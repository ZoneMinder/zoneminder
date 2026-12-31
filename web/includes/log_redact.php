<?php
//
// ZoneMinder web log redaction helpers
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
// Credentials never go into a log line. Log files are often world-readable,
// debug logs get pasted into support threads, and the Logs table is readable
// by every System=View user. These helpers turn credentials into something
// that can be logged. No dependencies, so they can be loaded and tested alone.

namespace ZM;

// A log message as one line, for the log file, syslog and the web server
// log: a carriage return
// or line feed inside it becomes the two characters \r or \n. Tools that read
// the file line by line (fail2ban) would otherwise take the text after a line
// break, which may come from the request, for a separate entry.
function logOneLine($message) {
  return strtr($message, array("\r" => '\\r', "\n" => '\\n'));
}

// A short, non-reversible tag for a credential such as an auth hash, a token
// or a session id: "fp:" plus the first 8 hex digits of its SHA-256. Lets log
// lines be matched up (zms and zm_rtsp_server log the same tag through
// zm::crypto::LogFingerprint) without the credential being recoverable. Not
// for passwords: a password's fingerprint can be brute-forced offline.
function logFingerprint($value) {
  if ($value === null or $value === '') return 'fp:none';
  return 'fp:'.substr(hash('sha256', (string)$value), 0, 8);
}

// A URL as it may be logged: no user:password@, and its query string through
// redactQueryString(), so the auth relay (auth=, token=, pass=) is not logged
// but the other parameters still are.
function urlForLog($url) {
  // The userinfo goes first: a password with a raw ? in it would be split there
  $url = removeUserinfo($url);
  $query_at = strpos($url, '?');
  $query = '';
  if ($query_at !== false) {
    $query = redactQueryString(substr($url, $query_at));
    $url = substr($url, 0, $query_at);
  }
  return $url.$query;
}

// $value without the user:password@ of a URL (scheme://user:pw@host/...) or
// of a host spec such as a ControlAddress (user:pw@host:port). Up to the last
// @ before the path: older installs have camera passwords with a raw @ in
// them, which cameras and ffmpeg accept.
//
// A password can also hold a raw /, ? or # (S3 secrets often hold a /). That
// is assumed when there is no @ before the first of them and user:... is not
// host:port, and the userinfo then runs to the following @.
function removeUserinfo($value) {
  $value = preg_replace('#([a-z][a-z0-9+.-]*://)[^/?\#\s:@\[\]]*:(?!\d{1,5}[/?\#])[^/?\#\s@]*[/?\#][^\s@]*@(?:[^\s/?\#]*@)?(?=[a-z0-9\[])#i', '$1', (string)$value);
  $value = preg_replace('#([a-z][a-z0-9+.-]*://)[^/?\#\s]*@#i', '$1', $value);
  $value = preg_replace('#^[^\s/?\#:@\[\]]+:(?!//)(?!\d{1,5}[/?\#])[^/?\#\s@]+[/?\#][^\s@]*@(?:[^\s/?\#]*@)?(?=[a-z0-9\[])#i', '', $value);
  return preg_replace('#^[^\s/:@]+:[^\s/?\#]*@(?=[a-z0-9\[])#i', '', $value);
}

// $value (a camera URL or a host spec) for a user who may not have the camera's
// credentials: removeUserinfo(), then the value of every name=value pair whose
// name reads as a user name, password, key or token is emptied. Cameras take
// those in the query string (snapshot.cgi?user=admin&pwd=secret) and some in
// the path (rtsp://host/user=admin&password=secret&channel=1&stream=0.sdp).
// The names stay, and so do the other parameters (channel=1&subtype=0). Names match
// by substring, so keyframe= is emptied too, as are u= and p=. A value runs over a '#', a space,
// and a ';' that no name= follows: a password may hold any of them.
function removeUrlCredentials($value) {
  return preg_replace(
    '#(?:^|(?<=[/?&;]))((?:[^=/?&;\#\s]*(?:pass|pwd|psw|secret|user|usr|login|account|auth|token|key|cred)[^=/?&;\#\s]*)|u|p|pw|sid)=(?:[^&;]|;(?![^=&?\#;]+=))*#i',
    '$1=', removeUserinfo($value));
}

