<?php
// Monitor::Source() fills the console's Source column and is what the Source filter
// matches, so it leaves out the credentials in Host and Path.
//
// Monitor.php can't be included without the web bootstrap and a database, so
// the method is taken from the source and run in a stand-in.
//
// Run as: php tests/php/test_monitor_source_credentials.php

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

$source = file_get_contents(__DIR__.'/../../web/includes/Monitor.php');
if (!preg_match('/^  public function Source\(.*?^  }[^\n]*\n/ms', $source, $m)) {
  echo "FAIL - could not find Monitor::Source\n";
  exit(1);
}

define('ZM_WEB_FILTER_SOURCE', $argv[1] ?? 'NoCredentials');

// The real one lives in functions.php; only the scheme, host and path matter here.
function unparse_url($p) {
  return $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '').($p['path'] ?? '');
}

// Source() calls it unqualified, from namespace ZM
require_once __DIR__.'/../../web/includes/log_redact.php';
function removeUrlCredentials($value) { return ZM\removeUrlCredentials($value); }

eval('class SourceHarness { '
  .'public $Id = 7; public $Type = ""; public $Path = null; public $Device = ""; public $Channel = 0; public $Host = ""; public $Port = ""; '
  .$m[0].' }');

function sourceOf($type, $path) {
  $h = new SourceHarness();
  $h->Type = $type;
  $h->Path = $path;
  return $h->Source();
}

if (ZM_WEB_FILTER_SOURCE == 'Hostname') {
  check('Hostname, a URL PHP cannot parse has no credentials', sourceOf('Ffmpeg', 'rtsp://admin:pa#ss@cam/live'), 'rtsp://cam/live');
  exit($failures ? 1 : 0);
}
passthru(PHP_BINARY.' '.escapeshellarg(__FILE__).' Hostname', $status);
if ($status) $failures++;

check('NoCredentials leaves out credentials in the path',
  sourceOf('Ffmpeg', 'rtsp://cam.local/user=admin&password=s3cret&channel=1'), 'rtsp://cam.local/user=&password=&channel=1');
function hostSourceOf($type, $host, $port) {
  $h = new SourceHarness();
  $h->Type = $type;
  $h->Host = $host;
  $h->Port = $port;
  return $h->Source();
}
check('a Remote monitor shows no user:password@', hostSourceOf('Remote', 'admin:s3cret@cam.local', '80'), 'cam.local');
check('a Remote monitor shows no credentials given as parameters', hostSourceOf('Remote', 'cam.local?user=admin&pwd=s3@cret', '8080'), 'cam.local?user=&pwd=:8080');
check('a VNC monitor shows no credentials given as parameters', hostSourceOf('VNC', 'root:pw@vnc.local?password=s3cret', '5900'), 'vnc.local?password=');
check('an Ffmpeg monitor is unchanged', sourceOf('Ffmpeg', 'rtsp://user:pw@cam.local:554/stream?x=1'), 'rtsp://cam.local/stream');

echo "$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
