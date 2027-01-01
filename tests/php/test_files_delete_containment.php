<?php
// The files delete action decided where it may delete with a prefix test on the path, so
// a System=Edit user could delete in a sibling folder that only starts with the Storage
// path, in the parent through "..", or through a symlink that leaves the Storage area.
// It now compares resolved paths, as the files view does, and takes each files[] entry
// as one file name in that folder. refs GHSA-rvvp-pwwf-5g76
//
// Runs the real web/includes/actions/files.php against a temporary folder tree.
//
// Run as: php tests/php/test_files_delete_containment.php [web root]

namespace ZM {
  class Storage {
    public $p;
    function __construct($p) { $this->p = $p; }
    function Path() { return $this->p; }
    static function find() { return array(new Storage($GLOBALS['store'])); }
  }
  function Error($s) {}
  function Warning($s) {}
  function Debug($s) {}
}

namespace {
  $root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../../web';
  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }
  function canView($r) { return true; }
  function canEdit($r) { return true; }

  // The tree's own detaint functions, so the test follows the code. functions.php can't be
  // included without the rest of the web bootstrap, so the functions are taken from the source.
  $source = file_get_contents($root.'/includes/functions.php');
  foreach (array('detaintPathAllowAbsolute', 'detaintPath') as $fn) {
    if (!preg_match('/^function '.$fn.'\(.*?^}\n/ms', $source, $m)) {
      echo "FAIL - could not find $fn in functions.php\n";
      exit(1);
    }
    eval($m[0]);
  }

  $tmp = sys_get_temp_dir().'/zm_files_del_'.getmypid();
  $store = $tmp.'/events';
  $event = $store.'/1/2026-12-01/11';
  mkdir($event, 0777, true);
  mkdir($tmp.'/events2', 0777, true);
  mkdir($tmp.'/outside', 0777, true);
  file_put_contents($event.'/a.jpg', 'a');
  file_put_contents($event.'/b.jpg', 'b');
  file_put_contents($event.'/keep.jpg', 'k');
  file_put_contents($tmp.'/events2/sibling.jpg', 's');
  file_put_contents($tmp.'/parent.jpg', 'p');
  file_put_contents($tmp.'/outside/o.jpg', 'o');
  file_put_contents($tmp.'/outside/o2.jpg', 'o');
  symlink($tmp.'/outside', $store.'/1/out');

  // One request to the delete action. Gives the error message it left.
  function delete_request($path, $files) {
    global $root, $store;
    $action = 'delete';
    $GLOBALS['error_message'] = '';
    $_REQUEST = array('path' => $path, 'files' => $files);
    include $root.'/includes/actions/files.php';
    return $GLOBALS['error_message'];
  }

  delete_request($tmp.'/events2', array('sibling.jpg'));
  check('a sibling folder that shares the Storage path prefix is refused', file_exists($tmp.'/events2/sibling.jpg'), true);

  delete_request($store.'/..', array('parent.jpg'));
  check('a path that leaves the Storage area with .. is refused', file_exists($tmp.'/parent.jpg'), true);

  delete_request($store.'/1/..', array('2026-12-01'));
  check('.. inside the Storage area resolves and deletes nothing that is not a file', is_dir($store.'/1/2026-12-01'), true);

  delete_request($store.'/1/out', array('o.jpg'));
  check('a symlink out of the Storage area is refused as the path', file_exists($tmp.'/outside/o.jpg'), true);

  $message = delete_request($store.'/1', array('out/o2.jpg'));
  check('a files entry that goes through a symlink is refused', file_exists($tmp.'/outside/o2.jpg'), true);
  check('and it is reported', $message != '', true);

  delete_request($store.'/1/2026-12-01', array('11/keep.jpg'));
  check('a files entry with a folder in it is refused', file_exists($event.'/keep.jpg'), true);

  delete_request($store.'/1/gone', array('a.jpg'));
  check('a path that does not exist deletes nothing', file_exists($event.'/a.jpg'), true);

  $message = delete_request($event, array('a.jpg', 'b.jpg'));
  check('files in an event folder are deleted', file_exists($event.'/a.jpg') or file_exists($event.'/b.jpg'), false);
  check('with no error', $message, '');
  check('a file that was not named is kept', file_exists($event.'/keep.jpg'), true);

  shell_exec('rm -rf '.escapeshellarg($tmp));
  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
