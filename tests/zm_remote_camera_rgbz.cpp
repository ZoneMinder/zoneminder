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

#include "zm_http_camera_config.h"
#include "zm_image.h"
#include "zm_packet.h"
#include "zm_remote_camera.h"
#include "zm_remote_camera_http.h"
#include <arpa/inet.h>
#include <netinet/in.h>
#include <sys/socket.h>
#include <unistd.h>
#include <zlib.h>
#include <cstring>
#include <memory>
#include <string>
#include <thread>
#include <vector>

namespace {

// 32 pixels, so that a row of RGB24 has no padding in an Image.
constexpr int kWidth = 32;
constexpr int kHeight = 16;
constexpr size_t kFrameSize = kWidth * kHeight * 3;

std::vector<unsigned char> TestFrame() {
  std::vector<unsigned char> frame(kFrameSize);
  for (size_t i = 0; i < frame.size(); i++) frame[i] = static_cast<unsigned char>(i * 7 + i / 96);
  return frame;
}

std::string Compressed(const std::vector<unsigned char> &frame, int level) {
  uLongf size = compressBound(frame.size());
  std::string out(size, '\0');
  REQUIRE(compress2(reinterpret_cast<Bytef *>(&out[0]), &size, frame.data(), frame.size(), level) == Z_OK);
  out.resize(size);
  return out;
}

// Answers one request on a loopback port, then closes.
class OneReplyServer {
 public:
  explicit OneReplyServer(std::string reply) : reply_(std::move(reply)) {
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
      send(c, reply_.data(), reply_.size(), MSG_NOSIGNAL);
      close(c);
    });
  }
  ~OneReplyServer() {
    shutdown(fd_, SHUT_RDWR);
    close(fd_);
    thread_.join();
  }
  std::string Port() const { return std::to_string(port_); }

 private:
  std::string reply_;
  int fd_;
  int port_;
  std::thread thread_;
};

// What Capture() makes of a camera that answers with this content type and body.
int CaptureFrom(const std::string &type, const std::string &body, std::shared_ptr<ZMPacket> &packet) {
  HttpCameraConfig http_camera_config;
  // Creating an Image reads this, and it is null in the test build.
  if (!config.font_file_location) config.font_file_location = "";
  OneReplyServer server("HTTP/1.0 200 OK\r\nContent-Type: " + type +
                        "\r\nContent-Length: " + std::to_string(body.size()) + "\r\n\r\n" + body);
  RemoteCameraHttp camera(nullptr, "simple", "127.0.0.1", server.Port(), "/", "", "",
                          kWidth, kHeight, 3, 0, 0, 0, 0, false, false);
  camera.Initialise();
  REQUIRE(camera.Connect() >= 0);
  REQUIRE(camera.SendRequest() == 0);
  int result = camera.Capture(packet);
  camera.Disconnect();
  return result;
}

}  // namespace

// The frame was unzipped into the image, and then a frame's worth of bytes from after the
// body was copied over it, which read past the end of the receive buffer.
TEST_CASE("HTTP camera: a zipped RGB frame is what the camera sent", "[RemoteCamera]") {
  const std::vector<unsigned char> frame = TestFrame();
  auto packet = std::make_shared<ZMPacket>();

  SECTION("compressed") {
    REQUIRE(CaptureFrom("image/x-rgbz", Compressed(frame, 9), packet) == 1);
  }
  SECTION("stored") {
    REQUIRE(CaptureFrom("image/x-rgbz", Compressed(frame, 0), packet) == 1);
  }
  SECTION("not zipped") {
    REQUIRE(CaptureFrom("image/x-rgb", std::string(frame.begin(), frame.end()), packet) == 1);
  }

  REQUIRE(packet->image != nullptr);
  REQUIRE(packet->image->Size() == frame.size());
  REQUIRE(memcmp(packet->image->Buffer(), frame.data(), frame.size()) == 0);
}

TEST_CASE("HTTP camera: a zipped RGB frame of the wrong size is refused", "[RemoteCamera]") {
  std::vector<unsigned char> frame = TestFrame();
  auto packet = std::make_shared<ZMPacket>();
  frame.resize(frame.size() / 2);
  REQUIRE(CaptureFrom("image/x-rgbz", Compressed(frame, 9), packet) == -1);
}
