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
 * You should have received a copy of the GNU General Public License along
 * with this program. If not, see <http://www.gnu.org/licenses/>.
 */

#include "zm_catch2.h"

#include "zm_analysis_feed.h"
#include "zm_comms.h"
#include "zm_config.h"
#include "zm_monitor.h"
#include "zm_secondary_stream.h"
#include "zm_stream_socket.h"
#include "zm_stream_socket_protocol.h"

#include <arpa/inet.h>
#include <atomic>
#include <chrono>
#include <filesystem>
#include <fstream>
#include <iterator>
#include <memory>
#include <mutex>
#include <netinet/in.h>
#include <string>
#include <poll.h>
#include <sys/socket.h>
#include <sys/time.h>
#include <thread>
#include <unistd.h>
#include <vector>

using namespace zm::stream_socket;
using namespace std::chrono_literals;

namespace {

const std::string kSockPath =
    "/tmp/zm.secondary_stream.unittest." + std::to_string(getpid()) + ".sock";

std::string fixture(const std::string &name) {
  return (std::filesystem::path(ZM_SOURCE_DIR) / "tests" / "data" / "mp4" / name).string();
}

struct Received {
  Header header;
  std::vector<uint8_t> payload;
};

class Viewer {
 public:
  bool Connect() { return sock_.connect(kSockPath.c_str()); }

  bool Read(Received &message, std::chrono::milliseconds timeout = 5s) {
    uint8_t header[kHeaderSize];
    if (!ReadExact(header, kHeaderSize, timeout) or !ParseHeader(header, message.header))
      return false;
    message.payload.resize(message.header.payload_size());
    return message.payload.empty() or
           ReadExact(message.payload.data(), message.payload.size(), timeout);
  }

  // Reads until a message matches or the time runs out.
  template<typename Pred>
  bool ReadUntil(Received &message, Pred pred, std::chrono::seconds limit = 10s) {
    auto end = std::chrono::steady_clock::now() + limit;
    while (std::chrono::steady_clock::now() < end) {
      if (!Read(message))
        return false;
      if (pred(message))
        return true;
    }
    return false;
  }

 private:
  bool ReadExact(uint8_t *out, size_t len, std::chrono::milliseconds timeout) {
    timeval tv = {};
    tv.tv_sec = timeout.count() / 1000;
    tv.tv_usec = (timeout.count() % 1000) * 1000;
    setsockopt(sock_.getDesc(), SOL_SOCKET, SO_RCVTIMEO, &tv, sizeof(tv));
    size_t done = 0;
    while (done < len) {
      ssize_t bytes = ::recv(sock_.getDesc(), out + done, len - done, 0);
      if (bytes <= 0)
        return false;
      done += bytes;
    }
    return true;
  }

  zm::TcpUnixClient sock_;
};

bool is_type(const Received &message, MessageType type, StreamId stream) {
  return message.header.type == static_cast<uint8_t>(type)
         and message.header.stream == static_cast<uint8_t>(stream);
}

bool is_event(const Received &message, uint16_t code) {
  if (message.header.type != static_cast<uint8_t>(MessageType::Event))
    return false;
  MonitorEvent event;
  return ParseEvent(message.payload.data(), message.payload.size(), event) and event.code == code;
}

template<typename Pred>
bool wait_for(Pred pred, std::chrono::milliseconds limit) {
  auto end = std::chrono::steady_clock::now() + limit;
  while (std::chrono::steady_clock::now() < end) {
    if (pred())
      return true;
    std::this_thread::sleep_for(10ms);
  }
  return pred();
}

SecondaryStream::Config file_config() {
  SecondaryStream::Config config;
  config.path = fixture("sidx-moof.mp4");
  config.protocol_whitelist = "file";
  config.poll_interval = 10ms;
  return config;
}

// A TCP port on the loopback. What it does with a connection is up to serve.
class TcpServer {
 public:
  TcpServer() {
    fd_ = ::socket(AF_INET, SOCK_STREAM, 0);
    REQUIRE(fd_ >= 0);
    sockaddr_in addr = {};
    addr.sin_family = AF_INET;
    addr.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    REQUIRE(::bind(fd_, reinterpret_cast<sockaddr *>(&addr), sizeof(addr)) == 0);
    REQUIRE(::listen(fd_, 4) == 0);
    socklen_t len = sizeof(addr);
    REQUIRE(::getsockname(fd_, reinterpret_cast<sockaddr *>(&addr), &len) == 0);
    port_ = ntohs(addr.sin_port);
  }
  virtual ~TcpServer() { Shutdown(); }

