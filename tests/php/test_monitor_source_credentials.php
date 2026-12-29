<?php
// Monitor::Source() feeds the console Source column and the Source filter, which
// every user with Monitors View has. With ZM_WEB_FILTER_SOURCE at Hostname or
// NoCredentials it must not show the credentials in the Path.
//
// Monitor.php can't be included without the web bootstrap and a database, so the
// method is taken from the source and run in a stand-in.
// Run as: php tests/php/test_monitor_source_credentials.php

$mode = isset($argv[1]) ? $argv[1] : '';
if ($mode == '') {
  $failed = 0;
  foreach (array('Hostname', 'NoCredentials', 'None') as $mode) {
    passthru(PHP_BINARY.' '.escapeshellarg(__FILE__).' '.$mode, $status);
    if ($status) $failed++;
  }
  exit($failed ? 1 : 0);
}

$failures = 0;
function check($name, $got, $want) {
  global $failures, $mode;
  if ($got === $want) echo "ok - $mode, $name\n";
  else { $failures++; echo "FAIL - $mode, $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

require_once __DIR__.'/../../web/includes/log_redact.php';
function removeUrlCredentials($value) { return ZM\removeUrlCredentials($value); }
$functions = file_get_contents(__DIR__.'/../../web/includes/functions.php');
$source = file_get_contents(__DIR__.'/../../web/includes/Monitor.php');
if (!preg_match('/^function unparse_url\(.*?^\}/ms', $functions, $u) or
    !preg_match('/^  public function Source\(.*?^  \}/ms', $source, $m)) {
  echo "FAIL - could not find unparse_url() or Monitor::Source()\n";
  exit(1);
}
eval($u[0]);
define('ZM_WEB_FILTER_SOURCE', $mode);
eval('class SourceHarness {
  public $Id = 7, $Type = "Ffmpeg", $Path, $Device = "", $Channel = 0, $Host = "", $Port = "";
  '.$m[0].' }');

function sourceOf($path) {
  $h = new SourceHarness();
  $h->Path = $path;
  return $h->Source();
}

$plain = 'rtsp://user:pw@cam.local:554/stream?x=1';
$hash = 'rtsp://admin:pa#ss@cam.local/live';
$tail = 'http://cam.local/snap.cgi?user=admin&pwd=a#tail';
$inpath = 'rtsp://cam.local/user=admin&password=s3cret&channel=1';
if ($mode == 'Hostname') {
  foreach (array($plain, $hash, $tail, $inpath) as $path) check($path, sourceOf($path), 'cam.local');
  check('no scheme', sourceOf('admin:s3cret@cam.local/live'), 'cam.local/live');
} else if ($mode == 'NoCredentials') {
  check('user:password@', sourceOf($plain), 'rtsp://cam.local/stream');
  check('a # in the password', sourceOf($hash), 'rtsp://cam.local/live');
  check('a # in a password parameter', sourceOf($tail), 'http://cam.local/snap.cgi');
  check('credentials in the path', sourceOf($inpath), 'rtsp://cam.local/user=&password=&channel=1');
} else {
  check('the Path as stored', sourceOf($plain), $plain);
}
exit($failures ? 1 : 0);
