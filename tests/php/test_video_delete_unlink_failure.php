<?php
// views/video.php removed a generated video from the list even when unlink() failed,
// so the page looked as if the file had been deleted. A failed delete must keep the
// file in the list and report a warning instead.
//
// Run as: php tests/php/test_video_delete_unlink_failure.php [repo-root]

namespace ZM {
  function Warning($s) { $GLOBALS['warnings'][] = $s; }
  function Debug($s) {}
  class Event {
    function __construct($id) {}
    function MonitorId() { return 1; }
    function Monitor() { return new Monitor(); }
    function Path() { return $GLOBALS['dir']; }
    function Id() { return 7; }
    function Width() { return 640; }
    function Height() { return 480; }
    function DefaultVideo() { return ''; }
    function canView($u=null) { return true; }
  }
  class Monitor {
    function DefaultRate() { return 100; }
    function DefaultScale() { return 100; }
  }
}

namespace {
  $root = isset($argv[1]) ? $argv[1] : dirname(__DIR__, 2);
  $dir = sys_get_temp_dir().'/zm_video_unlink_'.getmypid();
  mkdir($dir, 0700, true);
  file_put_contents($dir.'/7-video.mp4', 'x');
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

  set_error_handler(function ($no, $str) { $GLOBALS['phpWarnings'][] = $str; return true; });
  register_shutdown_function(function () {
    global $dir, $stubdir;
    @chmod($dir, 0700);
    @unlink($dir.'/7-video.mp4'); @rmdir($dir);
    @unlink($stubdir.'/includes/Event.php'); @rmdir($stubdir.'/includes'); @rmdir($stubdir);
  });

  $failures = 0;
  function check($n, $got, $want) {
    global $failures;
    if ($got === $want) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  function view($req) {
    global $root, $rates, $scales, $skin, $lastOutput;
    $GLOBALS['warnings'] = array(); $GLOBALS['phpWarnings'] = array();
    $_REQUEST = array_merge(array('eid' => '7'), $req);
    $_POST = $req;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $view = 'video';
    ob_start();
    try {
      include $root.'/web/skins/classic/views/video.php';
    } catch (Throwable $e) {
      ob_end_clean();
      return 'threw: '.$e->getMessage();
    }
    $lastOutput = ob_get_clean();
    return 'ok';
  }

  global $lastOutput;
  $lastOutput = '';

  chmod($dir, 0500);
  check('a failed delete does not throw',
    view(array('deleteIndex' => '0', 'deleteName' => '7-video.mp4')), 'ok');
  check('the video file is still there', file_exists($dir.'/7-video.mp4'), true);
  check('the page still lists the file', strpos($lastOutput, '7-video.mp4') !== false, true);
  check('the failed delete is reported', count($GLOBALS['warnings']) > 0, true);

  chmod($dir, 0700);
  check('a removable video does not throw',
    view(array('deleteIndex' => '0', 'deleteName' => '7-video.mp4')), 'ok');
  check('the video file is removed', file_exists($dir.'/7-video.mp4'), false);
  check('the page no longer lists the file', strpos($lastOutput, '7-video.mp4'), false);
  check('no warning for a removed file', count($GLOBALS['warnings']), 0);

  exit($failures ? 1 : 0);
}
