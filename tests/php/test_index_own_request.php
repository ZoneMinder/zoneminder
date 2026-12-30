<?php
// With authentication off, a link or image on any web page could make the browser of
// somebody on the network delete events through index.php?request=... Its ajax requests
// don't get the CSRF check that forms get, and a GET never does. index.php now refuses
// those that a page on another site may have sent. test_request_from_other_site.php
// covers how one is told apart.
//
// Runs the part of index.php from the CSRF check up to the login check, with
// csrf_check() stubbed. ZM_OPT_USE_AUTH and ZM_ENABLE_CSRF_MAGIC are constants, so each
// combination runs in its own process.
// Run as: php tests/php/test_index_own_request.php

namespace ZM { function Debug($s) {} function Warning($s) { $GLOBALS['warnings'][] = $s; } }

namespace {
error_reporting(E_ALL & ~E_DEPRECATED);
if (!isset($argv[1])) {
  $failed = 0;
  foreach (array('off', 'off-nocsrf', 'builtin', 'remote') as $mode) {
    passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$mode, $rc);
    if ($rc) $failed++;
  }
  exit($failed ? 1 : 0);
}
$mode = $argv[1];
ob_start(); // index.php sends headers
define('ZM_OPT_USE_AUTH', strpos($mode, 'off') === 0 ? 0 : 1);
define('ZM_AUTH_TYPE', $mode == 'remote' ? 'remote' : 'builtin');
define('ZM_ENABLE_CSRF_MAGIC', $mode == 'off-nocsrf' ? 0 : 1);
require_once __DIR__.'/../../web/includes/Network.php';

class Refused extends Exception {}
class BadToken extends Exception {}
function csrf_check() { if ($_SERVER['REQUEST_METHOD'] == 'POST' and empty($_POST['__csrf_magic'])) throw new BadToken(); }

$code = file_get_contents(__DIR__.'/../../web/index.php');
$start = strpos($code, '$csrf_checked = false;');
$end = strpos($code, '# If I put this here, it protects all views');
if ($start === false or $end === false) { echo "FAIL - can't find the check in index.php\n"; exit(1); }
$block = substr($code, $start, $end - $start);
$block = str_replace("require_once('includes/csrf/csrf-magic.php');", '', $block);
$block = preg_replace('/\bexit;/', 'throw new Refused();', $block);

$failures = 0;
function check($name, $verb, $headers, $params, $want) {
  global $block, $failures, $mode;
  $_SERVER = $headers + array('REQUEST_METHOD' => $verb, 'HTTP_HOST' => 'zm.lan', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11)');
  $_REQUEST = $params;
  $_POST = $verb == 'POST' ? $params : array();
  $view = isset($params['view']) ? $params['view'] : null;
  $request = isset($params['request']) ? $params['request'] : null;
  $action = isset($_POST['action']) ? $_POST['action'] : null;
  $user = (object)array(); // the code under test runs after the login is worked out
  try { eval($block); $got = 'allowed'; }
  catch (Refused $e) { $got = 'refused'; }
  catch (BadToken $e) { $got = 'bad token'; }
  if ($got === $want) echo "ok - $mode: $name\n";
  else { $failures++; echo "FAIL - $mode: $name (got $got, want $want)\n"; }
}

$evil = array('HTTP_ORIGIN' => 'http://evil.example');
$own = array('HTTP_ORIGIN' => 'http://zm.lan');
$ownGet = array('HTTP_REFERER' => 'http://zm.lan/zm/?view=events');
$ajax = array('HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest');
$delete = array('request' => 'events', 'task' => 'delete', 'eids' => array(1));
$token = array('__csrf_magic' => 'sid:x');
$checked = $mode != 'builtin'; // ZoneMinder's own login needs no check here
$refused = $checked ? 'refused' : 'allowed';