// An option value for someone who may not change the options: an option that holds
// a URL (ZM_GO2RTC_PATH, ZM_RTSP2WEB_PATH, ...) may carry credentials for the server
// side (zmc), as user:password@ or as parameters, and only those who can edit System
// need them. ZM_RTSP2WEB_PATH may have no scheme (user:password@host:port).
// Parameters are only emptied after a scheme or a user:password@. Other values are
// returned as they are.
function configValueWithoutCredentials($value) {
  if (is_string($value) and preg_match('#^(?:[a-z][a-z0-9+.-]*://|[^\s/:@]+:[^\s@]*@[a-z0-9\[])#i', $value)) return removeUrlCredentials($value);
  return $value;
}

// Why the last PHP call failed (error_get_last()), for a log line, without the
// call itself: for file_get_contents($url) or fopen($url) PHP's message starts
// with the call and its URL, ?auth= or user:password@ included. Callers use @ so
// that PHP does not write that message to the web server's error log either.
function lastErrorForLog() {
  $error = error_get_last();
  if (!$error) return '';
  return preg_replace('/^[\w:]+\(.*?\):\s*/s', '', $error['message']);
}

// Whether a request parameter of this name holds a password or secret (to be
// replaced) or a token, auth hash, session id or CSRF token (fingerprinted).
function logKeyKind($key) {
  $key = (string)$key;
  if (preg_match('/pass|pwd|secret/i', $key)) return 'secret';
  if (preg_match('/^(auth|jwt|sid|ZMSESSID|__csrf_magic)$|token|api[_-]?key|bearer|^AuthHash(?!GeneratedAt)/i', $key)) {
    return 'token';
  }
  return null;
}

// A query string (a=1&b=2) with the values of credential parameters replaced,
// for a string that carries one: postLoginQuery, a redirect target.
function redactQueryString($query) {
  return preg_replace_callback('/(^|[?&;])([^=&?#;]+)=((?:[^&?#;]|;(?![^=&?#;]+=))*)/', function ($m): string {
    $kind = logKeyKind(urldecode($m[2]));
    if ($kind === null) return $m[0];
    $value = ($kind === 'secret') ? '[redacted]' : logFingerprint(urldecode($m[3]));
    return $m[1].$m[2].'='.$value;
  }, (string)$query);
}

// A string with the values of "key":"value" pairs replaced the way redactForLog()
// treats a key of that name.
function redactJsonPairs($text) {
  return preg_replace_callback('/("([^"\\\\]+)"\s*:\s*)"((?:[^"\\\\]|\\\\.)*)"/', function ($m) {
    $kind = logKeyKind($m[2]);
    if ($kind === null) return $m[0];
    return $m[1].'"'.(($kind === 'secret') ? '[redacted]' : logFingerprint($m[3])).'"';
  }, (string)$text);
}

// A copy of $data (such as $_REQUEST or $_SESSION) fit for print_r() into a
// log: passwords and secrets replaced, tokens, auth hashes, session ids and
// CSRF tokens replaced by their fingerprint, credentials removed from URLs.
function redactForLog($data, $key = null) {
  if (is_array($data)) {
    $out = array();
    foreach ($data as $k => $v) $out[$k] = redactForLog($v, $k);
    return $out;
  }
  if (is_object($data)) return '['.get_class($data).']';
  if ($key !== null) {
    $kind = logKeyKind($key);
    if ($kind === 'secret') return '[redacted]';
    if ($kind === 'token') return logFingerprint($data);
  }
  if (is_string($data)) {
    $data = removeUserinfo($data);
    // JSON first: a value holding '=' would otherwise be cut by the query pass.
    // A JSON text with credentials in it, such as a logged request body.
    if (str_contains($data, '":')) $data = redactJsonPairs($data);
    // A value that is itself a query string, such as postLoginQuery.
    if (str_contains($data, '=')) $data = redactQueryString($data);
  }
  return $data;
}
