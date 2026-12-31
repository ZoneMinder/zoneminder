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

#include "zm_fake_http.h"
#include "zm_monitor.h"
#include "zm_utils.h"

#include <atomic>
#include <map>
#include <memory>
#include <mutex>

#if HAVE_LIBCURL

namespace {

class Go2RTCMonitor : public Monitor {
 public:
  Go2RTCMonitor() : Monitor() {
    id = 7;
    name = "Front";
    path = "rtsp://192.168.1.10/stream?channel=1&subtype=0";
    device_class = "Camera";
  }
  void SetPaths(const std::string &first, const std::string &second) {
    path = first;
    second_path = second;
  }
  void Create() { manager.reset(new Go2RTCManager(this)); }
  void Destroy() { manager.reset(); }
  int Add() { return manager->add_to_Go2RTC(); }
  int Check() { return manager->check_Go2RTC(); }

 private:
  std::unique_ptr<Go2RTCManager> manager;
};

std::string g_endpoint;

// Keeps streams by name as go2rtc does, including across a restart of zmc.
class FakeGo2RTC {
 public:
  explicit FakeGo2RTC(std::map<std::string, std::string> streams)
      : streams_(std::move(streams)),
        server([this](const FakeHttpServer::Request &request) { return Handle(request); }) {
    g_endpoint = server.Url();
    config.go2rtc_path = g_endpoint.c_str();
  }

  std::map<std::string, std::string> Streams() {
    std::lock_guard<std::mutex> lock(mutex_);
    return streams_;
  }

 private:
  static std::string Query(const std::string &target, const std::string &key) {
    size_t start = target.find_first_of("?");
    while (start != std::string::npos) {
      start++;
      if (target.compare(start, key.size() + 1, key + "=") == 0) {
        start += key.size() + 1;
        return UriDecode(target.substr(start, target.find('&', start) - start));
      }
      start = target.find('&', start);
    }
    return "";
  }

  std::string Handle(const FakeHttpServer::Request &request) {
    std::lock_guard<std::mutex> lock(mutex_);
    if (request.method == "PUT") {
      streams_[Query(request.target, "name")] = Query(request.target, "src");
    } else if (request.method == "DELETE") {
      streams_.erase(Query(request.target, "src"));
    } else {
      auto it = streams_.find(Query(request.target, "src"));
      if (it != streams_.end()) return "{\"producers\":[{\"url\":\"" + it->second + "\"}]}";
    }
    return "{}";
  }

  std::mutex mutex_;
  std::map<std::string, std::string> streams_;

 public:
  FakeHttpServer server;  // last, so that its thread stops first
};

const char kFfmpegSource[] = "ffmpeg:virtual?video=testsrc#video=h264#raw=-f#raw=mpegts#raw=/tmp/x.ts";

}  // namespace

// go2rtc writes its JSON with Go's encoding/json, which escapes & < > as \u0026
// \u003c \u003e, so the stream list never holds a camera URL's & verbatim.
TEST_CASE("Go2RTCManager: a registered stream whose URL has an & is found again", "[Go2RTC]") {
  std::atomic<bool> added(false);
  FakeHttpServer server([&added](const FakeHttpServer::Request &request) {
    if (request.method == "PUT") {
      added = true;
      return std::string("{}");
    }
    if (request.method == "GET" && added) {
      return std::string("{\"producers\":[{\"url\":\"rtsp://192.168.1.10/stream?channel=1\\u0026subtype=0#backchannel=0\"}]}");
    }
    return std::string("{}");
  });
  g_endpoint = server.Url();
  config.go2rtc_path = g_endpoint.c_str();

  Go2RTCMonitor monitor;
  monitor.Create();

  // What Monitor::Poll does every 10 seconds.
  for (int poll = 0; poll < 3; poll++) {
    if (monitor.Check() == 0) monitor.Add();
  }
  monitor.Destroy();

  INFO("PUT requests with name=7&: " << server.Count("PUT", "/api/streams?name=7&"));
  REQUIRE(server.Count("PUT", "/api/streams?name=7&") == 1);
}

// A monitor's Path and SecondPath are settings; go2rtc acts on a source's kind,
// so only camera URLs may reach it.
TEST_CASE("Go2RTCManager: a SecondPath that is not a camera URL is not registered", "[Go2RTC]") {
  FakeHttpServer server([](const FakeHttpServer::Request &) { return std::string("{}"); });
  g_endpoint = server.Url();
  config.go2rtc_path = g_endpoint.c_str();

  Go2RTCMonitor monitor;
  monitor.SetPaths("rtsp://192.168.1.10/stream", "ffmpeg:virtual?video=testsrc#video=h264#raw=-f#raw=mpegts#raw=/tmp/x.ts");
  monitor.Create();
  if (monitor.Check() == 0) monitor.Add();
  monitor.Destroy();

  REQUIRE(server.Count("PUT", "/api/streams?name=7_CameraDirectPrimary&") == 1);
  REQUIRE(server.Count("PUT", "/api/streams?name=7_CameraDirectSecondary&") == 0);
}