  int Port() const { return port_; }

 protected:
  void Run() { thread_ = std::thread([this] { Accept(); }); }
  void Shutdown() {
    stop_ = true;
    if (fd_ >= 0)
      ::shutdown(fd_, SHUT_RDWR);
    if (thread_.joinable())
      thread_.join();
    if (fd_ >= 0)
      ::close(fd_);
    fd_ = -1;
  }
  virtual void Serve(int client) = 0;

  std::atomic<bool> stop_{false};

 private:
  void Accept() {
    while (!stop_) {
      // shutdown() on a listening socket wakes accept() on Linux but not on
      // every macOS, so wait with a timeout and look at stop_
      pollfd waiting = {fd_, POLLIN, 0};
      if (::poll(&waiting, 1, 50) <= 0)
        continue;
      int client = ::accept(fd_, nullptr, nullptr);
      if (client < 0)
        return;
      Serve(client);
      ::close(client);
    }
  }

  int fd_ = -1;
  int port_ = 0;
  std::thread thread_;
};

// Accepts and never answers, so an RTSP open against it blocks until it is
// interrupted.
class SilentServer : public TcpServer {
 public:
  SilentServer() { Run(); }
  ~SilentServer() override { Shutdown(); }

 protected:
  void Serve(int client) override {
    char byte;
    while (!stop_ and ::recv(client, &byte, 1, MSG_DONTWAIT) != 0)
      std::this_thread::sleep_for(10ms);
  }
};

// A camera that never stops: sends a fragmented mp4's header once, then its
// fragments over and over at about the rate they play. The timestamps start
// again on each pass, which a consumer sees as a stream that keeps coming.
class EndlessCamera : public TcpServer {
 public:
  explicit EndlessCamera(const std::string &path) {
    std::ifstream file(path, std::ios::binary);
    data_.assign(std::istreambuf_iterator<char>(file), std::istreambuf_iterator<char>());
    // Top-level boxes: u32 big-endian size, then a four character type
    size_t pos = 0;
    fragments_end_ = data_.size();
    while (pos + 8 <= data_.size()) {
      const unsigned char *box = reinterpret_cast<const unsigned char *>(data_.data()) + pos;
      size_t size = (size_t{box[0]} << 24) | (size_t{box[1]} << 16) | (size_t{box[2]} << 8) | box[3];
      std::string type(data_.data() + pos + 4, 4);
      if (type == "moof" and fragments_begin_ == 0)
        fragments_begin_ = pos;
      if (type == "mfra")
        fragments_end_ = pos;
      if (size < 8)
        break;
      pos += size;
    }
    REQUIRE(fragments_begin_ > 0);
    REQUIRE(fragments_end_ > fragments_begin_);
    Run();
  }
  ~EndlessCamera() override { Shutdown(); }

  int Connections() const { return connections_; }
  bool PeerGone() const { return peer_gone_; }
  // When each connection was accepted
  std::vector<std::chrono::steady_clock::time_point> ConnectedAt() const {
    std::lock_guard<std::mutex> lock(mutex_);
    return connected_at_;
  }

  // Set to stop sending and keep the connection, as a camera that hangs does
  std::atomic<bool> quiet{false};
  // Set before a connection to send the whole file at once and then go quiet
  std::atomic<bool> burst_then_quiet{false};

