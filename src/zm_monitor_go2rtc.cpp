//
// ZoneMinder Monitor::Go2RTCManager Class Implementation
// Copyright (C) 2025 Ben Dailey
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
// Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
//

#include <algorithm>

#include "zm_crypt.h"
#include "zm_monitor.h"
#include "zm_server.h"
#include "zm_time.h"
#include "zm_user.h"
#include "zm_utils.h"

#if HAVE_LIBCURL

namespace {

// go2rtc writes its JSON with Go's encoding/json, which also escapes & < > as
// \u0026 \u003c \u003e, so the stream list holds a URL in this form.
std::string go_json_escape(const std::string &input) {
  std::string output;
  for (char c : escape_json_string(input)) {
    switch (c) {
    case '&': output += "\\u0026"; break;
    case '<': output += "\\u003c"; break;
    case '>': output += "\\u003e"; break;
    default: output += c; break;
    }
  }
  return output;
}

}  // namespace

Monitor::Go2RTCManager::Go2RTCManager(Monitor *parent_)
    : parent(parent_), Go2RTC_Healthy(false) {

  Debug(1, "Go2RTC: Initializing Go2RTCManager for monitor %s (%d)", parent->Name(), parent->Id());

  if ((config.go2rtc_path != nullptr) && (config.go2rtc_path[0] != '\0')) {
    // Accept the server address as well as its /api path; the requests below
    // append /streams to the API base.
    Go2RTC_endpoint = Go2RTCApiEndpoint(config.go2rtc_path);
    Debug(1, "Go2RTC: Using configured endpoint: %s", url_for_log(Go2RTC_endpoint).c_str());
  } else {
    Go2RTC_endpoint = "demo:demo@127.0.0.1:1984";
    Warning("Go2RTC: No endpoint configured in ZM_GO2RTC_PATH, using default: %s",
            url_for_log(Go2RTC_endpoint).c_str());
  }

  // ZoneMinder's RTSP server only runs when ZM_MIN_RTSP_PORT is set, so without it
  // there is no restream to point go2rtc at; use the camera's own stream instead.
  Use_RTSP_Restream = parent->RTSPServer() && config.min_rtsp_port;
  if (parent->RTSPServer() && !config.min_rtsp_port) {
    Warning("Go2RTC: monitor %u has RTSP Server enabled but ZM_MIN_RTSP_PORT is not set, "
            "so there is no restream; using the camera stream", parent->Id());
  }
  if (Use_RTSP_Restream) {
    if (parent->server_id) {
      Server server(parent->server_id);
      rtsp_restream_base_path = "rtsp://"+UrlHost(server.Hostname());
    } else {
      rtsp_restream_base_path = "rtsp://127.0.0.1";
    }
    rtsp_restream_base_path += ":" + std::to_string(config.min_rtsp_port) + "/" + parent->rtsp_streamname;
    rtsp_restream_path = rtsp_restream_base_path;
    if (config.opt_use_auth) {
      if (parent->rtsp_user) {
        User *rtsp_user = User::find(parent->rtsp_user);
        if (rtsp_user) {
          std::string auth_key = rtsp_user->getAuthHash();
          delete rtsp_user;
          rtsp_restream_path += "?auth=" + auth_key;
          last_auth_refresh = std::chrono::system_clock::now();
        } else {
          Warning("Go2RTC: Could not find RTSP user %d for RTSP_Server authentication", parent->rtsp_user);
        }
      } else {
        Warning("No user selected for RTSP_Server authentication!");
      }
    }  // end if config.opt_use_auth
  }  // end if User_RTSP_REstream

  rtsp_path = parent->path;
  rtsp_second_path = parent->GetSecondPath();

  if (!parent->user.empty()) {
    // Stored raw. These end up in an RTSP URL, not in JSON, and the JSON
    // payloads that embed the assembled path escape it themselves at the point
    // it becomes JSON. Escaping here as well meant a password containing a
    // backslash reached go2rtc doubled.
    rtsp_username = parent->user;
    rtsp_password = parent->pass;
    rtsp_path = UrlWithCredentials(rtsp_path, rtsp_username, rtsp_password);
    if (!rtsp_second_path.empty()) {
      rtsp_second_path = UrlWithCredentials(rtsp_second_path, rtsp_username, rtsp_password);
    }
  }  // end if !user.empty

  // The paths come from the monitor's settings, and go2rtc acts on a source's
  // kind (ffmpeg:, exec:, ...), so only camera URLs are registered with it.
  for (std::string *source : {&rtsp_path, &rtsp_second_path}) {
    if (!source->empty() && !Go2RTCSourceAllowed(*source)) {
      Warning("Go2RTC: Monitor %d: %s is not an rtsp, rtmp or http URL, not registering it with go2rtc",
              parent->Id(), url_for_log(*source).c_str());
      source->clear();
    }
  }

  // Helper to add or update a Go2RTC URL option while preserving other options.
  // For cameras, disable RTSP backchannel by default to prevent issues with
  // Dahua cameras, such as events not being recorded and ONVIF not working
  // when viewing the camera on the Watch page using go2rtc.
  // Unlike simply appending "#backchannel=0", this helper updates an existing
  // backchannel option without adding a duplicate, and preserves other Go2RTC
  // options such as "#media=" or "#video=" in the URL.
  // The Go2RTC_disable_backchannel setting controls this behavior:
  // when enabled, set backchannel=0, adding the option if it does not exist;
  // when disabled, set an existing backchannel option to 1, but do not add
  // the option if it is absent from the RTSP path.
  auto set_rtsp_param = [](std::string& path,
                           const std::string& name,
                           const std::string& value) {
    const std::string param = "#" + name + "=";
    size_t pos = path.find(param);

    if (pos != std::string::npos) {
      size_t value_start = pos + param.size();
      size_t value_end = path.find('#', value_start);
      path.replace(value_start,
                   value_end == std::string::npos ? std::string::npos : value_end - value_start,
                   value);
    } else {
      path += param + value;
    }
  };

  // The credentials may be in the path itself rather than in the monitor's
  // User field, so this does not depend on the latter; only RTSP sources
  // have a backchannel.
  const auto is_rtsp = [](const std::string &path) { return path.compare(0, 4, "rtsp") == 0; };
  if (parent->device_class == "Camera") {
    if (parent->Go2RTC_disable_backchannel) {
      // Disable backchannel for both RTSP stream paths.
      if (is_rtsp(rtsp_path))
        set_rtsp_param(rtsp_path, "backchannel", "0");

      if (is_rtsp(rtsp_second_path))
        set_rtsp_param(rtsp_second_path, "backchannel", "0");
    } else {
      // Re-enable backchannel only if explicitly configured in the RTSP path.
      // Do not add the option when absent, as backchannel is enabled by default.
      if (rtsp_path.find("#backchannel=") != std::string::npos)
        set_rtsp_param(rtsp_path, "backchannel", "1");

      if (!rtsp_second_path.empty() &&
          rtsp_second_path.find("#backchannel=") != std::string::npos)
        set_rtsp_param(rtsp_second_path, "backchannel", "1");
    }
  }  // end if Camera

  Debug(1, "Go2RTC: Primary RTSP path: %s", url_for_log(rtsp_path).c_str());
  if (!rtsp_second_path.empty()) {
    Debug(1, "Go2RTC: Secondary RTSP path: %s", url_for_log(rtsp_second_path).c_str());
  }
  if (!rtsp_restream_path.empty()) {
    Debug(1, "Go2RTC: ZM RTSP restream path: %s", url_for_log(rtsp_restream_path).c_str());
  }
}

