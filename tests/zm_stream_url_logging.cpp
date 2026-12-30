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
#include "zm_ffmpeg.h"
#include "zm_ffmpeg_camera.h"
#include "zm_ffmpeg_input.h"
#include "zm_logger.h"
#include "zm_monitor.h"
#include "zm_rtsp_auth.h"
#include "zm_utils.h"

#include <arpa/inet.h>
#include <fstream>
#include <functional>
#include <memory>
#include <netinet/in.h>
#include <poll.h>
#include <sstream>
#include <string>
#include <sys/socket.h>
#include <thread>
#include <unistd.h>

// A camera's login must not reach the log, whether it comes before the host or
// in the query string.

namespace {

// Everything the action logs, down to debug level 3, with ffmpeg's own messages
std::string LogOf(const std::function<void()> &action) {
  const std::string path = stringtf("/tmp/zm_test_stream_url_%d.log", getpid());
  unlink(path.c_str());
  Logger::Options options(Logger::NOLOG, Logger::NOLOG, Logger::DEBUG3, Logger::NOLOG);
  options.mLogFile = path;
  logInit("zm_test_stream_url", options);
  // logInit() may keep the file at INFO while debug is off in the config
  Logger::fetch()->fileLevel(Logger::DEBUG3);
  Logger::fetch()->level(Logger::DEBUG3);

  const bool log_ffmpeg = config.log_ffmpeg;
  config.log_ffmpeg = true;
  FFMPEGDeInit();  // so that FFMPEGInit() looks at the settings again
  FFMPEGInit();

  action();

  // A fatal message from ffmpeg would end the process if later tests logged it
  config.log_ffmpeg = log_ffmpeg;
  av_log_set_callback(av_log_default_callback);
  av_log_set_level(AV_LOG_QUIET);
  logTerm();

  std::stringstream log;
  log << std::ifstream(path).rdbuf();
  unlink(path.c_str());
  return log.str();
}

bool Has(const std::string &log, const std::string &text) {
  return log.find(text) != std::string::npos;
}

void CheckNoLogin(const std::string &log) {
  const bool has_user = Has(log, "camuser");
  const bool has_password = Has(log, "CamPw1");
  const bool has_basic = Has(log, "Y2FtdXNlcjpDYW1QdzE");  // camuser:CamPw1 in base64
  CHECK_FALSE(has_user);
  CHECK_FALSE(has_password);
  CHECK_FALSE(has_basic);
}

// Monitor() builds Images, which read the font path from config.
void EnsureConfig() {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
}

class TestMonitor : public Monitor {
 public:
  explicit TestMonitor(const std::string &p_second_path) : Monitor() {
    second_path = p_second_path;
    importance = 0;
  }
};

std::unique_ptr<FfmpegCamera> MakeCamera(const Monitor *monitor, const std::string &path) {
  return std::unique_ptr<FfmpegCamera>(new FfmpegCamera(
      monitor, path, monitor->GetSecondPath(), "", "", "", "",
      160, 120, ZM_COLOUR_RGB24, -1, -1, -1, -1, true, true, "", ""));
}

// Refuses every request, asking for a Basic login. Stops when destroyed.
class HttpCamera {
 public:
  HttpCamera() : listener(socket(AF_INET, SOCK_STREAM, 0)) {
    sockaddr_in addr = {};
    addr.sin_family = AF_INET;
    addr.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    socklen_t addr_len = sizeof(addr);
    REQUIRE(bind(listener, reinterpret_cast<sockaddr *>(&addr), sizeof(addr)) == 0);
    REQUIRE(listen(listener, 4) == 0);
    REQUIRE(getsockname(listener, reinterpret_cast<sockaddr *>(&addr), &addr_len) == 0);
    REQUIRE(pipe(stop) == 0);
    host = "127.0.0.1:" + std::to_string(ntohs(addr.sin_port));
    thread = std::thread([this] { Run(); });
  }
  ~HttpCamera() {
    close(stop[1]);
    thread.join();
    close(stop[0]);
    close(listener);
  }
  std::string host;

 private:
  void Run() {
    while (true) {
      pollfd fds[2] = {{listener, POLLIN, 0}, {stop[0], POLLIN, 0}};
      if (poll(fds, 2, 10000) <= 0 or fds[1].revents) return;
      int client = accept(listener, nullptr, nullptr);
      if (client < 0) return;
      std::string request;
      char buffer[1024];
      ssize_t bytes;
      while (request.find("\r\n\r\n") == std::string::npos
             and (bytes = recv(client, buffer, sizeof(buffer), 0)) > 0) {
        request.append(buffer, bytes);
      }
      const char reply[] = "HTTP/1.1 401 Unauthorized\r\nWWW-Authenticate: Basic realm=\"cam\"\r\n"
                           "Content-Length: 0\r\nConnection: close\r\n\r\n";
      if (send(client, reply, sizeof(reply) - 1, 0) < 0) perror("send");
      close(client);
    }
  }
  int listener;
  int stop[2];
  std::thread thread;
};

}  // namespace