 protected:
  void Serve(int client) override {
    ++connections_;
    {
      std::lock_guard<std::mutex> lock(mutex_);
      connected_at_.push_back(std::chrono::steady_clock::now());
    }
    peer_gone_ = false;
    if (burst_then_quiet) {
      if (Send(client, 0, fragments_end_))
        Hold(client);
      return;
    }
    if (!Send(client, 0, fragments_begin_))
      return;
    while (!stop_) {
      for (size_t pos = fragments_begin_; pos < fragments_end_ and !stop_; pos += kStep) {
        if (quiet) {
          Hold(client);
          return;
        }
        if (!Send(client, pos, std::min(pos + kStep, fragments_end_)))
          return;
        std::this_thread::sleep_for(50ms);
      }
    }
  }

 private:
  // Sends nothing more, until the peer closes the connection
  void Hold(int client) {
    char byte;
    while (!stop_) {
      if (::recv(client, &byte, 1, MSG_DONTWAIT) == 0) {
        peer_gone_ = true;
        return;
      }
      std::this_thread::sleep_for(10ms);
    }
  }

  bool Send(int client, size_t begin, size_t end) {
    if (::send(client, data_.data() + begin, end - begin, MSG_NOSIGNAL)
        == static_cast<ssize_t>(end - begin))
      return true;
    peer_gone_ = true;
    return false;
  }

  static constexpr size_t kStep = 1200;

  std::vector<char> data_;
  size_t fragments_begin_ = 0;
  size_t fragments_end_ = 0;
  std::atomic<int> connections_{0};
  std::atomic<bool> peer_gone_{false};
  mutable std::mutex mutex_;
  std::vector<std::chrono::steady_clock::time_point> connected_at_;
};

// A capture monitor with only the fields StartSecondaryStream reads, so a test
// can change them the way a reload does.
class RelayMonitor : public Monitor {
 public:
  RelayMonitor() {
    id = 1;
    purpose = CAPTURE;
    type = FFMPEG;
  }
  void SetSecondPath(const std::string &path) { second_path = path; }
  const SecondaryStream *Relay() const { return secondary_stream.get(); }
};

}  // namespace

TEST_CASE("SecondaryStream leaves the camera alone until a consumer connects", "[secondary_stream]") {
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  SecondaryStream stream(1, file_config(), &socket);
  stream.Start();

  std::this_thread::sleep_for(300ms);
  REQUIRE(stream.Opens() == 0);
  REQUIRE_FALSE(stream.IsOpen());

  Viewer viewer;
  REQUIRE(viewer.Connect());
  REQUIRE(wait_for([&] { return stream.Opens() == 1; }, 5s));

  stream.Stop();
  socket.Stop();
}

TEST_CASE("SecondaryStream relays video and audio on the socket's own stream ids", "[secondary_stream]") {
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  SecondaryStream stream(1, file_config(), &socket);
  stream.Start();

  Viewer viewer;
  REQUIRE(viewer.Connect());

  // Connected before the camera stream is open: the snapshot comes first and
  // says nothing is wrong.
  Received message;
  REQUIRE(viewer.Read(message));
  REQUIRE(is_event(message, kEventSnapshot));
  MonitorEvent snapshot;
  REQUIRE(ParseEvent(message.payload.data(), message.payload.size(), snapshot));
  REQUIRE_FALSE(snapshot.has_health_code);

  bool audio_hello = false;
  bool video_hello = false;
  bool audio_before_video = false;
  bool video_media = false;
  bool audio_media = false;
  HelloInfo video_info;
  REQUIRE(viewer.ReadUntil(message, [&](const Received &m) {
    if (is_type(m, MessageType::Hello, StreamId::Audio)) {
      audio_hello = true;
      audio_before_video = !video_hello;
    } else if (is_type(m, MessageType::Hello, StreamId::Video)) {
      video_hello = true;
      REQUIRE(ParseHello(m.payload.data(), m.payload.size(), video_info));
    } else if (is_type(m, MessageType::Media, StreamId::Video)) {
      video_media = true;
      // Nothing is relayed before it is announced
      REQUIRE(video_hello);
    } else if (is_type(m, MessageType::Media, StreamId::Audio)) {
      audio_media = true;
      REQUIRE(audio_hello);
    }
    return video_media and audio_media;
  }));
  REQUIRE(audio_before_video);
  REQUIRE(video_info.codec_name == "h264");
  REQUIRE(video_info.width > 0);
  REQUIRE(video_info.height > 0);

  stream.Stop();
  socket.Stop();
}