Monitor::Go2RTCManager::~Go2RTCManager() { remove_from_Go2RTC(); }

int Monitor::Go2RTCManager::check_Go2RTC() {
  Debug(2, "Go2RTC: check_Go2RTC called for monitor %s (%d)", parent->Name(), parent->id);

  // go2rtc keeps streams in its config file, and a zmc that was killed leaves its
  // own behind. Their sources may differ from the settings now, or be refused.
  if (!old_streams_removed) {
    if (remove_from_Go2RTC() < 0) return -1;  // not reachable, try again at the next check
    old_streams_removed = true;
  }

  // Check if auth_hash needs refreshing (called periodically)
  if (refresh_auth_if_needed()) {
    // Auth was refreshed and streams were re-registered
    return 1;
  }

  CURL *curl = curl_easy_init();
  if (!curl) {
    Error("Go2RTC: Failed to init curl in check_Go2RTC");
    return -1;
  }
  zm_curl_set_timeouts(curl);

  // Assemble our actual request
  std::string endpoint = Go2RTC_endpoint + "/streams?src=" + std::to_string(parent->id);
  std::string response;

  Debug(2, "Go2RTC: Checking endpoint: %s", url_for_log(endpoint).c_str());

  curl_easy_setopt(curl, CURLOPT_URL, endpoint.c_str());
  curl_easy_setopt(curl, CURLOPT_WRITEFUNCTION, WriteCallback);
  curl_easy_setopt(curl, CURLOPT_WRITEDATA, &response);
  if (ssl_verification_failed) {
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYHOST, 0);
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYPEER, 0);
  } else {
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYHOST, 2);
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYPEER, 1);
  }
  CURLcode res = curl_easy_perform(curl);

  // If SSL verification failed, retry without verification and remember for future calls
  if (!ssl_verification_failed &&
      (res == CURLE_SSL_CACERT || res == CURLE_SSL_PEER_CERTIFICATE || res == CURLE_SSL_CACERT_BADFILE ||
       res == CURLE_SSL_CERTPROBLEM || res == CURLE_PEER_FAILED_VERIFICATION)) {
    Warning("Go2RTC: SSL certificate verification failed for %s (%s), retrying without verification",
            url_for_log(endpoint).c_str(), curl_easy_strerror(res));
    ssl_verification_failed = true;
    response.clear();
    curl_easy_reset(curl);
    zm_curl_set_timeouts(curl);
    curl_easy_setopt(curl, CURLOPT_URL, endpoint.c_str());
    curl_easy_setopt(curl, CURLOPT_WRITEFUNCTION, WriteCallback);
    curl_easy_setopt(curl, CURLOPT_WRITEDATA, &response);
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYHOST, 0);
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYPEER, 0);
    res = curl_easy_perform(curl);
  }
  curl_easy_cleanup(curl);

  response = remove_newlines(response);
  if (res != CURLE_OK) {
    Warning("Go2RTC: Check failed - attempted %s and got %s", url_for_log(endpoint).c_str(), curl_easy_strerror(res));
    return -1;
  }

  // Check for the primary path (restream if enabled, otherwise direct camera path)
  const std::string &primary_path = Use_RTSP_Restream ? rtsp_restream_path : rtsp_path;
  if (primary_path.empty()) return 1;  // nothing to register

  // The stream list holds every source URL, with camera credentials and auth hashes.
  Debug(2, "Go2RTC: Check response: %zu bytes", response.size());
  Debug(2, "Go2RTC: Looking for primary path: %s", url_for_log(primary_path).c_str());

  if (response.find(primary_path) == std::string::npos &&
      response.find(go_json_escape(primary_path)) == std::string::npos) {
    Debug(1, "Go2RTC: Stream not found in Go2RTC (expected path '%s' not in response)", url_for_log(primary_path).c_str());
    return 0;
  }

  Debug(1, "Go2RTC: Stream found in Go2RTC");
  return 1;
}

