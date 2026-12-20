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
#include "zm_monitor.h"

#include <string>

#if HAVE_LIBCURL

namespace {

const std::string kEndpoint = "https://user:pass@server.example/api";

// The managers are nested in Monitor, so reach their decision through a subclass.
class StreamMonitor : public Monitor {
 public:
  static bool Janus(CURLcode res) { return JanusManager::retry_unverified(res, kEndpoint); }
  static bool Go2RTC(CURLcode res) { return Go2RTCManager::retry_unverified(res, kEndpoint); }
  static bool RTSP2Web(CURLcode res) { return RTSP2WebManager::retry_unverified(res, kEndpoint); }
};

const CURLcode kCertificateFailures[] = {
    CURLE_SSL_CACERT, CURLE_SSL_PEER_CERTIFICATE, CURLE_SSL_CACERT_BADFILE, CURLE_SSL_CERTPROBLEM,
    CURLE_PEER_FAILED_VERIFICATION};

struct SavedOptions {
  bool janus = config.janus_verify_tls;
  bool go2rtc = config.go2rtc_verify_tls;
  bool rtsp2web = config.rtsp2web_verify_tls;
  ~SavedOptions() {
    config.janus_verify_tls = janus;
    config.go2rtc_verify_tls = go2rtc;
    config.rtsp2web_verify_tls = rtsp2web;
  }
};

void Set(bool janus, bool go2rtc, bool rtsp2web) {
  config.janus_verify_tls = janus;
  config.go2rtc_verify_tls = go2rtc;
  config.rtsp2web_verify_tls = rtsp2web;
}

}  // namespace

// The requests to these servers carry their secret or login and the cameras'
// RTSP credentials. Off, a certificate failure is retried without the check,
// as before. On, nothing more is sent to a peer whose certificate failed.
TEST_CASE("Stream servers: with VERIFY_TLS off a certificate failure is retried unchecked", "[Janus][Go2RTC][RTSP2Web]") {
  SavedOptions saved;
  Set(false, false, false);
  for (CURLcode res : kCertificateFailures) {
    REQUIRE(StreamMonitor::Janus(res));
    REQUIRE(StreamMonitor::Go2RTC(res));
    REQUIRE(StreamMonitor::RTSP2Web(res));
  }
}

TEST_CASE("Stream servers: with VERIFY_TLS on a certificate failure is not retried", "[Janus][Go2RTC][RTSP2Web]") {
  SavedOptions saved;
  Set(true, true, true);
  for (CURLcode res : kCertificateFailures) {
    REQUIRE_FALSE(StreamMonitor::Janus(res));
    REQUIRE_FALSE(StreamMonitor::Go2RTC(res));
    REQUIRE_FALSE(StreamMonitor::RTSP2Web(res));
  }
}

TEST_CASE("Stream servers: each server follows its own VERIFY_TLS option", "[Janus][Go2RTC][RTSP2Web]") {
  SavedOptions saved;
  Set(true, false, false);
  REQUIRE_FALSE(StreamMonitor::Janus(CURLE_PEER_FAILED_VERIFICATION));
  REQUIRE(StreamMonitor::Go2RTC(CURLE_PEER_FAILED_VERIFICATION));
  REQUIRE(StreamMonitor::RTSP2Web(CURLE_PEER_FAILED_VERIFICATION));
  Set(false, true, false);
  REQUIRE(StreamMonitor::Janus(CURLE_PEER_FAILED_VERIFICATION));
  REQUIRE_FALSE(StreamMonitor::Go2RTC(CURLE_PEER_FAILED_VERIFICATION));
  REQUIRE(StreamMonitor::RTSP2Web(CURLE_PEER_FAILED_VERIFICATION));
  Set(false, false, true);
  REQUIRE(StreamMonitor::Janus(CURLE_PEER_FAILED_VERIFICATION));
  REQUIRE(StreamMonitor::Go2RTC(CURLE_PEER_FAILED_VERIFICATION));
  REQUIRE_FALSE(StreamMonitor::RTSP2Web(CURLE_PEER_FAILED_VERIFICATION));
}

TEST_CASE("Stream servers: a failure that is not about the certificate is never retried unchecked",
          "[Janus][Go2RTC][RTSP2Web]") {
  SavedOptions saved;
  for (bool verify : {false, true}) {
    Set(verify, verify, verify);
    for (CURLcode res : {CURLE_OK, CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT, CURLE_SSL_CONNECT_ERROR}) {
      REQUIRE_FALSE(StreamMonitor::Janus(res));
      REQUIRE_FALSE(StreamMonitor::Go2RTC(res));
      REQUIRE_FALSE(StreamMonitor::RTSP2Web(res));
    }
  }
}

#endif  // HAVE_LIBCURL