TEST_CASE("SecondaryStream relays a SecondPath that only has video", "[secondary_stream]") {
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  SecondaryStream::Config config = file_config();
  config.path = fixture("video-only.mp4");
  SecondaryStream stream(1, config, &socket);
  stream.Start();

  Viewer viewer;
  REQUIRE(viewer.Connect());
  Received message;
  REQUIRE(viewer.ReadUntil(message, [&](const Received &m) {
    REQUIRE_FALSE(is_type(m, MessageType::Hello, StreamId::Audio));
    return is_type(m, MessageType::Media, StreamId::Video);
  }));

  stream.Stop();
  socket.Stop();
}

TEST_CASE("SecondaryStream closes the camera stream once nobody is connected", "[secondary_stream]") {
  EndlessCamera camera(fixture("sidx-moof.mp4"));
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  SecondaryStream::Config config;
  config.path = "tcp://127.0.0.1:" + std::to_string(camera.Port());
  config.protocol_whitelist = "tcp";
  config.poll_interval = 10ms;
  config.linger = 300ms;
  SecondaryStream stream(1, config, &socket);
  stream.Start();

  {
    Viewer viewer;
    REQUIRE(viewer.Connect());
    REQUIRE(wait_for([&] { return stream.IsOpen(); }, 10s));
    // Well past the linger with a consumer connected: it stays open
    Received message;
    auto until = std::chrono::steady_clock::now() + 1s;
    while (std::chrono::steady_clock::now() < until)
      viewer.Read(message, 100ms);
    REQUIRE(stream.IsOpen());
  }  // the consumer leaves

  REQUIRE(wait_for([&] { return !stream.IsOpen(); }, 10s));
  // The camera, still sending, sees the session end
  REQUIRE(wait_for([&] { return camera.PeerGone(); }, 5s));

  // and it is not opened again until somebody asks
  std::this_thread::sleep_for(500ms);
  REQUIRE(stream.Opens() == 1);
  REQUIRE(camera.Connections() == 1);

  Viewer again;
  REQUIRE(again.Connect());
  REQUIRE(wait_for([&] { return stream.Opens() == 2; }, 10s));

  stream.Stop();
  socket.Stop();
}

// The linger runs on the clock, not on packets: a stream that has stopped
// sending still closes when its last consumer has been gone that long, well
// before the read timeout would end it as a failure.
TEST_CASE("SecondaryStream closes a stream that has gone quiet once nobody is connected", "[secondary_stream]") {
  EndlessCamera camera(fixture("sidx-moof.mp4"));
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  SecondaryStream::Config config;
  config.path = "tcp://127.0.0.1:" + std::to_string(camera.Port());
  config.protocol_whitelist = "tcp";
  config.poll_interval = 10ms;
  config.linger = 300ms;
  REQUIRE(config.read_timeout >= 10s);
  SecondaryStream stream(1, config, &socket);
  stream.Start();

  std::chrono::steady_clock::time_point left;
  {
    Viewer viewer;
    REQUIRE(viewer.Connect());
    REQUIRE(wait_for([&] { return stream.IsOpen(); }, 10s));
    camera.quiet = true;
    std::this_thread::sleep_for(200ms);
    left = std::chrono::steady_clock::now();
  }  // the consumer leaves a camera that sends nothing

  REQUIRE(wait_for([&] { return !stream.IsOpen(); }, 5s));
  REQUIRE(std::chrono::steady_clock::now() - left < 3s);
  REQUIRE(wait_for([&] { return camera.PeerGone(); }, 5s));

  stream.Stop();
  socket.Stop();
}