TEST_CASE("Go2RTCManager: a Path that is not a camera URL registers nothing", "[Go2RTC]") {
  FakeHttpServer server([](const FakeHttpServer::Request &) { return std::string("{}"); });
  g_endpoint = server.Url();
  config.go2rtc_path = g_endpoint.c_str();

  Go2RTCMonitor monitor;
  monitor.SetPaths("exec:/bin/true", "rtsp://192.168.1.10/sub");
  monitor.Create();
  if (monitor.Check() == 0) monitor.Add();
  monitor.Destroy();

  REQUIRE(server.Count("PUT", "/api/streams?name=7&") == 0);
  REQUIRE(server.Count("PUT", "/api/streams?name=7_") == 0);
}

// go2rtc keeps its streams, in its config file too. A zmc that was killed did not
// remove its own, so a source that is refused now may be registered already.
TEST_CASE("Go2RTCManager: streams left by an earlier zmc are replaced", "[Go2RTC]") {
  const std::string camera = "rtsp://192.168.1.10/stream";
  FakeGo2RTC go2rtc({{"7", camera + "#backchannel=0"},
                     {"7_CameraDirectPrimary", camera + "#backchannel=0"},
                     {"7_CameraDirectSecondary", kFfmpegSource},
                     {"70", "rtsp://192.168.1.70/stream"}});
  Go2RTCMonitor monitor;
  bool go2rtc_was_down = false;
  std::string second_path, expected;

  SECTION("the source is refused") { second_path = kFfmpegSource; }
  SECTION("the setting is empty now") { second_path = ""; }
  SECTION("the setting is a camera URL now") {
    second_path = "rtsp://192.168.1.10/sub";
    expected = "rtsp://192.168.1.10/sub";
  }
  SECTION("go2rtc is not up yet when zmc starts") {
    second_path = kFfmpegSource;
    go2rtc_was_down = true;
  }
  monitor.SetPaths(camera, second_path);
  monitor.Create();

  go2rtc.server.SetDown(go2rtc_was_down);
  if (monitor.Check() == 0) monitor.Add();
  go2rtc.server.SetDown(false);
  for (int poll = 0; poll < 3; poll++) {
    if (monitor.Check() == 0) monitor.Add();
  }

  std::map<std::string, std::string> streams = go2rtc.Streams();
  const std::string second = streams["7_CameraDirectSecondary"];
  REQUIRE(second.substr(0, second.find('#')) == expected);
  REQUIRE(streams["7"].find(camera) == 0);
  REQUIRE(streams["7_CameraDirectPrimary"].find(camera) == 0);
  REQUIRE(streams["70"] == "rtsp://192.168.1.70/stream");  // another monitor's
  REQUIRE(go2rtc.server.Count("PUT", "/api/streams?name=7&") == 1);
  monitor.Destroy();
}

TEST_CASE("Go2RTCManager: a stream left for a Path that is refused now is removed", "[Go2RTC]") {
  FakeGo2RTC go2rtc({{"7", "exec:/bin/true"}, {"7_CameraDirectPrimary", "exec:/bin/true"}});
  Go2RTCMonitor monitor;
  monitor.SetPaths("exec:/bin/true", "");
  monitor.Create();
  if (monitor.Check() == 0) monitor.Add();

  REQUIRE(go2rtc.Streams().empty());
  monitor.Destroy();
}

TEST_CASE("Go2RTCManager: special characters in ZM_GO2RTC_PATH password reach the server", "[Go2RTC]") {
  FakeHttpServer server([](const FakeHttpServer::Request &) {
    return std::string("{}");
  });

  SECTION("raw special characters including stray percent") {
    g_endpoint = "http://user:p@ss:w#rd%1@" + server.Url() + "/api";
    config.go2rtc_path = g_endpoint.c_str();

    Go2RTCMonitor monitor;
    monitor.Create();
    int check_result = monitor.Check();
    size_t checks = server.Count("GET", "/api/streams?src=7");
    auto requests = server.Requests();
    monitor.Destroy();

    REQUIRE(check_result == 0);
    REQUIRE(checks == 1);
    // base64("user:p@ss:w#rd%1")
    // The first contact also removes streams left by an earlier zmc.
    for (const auto &request : requests) REQUIRE(request.authorization == "Basic dXNlcjpwQHNzOncjcmQlMQ==");
  }

  SECTION("percent-encoded characters are decoded without touching plus") {
    g_endpoint = "http://user:p%40ss+1@" + server.Url() + "/api";
    config.go2rtc_path = g_endpoint.c_str();

    Go2RTCMonitor monitor;
    monitor.Create();
    int check_result = monitor.Check();
    size_t checks = server.Count("GET", "/api/streams?src=7");
    auto requests = server.Requests();
    monitor.Destroy();

    REQUIRE(check_result == 0);
    REQUIRE(checks == 1);
    // base64("user:p@ss+1")
    // The first contact also removes streams left by an earlier zmc.
    for (const auto &request : requests) REQUIRE(request.authorization == "Basic dXNlcjpwQHNzKzE=");
  }
}

#endif  // HAVE_LIBCURL
