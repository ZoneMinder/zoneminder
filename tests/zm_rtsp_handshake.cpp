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
#include "zm_rtsp.h"
#include "zm_sdp.h"

#include <arpa/inet.h>
#include <netinet/in.h>
#include <sys/socket.h>
#include <unistd.h>

#include <functional>
#include <string>
#include <thread>
#include <vector>

// RtspThread::Run() copied fields of the camera's handshake responses into 256 byte stack
// buffers with unbounded sscanf conversions, and SessionDescriptor::generateFormatContext()
// copied sprop-parameter-sets into a 1024 byte one with strcpy. A camera, or anyone on the
// path to it, could overflow them. refs GHSA-xp4c-29hh-2w4j GHSA-wg5h-vcgv-74pv

namespace {

// A camera on localhost that answers one connection's RTSP requests with reply(method)
// and hangs up when that returns nothing.
class FakeCamera {
 public:
  explicit FakeCamera(std::function<std::string(const std::string &)> reply) {
    listener_ = socket(AF_INET, SOCK_STREAM, 0);
    sockaddr_in addr = {};
    addr.sin_family = AF_INET;
    addr.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    socklen_t len = sizeof(addr);
    REQUIRE(bind(listener_, reinterpret_cast<sockaddr *>(&addr), len) == 0);
    REQUIRE(listen(listener_, 1) == 0);
    REQUIRE(getsockname(listener_, reinterpret_cast<sockaddr *>(&addr), &len) == 0);
    port_ = std::to_string(ntohs(addr.sin_port));
    thread_ = std::thread([this, reply] {
      int s = accept(listener_, nullptr, nullptr);
      std::string request;
      char buffer[4096];
      ssize_t n;
      while ((n = read(s, buffer, sizeof(buffer))) > 0) {
        request.append(buffer, n);
        if (request.find("\r\n\r\n") == std::string::npos) continue;
        std::string method = request.substr(0, request.find(' '));
        methods_.push_back(method);
        request.clear();
        std::string response = reply(method);
        if (response.empty()) break;
        if (write(s, response.data(), response.size()) != static_cast<ssize_t>(response.size())) break;
      }
      close(s);
    });
  }
  ~FakeCamera() {
    thread_.join();
    close(listener_);
  }

  const std::string &port() const { return port_; }
  // Only valid once the client has gone away.
  const std::vector<std::string> &methods() const { return methods_; }

 private:
  int listener_;
  std::string port_;
  std::thread thread_;
  std::vector<std::string> methods_;
};

const std::string kOk = "RTSP/1.0 200 OK\r\nCSeq: 1\r\n";

// Runs a handshake against the camera until it hangs up, and gives the methods it saw.
std::vector<std::string> handshake(const std::function<std::string(const std::string &)> &reply) {
  std::vector<std::string> seen;
  {
    FakeCamera camera([&](const std::string &method) {
      seen.push_back(method);
      return reply(method);
    });
    RtspThread rtsp(1, RtspThread::RTP_RTSP, "rtsp", "127.0.0.1", camera.port(), "/", "user:pass", false);
  }
  return seen;
}

std::string sdp(const std::string &sprops) {
  return "v=0\r\no=- 0 0 IN IP4 127.0.0.1\r\ns=test\r\nt=0 0\r\nm=video 0 RTP/AVP 96\r\n"
         "a=rtpmap:96 H264/90000\r\na=fmtp:96 packetization-mode=1;sprop-parameter-sets=" + sprops + "\r\n"
         "a=control:track1\r\n";
}

int extradata_size(const std::string &sprops) {
  SessionDescriptor descriptor("rtsp://127.0.0.1/", sdp(sprops));
  AVFormatContext *context = descriptor.generateFormatContext();
  REQUIRE(context);
  REQUIRE(context->nb_streams == 1);
  int size = context->streams[0]->codecpar->extradata_size;
  avformat_free_context(context);
  return size;
}

}  // namespace

TEST_CASE("RtspThread: an oversized Public header does not overflow", "[RtspHandshake]") {
  auto seen = handshake([](const std::string &method) -> std::string {
    if (method == "OPTIONS") return kOk + "Public: " + std::string(8000, 'A') + "\r\n\r\n";
    return "";
  });
  REQUIRE(seen == std::vector<std::string>{"OPTIONS", "DESCRIBE"});
}

TEST_CASE("RtspThread: an oversized Transport header does not overflow", "[RtspHandshake]") {
  auto seen = handshake([](const std::string &method) -> std::string {
    if (method == "OPTIONS") return kOk + "Public: OPTIONS, DESCRIBE, SETUP, PLAY\r\n\r\n";
    if (method == "DESCRIBE") return kOk + "\r\n" + sdp("Z0IAKeKQFAe2AtwEBAaQeJEV,aM48gA==");
    if (method == "SETUP") return kOk + "Session: 1234\r\nTransport: " + std::string(8000, 'B') + "\r\n\r\n";
    return "";
  });
  REQUIRE(seen == std::vector<std::string>{"OPTIONS", "DESCRIBE", "SETUP", "PLAY"});
}

TEST_CASE("RtspThread: status text longer than the usual line is accepted", "[RtspHandshake]") {
  auto seen = handshake([](const std::string &method) -> std::string {
    if (method == "OPTIONS") return "RTSP/1.0 200 " + std::string(9000, 'C') + "\r\nPublic: OPTIONS\r\n\r\n";
    return "";
  });
  REQUIRE(seen == std::vector<std::string>{"OPTIONS", "DESCRIBE"});
}

TEST_CASE("SessionDescriptor: sprop-parameter-sets become extradata", "[RtspHandshake]") {
  // Two sets of 18 and 4 bytes, each after a 3 byte start sequence.
  REQUIRE(extradata_size("Z0IAKeKQFAe2AtwEBAaQeJEV,aM48gA==") == 28);
}

TEST_CASE("SessionDescriptor: oversized sprop-parameter-sets are ignored", "[RtspHandshake]") {
  REQUIRE(extradata_size(std::string(1023, 'A')) > 0);
  REQUIRE(extradata_size(std::string(1024, 'A')) == 0);
  REQUIRE(extradata_size(std::string(20000, 'A')) == 0);
}
