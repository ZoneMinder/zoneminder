<?php
//
// ZoneMinder go2rtc check for Apache: FastCGI authorizer entry (mod_authnz_fcgi)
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
// FastCGI Authorizer entry for Apache's mod_authnz_fcgi (go2rtc websocket).
// Apache sends the browser's request (cookies, REQUEST_URI) with FCGI_ROLE=AUTHORIZER
// and SCRIPT_FILENAME = this file (AliasMatch). It runs ZoneMinder's own check,
// index.php?view=request&request=go2rtc_auth, as nginx's auth_request does:
// X-Original-URI = the browser's URI, only token= passed on from its query.
// FastCGI authorizers allow on 200 only, so the check's 204 becomes 200;
// 401 (not logged in) and 403 (not allowed) go back to the browser as they are.
if (!isset($_SERVER['FCGI_ROLE']) || $_SERVER['FCGI_ROLE'] !== 'AUTHORIZER') {
  http_response_code(404);
  exit;
}
$uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
parse_str(isset($_SERVER['QUERY_STRING']) ? $_SERVER['QUERY_STRING'] : '', $orig);
$get = array('view' => 'request', 'request' => 'go2rtc_auth');
if (isset($orig['token']) && is_string($orig['token'])) $get['token'] = $orig['token'];
$_GET = $get;
$_POST = array();
$_REQUEST = $get;
$_SERVER['QUERY_STRING'] = http_build_query($get);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_X_ORIGINAL_URI'] = $uri;
unset($_SERVER['CONTENT_TYPE'], $_SERVER['CONTENT_LENGTH']);
register_shutdown_function(function () {
  if (http_response_code() == 204) {
    http_response_code(200);
    global $user;
    $name = 'zm';
    if (is_object($user)) { try { $name = (string)$user->Username(); } catch (Throwable $e) {} }
    header('Variable-ZM_GO2RTC_USER: '.preg_replace('/[^A-Za-z0-9._@-]/', '_', $name));
  }
});
chdir('/usr/share/zoneminder/www');
require '/usr/share/zoneminder/www/index.php';