bool Monitor::Go2RTCManager::refresh_auth_if_needed() {
  // Only refresh if using RTSP restream with auth
  if (!Use_RTSP_Restream || !config.opt_use_auth || !parent->rtsp_user) {
    return false;
  }

  // Auth hashes are tied to the clock hour: refresh at the top of the hour,
  // TTL-1 hours (at least 1) after the hour the current hash was made in.
  auto now = std::chrono::system_clock::now();
  auto age = std::chrono::duration_cast<std::chrono::minutes>(now - last_auth_refresh);
  time_t minted_t = std::chrono::system_clock::to_time_t(last_auth_refresh);
  tm minted_tm = {};
  localtime_r(&minted_t, &minted_tm);

  if (now - last_auth_refresh + Minutes(minted_tm.tm_min) + Seconds(minted_tm.tm_sec)
      < Hours(std::max(config.auth_hash_ttl - 1, 1))) {
    Debug(3, "Go2RTC: Auth hash is %jd minutes old, no refresh needed", static_cast<intmax_t>(age.count()));
    return false;
  }

  Debug(1, "Go2RTC: Auth hash is %jd minutes old, refreshing", static_cast<intmax_t>(age.count()));

  User *rtsp_user = User::find(parent->rtsp_user);
  if (!rtsp_user) {
    Warning("Go2RTC: Could not find RTSP user %d for auth refresh", parent->rtsp_user);
    return false;
  }

  std::string auth_key = rtsp_user->getAuthHash();
  delete rtsp_user;
  std::string old_path = rtsp_restream_path;
  rtsp_restream_path = rtsp_restream_base_path + "?auth=" + auth_key;
  last_auth_refresh = now;

  // rtsp_restream_path carries the auth hash: log the base path and a fingerprint.
  Debug(1, "Go2RTC: Auth refreshed, new restream path: %s?auth=<%s>",
        rtsp_restream_base_path.c_str(), zm::crypto::LogFingerprint(auth_key).c_str());

  // Re-register with go2rtc using the updated auth
  if (add_to_Go2RTC() == 0) {
    Debug(1, "Go2RTC: Successfully updated streams with refreshed auth");
    return true;
  } else {
    Warning("Go2RTC: Failed to update streams with refreshed auth");
    return false;
  }
}

