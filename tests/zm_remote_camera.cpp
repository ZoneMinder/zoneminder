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
#include "zm_logger.h"
#include "zm_regexp.h"
#include "zm_image.h"
#include "zm_packet.h"
#include "zm_remote_camera.h"
#include "zm_remote_camera_http.h"
#include "zm_signal.h"
#include <arpa/inet.h>
#include <netinet/in.h>
#include <sys/socket.h>
#include <unistd.h>
#include <atomic>
#include <chrono>
#include <fstream>
#include <iterator>
#include <memory>
#include <string>
#include <thread>
#include <vector>
#include <cstring>

TEST_CASE("SplitUserInfo") {
  std::string host = "bob:secret@cam.local";
  std::string user, pass;
  REQUIRE(SplitUserInfo(host, user, pass));
  REQUIRE(host == "cam.local");
  REQUIRE(user == "bob");
  REQUIRE(pass == "secret");

  host = "bob@cam.local";
  user = ""; pass = "";
  REQUIRE(SplitUserInfo(host, user, pass));
  REQUIRE(host == "cam.local");
  REQUIRE(user == "bob");
  REQUIRE(pass.empty());

  host = "bob:pa:ss@cam.local";
  user = ""; pass = "";
  REQUIRE(SplitUserInfo(host, user, pass));
  REQUIRE(host == "cam.local");
  REQUIRE(user == "bob");
  REQUIRE(pass == "pa:ss");

  host = "cam.local";
  user = "u"; pass = "p";
  REQUIRE_FALSE(SplitUserInfo(host, user, pass));
  REQUIRE(host == "cam.local");
  REQUIRE(user == "u");
  REQUIRE(pass == "p");
}

#if HAVE_LIBPCRE
TEST_CASE("RegExpr match indexes") {
  RegExpr re("^(a)(b)?(c)?");
  const char *s = "ab";
  REQUIRE(re.Match(s, strlen(s)) == 3);
  REQUIRE(std::string(re.MatchString(1)) == "a");
  REQUIRE(std::string(re.MatchString(2)) == "b");
  // index equal to the match count is not a participating group
  REQUIRE(re.MatchString(3) == nullptr);
  REQUIRE(re.MatchLength(3) == 0);
  REQUIRE(re.MatchString(-1) == nullptr);
  REQUIRE(re.MatchString(1000) == nullptr);
}

TEST_CASE("RegExpr failed match leaves no stale data") {
  RegExpr re("(x+)");
  const char *s = "axxb";
  REQUIRE(re.Match(s, strlen(s)) == 2);
  REQUIRE(std::string(re.MatchString(0)) == "xx");
  const char *t = "none";
  REQUIRE(re.Match(t, strlen(t)) == 0);
  REQUIRE(re.MatchString(0) == nullptr);
  REQUIRE(re.MatchLength(0) == 0);
  REQUIRE(re.MatchString(1) == nullptr);
}

TEST_CASE("RemoteCameraHttp::QuoteRegex matches a multipart boundary literally", "[RemoteCameraHttp]") {
  REQUIRE(RemoteCameraHttp::QuoteRegex("frame") == "frame");
  REQUIRE(RemoteCameraHttp::QuoteRegex("a(b)+c?") == "a\\(b\\)\\+c\\?");

  // RFC 2046 allows ( ) + . ? and more in a boundary.
  for (const char *boundary : {"frame", "a(b)c", "frame+1", "what?", "x(", "=_Part_(1)+2/3:4,5'6"}) {
    const std::string pattern = "^(?:--)?" + RemoteCameraHttp::QuoteRegex(boundary) + "\r?\n";
    RegExpr re(pattern.c_str());
    const std::string line = std::string("--") + boundary + "\r\n";
    REQUIRE(re.Match(line.c_str(), line.size()) == 1);
  }

  RegExpr dot(("^" + RemoteCameraHttp::QuoteRegex("a.b") + "$").c_str());
  REQUIRE(dot.Match("axb", 3) == 0);
}
#endif

