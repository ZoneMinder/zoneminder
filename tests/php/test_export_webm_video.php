<?php
// exportFileList() classifies event recordings by a hardcoded list of video
// extensions. The webm container was missing from both lists, so a Video-only
// export (Images unticked, Misc unticked) left the event's .webm recording in
// $filesLeft and dropped it from the archive.
//
// Run: php tests/php/test_export_webm_video.php [repo root]

namespace ZM {
  function Error($m) {}
  function Warning($m) {}
  function Debug($m) {}
  function Fatal($m) { throw new \Exception("Fatal: $m"); }
  class Event {
    public function Id() { return 5; }
    public function canView() { return true; }
    public function Path() { return $GLOBALS['evdir']; }
    public function Relative_Path() { return 'ev'; }
  }
}

namespace {
  $repo = $argv[1] ?? __DIR__.'/../..';
  $root = sys_get_temp_dir().'/zm_export_webm_'.getmypid();
  $evdir = "$root/ev";
  mkdir($evdir, 0700, true);
  foreach (['5-video.h264.webm', '00001-capture.jpg', 'note.txt'] as $f) {
    file_put_contents("$evdir/$f", 'x');
  }
  set_error_handler(function() { return true; });
  require_once $repo.'/web/skins/classic/includes/export_functions.php';

  $tests = 0;
  $failures = 0;
  function check($label, $cond) {
    global $tests, $failures;
    $tests++;
    if ($cond) { echo "  ok  - $label\n"; } else { $failures++; echo "  NOT OK - $label\n"; }
  }

  $ev = new ZM\Event();
  $list = exportFileList($ev, false, false, false, true, false);
  check('a webm recording is in a Video-only export ('.json_encode($list).')', in_array('5-video.h264.webm', $list, true));
  check('unselected images are still left out ('.json_encode($list).')', !in_array('00001-capture.jpg', $list, true));

  foreach (scandir($evdir) as $e) if ($e[0] != '.') unlink("$evdir/$e");
  rmdir($evdir); rmdir($root);
  echo "\n$tests tests, $failures failures\n";
  exit($failures ? 1 : 0);
}