// A stream that opens, sends a little and then hangs is open until the read
// times out. That is not a stream that works, so the delay before each retry
// still grows.
TEST_CASE("SecondaryStream backs off from a stream that opens and then hangs", "[secondary_stream]") {
  EndlessCamera camera(fixture("sidx-moof.mp4"));
  camera.burst_then_quiet = true;
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  SecondaryStream::Config config;
  config.path = "tcp://127.0.0.1:" + std::to_string(camera.Port());
  config.protocol_whitelist = "tcp";
  config.poll_interval = 10ms;
  config.read_timeout = 500ms;
  config.stable_after = 400ms;
  config.retry_delay = 500ms;
  SecondaryStream stream(1, config, &socket);
  stream.Start();

  Viewer viewer;
  REQUIRE(viewer.Connect());
  REQUIRE(wait_for([&] { return camera.Connections() >= 4; }, 30s));
  stream.Stop();
  socket.Stop();

  // Each try lasts as long as the last, so the gaps differ by the delay alone:
  // 0.5 s, 1 s, then 2 s
  auto at = camera.ConnectedAt();
  auto first_gap = at[1] - at[0];
  auto third_gap = at[3] - at[2];
  REQUIRE(third_gap - first_gap >= 1s);
}

TEST_CASE("SecondaryStream keeps the camera stream through a short gap between consumers", "[secondary_stream]") {
  EndlessCamera camera(fixture("sidx-moof.mp4"));
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  SecondaryStream::Config config;
  config.path = "tcp://127.0.0.1:" + std::to_string(camera.Port());
  config.protocol_whitelist = "tcp";
  config.poll_interval = 10ms;
  config.linger = 30s;
  SecondaryStream stream(1, config, &socket);
  stream.Start();

  {
    Viewer viewer;
    REQUIRE(viewer.Connect());
    REQUIRE(wait_for([&] { return stream.IsOpen(); }, 10s));
  }
  std::this_thread::sleep_for(500ms);
  REQUIRE(stream.IsOpen());

  // The next consumer is primed from the stream that stayed open
  Viewer next;
  REQUIRE(next.Connect());
  Received message;
  REQUIRE(next.ReadUntil(message, [&](const Received &m) {
    return is_type(m, MessageType::Hello, StreamId::Video);
  }));
  REQUIRE(stream.Opens() == 1);

  stream.Stop();
  socket.Stop();
}

TEST_CASE("SecondaryStream refuses a protocol outside its whitelist", "[secondary_stream]") {
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  SecondaryStream::Config config;
  config.path = fixture("sidx-moof.mp4");  // a file, with the default network-only whitelist
  config.poll_interval = 10ms;
  SecondaryStream stream(1, config, &socket);
  stream.Start();

  Viewer viewer;
  REQUIRE(viewer.Connect());
  Received message;
  REQUIRE(viewer.ReadUntil(message, [&](const Received &m) {
    return is_event(m, kEventConnectionFailed);
  }));
  REQUIRE(stream.Opens() == 0);

  // A consumer that connects now learns of the fault from its snapshot
  Viewer late;
  REQUIRE(late.Connect());
  REQUIRE(late.Read(message));
  REQUIRE(is_event(message, kEventSnapshot));
  MonitorEvent snapshot;
  REQUIRE(ParseEvent(message.payload.data(), message.payload.size(), snapshot));
  REQUIRE(snapshot.has_health_code);
  REQUIRE(snapshot.health_code == kEventConnectionFailed);

  stream.Stop();
  socket.Stop();
}

