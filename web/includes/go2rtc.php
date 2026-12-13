<?php
//
// ZoneMinder go2rtc helpers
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
// No dependencies, so it can be loaded and tested alone.

// The monitor id of the go2rtc stream a browser asks for, from the URI a reverse
// proxy passes on (X-Original-URI), or null with the reason in $why.
//
// Only the websocket the players open (MonitorStream.js select_go2rtc(), skin.js
// createGo2rtcStream()), wherever the proxy mounts go2rtc: <prefix>/api/ws, with
// exactly one src and at most one token (the API access token apps such as
// zmNinjaNg send, as they hold no session cookie; index.php checks it), no other
// parameter, and src one of the names zmc registers
// (src/zm_monitor_go2rtc.cpp): <id>, <id>_h264, <id>_ZoneMinderPrimary,
// <id>_CameraDirectPrimary, <id>_CameraDirectSecondary. Everything else go2rtc
// serves (the stream list with the cameras' URLs, stream creation, arbitrary
// rtsp:, ffmpeg: or exec: sources) gets null.
function go2rtcStreamMonitorId($uri, &$why = null) {
  $why = '';
  if (!is_string($uri) or $uri === '') { $why = 'no X-Original-URI'; return null; }
  $parts = parse_url($uri);
  if ($parts === false or !isset($parts['path'])) { $why = 'unparsable URI'; return null; }
  if (!preg_match('#/api/ws$#D', $parts['path'])) { $why = 'not the websocket path'; return null; }

  $src = null;
  $token = false;
  $query = isset($parts['query']) ? $parts['query'] : '';
  foreach (explode('&', $query) as $pair) {
    if ($pair === '') continue;
    $kv = explode('=', $pair, 2);
    $key = rawurldecode($kv[0]);
    if ($key === 'token' and !$token) { $token = true; continue; }
    if ($key !== 'src' or $src !== null) { $why = 'unexpected query parameter'; return null; }
    $src = isset($kv[1]) ? rawurldecode($kv[1]) : '';
  }
  if ($src === null) { $why = 'no src'; return null; }

  if (!preg_match('/^([1-9][0-9]{0,9})(?:_h264|_ZoneMinderPrimary|_CameraDirectPrimary|_CameraDirectSecondary)?$/D', $src, $m)) {
    $why = 'src is not a ZoneMinder stream name';
    return null;
  }
  return (int)$m[1];
}
