<?php
// Test: the per-monitor Verify TLS setting (Monitors.VerifyTLS) for the web UI's
// own requests to cameras.
//
// The image proxy (view=image&proxy=, the Add Monitors thumbnails) never checked
// a camera's certificate, and the network probe's curl() retried any certificate
// failure without the check. Cameras usually ship self-signed certificates, so
// that stays the default. A monitor with VerifyTLS on gets its certificate
// checked, and a failure is not retried without it.
//
// curl() is taken from monitor_probe.php and run against stubbed curl_*
// functions: the source is evaluated in a namespace, where unqualified calls
// resolve to the stubs first. image.php and the rest of the wiring can't be
// loaded without the web bootstrap, so they are checked in the source.
//
// Run as: php tests/php/test_camera_tls_verify.php

namespace CurlStub\ZM {
  require_once __DIR__.'/../../web/includes/log_redact.php';
  function urlForLog($url) { return \ZM\urlForLog($url); }
  function Warning($m) { $GLOBALS['stub']['warnings'][] = $m; }
  function Debug($m) {}
  function Error($m) { $GLOBALS['stub']['errors'][] = $m; }
}

namespace CurlStub {
  const CURLOPT_FOLLOWLOCATION = 52;
  const CURLOPT_HTTPAUTH = 107;
  const CURLAUTH_DIGEST = 2;
  const CURLOPT_USERPWD = 10005;
  const CURLOPT_URL = 10002;
  const CURLOPT_RETURNTRANSFER = 19913;
  const CURLOPT_SSL_VERIFYPEER = 64;
  const CURLOPT_SSL_VERIFYHOST = 81;
  const CURLOPT_HEADER = 42;
  const CURLOPT_COOKIESESSION = 96;
  const CURLOPT_CONNECTTIMEOUT = 78;
  const CURLOPT_TIMEOUT = 13;
  const CURLINFO_HEADER_SIZE = 2097163;
  const CURLE_SSL_CACERT = 60;
  const CURLE_SSL_PEER_CERTIFICATE = 51;
  const CURLE_SSL_CACERT_BADFILE = 77;
  const CURLE_SSL_CERTPROBLEM = 58;

  function function_exists($name) { return $name == 'curl_version' ? true : \function_exists($name); }
  // Each handle records its options; curl_exec() answers from the script:
  // true = the camera answers, 'ssl' = certificate verify failure, unless the
  // handle has VERIFYPEER false, which always gets the answer.
  function curl_init() {
    $GLOBALS['stub']['handles'][] = array();
    return count($GLOBALS['stub']['handles']) - 1;
  }
  function curl_setopt($ch, $opt, $value) { $GLOBALS['stub']['handles'][$ch][$opt] = $value; }
  function curl_exec($ch) {
    $h = $GLOBALS['stub']['handles'][$ch];
    $GLOBALS['stub']['errno'] = 0;
    if ($GLOBALS['stub']['camera'] == 'self-signed' and $h[CURLOPT_SSL_VERIFYPEER] !== false) {
      $GLOBALS['stub']['errno'] = CURLE_SSL_CACERT;
      return false;
    }
    return "HTTP/1.1 200 OK\r\n\r\nbody";
  }
  function curl_error($ch) { return $GLOBALS['stub']['errno'] ? 'SSL certificate problem: self-signed certificate' : ''; }
  function curl_errno($ch) { return $GLOBALS['stub']['errno']; }
  function curl_getinfo($ch, $opt = null) { return $opt === CURLINFO_HEADER_SIZE ? strlen("HTTP/1.1 200 OK\r\n\r\n") : array(); }
  function curl_close($ch) {}
}