TEST_CASE("SecondaryStream::Stop returns promptly while the camera does not answer", "[secondary_stream]") {
  SilentServer camera;
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  SecondaryStream::Config config;
  config.path = "rtsp://127.0.0.1:" + std::to_string(camera.Port()) + "/sub";
  config.poll_interval = 10ms;
  SecondaryStream stream(1, config, &socket);
  stream.Start();

  Viewer viewer;
  REQUIRE(viewer.Connect());
  std::this_thread::sleep_for(500ms);  // now blocked in the open

  auto begin = std::chrono::steady_clock::now();
  stream.Stop();
  REQUIRE(std::chrono::steady_clock::now() - begin < 2s);
  REQUIRE(stream.Opens() == 0);

  socket.Stop();
}

// A SecondPath that opens and then ends at once (the file reaches EOF) is
// retried with a growing delay, as one that will not open is, rather than at
// the first retry delay forever.
TEST_CASE("SecondaryStream backs off from a stream that keeps ending", "[secondary_stream]") {
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  SecondaryStream::Config config = file_config();
  config.retry_delay = 20ms;
  SecondaryStream stream(1, config, &socket);
  stream.Start();

  Viewer viewer;
  REQUIRE(viewer.Connect());
  REQUIRE(wait_for([&] { return stream.Opens() >= 1; }, 5s));
  std::this_thread::sleep_for(1s);
  // 20, 40, 80, 160, 320 ms: about six opens. Without the back off, one every
  // 20 ms or so.
  REQUIRE(stream.Opens() >= 2);
  REQUIRE(stream.Opens() <= 10);

  stream.Stop();
  socket.Stop();
}

// zmc re-reads the monitor on a reload (SIGHUP) and calls StartSecondaryStream
// again. A changed SecondPath has to reach the relay, and a cleared one has to
// stop it, as a changed Path reaches the main camera.
TEST_CASE("Monitor restarts the secondary relay when a reload changes SecondPath", "[secondary_stream]") {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
  char dir_template[] = "/tmp/zm.secondary_reload.XXXXXX";
  REQUIRE(mkdtemp(dir_template));
  const std::string dir = dir_template;
  const std::string saved_socks = staticConfig.PATH_SOCKS;
  staticConfig.PATH_SOCKS = dir;
  const std::string sock = dir + "/stream_1_secondary.sock";

  {
    RelayMonitor monitor;
    monitor.SetSecondPath("rtsp://127.0.0.1:1/first");
    monitor.StartSecondaryStream();
    REQUIRE(monitor.Relay());
    REQUIRE(monitor.Relay()->GetConfig().path == "rtsp://127.0.0.1:1/first");
    const SecondaryStream *first = monitor.Relay();

    // Unchanged: the relay, and its consumers, are left alone
    monitor.StartSecondaryStream();
    REQUIRE(monitor.Relay() == first);

    monitor.SetSecondPath("rtsp://127.0.0.1:1/second");
    monitor.StartSecondaryStream();
    REQUIRE(monitor.Relay());
    REQUIRE(monitor.Relay()->GetConfig().path == "rtsp://127.0.0.1:1/second");
    REQUIRE(std::filesystem::exists(sock));

    monitor.SetSecondPath("");
    monitor.StartSecondaryStream();
    REQUIRE_FALSE(monitor.Relay());
    REQUIRE_FALSE(std::filesystem::exists(sock));
  }

  staticConfig.PATH_SOCKS = saved_socks;
  std::filesystem::remove_all(dir);
}

TEST_CASE("SecondaryStream rescales pts and passes a missing one through", "[secondary_stream]") {
  REQUIRE(SecondaryStream::RescalePts(90000, {1, 90000}) == AV_TIME_BASE);
  REQUIRE(SecondaryStream::RescalePts(-45000, {1, 90000}) == -AV_TIME_BASE / 2);
  REQUIRE(SecondaryStream::RescalePts(AV_NOPTS_VALUE, {1, 90000}) == AV_NOPTS_VALUE);
}