namespace {

// Answers one request with the given bytes, then closes the connection. With several chunks it
// pauses between them, so the camera reads each one on its own.
class OneShotServer {
 public:
  explicit OneShotServer(std::string reply) : OneShotServer(std::vector<std::string>{std::move(reply)}) {}
  explicit OneShotServer(std::vector<std::string> chunks) : chunks_(std::move(chunks)) {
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
      for (size_t i = 0; i < chunks_.size(); i++) {
        if (i) std::this_thread::sleep_for(std::chrono::milliseconds(150));
        send(c, chunks_[i].data(), chunks_[i].size(), MSG_NOSIGNAL);
      }
      close(c);
    });
  }
  ~OneShotServer() {
    shutdown(fd_, SHUT_RDWR);
    close(fd_);
    thread_.join();
  }
  std::string Port() const { return std::to_string(port_); }

 private:
  std::vector<std::string> chunks_;
  int fd_;
  int port_;
  std::thread thread_;
};

// GetResponse() result for the reply, with a watchdog that sets zm_terminate if it never returns.
int HttpResponseFor(const std::vector<std::string> &chunks, bool &watchdog_fired, const char *method = "simple") {
  HttpCameraConfig http_camera_config;
  OneShotServer server(chunks);
  RemoteCameraHttp camera(nullptr, method, "127.0.0.1", server.Port(), "/", "", "",
                          4, 4, 3, 0, 0, 0, 0, false, false);
  camera.Initialise();
  REQUIRE(camera.Connect() >= 0);
  REQUIRE(camera.SendRequest() == 0);

  std::atomic<bool> done{false};
  std::thread watchdog([&] {
    for (int i = 0; i < 40 && !done; i++) std::this_thread::sleep_for(std::chrono::milliseconds(100));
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

int HttpResponseFor(const std::string &reply, bool &watchdog_fired, const char *method = "simple") {
  return HttpResponseFor(std::vector<std::string>{reply}, watchdog_fired, method);
}

// An HTTP reply carrying a w x h JPEG.
std::string JpegReply(unsigned int w, unsigned int h) {
  Image source(w, h, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
  source.Fill(0x00808080);
  std::vector<JOCTET> jpeg(1 << 20);
  size_t jpeg_size = 0;
  REQUIRE(source.EncodeJpeg(jpeg.data(), jpeg.size(), &jpeg_size));
  std::string reply = "HTTP/1.0 200 OK\r\nContent-Type: image/jpeg\r\nContent-Length: " +
                      std::to_string(jpeg_size) + "\r\n\r\n";
  reply.append(reinterpret_cast<const char *>(jpeg.data()), jpeg_size);
  return reply;
}

// Puts the reply's header values behind the given whitespace instead of one space.
std::string WithHeaderWhitespace(std::string reply, const std::string &whitespace) {
  for (const char *name : {"Content-Type:", "Content-Length:"}) {
    const size_t at = reply.find(name);
    if (at == std::string::npos) continue;
    const size_t value = at + strlen(name);
    size_t first = value;
    while (first < reply.size() && (reply[first] == ' ' || reply[first] == '\t')) first++;
    reply.replace(value, first - value, whitespace);
  }
  return reply;
}

// Capture() result for a 4x4 monitor served the reply; the captured image's size goes to *w, *h.
int HttpCaptureFor(const std::string &reply, unsigned int *w = nullptr, unsigned int *h = nullptr) {
  HttpCameraConfig http_camera_config;
  OneShotServer server(reply);
  RemoteCameraHttp camera(nullptr, "simple", "127.0.0.1", server.Port(), "/", "", "",
                          4, 4, 3, 0, 0, 0, 0, false, false);
  camera.Initialise();
  REQUIRE(camera.Connect() >= 0);
  REQUIRE(camera.SendRequest() == 0);
  std::shared_ptr<ZMPacket> packet = std::make_shared<ZMPacket>();
  int result = camera.Capture(packet);
  if (w) *w = packet->image ? packet->image->Width() : 0;
  if (h) *h = packet->image ? packet->image->Height() : 0;
  camera.Disconnect();
  return result;
}

std::string ReadFile(const std::string &path) {
  std::ifstream in(path);
  return std::string(std::istreambuf_iterator<char>(in), std::istreambuf_iterator<char>());
}

std::string TestLogPath(const char *name) {
  return std::string(name) + "_" + std::to_string(getpid()) + ".log";
}

}  // namespace

TEST_CASE("HTTP camera tests put the shared config back", "[RemoteCamera]") {
  const auto before = config.watch_max_delay;
  config.watch_max_delay = 45;
  bool watchdog_fired = false;
  HttpResponseFor("HTTP/1.0 200 OK\r\nContent-Type: image/jpeg\r\nContent-Length: 4\r\n\r\nabcd", watchdog_fired);
  const auto after = config.watch_max_delay;
  config.watch_max_delay = before;
  REQUIRE(after == 45);
}

TEST_CASE("HTTP camera: a JPEG of a different size than the monitor is scaled to it", "[RemoteCamera]") {
  unsigned int w = 0, h = 0;
  SECTION("same size is kept") {
    REQUIRE(HttpCaptureFor(JpegReply(4, 4), &w, &h) == 1);
    REQUIRE(w == 4);
    REQUIRE(h == 4);
  }
  SECTION("larger than the monitor") {
    REQUIRE(HttpCaptureFor(JpegReply(8, 8), &w, &h) == 1);
    REQUIRE(w == 4);
    REQUIRE(h == 4);
  }
  SECTION("smaller than the monitor") {
    REQUIRE(HttpCaptureFor(JpegReply(2, 2), &w, &h) == 1);
    REQUIRE(w == 4);
    REQUIRE(h == 4);
  }
}

TEST_CASE("HTTP camera accepts tabs and extra spaces after a header colon", "[RemoteCamera]") {
  const std::string reply = JpegReply(4, 4);
  const size_t body_at = reply.find("\r\n\r\n") + 4;
  const int expected = static_cast<int>(reply.size() - body_at);

  for (const std::string &whitespace : {std::string("\t"), std::string("  "), std::string(" \t ")}) {
    const std::string spaced = WithHeaderWhitespace(reply, whitespace);

    bool simple_watchdog_fired = false;
    CHECK(HttpResponseFor(spaced, simple_watchdog_fired) == expected);
    CHECK_FALSE(simple_watchdog_fired);

#if HAVE_LIBPCRE
    bool regexp_watchdog_fired = false;
    CHECK(HttpResponseFor(spaced, regexp_watchdog_fired, "regexp") == expected);
    CHECK_FALSE(regexp_watchdog_fired);
#endif
  }
}

TEST_CASE("HTTP camera: an empty single image body is an error, not an endless read", "[RemoteCamera]") {
  bool watchdog_fired = false;
  SECTION("Content-Length: 0") {
    int r = HttpResponseFor("HTTP/1.0 200 OK\r\nContent-Type: image/jpeg\r\nContent-Length: 0\r\n\r\n", watchdog_fired);
    REQUIRE_FALSE(watchdog_fired);
    REQUIRE(r < 0);
  }
  SECTION("no Content-Length and no body") {
    int r = HttpResponseFor("HTTP/1.0 200 OK\r\nContent-Type: image/jpeg\r\n\r\n", watchdog_fired);
    REQUIRE_FALSE(watchdog_fired);
    REQUIRE(r < 0);
  }
}

TEST_CASE("HTTP camera simple parser: a part without Content-Length ends at the boundary line", "[RemoteCamera]") {
  bool watchdog_fired = false;
  // The image holds CRLF and two dashes by chance, as encoded image data can.
  const std::string body = std::string("\xff\xd8") + "AB\r\n--CD" + "\xff\xd9";
  const std::string head =
    "HTTP/1.0 200 OK\r\nContent-Type: multipart/x-mixed-replace;boundary=frame\r\n\r\n"
    "--frame\r\nContent-Type: image/jpeg\r\n\r\n";
  const std::string next = "\r\n--frame\r\nContent-Type: image/jpeg\r\n\r\n";
  int r = HttpResponseFor(std::vector<std::string>{head, body + next}, watchdog_fired);
  REQUIRE_FALSE(watchdog_fired);
  REQUIRE(r == static_cast<int>(body.size()));
}

TEST_CASE("RemoteCameraHttp::FindPartEnd skips CRLF and dashes that are not a boundary", "[RemoteCameraHttp]") {
  const std::string boundary = "frame";
  const std::string body = std::string("\xff\xd8") + "AB";
  const std::string chance = std::string("\xff\xd8") + "A\r\n--B" + "\xff\xd9";
  auto end_of = [&](const std::string &data) -> long {
    const char *end = RemoteCameraHttp::FindPartEnd(data.data(), data.size(), boundary.c_str(), boundary.size());
    return end ? end - data.data() : -1;
  };

  REQUIRE(end_of(body + "\r\n--frame\r\n") == static_cast<long>(body.size()));
  REQUIRE(end_of(body + "\r\n---frame\r\n") == static_cast<long>(body.size()));
  REQUIRE(end_of(body + "\r\n--FRAME\r\n") == static_cast<long>(body.size()));
  // Image data that happens to hold CRLF and two dashes
  REQUIRE(end_of(chance + "\r\n--frame\r\n") == static_cast<long>(chance.size()));
  REQUIRE(end_of(chance + "\r\n--fra") == static_cast<long>(chance.size()));
  REQUIRE(end_of(chance) == -1);
  REQUIRE(end_of(body + "\r\n-frame\r\n") == -1);
  // A boundary cut off by the end of the data is on its way
  REQUIRE(end_of(body + "\r\n--") == static_cast<long>(body.size()));
  REQUIRE(end_of(body + "\r\n-") == -1);
  REQUIRE(end_of("") == -1);
}

#if HAVE_LIBPCRE
TEST_CASE("HTTP camera regexp parser: a single image without Content-Length ends when the camera closes", "[RemoteCamera]") {
  bool watchdog_fired = false;
  const std::string body = "\xff\xd8JPEGDATA\xff\xd9";
  SECTION("body") {
    int r = HttpResponseFor("HTTP/1.0 200 OK\r\nContent-Type: image/jpeg\r\n\r\n" + body, watchdog_fired, "regexp");
    REQUIRE_FALSE(watchdog_fired);
    REQUIRE(r == static_cast<int>(body.size()));
  }
  SECTION("no body") {
    int r = HttpResponseFor("HTTP/1.0 200 OK\r\nContent-Type: image/jpeg\r\n\r\n", watchdog_fired, "regexp");
    REQUIRE_FALSE(watchdog_fired);
    REQUIRE(r < 0);
  }
}

TEST_CASE("HTTP camera regexp parser: an error status log is bounded to the response buffer", "[RemoteCamera]") {
  const std::string path = TestLogPath("zm_test_http_status");
  unlink(path.c_str());
  Logger::Options options(Logger::NOLOG, Logger::NOLOG, Logger::ERROR, Logger::NOLOG);
  options.mLogFile = path;
  logInit("zm_test_http_status", options);
  Logger::fetch()->level(Logger::ERROR);

  // No NUL in the body or the header. An unbound %s reads past the buffer once
  // it runs out of bytes that were read from the camera.
  std::string reply = "HTTP/1.0 403 Forbidden\r\n\r\n";
  reply.append(512, 'x');
  reply += "END-OF-ERROR-BODY";

  bool watchdog_fired = false;
  int r = HttpResponseFor(reply, watchdog_fired, "regexp");
  logTerm();
  const std::string log = ReadFile(path);
  unlink(path.c_str());

  REQUIRE_FALSE(watchdog_fired);
  REQUIRE(r < 0);
  REQUIRE(log.find("Invalid response status 403: Forbidden") != std::string::npos);
  REQUIRE(log.find("END-OF-ERROR-BODY]\n") != std::string::npos);
}
#endif
