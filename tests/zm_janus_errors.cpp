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

#include <memory>
#include <string>

#if HAVE_LIBCURL

namespace {

class JanusMonitor : public Monitor {
 public:
  JanusMonitor() : Monitor() {
    id = 7;
    name = "Front";
    path = "rtsp://192.168.1.10/stream";
    shared_data = &data;
  }
  ~JanusMonitor() { shared_data = nullptr; }
  void Create() { manager.reset(new JanusManager(this)); }
  void Destroy() { manager.reset(); }
  int Add() { return manager->add_to_janus(); }
  int Check() { return manager->check_janus(); }

 private:
  SharedData data = {};
  std::unique_ptr<JanusManager> manager;
};

std::string g_endpoint;
std::string g_create_reply;
std::string g_info_reply;

std::string JanusReply(const std::string &id) {
  return "{\"janus\": \"success\", \"data\": {\"id\": " + id + "}}";
}

std::string JanusHandler(const FakeHttpServer::Request &request) {
  if (request.target == "/janus") return JanusReply("1234567890123456");
  if (request.target == "/janus/1234567890123456") return JanusReply("6543210987654321");
  if (!g_info_reply.empty() && request.body.find("\"request\" : \"info\"") != std::string::npos) {
    return g_info_reply;
  }
  if (request.body.find("\"request\" : \"create\"") != std::string::npos) return g_create_reply;
  return "{\"janus\": \"success\"}";
}

size_t CountAttaches(FakeHttpServer &server) {
  size_t n = 0;
  for (const FakeHttpServer::Request &r : server.Requests()) {
    if (r.body.find("\"janus\" : \"attach\"") != std::string::npos) n++;
  }
  return n;
}

std::string g_old_path;
std::string g_old_secret;

void SaveConfig() {
  g_old_path = config.janus_path ? config.janus_path : "";
  g_old_secret = config.janus_secret ? config.janus_secret : "";
  config.janus_path = g_endpoint.c_str();
  config.janus_secret = "secret";
}

void RestoreConfig() {
  config.janus_path = g_old_path.c_str();
  config.janus_secret = g_old_secret.c_str();
}

}  // namespace

// What the streaming plugin sends for a create it refuses: janus "success" with the error in plugindata.
const char *kPluginError =
    "{\"janus\": \"success\", \"session_id\": 1, \"sender\": 2, \"plugindata\": {\"plugin\": \"janus.plugin.streaming\", "
    "\"data\": {\"streaming\": \"event\", \"error_code\": 456, \"error\": \"A stream with the provided ID already exists\"}}}";

// A create that Janus rejects for any reason other than a dead session or
// handle is not a successful mount. It used to fall through to "Added stream"
// and return 0, so the caller believed the mountpoint existed.
TEST_CASE("JanusManager: a create the plugin rejects is reported as a failure", "[Janus]") {
  g_create_reply = kPluginError;
  FakeHttpServer server(JanusHandler);
  g_endpoint = server.Url() + "/janus";
  SaveConfig();

  JanusMonitor monitor;
  monitor.Create();
  int result = monitor.Add();
  monitor.Destroy();
  RestoreConfig();

  g_create_reply.clear();
  REQUIRE(result < 0);
}

// A core error, such as a bad API secret, is also not a mount.
TEST_CASE("JanusManager: a create that Janus itself refuses is reported as a failure", "[Janus]") {
  g_create_reply = "{\"janus\": \"error\", \"error\": {\"code\": 403, \"reason\": \"Unauthorized request\"}}";
  FakeHttpServer server(JanusHandler);
  g_endpoint = server.Url() + "/janus";
  SaveConfig();

  JanusMonitor monitor;
  monitor.Create();
  int result = monitor.Add();
  monitor.Destroy();
  RestoreConfig();
  g_create_reply.clear();

  REQUIRE(result < 0);
}

// A session and its handles are replaced together. Clearing only the session
// left a handle from the dead session, so the next poll sent the info request
// to the new session with the old handle.
TEST_CASE("JanusManager: a dead session also drops its handle", "[Janus]") {
  g_create_reply = "{\"janus\": \"error\", \"error\": {\"reason\": \"No such session\"}}";
  FakeHttpServer server(JanusHandler);
  g_endpoint = server.Url() + "/janus";
  SaveConfig();

  JanusMonitor monitor;
  monitor.Create();
  REQUIRE(monitor.Add() == -2);
  REQUIRE(monitor.Add() == -2);
  size_t attaches = CountAttaches(server);
  monitor.Destroy();
  RestoreConfig();

  // Each Add must attach a handle to its session. The second Add attaching a
  // new handle is what proves the dead one was discarded.
  g_create_reply.clear();
  INFO("attach requests: " << attaches);
  REQUIRE(attaches == 2);
}

// The same session/handle coupling applies when the info request in
// check_janus() discovers that Janus dropped the session.
TEST_CASE("JanusManager: a dead session found by check drops its handle", "[Janus]") {
  g_info_reply = "{\"janus\": \"error\", \"error\": {\"reason\": \"No such session\"}}";
  FakeHttpServer server(JanusHandler);
  g_endpoint = server.Url() + "/janus";
  SaveConfig();

  JanusMonitor monitor;
  monitor.Create();
  REQUIRE(monitor.Check() == -2);
  REQUIRE(monitor.Check() == -2);
  size_t attaches = CountAttaches(server);
  monitor.Destroy();
  RestoreConfig();

  g_info_reply.clear();
  INFO("attach requests: " << attaches);
  REQUIRE(attaches == 2);
}

#endif  // HAVE_LIBCURL
