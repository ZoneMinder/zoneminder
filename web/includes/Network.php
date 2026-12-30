<?php
//
// ZoneMinder network address helpers
//
// Kept dependency-free so it can be included from anywhere - session.php pulls
// it in before the rest of the web bootstrap exists - and unit tested
// standalone. Policy decisions that happen to involve addresses mostly live
// with their callers (the auth hash's use of getRemoteAddr() is in auth.php).
// corsAllowedOrigin() is the exception: the web UI's CORSHeaders() and the
// API's AppController share it, and functions.php cannot be loaded without
// the web bootstrap, so its tests could not reach it there.
//

// Return the effective client address.
//
// X-Forwarded-For is client-settable, so it is only honoured when the request
// arrives from one of ZM_AUTH_TRUSTED_PROXIES. The header is then walked from
// the right, skipping hops that are themselves trusted proxies, and the first
// untrusted hop is the client. Left-most values are never preferred: a proxy
// appends to whatever the client sent, so they are attacker-chosen. With no
// trusted proxies configured (the default) this is always REMOTE_ADDR.
//
// src/zm_utils.cpp ClientAddress() implements the same rule for zms; the two
// must agree or IP-bound auth hashes fail to validate.
//
// $trustedProxies defaults to the ZM_AUTH_TRUSTED_PROXIES config and is a
// parameter only so the tests can vary it.
//
// ponytail: exact address match only. Add CIDR ranges if proxies on dynamic
// addresses (e.g. container networks) need it.
function getRemoteAddr($trustedProxies=null) {
  if ($trustedProxies === null) {
    $trustedProxies = defined('ZM_AUTH_TRUSTED_PROXIES') ? ZM_AUTH_TRUSTED_PROXIES : '';
  }
  $remoteAddr = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
  $trusted = preg_split('/[\s,]+/', $trustedProxies, -1, PREG_SPLIT_NO_EMPTY);
  if (empty($_SERVER['HTTP_X_FORWARDED_FOR']) or !in_array($remoteAddr, $trusted, true)) {
    return $remoteAddr;
  }
  $hops = array_values(array_filter(array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])), 'strlen'));
  for ($i = count($hops) - 1; $i >= 0; $i--) {
    if (!in_array($hops[$i], $trusted, true)) return $hops[$i];
  }
  // Every hop is a trusted proxy; the left-most is the origin.
  return count($hops) ? $hops[0] : $remoteAddr;
}
// Return the request's Origin if it may make credentialed cross-origin calls,
// else ''. Allowed are pages on a server listed in the Servers table, matched
// by its Hostname or Name, or, on a single server using streaming ports
// (ZM_MIN_STREAMING_PORT), pages on this same host on another port. The
// Origin's host must equal one of those names exactly; any port is accepted.
//
// The caller sends Access-Control-Allow-Origin with this value and
// Access-Control-Allow-Credentials: true, so a match lets that page read API
// and web responses with the viewer's session. A prefix match would let
// https://zm.example.com.evil.net read as zm.example.com.
//
// $servers and $minStreamingPort default to the global $Servers and the
// ZM_MIN_STREAMING_PORT config and are parameters only so the tests can vary them.
function corsAllowedOrigin($servers=null, $minStreamingPort=null) {
  if ($servers === null) {
    global $Servers;
    $servers = isset($Servers) ? $Servers : array();
  }
  if ($minStreamingPort === null) {
    $minStreamingPort = defined('ZM_MIN_STREAMING_PORT') ? ZM_MIN_STREAMING_PORT : 0;
  }
  $origin = isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '';
  // scheme://host[:port] and nothing else, which is what browsers send.
  if (!preg_match('#^https?://[^/?\#@\\\\]+$#i', $origin)) return '';
  $host = parse_url($origin, PHP_URL_HOST);
  if (!$host) return '';
  // parse_url keeps the brackets of an IPv6 host; Hostname may or may not.
  $host = trim($host, '[]');

  $allowed = array();
  if (count($servers)) {
    foreach ($servers as $Server) {
      $allowed[] = $Server->Hostname();
      $allowed[] = $Server->Name();
    }
  } else if ($minStreamingPort and isset($_SERVER['HTTP_HOST'])) {
    $allowed[] = parse_url('http://'.$_SERVER['HTTP_HOST'], PHP_URL_HOST);
  }
  foreach ($allowed as $name) {
    if ($name and !strcasecmp($host, trim($name, '[]'))) return $origin;
  }
  return '';
}

// Whether to refuse a request that changes something, as a web page on another site may
// have made the user's browser send it.
//
// With ZoneMinder's own login the answer is no: a request is somebody's only if it carries
// a token, a hash or a password, or our session cookie, which is SameSite=Strict, so
// browsers don't send it for another site. The API can then be called from anywhere. With
// authentication off, or when the web server does the login and the browser repeats it for
// any page, such a request looks just like one from the user. $ownCredentials says that
// the request logged in with something it carried itself, which such a page doesn't have.
function mayBeForgedRequest($ownCredentials=false) {
  if (ZM_OPT_USE_AUTH and ($ownCredentials or ZM_AUTH_TYPE != 'remote')) return false;
  return requestFromOtherSite();
}

// Whether a web page on another site may have made the user's browser send this request.
//
// Browsers send Origin with a POST, but not with a plain GET, and Sec-Fetch-Site only over
// https or to localhost. So a GET from a browser counts as another site's unless something
// says it came from here. Programs that aren't browsers can't be driven by a page, and some
// change things by GET: Home Assistant, and the servers of a multi-server install.
//
// zmNinja's desktop app looks like a page on another site, apart from its name in the
// User-Agent. A page can't put that there: a browser asks us before it sends a changed
// User-Agent from another site, and CORSHeaders() never agrees to that.
//
// Hosts are compared without the port, because a proxy may leave it out of Host.
// A page can't set X-Forwarded-Host on what it sends. This does not stop DNS
// rebinding, where the other site's name leads to this server.
function requestFromOtherSite($servers=null) {
  $header = function($name) { return isset($_SERVER[$name]) ? $_SERVER[$name] : ''; };

  // Our pages' ajax requests have this header. A browser asks us before it sends it from
  // another site, and CORSHeaders() agrees only for our own servers. The value matters:
  // Android's WebView puts the app's name here in every request.
  if ($header('HTTP_X_REQUESTED_WITH') === 'XMLHttpRequest') return false;
  $agent = $header('HTTP_USER_AGENT');
  if (stripos($agent, 'zmninja') !== false) return false;
  // The browser compared the addresses it used, which a proxy may change on the way here.
  if (in_array($header('HTTP_SEC_FETCH_SITE'), array('same-origin', 'none'), true)) return false;

  $forwarded = explode(',', $header('HTTP_X_FORWARDED_HOST'));
  $ours = array();
  foreach (array($header('HTTP_HOST'), trim($forwarded[0])) as $host) {
    if ($host !== '') $ours[] = strtolower((string)parse_url('http://'.$host, PHP_URL_HOST));
  }
  $isOurs = function($url) use ($ours) {
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    return $host !== '' and in_array($host, $ours, true);
  };

  if ($header('HTTP_ORIGIN') !== '') {
    return !$isOurs($header('HTTP_ORIGIN')) and corsAllowedOrigin($servers) === '';
  }
  if ($header('HTTP_SEC_FETCH_SITE') !== '') return true;
  if (!in_array($header('REQUEST_METHOD'), array('GET', 'HEAD'), true)) return false;
  return stripos($agent, 'Mozilla/') === 0 and !$isOurs($header('HTTP_REFERER'));
}
?>
