<?php
// The video view deletes a recording for a GET, which gets no CSRF check. With
// authentication off a link on any web page could do that in the browser of somebody on
// the network. Runs the real lines of views/video.php against a file.
// Run as: php tests/php/test_video_delete_own_request.php

namespace ZM { function Debug($s) {} function Warning($s) {} }

namespace {
define('ZM_OPT_USE_AUTH', 0);
define('ZM_AUTH_TYPE', 'builtin');
require_once __DIR__.'/../../web/includes/Network.php';
function validCardinal($v) { return (int)$v; }
function validInt($v) { return (int)$v; }

$code = file_get_contents(__DIR__.'/../../web/skins/classic/views/video.php');
$start = strpos($code, "if (isset(\$_REQUEST['deleteIndex'])");
$end = strpos($code, "} else if (isset(\$_REQUEST['downloadIndex']))");
if ($start === false or $end === false) { echo "FAIL - can't find the delete in video.php\n"; exit(1); }
$block = substr($code, $start, $end - $start).'}';

$failures = 0;
function check($name, $headers, $want) {
  global $block, $failures;
  $file = tempnam(sys_get_temp_dir(), 'zmvideo');
  $videoFiles = array($file);
  $canDeleteVideo = function($file) { return true; };
  $_SERVER = $headers + array('REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'zm.lan', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11)');
  $_REQUEST = array('view' => 'video', 'eid' => 1, 'deleteIndex' => 0);
  eval($block);
  clearstatcache();
  $got = file_exists($file) ? 'kept' : 'deleted';
  if ($got == 'kept') unlink($file);
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got $got, want $want)\n"; }
}
check('a link on another site', array('HTTP_REFERER' => 'http://evil.example/'), 'kept');
check('a link that says nothing about its page', array(), 'kept');
check('the link on our own page', array('HTTP_REFERER' => 'http://zm.lan/zm/?view=video&eid=1'), 'deleted');
exit($failures ? 1 : 0);
}
