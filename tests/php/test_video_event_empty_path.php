<?php
// Event::Path() returns '' when the event's path can't be built (no storage path, or a Deep/Medium
// event without a StartDateTime). findVideoEventFile() and view_video.php then looked for the
// recording in the filesystem root: '/'.DefaultVideo, '/'.basename(file) and glob('/7-video.*').
// They must report no video instead, and still find it when the path is there.
//
// Run as: php tests/php/test_video_event_empty_path.php [repo_root]

namespace ZM {
  function Error($s) {}
  function Warning($s) {}
  function Debug($s) {}
}

namespace {
  $root = $argv[1] ?? __DIR__.'/../..';
  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }
  function source_of($file, $re) {
    if (!preg_match($re, file_get_contents($file), $m)) {
      echo "FAIL - block not found in $file\n";
      exit(1);
    }
    return $m[0];
  }

  $dir = sys_get_temp_dir().'/zm_video_empty_path_'.getmypid();
  mkdir($dir, 0700, true);
  register_shutdown_function(function () use ($dir) { array_map('unlink', glob($dir.'/*')); @rmdir($dir); });

  class FakeEvent {
    public $path;
    public $video;
    function __construct($path, $video = '') { $this->path = $path; $this->video = $video; }
    function Path() { return $this->path; }
    function Id() { return 7; }
    function DefaultVideo() { return $this->video; }
    function canView() { return true; }
  }
  function to_string($v) { return (string)$v; }

  // findVideoEventFile() runs in a namespace whose glob()/is_file() record every path asked for.
  $fn = source_of($root.'/web/includes/functions.php', '/^function findVideoEventFile .*?^}/ms');
  eval('namespace Probe; function glob($p) { $GLOBALS["asked"][] = $p; return \glob($p); }
    function is_file($p) { $GLOBALS["asked"][] = $p; return \is_file($p); }
    '.$fn);
  function root_lookups() {
    return array_values(array_filter($GLOBALS['asked'], function ($p) { return $p !== '' && dirname($p) === '/'; }));
  }

  foreach (array('' => 'no DefaultVideo', '7-video.h264.mp4' => 'DefaultVideo set') as $video => $label) {
    $GLOBALS['asked'] = array();
    check("findVideoEventFile, empty path, $label: no video", \Probe\findVideoEventFile(new FakeEvent('', $video)), '');
    check("findVideoEventFile, empty path, $label: nothing looked up in /", root_lookups(), array());
  }
  file_put_contents($dir.'/7-video.h264.mp4', 'x');
  check('findVideoEventFile still finds the recording', \Probe\findVideoEventFile(new FakeEvent($dir)), $dir.'/7-video.h264.mp4');
  check('findVideoEventFile still finds DefaultVideo', \Probe\findVideoEventFile(new FakeEvent($dir, '7-video.h264.mp4')), $dir.'/7-video.h264.mp4');

  // view_video.php: from the event load to the end of the mp4 fallback.
  // Starts inside the `if ($event_id !== null) {` block, so it is reopened with `if (true) {`.
  $block = 'if (true) {'.source_of($root.'/web/views/view_video.php', '/^  if \(!\$Event->canView\(\)\) \{.*?^if \(\$Event && !\$errorText\) \{.*?^\}/ms');
  $block = str_replace('ZM\\', '\\ZM\\', $block);
  eval('namespace ProbeView; function glob($p) { $GLOBALS["asked"][] = $p; return \glob($p); }
    function header($h) { $GLOBALS["headers"][] = $h; }
    class StopRequest extends \Exception {}
    function view($Event, $request, $mode) {
      $_REQUEST = $request; $errorText = false; $path = "";
      $GLOBALS["asked"] = array(); $GLOBALS["headers"] = array();
      try {
        '.str_replace('die();', 'throw new StopRequest();', $block).'
      } catch (StopRequest $e) {
        return "stopped";
      }
      return $errorText ? "error" : $path;
    }');
  foreach (array(
    'no file' => array(array(), ''),
    'file=passwd' => array(array('file' => 'passwd'), ''),
    'mode=mp4' => array(array(), 'mp4'),
  ) as $label => list($request, $mode)) {
    $got = \ProbeView\view(new FakeEvent('', 'index.mp4'), $request, $mode);
    check("view_video, empty path, $label: refused", $got === 'stopped' || $got === 'error' || $got === '', true);
    check("view_video, empty path, $label: no path in /", ($got !== '' && dirname($got) === '/') || root_lookups(), false);
  }
  check('view_video still serves from the event path', \ProbeView\view(new FakeEvent($dir, '7-video.h264.mp4'), array(), ''), $dir.'/7-video.h264.mp4');

  exit($failures ? 1 : 0);
}
