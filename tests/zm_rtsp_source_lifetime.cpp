/*
 * This file is part of the ZoneMinder Project. See AUTHORS file for Copyright information
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation; either version 2 of the License, or (at your
 * option) any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

#include "zm_catch2.h"

#include "zm_config.h"
#include "zm_rtsp.h"

#include <arpa/inet.h>
#include <atomic>
#include <cerrno>
#include <chrono>
#include <csignal>
#include <cstdint>
#include <cstring>
#include <future>
#include <memory>
#include <netinet/in.h>
#include <string>
#include <sys/socket.h>
#include <thread>
#include <unistd.h>

// RtspThread::Run() deleted its RtpSource when the session ended (the camera went
// quiet for http_timeout, or sent RTCP BYE) while the capture thread was still
// waiting inside RtpSource::getFrame() on that source. The waiter then woke on
// freed memory. A camera needs no credentials to cause this: it only has to
// answer the handshake and then send nothing. getFrame() must instead return
// false. Under ASAN the pre-fix code reports a heap-use-after-free here.
// refs GHSA-8qf5-32q8-43g5

namespace {

// MSG_NOSIGNAL is Linux only. Elsewhere the socket option does the same job.
#if defined(MSG_NOSIGNAL)
const int kSendFlags = MSG_NOSIGNAL;
#else
const int kSendFlags = 0;
#endif

// Answers OPTIONS, DESCRIBE, SETUP and PLAY over interleaved TCP. What it does
// next depends on the mode: Silent sends no RTP at all and holds the connection
// open until told to stop, Stream sends a one packet frame every few
// milliseconds, CloseAfterPlay closes the connection, and CloseAtOnce closes it
// before answering anything.
class FakeRtspCamera {
 public:
  enum Mode { Silent, Stream, CloseAfterPlay, CloseAtOnce };

  explicit FakeRtspCamera(Mode mode = Silent) : mode_(mode) {
    listen_fd_ = socket(AF_INET, SOCK_STREAM, 0);
    int one = 1;
    setsockopt(listen_fd_, SOL_SOCKET, SO_REUSEADDR, &one, sizeof(one));
    sockaddr_in addr = {};
    addr.sin_family = AF_INET;
    addr.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    addr.sin_port = 0;
    bind(listen_fd_, reinterpret_cast<sockaddr *>(&addr), sizeof(addr));
    socklen_t len = sizeof(addr);
    getsockname(listen_fd_, reinterpret_cast<sockaddr *>(&addr), &len);
    port_ = ntohs(addr.sin_port);
    listen(listen_fd_, 1);
    thread_ = std::thread(&FakeRtspCamera::Serve, this);
  }

  ~FakeRtspCamera() {
    stop_ = true;
    if (thread_.joinable()) thread_.join();
    if (listen_fd_ >= 0) close(listen_fd_);
    listen_fd_ = -1;
  }

  int port() const { return port_; }

 private:
  void Serve() {
    int fd = accept(listen_fd_, nullptr, nullptr);
    if (fd < 0) return;
#if defined(SO_NOSIGPIPE)
    int one = 1;
    setsockopt(fd, SOL_SOCKET, SO_NOSIGPIPE, &one, sizeof(one));
#endif
    if (mode_ == CloseAtOnce) {
      close(fd);
      return;
    }
    const std::string sdp =
      "v=0\r\no=- 0 0 IN IP4 127.0.0.1\r\ns=Silent\r\n"
      "c=IN IP4 127.0.0.1\r\nt=0 0\r\n"
      "m=video 0 RTP/AVP 96\r\na=rtpmap:96 H264/90000\r\na=control:track0\r\n";
    std::string pending;
    bool playing = false;
    while (!playing and !stop_) {
      char buf[4096];
      ssize_t n = recv(fd, buf, sizeof(buf), 0);
      if (n <= 0) break;
      pending.append(buf, n);
      size_t end;
      while (!playing and (end = pending.find("\r\n\r\n")) != std::string::npos) {
        std::string request = pending.substr(0, end);
        pending.erase(0, end + 4);
        std::string method = request.substr(0, request.find(' '));
        std::string cseq = "1";
        size_t c = request.find("CSeq:");
        if (c != std::string::npos) {
          size_t e = request.find("\r\n", c);
          cseq = request.substr(c + 5, e == std::string::npos ? std::string::npos : e - c - 5);
          cseq.erase(0, cseq.find_first_not_of(' '));
        }
        std::string headers;
        if (method == "OPTIONS") {
          headers = "Public: OPTIONS, DESCRIBE, SETUP, PLAY, TEARDOWN\r\n\r\n";
        } else if (method == "DESCRIBE") {
          headers = "Content-Type: application/sdp\r\nContent-Length: " + std::to_string(sdp.size()) + "\r\n\r\n" + sdp;
        } else if (method == "SETUP") {
          headers = "Transport: RTP/AVP/TCP;interleaved=0-1\r\nSession: 12345;timeout=60\r\n\r\n";
        } else {
          headers = "Session: 12345;timeout=60\r\n\r\n";
          if (method == "PLAY") playing = true;
        }
        std::string response = "RTSP/1.0 200 OK\r\nCSeq: " + cseq + "\r\n" + headers;
        send(fd, response.data(), response.size(), kSendFlags);
      }
    }
    // Drain whatever the client sends (TEARDOWN) until told to stop.
    uint16_t seq = 0;
    while (!stop_ and mode_ != CloseAfterPlay) {
      char buf[1024];
      ssize_t n = recv(fd, buf, sizeof(buf), MSG_DONTWAIT);
      if (n == 0) break;
      if (mode_ == Stream) {
        // '$', channel 0, length, then a 12 byte RTP header with the marker bit
        // set and 8 bytes of H264 payload: one whole frame for getFrame().
        unsigned char packet[4 + 12 + 8] = {};
        packet[0] = '$';
        packet[3] = 12 + 8;
        packet[4] = 0x80;
        packet[5] = 0x80 | 96;
        packet[6] = seq >> 8;
        packet[7] = seq & 0xff;
        seq++;
        packet[16] = 0x41;
        packet[17] = 0x01;
        // Never block here: the client may have stopped reading.
        if (send(fd, packet, sizeof(packet), kSendFlags | MSG_DONTWAIT) < 0
            and errno != EAGAIN and errno != EWOULDBLOCK)
          break;
        std::this_thread::sleep_for(std::chrono::milliseconds(5));
      } else {
        std::this_thread::sleep_for(std::chrono::milliseconds(10));
      }
    }
    close(fd);
  }

  Mode mode_;
  int listen_fd_ = -1;
  int port_ = 0;
  std::atomic<bool> stop_{false};
  std::thread thread_;
};

}  // namespace

TEST_CASE("RtspThread::getFrame survives the session ending while it waits", "[RtspThread]") {
  int saved_timeout = config.http_timeout;
  config.http_timeout = 500;  // milliseconds of silence before Run() gives up

  FakeRtspCamera camera;
  {
    RtspThread rtsp(1, RtspThread::RTP_RTSP, "rtsp", "127.0.0.1", std::to_string(camera.port()),
                    "/stream", "", "", false);

    // Wait for PLAY to be answered and the source to exist.
    auto deadline = std::chrono::steady_clock::now() + std::chrono::seconds(5);
    while (!rtsp.hasSources() and std::chrono::steady_clock::now() < deadline)
      std::this_thread::sleep_for(std::chrono::milliseconds(5));
    REQUIRE(rtsp.hasSources());

    // Blocks: the camera sends nothing. Run() times out and drops the source while
    // this thread is waiting on it.
    Buffer frame;
    REQUIRE_FALSE(rtsp.getFrame(frame));

    // The session is gone, so a later call returns at once.
    deadline = std::chrono::steady_clock::now() + std::chrono::seconds(5);
    while (rtsp.hasSources() and std::chrono::steady_clock::now() < deadline)
      std::this_thread::sleep_for(std::chrono::milliseconds(5));
    REQUIRE_FALSE(rtsp.hasSources());
    REQUIRE_FALSE(rtsp.getFrame(frame));
  }
  config.http_timeout = saved_timeout;
}

namespace {

// The client writes to the camera with plain send(). A write to a connection the
// camera has closed can raise SIGPIPE, which would end the whole test run.
class IgnoreSigpipe {
 public:
  IgnoreSigpipe() : saved_(signal(SIGPIPE, SIG_IGN)) {}
  ~IgnoreSigpipe() { signal(SIGPIPE, saved_); }
 private:
  void (*saved_)(int);
};

// Sets how long Run() waits for the camera before "RTSP timed out", in
// milliseconds. Long here, so that it is not the timeout that ends the session.
class HttpTimeout {
 public:
  explicit HttpTimeout(int timeout) : saved_(config.http_timeout) { config.http_timeout = timeout; }
  ~HttpTimeout() { config.http_timeout = saved_; }
 private:
  int saved_;
};

bool WaitUntilStopped(const RtspThread &rtsp) {
  auto deadline = std::chrono::steady_clock::now() + std::chrono::seconds(5);
  while (!rtsp.IsStopped() and std::chrono::steady_clock::now() < deadline)
    std::this_thread::sleep_for(std::chrono::milliseconds(5));
  return rtsp.IsStopped();
}

// What RemoteCameraRtsp::Capture() does while it has no frame: test IsStopped(),
// call getFrame(), go round again. Returns how often getFrame() was called.
long CaptureLoopCalls(RtspThread &rtsp, std::chrono::milliseconds duration) {
  Buffer frame;
  long calls = 0;
  auto until = std::chrono::steady_clock::now() + duration;
  while (!rtsp.IsStopped() and std::chrono::steady_clock::now() < until) {
    if (rtsp.getFrame(frame)) break;
    calls++;
  }
  return calls;
}

}  // namespace

// Run() left on "RTSP connection closed" (and on "RTSP timed out") without
// marking the thread stopped. IsStopped() stayed false, getFrame() returned false
// at once because the source was gone, and the capture loop span on the two
// forever instead of returning -1 so that zmc reconnects.
TEST_CASE("RtspThread is stopped once the camera closes the connection", "[RtspThread]") {
  IgnoreSigpipe ignore_sigpipe;
  HttpTimeout http_timeout(30000);
  FakeRtspCamera camera(FakeRtspCamera::CloseAfterPlay);
  RtspThread rtsp(1, RtspThread::RTP_RTSP, "rtsp", "127.0.0.1", std::to_string(camera.port()),
                  "/stream", "", "", false);

  CHECK(WaitUntilStopped(rtsp));
  REQUIRE(CaptureLoopCalls(rtsp, std::chrono::milliseconds(200)) == 0);
}

// The same for a way out of Run() that comes before any source exists.
TEST_CASE("RtspThread is stopped once the handshake fails", "[RtspThread]") {
  IgnoreSigpipe ignore_sigpipe;
  HttpTimeout http_timeout(30000);
  FakeRtspCamera camera(FakeRtspCamera::CloseAtOnce);
  RtspThread rtsp(1, RtspThread::RTP_RTSP, "rtsp", "127.0.0.1", std::to_string(camera.port()),
                  "/stream", "", "", false);

  CHECK(WaitUntilStopped(rtsp));
  REQUIRE_FALSE(rtsp.hasSources());
  REQUIRE(CaptureLoopCalls(rtsp, std::chrono::milliseconds(200)) == 0);
}

// While the camera streams, Run() sleeps in RtpSource::handlePacket() until the
// capture thread takes the frame. Stop() only set a flag that Run() was not
// looking at, so ~RtspThread joined a thread that never woke.
TEST_CASE("RtspThread can be destroyed while the camera is streaming", "[RtspThread]") {
  IgnoreSigpipe ignore_sigpipe;
  HttpTimeout http_timeout(30000);
  // On the heap: if the destructor hangs, both are left behind with the stuck
  // thread so that the test fails instead of hanging the run.
  FakeRtspCamera *camera = new FakeRtspCamera(FakeRtspCamera::Stream);
  RtspThread *rtsp = new RtspThread(1, RtspThread::RTP_RTSP, "rtsp", "127.0.0.1",
                                    std::to_string(camera->port()), "/stream", "", "", false);

  auto deadline = std::chrono::steady_clock::now() + std::chrono::seconds(5);
  while (!rtsp->hasSources() and std::chrono::steady_clock::now() < deadline)
    std::this_thread::sleep_for(std::chrono::milliseconds(5));
  REQUIRE(rtsp->hasSources());

  // Take one frame, as capture would, then stop taking them. Run() is soon
  // waiting for the next one to be taken.
  Buffer frame;
  REQUIRE(rtsp->getFrame(frame));
  std::this_thread::sleep_for(std::chrono::milliseconds(200));

  auto destroyed = std::make_shared<std::promise<void>>();
  std::future<void> done = destroyed->get_future();
  std::thread destroyer([rtsp, destroyed] {
    delete rtsp;
    destroyed->set_value();
  });
  if (done.wait_for(std::chrono::seconds(5)) != std::future_status::ready) {
    destroyer.detach();
    FAIL("~RtspThread did not return within 5 seconds");
  }
  destroyer.join();
  delete camera;
}
