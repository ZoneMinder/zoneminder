<?php
// exportFileList() only logged a failed write of zmEventDetail/Frames/Images.html and left the page
// out of its list, so exportEvents() still handed back a download without the pages that were
// ticked. A page that cannot be written now fails the list, and so the export.
//
// Run: php tests/php/test_export_page_write_failure.php [repo root]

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
  $root = sys_get_temp_dir().'/zm_page_write_'.getmypid();
  $evdir = "$root/ev";
  mkdir($evdir, 0700, true);
  file_put_contents("$evdir/note.txt", 'x');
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
  chmod($evdir, 0500);
  if (is_writable($evdir)) {
    echo "  skip - the directory stays writable for this user (root?)\n";
  } else {
    check('Detail page that cannot be written fails the list', exportFileList($ev, true, false, false, false, false) === false);
    check('Frames page that cannot be written fails the list', exportFileList($ev, false, true, false, false, false) === false);
    check('Images page that cannot be written fails the list', exportFileList($ev, false, false, true, false, false) === false);
    $list = exportFileList($ev, false, false, false, false, true);
    check('a list that needs no page still works ('.json_encode($list).')', $list === ['note.txt']);
  }
  chmod($evdir, 0700);

  foreach (scandir($evdir) as $e) if ($e[0] != '.') unlink("$evdir/$e");
  rmdir($evdir); rmdir($root);
  echo "\n$tests tests, $failures failures\n";
  exit($failures ? 1 : 0);
}