int Monitor::Go2RTCManager::add_to_Go2RTC() {
  Debug(1, "Go2RTC: add_to_Go2RTC called for monitor %s (%d)", parent->Name(), parent->Id());

  if ((Use_RTSP_Restream ? rtsp_restream_path : rtsp_path).empty()) {
    Debug(1, "Go2RTC: No source to register for monitor %d", parent->Id());
    return -1;
  }

  CURL *curl = curl_easy_init();
  if (!curl) {
    Error("Go2RTC: Failed to init curl");
    return -1;
  }
  zm_curl_set_timeouts(curl);

  // When RTSP restreamer is enabled, use it as the primary stream source.
  // This avoids go2rtc connecting directly to the camera (which may have
  // connection limits) and provides a single point of access.
  const std::string &primary_path = Use_RTSP_Restream ? rtsp_restream_path : rtsp_path;
  const std::string id_str = std::to_string(parent->Id());

  // Add primary stream using just the monitor ID (for backward compatibility)
  Debug(1, "Go2RTC: Adding primary stream (monitor ID) - path: %s%s",
        url_for_log(primary_path).c_str(), Use_RTSP_Restream ? " (via RTSP restreamer)" : "");
  std::string endpoint = Go2RTC_endpoint + "/streams?name=" + id_str + "&src=" + UriEncode(primary_path);
  std::string postData = "{\"name\" : \"" + escape_json_string(parent->Name()) + "\", \"src\": \"" + escape_json_string(primary_path) + "\" }";
  std::pair<CURLcode, std::string> response = CURL_PUT(endpoint, postData);
  if (response.first != CURLE_OK) {
    curl_easy_cleanup(curl);
    Warning("Go2RTC: Failed to add primary stream (monitor ID)");
    return -1;
  }
  Debug(1, "Go2RTC: Successfully added primary stream (monitor ID), response: %s", response.second.c_str());

  // Add a lazily-transcoded H.264 variant of the primary stream.  Browsers that
  // cannot decode the camera's native codec (Chrome, for example, decodes H.265
  // over neither WebRTC nor MSE) request "<id>_h264"; go2rtc only spawns ffmpeg
  // when such a client actually connects, so H.264 cameras never pay for it.  The
  // source references the primary stream by name so the existing camera connection
  // is reused rather than opened a second time.
  {
    std::string transcode_src = "ffmpeg:" + id_str + "#video=h264";
    Debug(1, "Go2RTC: Adding H.264 transcode stream - src: %s", transcode_src.c_str());
    endpoint = Go2RTC_endpoint + "/streams?name=" + id_str + "_h264&src=" + UriEncode(transcode_src);
    postData = "{\"name\" : \"" + escape_json_string(parent->Name()) + " H264\", \"src\": \"" + escape_json_string(transcode_src) + "\" }";
    response = CURL_PUT(endpoint, postData);
    if (response.first == CURLE_OK) {
      Debug(1, "Go2RTC: Successfully added H.264 transcode stream, response: %s", response.second.c_str());
    }
  }

  // Add ZoneMinder restream paths (when RTSP restreamer is enabled)
  if (Use_RTSP_Restream) {
    Debug(1, "Go2RTC: Adding ZoneMinderPrimary stream - path: %s", url_for_log(rtsp_restream_path).c_str());
    endpoint = Go2RTC_endpoint + "/streams?name=" + id_str + "_ZoneMinderPrimary&src=" + UriEncode(rtsp_restream_path);
    postData = "{\"name\" : \"" + escape_json_string(parent->Name()) + " ZoneMinder Primary\", \"src\": \"" + escape_json_string(rtsp_restream_path) + "\" }";
    response = CURL_PUT(endpoint, postData);
    if (response.first == CURLE_OK) {
      Debug(1, "Go2RTC: Successfully added ZoneMinderPrimary, response: %s", response.second.c_str());
    }
  }

  // Add direct camera paths
  if (!rtsp_path.empty()) {
    Debug(1, "Go2RTC: Adding CameraDirectPrimary stream - path: %s", url_for_log(rtsp_path).c_str());
    endpoint = Go2RTC_endpoint + "/streams?name=" + id_str + "_CameraDirectPrimary&src=" + UriEncode(rtsp_path);
    postData = "{\"name\" : \"" + escape_json_string(parent->Name()) + " Camera Direct Primary\", \"src\": \"" + escape_json_string(rtsp_path) + "\" }";
    response = CURL_PUT(endpoint, postData);
    if (response.first == CURLE_OK) {
      Debug(1, "Go2RTC: Successfully added CameraDirectPrimary, response: %s", response.second.c_str());
    }
  }

  if (!rtsp_second_path.empty()) {
    Debug(1, "Go2RTC: Adding CameraDirectSecondary stream - path: %s", url_for_log(rtsp_second_path).c_str());
    endpoint = Go2RTC_endpoint + "/streams?name=" + id_str + "_CameraDirectSecondary&src=" + UriEncode(rtsp_second_path);
    postData = "{\"name\" : \"" + escape_json_string(parent->Name()) + " Camera Direct Secondary\", \"src\": \"" + escape_json_string(rtsp_second_path) + "\" }";
    response = CURL_PUT(endpoint, postData);
    if (response.first == CURLE_OK) {
      Debug(1, "Go2RTC: Successfully added CameraDirectSecondary, response: %s", response.second.c_str());
    }
  } else {
    Debug(2, "Go2RTC: No secondary camera path configured");
  }

  curl_easy_cleanup(curl);
  Debug(1, "Go2RTC: Finished adding streams for monitor %d", parent->Id());
  return 0;
}

