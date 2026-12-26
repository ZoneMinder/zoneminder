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

#ifndef ZONEMINDER_TESTS_ZM_HTTP_CAMERA_CONFIG_H_
#define ZONEMINDER_TESTS_ZM_HTTP_CAMERA_CONFIG_H_

#include "zm_config.h"

// The options an HTTP camera test runs with. Puts the old ones back afterwards:
// config is shared by the whole suite, and a watch_max_delay of 1 s left behind
// makes a linked monitor's fresh heartbeat look stale.
class HttpCameraConfig {
 public:
  HttpCameraConfig()
    : http_timeout_(config.http_timeout),
      watch_max_delay_(config.watch_max_delay),
      http_version_(config.http_version),
      http_ua_(config.http_ua) {
    config.http_timeout = 300;
    config.watch_max_delay = 1;
    config.http_version = "1.0";
    config.http_ua = "test";
  }
  ~HttpCameraConfig() {
    config.http_timeout = http_timeout_;
    config.watch_max_delay = watch_max_delay_;
    config.http_version = http_version_;
    config.http_ua = http_ua_;
  }
  HttpCameraConfig(const HttpCameraConfig &) = delete;
  HttpCameraConfig &operator=(const HttpCameraConfig &) = delete;

 private:
  decltype(config.http_timeout) http_timeout_;
  decltype(config.watch_max_delay) watch_max_delay_;
  decltype(config.http_version) http_version_;
  decltype(config.http_ua) http_ua_;
};

#endif  // ZONEMINDER_TESTS_ZM_HTTP_CAMERA_CONFIG_H_
