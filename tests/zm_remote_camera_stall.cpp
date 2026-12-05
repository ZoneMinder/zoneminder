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

#include "zm_config.h"
#include "zm_remote_camera.h"
#include "zm_remote_camera_http.h"
#include "zm_signal.h"
#include <arpa/inet.h>
#include <netinet/in.h>
#include <sys/socket.h>
#include <unistd.h>
#include <atomic>
#include <chrono>
#include <string>
#include <thread>
#include <utility>
#include <vector>

namespace {

// Answers one request with the chunks in turn, waiting the given milliseconds before each, then closes.
class PausingServer {
 public:
  explicit PausingServer(std::vector<std::pair<int, std::string>> chunks) : chunks_(std::move(chunks)) {
    fd_ = socket(AF_INET, SOCK_STREAM, 0);
    sockaddr_in addr = {};
    addr.sin_family = AF_INET;
    addr.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    bind(fd_, reinterpret_cast<sockaddr *>(&addr), sizeof(addr));
    socklen_t len = sizeof(addr);
    getsockname(fd_, reinterpret_cast<sockaddr *>(&addr), &len);
    port_ = ntohs(addr.sin_port);
    listen(fd_, 1);
    thread_ = std::thread([this] {
      int c = accept(fd_, nullptr, nullptr);
      if (c < 0) return;
      std::string req;
      char buf[1024];
      while (req.find("\r\n\r\n") == std::string::npos) {
        ssize_t n = recv(c, buf, sizeof(buf), 0);
        if (n <= 0) break;
        req.append(buf, n);
      }
      for (const auto &chunk : chunks_) {
        std::this_thread::sleep_for(std::chrono::milliseconds(chunk.first));
        send(c, chunk.second.data(), chunk.second.size(), MSG_NOSIGNAL);
      }
      close(c);
    });
  }
  ~PausingServer() {
    shutdown(fd_, SHUT_RDWR);
    close(fd_);
    thread_.join();
  }
  std::string Port() const { return std::to_string(port_); }

 private:
  std::vector<std::pair<int, std::string>> chunks_;
  int fd_;
  int port_;
  std::thread thread_;
};

// GetResponse() result for the simple parser, with a watchdog that sets zm_terminate if it never returns.
int ResponseFor(const std::vector<std::pair<int, std::string>> &chunks, bool &watchdog_fired) {
  config.http_timeout = 300;
  config.watch_max_delay = 1;
  config.http_version = "1.0";
  config.http_ua = "test";
  PausingServer server(chunks);
  RemoteCameraHttp camera(nullptr, "simple", "127.0.0.1", server.Port(), "/", "", "",
                          4, 4, 3, 0, 0, 0, 0, false, false);
  camera.Initialise();
  REQUIRE(camera.Connect() >= 0);
  REQUIRE(camera.SendRequest() == 0);

  std::atomic<bool> done{false};
  std::thread watchdog([&] {
    for (int i = 0; i < 50 && !done; i++) std::this_thread::sleep_for(std::chrono::milliseconds(100));
    if (!done) {
      watchdog_fired = true;
      zm_terminate = true;
    }
  });
  int result = camera.GetResponse();
  done = true;
  watchdog.join();
  zm_terminate = false;
  camera.Disconnect();
  return result;
}

const std::string kHead =
    "HTTP/1.0 200 OK\r\nContent-Type: multipart/x-mixed-replace;boundary=frame\r\n\r\n"
    "--frame\r\nContent-Type: image/jpeg\r\n\r\n";
const std::string kFirstHalf = std::string("\xff\xd8") + "ABCDEFGH";
const std::string kSecondHalf = std::string("IJKL") + "\xff\xd9";
const std::string kNext = "\r\n--frame\r\nContent-Type: image/jpeg\r\n\r\n";

}  // namespace

TEST_CASE("HTTP camera simple parser: a stall inside a part without Content-Length is not the end of the image", "[RemoteCamera]") {
  bool watchdog_fired = false;
  const int whole = static_cast<int>(kFirstHalf.size() + kSecondHalf.size());

  SECTION("the camera resumes after the select timeout") {
    // 700 ms is two timeouts of 300 ms, and less than watch_max_delay.
    int r = ResponseFor({{0, kHead + kFirstHalf}, {700, kSecondHalf + kNext}}, watchdog_fired);
    REQUIRE_FALSE(watchdog_fired);
    REQUIRE(r == whole);
  }

  SECTION("the camera never finishes the image") {
    int r = ResponseFor({{0, kHead + kFirstHalf}, {1600, kSecondHalf}}, watchdog_fired);
    REQUIRE_FALSE(watchdog_fired);
    REQUIRE(r < 0);
  }

  SECTION("a complete image still ends at the timeout when the next boundary comes with the next frame") {
    int r = ResponseFor({{0, kHead + kFirstHalf + kSecondHalf}, {700, kNext}}, watchdog_fired);
    REQUIRE_FALSE(watchdog_fired);
    REQUIRE(r == whole);
  }
}