namespace {

// Records what the relay hands its sink, and wants the stream when told to.
class RecordingSink : public SecondaryStreamSink {
 public:
  void StreamOpened(const AVCodecParameters *par, AVRational) override {
    std::lock_guard<std::mutex> lock(mutex_);
    events_.push_back("open");
    width_ = par->width;
  }
  void StreamPacket(const AVPacket *, SystemTimePoint) override {
    std::lock_guard<std::mutex> lock(mutex_);
    const auto now = std::chrono::steady_clock::now();
    if (events_.empty() or events_.back() != "packet") {
      events_.push_back("packet");
    } else if (now - last_packet_ > longest_gap_) {
      longest_gap_ = now - last_packet_;
    }
    last_packet_ = now;
    ++packets_;
  }
  void StreamClosed() override {
    std::lock_guard<std::mutex> lock(mutex_);
    events_.push_back("close");
  }
  bool Wanted(std::chrono::steady_clock::time_point) const override { return wanted; }

  std::vector<std::string> Events() {
    std::lock_guard<std::mutex> lock(mutex_);
    return events_;
  }
  int Packets() {
    std::lock_guard<std::mutex> lock(mutex_);
    return packets_;
  }
  // The longest wait between two packets of one open stream
  std::chrono::steady_clock::duration LongestGap() {
    std::lock_guard<std::mutex> lock(mutex_);
    return longest_gap_;
  }
  int Width() {
    std::lock_guard<std::mutex> lock(mutex_);
    return width_;
  }

  std::atomic<bool> wanted{false};

 private:
  std::mutex mutex_;
  std::vector<std::string> events_;
  int packets_ = 0;
  std::chrono::steady_clock::time_point last_packet_;
  std::chrono::steady_clock::duration longest_gap_{};
  int width_ = 0;
};

SecondaryStream::Config camera_config(const EndlessCamera &camera) {
  SecondaryStream::Config config;
  config.path = "tcp://127.0.0.1:" + std::to_string(camera.Port());
  config.protocol_whitelist = "tcp";
  config.poll_interval = 10ms;
  config.linger = 300ms;
  return config;
}

}  // namespace

TEST_CASE("SecondaryStream hands its sink the codec, then packets, then a close", "[secondary_stream]") {
  EndlessCamera camera(fixture("sidx-moof.mp4"));
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  auto sink = std::make_shared<RecordingSink>();
  sink->wanted = true;
  SecondaryStream stream(1, camera_config(camera), &socket, sink);
  stream.Start();

  REQUIRE(wait_for([&] { return sink->Packets() > 10; }, 10s));
  stream.Stop();
  socket.Stop();

  std::vector<std::string> events = sink->Events();
  REQUIRE(events.size() >= 3);
  REQUIRE(events[0] == "open");
  REQUIRE(events[1] == "packet");
  REQUIRE(events.back() == "close");
  REQUIRE(sink->Width() == 160);
}

// When a read times out, FFmpeg hands over the packets it was still holding
// before it reports the error. They are as old as the timeout, so the sink
// must not get them as if the stream had come back.
TEST_CASE("SecondaryStream hands its sink nothing from a read that timed out", "[secondary_stream]") {
  EndlessCamera camera(fixture("sidx-moof.mp4"));
  camera.burst_then_quiet = true;
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  auto sink = std::make_shared<RecordingSink>();
  sink->wanted = true;
  SecondaryStream::Config config;
  config.path = "tcp://127.0.0.1:" + std::to_string(camera.Port());
  config.protocol_whitelist = "tcp";
  config.poll_interval = 10ms;
  config.read_timeout = 500ms;
  config.retry_delay = 5s;
  SecondaryStream stream(1, config, &socket, sink);
  stream.Start();

  REQUIRE(wait_for([&] {
    auto events = sink->Events();
    return !events.empty() and events.back() == "close";
  }, 10s));
  stream.Stop();
  socket.Stop();
  REQUIRE(sink->Packets() > 0);
  REQUIRE(sink->LongestGap() < 400ms);
}

