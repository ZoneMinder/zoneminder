<?php
//
// ZoneMinder go2rtc stream authorisation, for a reverse proxy's auth subrequest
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
// go2rtc has no per-stream permissions: whoever reaches its API can play any
// stream, list them (with the cameras' URLs) or add new ones. When browsers reach
// go2rtc through the web server, the web server can ask ZoneMinder first, per
// request (nginx auth_request, see docs/installationguide/go2rtc.rst):
//
//   GET index.php?view=request&request=go2rtc_auth
//   X-Original-URI: /go2rtc/api/ws?src=<stream>
//
// 204 when the logged-in user may watch the monitor the stream belongs to; 403
// for anything else, including every go2rtc path but the websocket and every
// src that is not one of the names zmc registers. index.php has already answered
// 401 when nobody is logged in.

require_once('includes/Monitor.php');
require_once('includes/go2rtc.php');

$why = '';
$monitor_id = go2rtcStreamMonitorId(isset($_SERVER['HTTP_X_ORIGINAL_URI']) ? $_SERVER['HTTP_X_ORIGINAL_URI'] : null, $why);
if (!$monitor_id) go2rtcAuthDeny($why);

if (!canView('Stream')) go2rtcAuthDeny('no Stream view permission');
$monitor = ZM\Monitor::find_one(array('Id' => $monitor_id));
if (!$monitor or $monitor->Deleted()) go2rtcAuthDeny('no monitor '.$monitor_id);
if (!$monitor->canView()) go2rtcAuthDeny('monitor '.$monitor_id.' not visible to this user');

http_response_code(204);
exit;

function go2rtcAuthDeny($why) {
  ZM\Debug('go2rtc_auth: deny, '.$why);
  http_response_code(403);
  exit;
}
