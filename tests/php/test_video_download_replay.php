<?php
// views/video.php: a download or play link names a video only by its position in the video list
// (downloadIndex, showIndex), so after a video is made or removed the same link reaches another
// file. The links also carry downloadName and showName; a link whose name is not the file at
// that position must not serve or play a different file.
//
// Run as: php tests/php/test_video_download_replay.php [repo-root]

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
    function canView($u = null) { return true; }
  }
  class Monitor {
    function DefaultRate() { return 100; }
    function DefaultScale() { return 100; }
  }
}

namespace {
  $child = isset($argv[1]) && $argv[1] === 'child';
  $root = $child ? $argv[2] : (isset($argv[1]) ? $argv[1] : dirname(__DIR__, 2));
  $names = array('a-video.mp4', 'b-video.mp4', 'c-video.mp4', 'd-video.mp4');
  $dir = $child ? $argv[3] : sys_get_temp_dir().'/zm_video_download_'.getmypid();
  $stubdir = $dir.'_stubs';
  if (!$child) {
    mkdir($dir, 0700, true);
    // Each file holds its own name, so what a download sends says which file it was.
    foreach ($names as $f) file_put_contents($dir.'/'.$f, $f);
    mkdir($stubdir.'/includes', 0700, true);
    file_put_contents($stubdir.'/includes/Event.php', "<?php\n");
  }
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
  function outputVideoStream($id, $src, $w, $h) { $GLOBALS['played'] = $src; }

  if ($child) {
    // The download ends in exit, so each one runs in its own process; stdout is the file sent.
    $_REQUEST = array('eid' => '7', 'downloadIndex' => $argv[4]);
    if ($argv[5] === 'array') $_REQUEST['downloadName'] = array('x');
    else if ($argv[5] !== '') $_REQUEST['downloadName'] = $argv[5];
    $view = 'video';
    include $root.'/web/skins/classic/views/video.php';
    exit(0);
  }

  set_error_handler(function ($no, $str) { throw new ErrorException($str); });
  register_shutdown_function(function () {
    global $dir, $stubdir, $names;
    foreach ($names as $f) if (file_exists($dir.'/'.$f)) unlink($dir.'/'.$f);
    rmdir($dir);
    unlink($stubdir.'/includes/Event.php'); rmdir($stubdir.'/includes'); rmdir($stubdir);
  });

  $failures = 0;
  function check($n, $got, $want) {
    global $failures;
    if ($got === $want) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n (got ".var_export($got, true).")\n"; }
  }

  // The view numbers the mp4 files in readdir order.
  function listing($dir) {
    $out = array();
    if (!($h = opendir($dir))) return $out;
    while (($file = readdir($h)) !== false) {
      if (is_file($dir.'/'.$file) && preg_match('/\.(?:mp4)$/', $file)) $out[] = $file;
    }
    closedir($h);
    return $out;
  }

  function download($index, $name) {
    global $root, $dir, $argv;
    $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' child '.escapeshellarg($root).' '
      .escapeshellarg($dir).' '.escapeshellarg((string)$index).' '.escapeshellarg($name).' 2>/dev/null';
    return (string)shell_exec($cmd);
  }

  function view($req) {
    global $root;
    $GLOBALS['warnings'] = array(); $GLOBALS['played'] = null;
    $_REQUEST = array_merge(array('eid' => '7'), $req);
    $view = 'video'; $rates = array(); $scales = array(); $skin = 'classic';
    ob_start();
    try {
      include $root.'/web/skins/classic/views/video.php';
    } catch (Throwable $e) {
      ob_end_clean();
      return 'threw: '.$e->getMessage();
    }
    $GLOBALS['html'] = ob_get_clean();
    return 'ok';
  }

  $order = listing($dir);
  check('the four videos are listed', count($order), 4);
  $target = $order[1];

  // The links drawn for the list name the file.
  check('list renders', view(array()), 'ok');
  check('Download link carries the file name',
    strpos($html, 'downloadIndex=1&downloadName='.urlencode($target)) !== false, true);
  check('play link carries the file name',
    strpos($html, 'showName='.urlencode($target).'&showIndex=1"') !== false, true);

  // A link with the right name and position serves that file.
  check('download with its name sends the file', download(1, $target), $target);
  // A link without a name (an old bookmark) still serves what is at that position.
  check('download without a name still works', download(1, ''), $target);
  check('download with a name list is refused', download(1, 'array'), '');

  // Remove the file listed first. The link drawn for $target now has another file at its position.
  unlink($dir.'/'.$order[0]);
  $after = listing($dir);
  check('the file at the old position changed', $after[1] !== $target, true);
  check('replayed download does not send another file', download(1, $target), '');
  check('download by the new position and its own name works', download(1, $after[1]), $after[1]);

  check('replayed play link does not throw', view(array('showIndex' => '1', 'showName' => $target)), 'ok');
  check('replayed play link plays nothing', $played, null);
  check('play link with its own name plays it', view(array('showIndex' => '1', 'showName' => $after[1])).' '
    .(strpos((string)$played, 'file='.urlencode($after[1])) !== false ? 'played' : 'not played'), 'ok played');
  check('play link without a name still plays', view(array('showIndex' => '1')).' '
    .(strpos((string)$played, 'file='.urlencode($after[1])) !== false ? 'played' : 'not played'), 'ok played');

  exit($failures ? 1 : 0);
}
