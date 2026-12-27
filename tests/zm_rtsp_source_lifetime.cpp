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
#include <chrono>
#include <cstring>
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

// Answers OPTIONS, DESCRIBE, SETUP and PLAY over interleaved TCP, then sends no
// RTP at all and holds the connection open until told to stop.
class SilentRtspCamera {
 public:
  SilentRtspCamera() {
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
    thread_ = std::thread(&SilentRtspCamera::Serve, this);
  }

  ~SilentRtspCamera() {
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
        send(fd, response.data(), response.size(), MSG_NOSIGNAL);
      }
    }
    // No RTP. Drain whatever the client sends (TEARDOWN) until told to stop.
    while (!stop_) {
      char buf[1024];
      ssize_t n = recv(fd, buf, sizeof(buf), MSG_DONTWAIT);
      if (n == 0) break;
      std::this_thread::sleep_for(std::chrono::milliseconds(10));
    }
    close(fd);
  }

  int listen_fd_ = -1;
  int port_ = 0;
  std::atomic<bool> stop_{false};
  std::thread thread_;
};

}  // namespace

TEST_CASE("RtspThread::getFrame survives the session ending while it waits", "[RtspThread]") {
  int saved_timeout = config.http_timeout;
  config.http_timeout = 500;  // milliseconds of silence before Run() gives up

  SilentRtspCamera camera;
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
