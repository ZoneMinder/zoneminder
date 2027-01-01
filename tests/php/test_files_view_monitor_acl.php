<?php
// The files view served any file below any Storage path to a user with only Events=View,
// including events of monitors the user may not view and the Storage root listing.
// Without System=View it now serves only paths inside an event folder of a viewable monitor.
//
// Run as: php tests/php/test_files_view_monitor_acl.php [web root]
// Each case runs in a child process because the view declares functions.

namespace ZM {
  class Storage {
    public $p;
    function __construct($p) { $this->p = $p; }
    function Path() { return $this->p; }
    static function find() { return array(new Storage($GLOBALS['store'])); }
  }
  class Monitor {
    public $id;
    function __construct($id) { $this->id = $id; }
    static function find_one($f) { return new Monitor($f['Id']); }
    function canView() { return $this->id == 1; }
  }
  function Error($s) {}
  function Warning($s) {}
}

namespace {
  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web';
  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }
  class Stop extends Exception {}
  $GLOBALS['system'] = false;
  function canView($r) { return $r == 'System' ? $GLOBALS['system'] : true; }
  // The tree's own detaintPathAllowAbsolute(), so the test follows the code. functions.php
  // can't be included without the rest of the web bootstrap, so the function is taken from the source.
  $source = file_get_contents($root.'/includes/functions.php');
  if (!preg_match('/^function detaintPathAllowAbsolute\(.*?^}\n/ms', $source, $m)) {
    echo "FAIL - could not find detaintPathAllowAbsolute in functions.php\n";
    exit(1);
  }
  eval($m[0]);
  function array_to_hash_by_key($k, $a) { return array(); }
  function output_file($p) { $GLOBALS['served'][] = $p; return true; }
  function translate($s) { return $s; }
  function xhtmlHeaders() { throw new Stop(); }

  if (isset($argv[2])) {
    $store = $argv[3];
    $path = $argv[2];
    $system = isset($argv[4]);
    $served = array(); $view = 'files';
    $_REQUEST = array('path' => ($path === 'ARRAY') ? array($store.'/2/e/b.jpg') : $path);
    $GLOBALS['system'] = $system;
    try { include $root.'/skins/classic/views/files.php'; echo "RESULT ".($view == 'error' ? 'denied' : ($served ? 'served' : 'none'))."\n"; }
    // The page is reached for a listing and for the "Path is not valid" message; tell them apart.
    catch (Stop $e) { echo "RESULT ".(empty($is_ok_path) ? 'invalid' : 'page')."\n"; }
    exit(0);
  }

  $store = sys_get_temp_dir().'/zm_files_acl_'.getmypid();
  mkdir("$store/1/e", 0777, true);
  mkdir("$store/2/e", 0777, true);
  file_put_contents("$store/1/e/a.jpg", 'a');
  file_put_contents("$store/2/e/b.jpg", 'b');
  file_put_contents("$store/secret.txt", 's');
  // A folder that only shares the Storage path as a prefix, and links that leave
  // the viewable monitor's folder.
  mkdir("{$store}2/1/e", 0777, true);
  file_put_contents("{$store}2/1/e/c.jpg", 'c');
  symlink("$store/2", "$store/1/link2");
  symlink("{$store}2", "$store/1/out");

  function run($root, $path, $system = false) {
    global $store;
    $out = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($root).' '
      .escapeshellarg($path).' '.escapeshellarg($store).($system ? ' system' : '').' 2>/dev/null');
    return preg_match('/^RESULT (.*)$/m', (string)$out, $m) ? $m[1] : 'no result';
  }
  check('file of a viewable monitor is served', run($root, "$store/1/e/a.jpg"), 'served');
  check('file of a denied monitor is refused', run($root, "$store/2/e/b.jpg"), 'denied');
  check('file in the Storage root is refused', run($root, "$store/secret.txt"), 'denied');
  check('Storage root listing is refused', run($root, $store), 'denied');
  check('a denied monitor folder listing is refused', run($root, "$store/2/e"), 'denied');
  check('folder of a viewable monitor lists', run($root, "$store/1/e"), 'page');
  check('a final dot segment inside a viewable monitor folder lists', run($root, "$store/1/."), 'page');
  check('a final dot dot after a viewable monitor folder (the Storage root) is refused', run($root, "$store/1/.."), 'denied');
  check('dot then dot dot after a viewable monitor folder is refused', run($root, "$store/1/./.."), 'denied');
  check('a dot segment before a denied monitor folder is refused', run($root, "$store/./2/e/b.jpg"), 'denied');
  check('a trailing slash and dot on the Storage root is refused', run($root, "$store/."), 'denied');
  check('System view may read other monitors', run($root, "$store/2/e/b.jpg", true), 'served');
  check('a sibling folder that shares the Storage path prefix is refused', run($root, "{$store}2/1/e/c.jpg"), 'invalid');
  check('a sibling folder is not listed either', run($root, "{$store}2/1/e"), 'invalid');
  check('System view is refused the sibling folder too', run($root, "{$store}2/1/e/c.jpg", true), 'invalid');
  check('a symlink from a viewable monitor into a denied monitor is refused', run($root, "$store/1/link2/e/b.jpg"), 'denied');
  check('a symlink from a viewable monitor out of the Storage area is refused', run($root, "$store/1/out/1/e/c.jpg"), 'invalid');
  check('path[]=x shows the first Storage area, which is refused, and does not stop with an error', run($root, 'ARRAY'), 'denied');
  check('System view is refused a symlink out of the Storage area', run($root, "$store/1/out/1/e/c.jpg", true), 'invalid');

  shell_exec('rm -rf '.escapeshellarg($store).' '.escapeshellarg($store.'2'));
  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