int Monitor::Go2RTCManager::remove_from_Go2RTC() {
  Debug(1, "Go2RTC: remove_from_Go2RTC called for monitor %s (%d)", parent->Name(), parent->Id());

  // add_to_Go2RTC() registers these names; deleting only the monitor id left the
  // others, and the camera URLs they hold, behind in go2rtc.
  const std::string id_str = std::to_string(parent->Id());
  const std::vector<std::string> names = {
    id_str + "_h264", id_str + "_ZoneMinderPrimary", id_str + "_CameraDirectPrimary",
    id_str + "_CameraDirectSecondary", id_str};

  for (const std::string &name : names) {
    if (delete_stream(name) < 0) return -1;  // not reachable, so the others would fail too
  }
  return 0;
}

int Monitor::Go2RTCManager::delete_stream(const std::string &name) {
  std::string endpoint = Go2RTC_endpoint + "/streams?src=" + name;
  std::string response;

  Debug(2, "Go2RTC: DELETE request to: %s", url_for_log(endpoint).c_str());

  CURL *curl = curl_easy_init();
  if (!curl) {
    Error("Go2RTC: Failed to init curl in remove_from_Go2RTC");
    return -1;
  }
  zm_curl_set_timeouts(curl);
  curl_easy_setopt(curl, CURLOPT_URL, endpoint.c_str());
  curl_easy_setopt(curl, CURLOPT_CUSTOMREQUEST, "DELETE");
  curl_easy_setopt(curl, CURLOPT_WRITEFUNCTION, WriteCallback);
  curl_easy_setopt(curl, CURLOPT_WRITEDATA, &response);
  if (ssl_verification_failed) {
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYHOST, 0);
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYPEER, 0);
  } else {
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYHOST, 2);
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYPEER, 1);
  }

  CURLcode res = curl_easy_perform(curl);

  // If SSL verification failed, retry without verification and remember for future calls
  if (!ssl_verification_failed &&
      (res == CURLE_SSL_CACERT || res == CURLE_SSL_PEER_CERTIFICATE || res == CURLE_SSL_CACERT_BADFILE ||
       res == CURLE_SSL_CERTPROBLEM || res == CURLE_PEER_FAILED_VERIFICATION)) {
    Warning("Go2RTC: SSL certificate verification failed for %s (%s), retrying without verification",
            url_for_log(endpoint).c_str(), curl_easy_strerror(res));
    ssl_verification_failed = true;
    response.clear();
    curl_easy_reset(curl);
    zm_curl_set_timeouts(curl);
    curl_easy_setopt(curl, CURLOPT_URL, endpoint.c_str());
    curl_easy_setopt(curl, CURLOPT_CUSTOMREQUEST, "DELETE");
    curl_easy_setopt(curl, CURLOPT_WRITEFUNCTION, WriteCallback);
    curl_easy_setopt(curl, CURLOPT_WRITEDATA, &response);
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYHOST, 0);
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYPEER, 0);
    res = curl_easy_perform(curl);
  }
  
  if (res != CURLE_OK) {
    Warning("Go2RTC: Delete failed - attempted %s got %s", url_for_log(endpoint).c_str(), curl_easy_strerror(res));
  } else {
    Debug(1, "Go2RTC: Successfully removed stream, response: %s", response.c_str());
  }

  curl_easy_cleanup(curl);
  return res == CURLE_OK ? 0 : -1;
}