namespace {

$failures = 0;
$passes = 0;

function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

$root = __DIR__.'/../..';
$probe = file_get_contents($root.'/web/includes/monitor_probe.php');
if (!preg_match('/^function curl\(.*?^}\n/ms', $probe, $m)) {
  echo "FAIL - could not find curl() in monitor_probe.php\n";
  exit(1);
}
eval('namespace CurlStub; '.$m[0]);

// Runs curl() against a camera; returns [body, VERIFYPEER of each handle, warnings].
function probe_camera($camera, $verify_tls = null) {
  $GLOBALS['stub'] = array('camera'=>$camera, 'handles'=>array(), 'warnings'=>array(), 'errors'=>array(), 'errno'=>0);
  $url = 'https://cam.example:8443/info';
  $body = ($verify_tls === null) ? \CurlStub\curl('GET', $url, 'u', 'p') : \CurlStub\curl('GET', $url, 'u', 'p', $verify_tls);
  $peers = array();
  foreach ($GLOBALS['stub']['handles'] as $h) $peers[] = $h[\CurlStub\CURLOPT_SSL_VERIFYPEER];
  return array($body, $peers, $GLOBALS['stub']['warnings']);
}

echo "probe curl(), Verify TLS off (default): as before\n";
list($body, $peers, $warnings) = probe_camera('self-signed');
check('no argument: self-signed camera answers after a retry without the check', $body, 'body');
check('no argument: checked first, then retried unchecked', $peers, array(true, false));
list($body, $peers) = probe_camera('self-signed', false);
check('off: self-signed camera answers', $body, 'body');
check('off: checked first, then retried unchecked', $peers, array(true, false));
list($body, $peers) = probe_camera('trusted', false);
check('off: trusted camera answers on the first try', array($body, $peers), array('body', array(true)));

echo "\nprobe curl(), Verify TLS on\n";
list($body, $peers, $warnings) = probe_camera('self-signed', true);
check('on: self-signed camera gives nothing', $body, '');
check('on: no retry without the check', $peers, array(true));
check('on: one warning naming the host and the setting', count($warnings) == 1 and
  strpos($warnings[0], 'cam.example') !== false and strpos($warnings[0], 'Verify TLS') !== false, true);
check('on: the warning has no credentials', strpos(implode(' ', $warnings), 'u:p') === false, true);
list($body, $peers) = probe_camera('trusted', true);
check('on: trusted camera answers, checked', array($body, $peers), array('body', array(true)));

echo "\nprobe plumbing\n";
check('probeNetwork reads VerifyTLS of the monitor at that address (both scans)',
  substr_count($probe, '$verify_tls = (isset($monitors[$ip]) and $monitors[$ip]->VerifyTLS());'), 2);
check('every probe call passes it', array(substr_count($probe, "call_user_func('probe'"),
  preg_match_all("/call_user_func\('probe'[^\n]*, \\\$verify_tls\);/", $probe)), array(4, 4));
check('every curl() call passes it', array(substr_count($probe, "curl('GET'"),
  preg_match_all("/curl\('GET', [^\n]*, \\\$verify_tls\);/", $probe)), array(3, 3));
check('one place turns verification off', substr_count($probe, 'CURLOPT_SSL_VERIFYPEER, false'), 1);

echo "\nimage proxy\n";
$image = file_get_contents($root.'/web/views/image.php');
check('no hard-coded verify_peer false', (bool)preg_match('/verify_peer(_name)?"\s*=>\s*false/', $image), false);
check('off unless a monitor says otherwise', strpos($image, '$verify_tls = false;') !== false, true);
check('read from the monitor named by mid, if the user can see it',
  (bool)preg_match('/if \(\$verify_monitor and \$verify_monitor->canView\(\)\) \{\s*\$verify_tls = \(bool\)\$verify_monitor->VerifyTLS\(\);/', $image), true);
check('verify_peer and verify_peer_name follow it',
  (bool)preg_match('/"verify_peer"=>\$verify_tls,\s*"verify_peer_name"=>\$verify_tls,/', $image), true);
$js = file_get_contents($root.'/web/skins/classic/views/js/add_monitors.js');
check('add_monitors passes mid for a camera that has a monitor',
  strpos($js, "if (stream.Monitor && stream.Monitor.Id) src += '&mid='+encodeURIComponent(stream.Monitor.Id);") !== false, true);

echo "\nsetting\n";
$def = "`VerifyTLS` tinyint(1) unsigned NOT NULL default '0'";
check('zm_create.sql.in: column, default 0', strpos(file_get_contents($root.'/db/zm_create.sql.in'), $def) !== false, true);
$updates = glob($root.'/db/zm_update-*.sql');
usort($updates, function($a, $b) {
  $v = function($f) { return preg_replace('/^.*zm_update-(.*)\.sql$/', '$1', $f); };
  return version_compare($v($a), $v($b));
});
$latest = end($updates);
check('newest update script adds the same column', strpos(file_get_contents($latest), 'ADD COLUMN '.$def) !== false, true);
check('update script matches version.txt', basename($latest), 'zm_update-'.trim(file_get_contents($root.'/version.txt')).'.sql');
check('Monitor object default 0', strpos(file_get_contents($root.'/web/includes/Monitor.php'),
  "'VerifyTLS' => array('type'=>'boolean', 'default'=>0),") !== false, true);
$functions = file_get_contents($root.'/web/includes/functions.php');
check('an unticked checkbox saves 0', (bool)preg_match('/^function monitorFormUncheckedDefaults\(.*?^}\n/ms', $functions, $m) and
  strpos($m[0], "'VerifyTLS' => 0") !== false, true);
check('monitor view has the checkbox', strpos(file_get_contents($root.'/web/skins/classic/views/monitor.php'),
  'name="newMonitor[VerifyTLS]"') !== false, true);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
}
