<?php
// views/video.php and views/view_video.php must find an event recording in any container a
// monitor can record (mp4, mkv, webm), not only the formats in ZM_FFMPEG_FORMATS or mp4.
//
// Run as: php tests/php/test_video_recording_containers.php

namespace ZM {
  function Warning($s) { $GLOBALS['warnings'][] = $s; }
  function Debug($s) {}
  class Event {
    function __construct($id) {}
    function MonitorId() { return 1; }
    function Monitor() { return new Monitor(); }
    function canView($u = null) { return true; }
    function Path() { return $GLOBALS['dir']; }
    function Id() { return 7; }
    function Width() { return 640; }
    function Height() { return 480; }
    function DefaultVideo() { return ''; }
  }
  class Monitor {
    function DefaultRate() { return 100; }
    function DefaultScale() { return 100; }
  }
}

namespace {
  $dir = sys_get_temp_dir().'/zm_video_containers_'.getmypid();
  mkdir($dir, 0700, true);
  $stubdir = $dir.'_stubs';
  mkdir($stubdir.'/includes', 0700, true);
  file_put_contents($stubdir.'/includes/Event.php', "<?php\n");
  set_include_path($stubdir.PATH_SEPARATOR.get_include_path());

  define('ZM_FFMPEG_FORMATS', 'mp4*');
  define('ZM_WEB_DEFAULT_RATE', 100);
  define('ZM_WEB_DEFAULT_SCALE', 100);
  define('RATE_BASE', 100);
  define('SCALE_BASE', 100);
  $rates = array(); $scales = array(); $skin = 'classic';
  function canView($a, $m = false) { return true; }
  function canEdit($a) { return true; }
  function validInt($v) { return is_scalar($v) ? (int)$v : ''; }
  function validCardinal($v) { return is_scalar($v) ? (int)$v : ''; }
  function reScale($a, $b, $c) { return $a; }
  function translate($s) { return $s; }
  function xhtmlHeaders() {}
  function xhtmlFooter() {}
  function getBodyTopHTML() {}
  function getNavBarHTML() {}
  function buildSelect() {}
  function human_filesize($n) { return $n; }
  function outputVideoStream($id, $src, $w, $h) { $GLOBALS['size'] = "{$w}x{$h}"; }

  set_error_handler(function ($no, $str) { throw new ErrorException($str); });
  register_shutdown_function(function () {
    global $dir, $stubdir, $failures;
    array_map('unlink', glob($dir.'/*')); @rmdir($dir);
    @unlink($stubdir.'/includes/Event.php'); @rmdir($stubdir.'/includes'); @rmdir($stubdir);
  });

  $failures = 0;
  function check($n, $got, $want) {
    global $failures;
    if ($got === $want) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n (got ".var_export($got, true).")\n"; }
  }
  function view($req) {
    $GLOBALS['warnings'] = array(); $GLOBALS['size'] = null;
    $_REQUEST = array_merge(array('eid' => '7'), $req);
    $view = 'video'; $rates = array(); $scales = array(); $skin = 'classic';
    ob_start();
    try {
      include __DIR__.'/../../web/skins/classic/views/video.php';
    } catch (Throwable $e) {
      ob_end_clean();
      $GLOBALS['dlResult'] = 'threw: '.$e->getMessage();
      return 'threw: '.$e->getMessage();
    }
    $GLOBALS['html'] = ob_get_clean();
    return 'ok';
  }

  // video.php lists the recording
  foreach (array('7-video.h264.mp4', '7-video.h264.mkv', '7-video.av1.webm', 'incomplete.h264.mkv') as $name) {
    file_put_contents($dir.'/'.$name, 'x');
    check("video page lists $name", view(array()).' '.(strpos($html, '>'.$name.'</a>') !== false ? 'listed' : 'missing'), 'ok listed');
    unlink($dir.'/'.$name);
  }
  file_put_contents($dir.'/notes.mkv.txt', 'x');
  check('video page still skips other files', view(array()).' '.(strpos($html, 'notes.mkv.txt') !== false ? 'listed' : 'missing'), 'ok missing');
  unlink($dir.'/notes.mkv.txt');

  // view_video.php falls back to the recording when DefaultVideo names a missing file
  $src = file_get_contents(__DIR__.'/../../web/views/view_video.php');
  if (!preg_match('/^if \(\$Event && !\$errorText\) \{.*?^\}/ms', $src, $m)) {
    echo "FAIL - fallback block not found\n";
    exit(1);
  }
  class FakeEvent {
    function Path() { return $GLOBALS['dir']; }
    function Id() { return 7; }
    function DefaultVideo() { return 'gone.mp4'; }
  }
  function fallback($code) {
    $Event = new FakeEvent(); $errorText = false; $mode = ''; $path = $GLOBALS['dir'].'/gone.mp4';
    eval($code);
    return basename($path);
  }
  foreach (array('7-video.h264.mp4', '7-video.h264.mkv', '7-video.av1.webm', 'incomplete.h264.mkv', 'incomplete.av1.webm') as $name) {
    file_put_contents($dir.'/'.$name, 'x');
    check("view_video falls back to $name", fallback($m[0]), $name);
    unlink($dir.'/'.$name);
  }
  // a finished recording wins over a leftover incomplete one
  file_put_contents($dir.'/7-video.h264.mkv', 'x');
  file_put_contents($dir.'/incomplete.h264.mp4', 'x');
  check('finished recording is preferred', fallback($m[0]), '7-video.h264.mkv');
  exit($failures ? 1 : 0);
}