TEST_CASE("SecondaryStream stays open while its sink wants it, with no consumer connected", "[secondary_stream]") {
  EndlessCamera camera(fixture("sidx-moof.mp4"));
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  auto sink = std::make_shared<RecordingSink>();
  SecondaryStream stream(1, camera_config(camera), &socket, sink);
  stream.Start();

  // A sink that does not want the stream is no reason to open it
  std::this_thread::sleep_for(300ms);
  REQUIRE(stream.Opens() == 0);

  sink->wanted = true;
  REQUIRE(wait_for([&] { return stream.IsOpen(); }, 10s));
  // Well past the linger with nobody connected to the socket: still open
  std::this_thread::sleep_for(1s);
  REQUIRE(stream.IsOpen());
  REQUIRE(socket.ClientCount() == 0);
  int packets = sink->Packets();
  REQUIRE(wait_for([&] { return sink->Packets() > packets; }, 5s));

  // Once the sink lets go it closes after the linger, and stays closed
  sink->wanted = false;
  REQUIRE(wait_for([&] { return !stream.IsOpen(); }, 10s));
  REQUIRE(wait_for([&] { return camera.PeerGone(); }, 5s));
  std::this_thread::sleep_for(300ms);
  REQUIRE(stream.Opens() == 1);

  stream.Stop();
  socket.Stop();
}

TEST_CASE("An AnalysisFeed's lease opens the secondary stream, which it then decodes", "[secondary_stream]") {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
  EndlessCamera camera(fixture("sidx-moof.mp4"));
  StreamSocket socket(1, kSockPath);
  REQUIRE(socket.Start());
  AnalysisFeed::Options options;
  // Long enough that a test runner that stalls the thread below does not drop it
  options.lease = 1s;
  auto feed = std::make_shared<AnalysisFeed>(1, options);
  AnalysisFeed::Settings settings;
  settings.monitor_width = 640;
  settings.monitor_height = 480;
  feed->SetSettings(settings);
  SecondaryStream stream(1, camera_config(camera), &socket, feed);
  stream.Start();

  // No lease, no consumer: the camera is left alone
  std::this_thread::sleep_for(300ms);
  REQUIRE(stream.Opens() == 0);

  // Analysis renews the lease as it goes; frames come and the feed is healthy
  std::atomic<bool> leasing{true};
  std::thread analysis([&] {
    while (leasing) {
      feed->Lease(std::chrono::steady_clock::now());
      std::this_thread::sleep_for(20ms);
    }
  });
  // A failed REQUIRE below must not leave the thread running
  struct Joiner {
    std::atomic<bool> &leasing;
    std::thread &thread;
    ~Joiner() {
      leasing = false;
      if (thread.joinable())
        thread.join();
    }
  } joiner{leasing, analysis};
  const bool healthy = wait_for([&] { return feed->Healthy(); }, 30s);
  INFO("opens " << stream.Opens() << ", open " << stream.IsOpen() << ", frames decoded " << feed->FramesDecoded());
  REQUIRE(healthy);
  REQUIRE(socket.ClientCount() == 0);
  auto frame = feed->Select(std::chrono::system_clock::now(), 0);
  REQUIRE(frame != nullptr);
  REQUIRE(frame->width == 160);

  // Analysis stops: the lease lapses, the relay closes after the linger and
  // the feed is no longer usable
  leasing = false;
  analysis.join();
  REQUIRE(wait_for([&] { return !stream.IsOpen(); }, 10s));
  REQUIRE_FALSE(feed->Healthy());
  REQUIRE(stream.Opens() == 1);

  stream.Stop();
  feed->Stop();
  socket.Stop();
}