size_t Monitor::Go2RTCManager::ReadCallback(char *ptr, size_t size, size_t nmemb, void *data) {
  struct transfer * tr = static_cast<struct transfer *>(data);
  size_t left = tr->total - tr->uploaded;
  size_t max_chunk = size * nmemb;
  size_t retcode = left < max_chunk ? left : max_chunk;

  memcpy(ptr, tr->buf + tr->uploaded, retcode); // <-- voodoo-mumbo-jumbo :-)

  tr->uploaded += retcode;  // <-- save progress
  return retcode;
}

size_t Monitor::Go2RTCManager::WriteCallback(void *contents, size_t size, size_t nmemb, void *userp) {
  ((std::string *)userp)->append((char *)contents, size * nmemb);
  return size * nmemb;
}

std::pair<CURLcode, std::string> Monitor::Go2RTCManager::CURL_PUT(const std::string &endpoint, const std::string &data) const {
  std::string response;

  CURL *curl = curl_easy_init();
  if (!curl) {
    Error("Go2RTC: Failed to init curl");
    return std::make_pair(CURLE_FAILED_INIT, response);
  }
  zm_curl_set_timeouts(curl);
  // The endpoint's src= and the payload carry the stream URL, with the camera's
  // credentials or the restream auth hash: log only the stream name part.
  Debug(1, "Go2RTC Sending %zu bytes to %s", data.size(), endpoint.substr(0, endpoint.find("&src=")).c_str());
  curl_easy_setopt(curl, CURLOPT_URL, endpoint.c_str());
  curl_easy_setopt(curl, CURLOPT_CUSTOMREQUEST, "PUT"); /* !!! */
  curl_easy_setopt(curl, CURLOPT_WRITEFUNCTION, WriteCallback);
  curl_easy_setopt(curl, CURLOPT_WRITEDATA, &response);
  curl_easy_setopt(curl, CURLOPT_POSTFIELDS, data.c_str());
  if (ssl_verification_failed) {
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYHOST, 0);
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYPEER, 0);
  } else {
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYHOST, 2);
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYPEER, 1);
  }
  CURLcode res = curl_easy_perform(curl);

  // If SSL verification failed, retry without verification and remember for future calls
  if (!ssl_verification_failed &&
      (res == CURLE_SSL_CACERT || res == CURLE_SSL_PEER_CERTIFICATE || res == CURLE_SSL_CACERT_BADFILE ||
       res == CURLE_SSL_CERTPROBLEM || res == CURLE_PEER_FAILED_VERIFICATION)) {
    Warning("Go2RTC: SSL certificate verification failed for %s (%s), retrying without verification",
            url_for_log(endpoint).c_str(), curl_easy_strerror(res));
    ssl_verification_failed = true;
    response.clear();
    curl_easy_reset(curl);
    zm_curl_set_timeouts(curl);
    curl_easy_setopt(curl, CURLOPT_URL, endpoint.c_str());
    curl_easy_setopt(curl, CURLOPT_CUSTOMREQUEST, "PUT");
    curl_easy_setopt(curl, CURLOPT_WRITEFUNCTION, WriteCallback);
    curl_easy_setopt(curl, CURLOPT_WRITEDATA, &response);
    curl_easy_setopt(curl, CURLOPT_POSTFIELDS, data.c_str());
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYHOST, 0);
    curl_easy_setopt(curl, CURLOPT_SSL_VERIFYPEER, 0);
    res = curl_easy_perform(curl);
  }
  
  curl_easy_cleanup(curl);

  if (res != CURLE_OK) {
    Error("Go2RTC Failed to curl_easy_perform adding rtsp stream %s", curl_easy_strerror(res));
  } else {
    Debug(1, "Go2RTC Added stream response: %s", response.c_str());
  }
  return std::make_pair(res, response);
}

#endif  // HAVE_LIBCURL