check('a link on another site that deletes events', 'GET', array(), $delete, $refused);
check('the same over https', 'GET', array('HTTP_SEC_FETCH_SITE' => 'cross-site'), $delete, $refused);
check('the same with a view', 'GET', array(), array('view' => 'request') + $delete, $refused);
check('a link on another site that opens a modal', 'GET', array(), array('request' => 'modal'), $refused);
check('our own page', 'GET', $ownGet, $delete, 'allowed');
check('our own page, when a proxy hides the Referer', 'GET', $ajax, $delete, 'allowed');
check('zmNinjaNG on the desktop', 'GET', array('HTTP_USER_AGENT' => 'Mozilla/5.0 (X11) zmNinjaNg/2.11.0 Electron/45'), array('view' => 'request', 'request' => 'stream'), 'allowed');
check('a script', 'GET', array('HTTP_USER_AGENT' => 'curl/8'), $delete, 'allowed');
check('a link on another site to a page', 'GET', array('HTTP_REFERER' => 'http://wiki.example/'), array('view' => 'event', 'eid' => 1), 'allowed');
check('a picture on another site', 'GET', array('HTTP_REFERER' => 'http://wiki.example/'), array('view' => 'image', 'eid' => 1), 'allowed');
check('a link with an action, which only a POST performs', 'GET', array(), array('view' => 'monitor', 'action' => 'save'), 'allowed');

// 1.36 checks the CSRF token of ajax requests too; there these stop at that.
$tokenForAjax = strpos($block, "(!\$request or (\$request == 'modal'))") === false;
$checksAjax = ($tokenForAjax and ZM_ENABLE_CSRF_MAGIC);
check('a form on another site that deletes events', 'POST', $evil, $delete, $checksAjax ? 'bad token' : $refused);
check('our own page posts it', 'POST', $own, $delete + $token, 'allowed');
check('a form on another site that moves a camera', 'POST', $evil, array('request' => 'control'), $refused);

$save = array('view' => 'monitor', 'action' => 'save');
check('a form on another site that saves a monitor', 'POST', $evil, $save, ZM_ENABLE_CSRF_MAGIC ? 'bad token' : $refused);
check('our own form', 'POST', $own, $save + $token, 'allowed');
if (ZM_ENABLE_CSRF_MAGIC) {
  // The token already proves it. Origin and Host differ behind some proxies.
  check('our own form behind a proxy that changes Host', 'POST', array('HTTP_ORIGIN' => 'http://cctv.example.com'), $save + $token, 'allowed');
}
check('an image view with an action, which skips the CSRF check', 'POST', $evil, array('view' => 'image', 'action' => 'save'), $refused);
// A page can name any address for its browser to report to, and that skips the CSRF check.
check('a report another site has sent here', 'POST', $evil + array('CONTENT_TYPE' => 'application/csp-report'), $delete, $refused);
foreach (array('login', 'setup') as $exempt) {
  check("a form on another site that says it is the $exempt form", 'POST', $evil, array('action' => $exempt) + $delete, $checksAjax && $exempt != 'login' ? 'bad token' : $refused);
  check("the same with the login view", 'POST', $evil, array('view' => 'login', 'action' => $exempt) + $delete, $checksAjax && $exempt != 'login' ? 'bad token' : $refused);
}
check('a form on another site that says it is the login form, for a view', 'POST', $evil, array('view' => 'video', 'action' => 'login', 'deleteIndex' => 0), $refused);
check('a form on another site without an action', 'POST', $evil, array('view' => 'video', 'deleteIndex' => 0), ZM_ENABLE_CSRF_MAGIC ? 'bad token' : $refused);
check('the login form', 'POST', array('HTTP_ORIGIN' => 'http://cctv.example.com'), array('view' => 'login', 'action' => 'login'), 'allowed');
if ($mode == 'remote') {
  check('a page on another site with a token', 'GET', array(), $delete + array('token' => 'good'), 'allowed');
} else if ($mode == 'off') {
  check('a token means nothing', 'GET', array(), $delete + array('token' => 'made-up'), 'refused');
  if (empty($GLOBALS['warnings'])) { $failures++; echo "FAIL - $mode: it is logged\n"; }
}
exit($failures ? 1 : 0);
}