// Nothing listens on port 1, so an open there fails at once.
TEST_CASE("FFmpeg_Input: a failed open logs the address without its login", "[ffmpeg]") {
  SECTION("user and password before the host") {
    const std::string log = LogOf([] {
      FFmpeg_Input input;
      REQUIRE(input.Open("rtsp://camuser:CamPw1@127.0.0.1:1/live") < 0);
    });
    CheckNoLogin(log);
    REQUIRE(Has(log, "Could not open input file 'rtsp://127.0.0.1:1/live'"));
  }
  SECTION("user and password in the query string") {
    const std::string log = LogOf([] {
      FFmpeg_Input input;
      REQUIRE(input.Open("rtsp://127.0.0.1:1/live?user=camuser&password=CamPw1") < 0);
    });
    CheckNoLogin(log);
    REQUIRE(Has(log, "Could not open input file 'rtsp://127.0.0.1:1/live?...'"));
  }
  SECTION("a file path is logged as it is") {
    const std::string log = LogOf([] {
      FFmpeg_Input input;
      REQUIRE(input.Open("/nonexistent/a@b/1-video.mp4") < 0);
    });
    REQUIRE(Has(log, "Could not open input file '/nonexistent/a@b/1-video.mp4'"));
  }
}

TEST_CASE("ffmpeg's own messages about an HTTP camera are logged without its login", "[ffmpeg]") {
  HttpCamera camera;

  SECTION("user and password before the host") {
    const std::string log = LogOf([&] {
      FFmpeg_Input input;
      REQUIRE(input.Open(("http://camuser:CamPw1@" + camera.host + "/live").c_str()) < 0);
    });
    CheckNoLogin(log);
    // So the messages this is about were logged
    REQUIRE(Has(log, "Opening 'http://" + camera.host + "/live' for reading"));
    REQUIRE(Has(log, "request: GET /live HTTP/1"));
    REQUIRE(Has(log, "Authorization: <not logged>"));
  }
  SECTION("user and password in the query string") {
    const std::string log = LogOf([&] {
      FFmpeg_Input input;
      REQUIRE(input.Open(("http://" + camera.host + "/live?user=camuser&password=CamPw1").c_str()) < 0);
    });
    CheckNoLogin(log);
    REQUIRE(Has(log, "request: GET /live?... HTTP/1"));
  }
}

TEST_CASE("FfmpegCamera: a failed open logs the path without its login", "[FfmpegCamera]") {
  EnsureConfig();
  TestMonitor monitor("");
  SECTION("user and password before the host") {
    const std::string log = LogOf([&] {
      REQUIRE(MakeCamera(&monitor, "rtsp://camuser:CamPw1@127.0.0.1:1/live")->PrimeCapture() < 0);
    });
    CheckNoLogin(log);
    REQUIRE(Has(log, "Unable to open input rtsp://127.0.0.1:1/live due to"));
  }
  SECTION("user and password in the query string") {
    const std::string log = LogOf([&] {
      REQUIRE(MakeCamera(&monitor, "rtsp://127.0.0.1:1/live?user=camuser&password=CamPw1")->PrimeCapture() < 0);
    });
    CheckNoLogin(log);
    REQUIRE(Has(log, "Unable to open input rtsp://127.0.0.1:1/live?... due to"));
  }
}

TEST_CASE("FfmpegCamera: a second path that cannot be opened is logged without its login", "[FfmpegCamera]") {
  EnsureConfig();
  TestMonitor monitor("rtsp://camuser:CamPw1@127.0.0.1:1/second?user=camuser&password=CamPw1");
  const std::string log = LogOf([&] {
    REQUIRE(MakeCamera(&monitor, "data/mp4/video-only.mp4")->PrimeCapture() == 1);
  });
  CheckNoLogin(log);
  REQUIRE(Has(log, "Trying secondary stream at rtsp://127.0.0.1:1/second?..."));
  REQUIRE(Has(log, "Could not open input file 'rtsp://127.0.0.1:1/second?...'"));
}

TEST_CASE("Authenticator: a Digest login is worked out without logging the login in the path", "[RTSP]") {
  const std::string log = LogOf([&] {
    zm::Authenticator auth("camuser", "CamPw1");
    auth.computeDigestResponse("GET", "/live?user=camuser&password=CamPw1");
  });
  CheckNoLogin(log);
  REQUIRE(Has(log, "HA2 pre-md5: GET:/live?..."));
}
