<?php
// GET /storage.json lists every storage area in the shared database, but
// DiskTotalSpace and DiskUsedSpace come from the web server's own filesystem.
// For a storage area owned by another server those figures are 0, or another
// server's numbers when both use the same default path, so they must not be
// measured here and must come back null. Local and unassigned areas keep them.
//
// Cake's App and the Storage class are stubbed; index() is read from the
// controller source and eval'd so this runs from a checkout:
// php tests/php/test_api_storage_other_server_diskspace.php [root]

namespace ZM {
  class Storage {
    private $row;
    public function __construct($row) { $this->row = $row; }
    public function ServerId() { return $this->row['ServerId']; }
    public function disk_total_space() {
      $GLOBALS['disk_calls'][] = $this->row['Id'].':total';
      return $this->row['Id'] * 1000;
    }
    public function disk_used_space() {
      $GLOBALS['disk_calls'][] = $this->row['Id'].':used';
      return $this->row['Id'] * 100;
    }
  }
}

namespace {
  define('ZM_SERVER_ID', 2);

  class App {
    public static function uses($class, $package) {}
  }
  class Component {}

  $failures = 0;
  $passes = 0;
  function check($name, $got, $expected) {
    global $failures, $passes;
    if ($got === $expected) {
      $passes++;
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "not ok - $name (got ".var_export($got, true)." expected ".var_export($expected, true).")\n";
    }
  }

  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
  $file = $root.'/web/api/app/Controller/StorageController.php';
  if (!is_file($file)) { echo "FAIL - controller not found at $file\n"; exit(1); }

  $source = file_get_contents($file);
  $start = strpos($source, 'public function index(');
  if ($start === false) { echo "FAIL - index() not found\n"; exit(1); }
  $open = strpos($source, '{', $start);
  $depth = 0;
  for ($i = $open; $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  $index = substr($source, $start, $i - $start + 1);
  // __DIR__ in eval'd code is not the controller directory.
  $index = preg_replace('/^[ \t]*require_once[^\n]*\n/m', '', $index);
  check('index() Storage require is removed for the test', strpos($index, 'includes/Storage.php'), false);

  class FakeRequest {
    public $params;
    function __construct() { $this->params = array('named' => array()); }
  }

  class FakeStorageModel {
    public $recursive = 0;
    public $rows;
    function __construct($rows) { $this->rows = $rows; }
    function find($type = 'all', $options = array()) { return $this->rows; }
  }

  eval('class FakeStorageCtl {
    public $request;
    public $Storage;
    public $out;
    public $called = false;
    function set($a) { $this->out = $a; $this->called = true; }
    function hideStorageSecrets($row) { return $row; }
    '.$index.'
  }');

  $rows = array(
    array('Storage' => array('Id' => 1, 'Name' => 'local', 'ServerId' => 2)),
    array('Storage' => array('Id' => 2, 'Name' => 'unassigned', 'ServerId' => 0)),
    array('Storage' => array('Id' => 3, 'Name' => 'remote', 'ServerId' => 3)),
  );

  $GLOBALS['disk_calls'] = array();
  $c = new FakeStorageCtl();
  $c->request = new FakeRequest();
  $c->Storage = new FakeStorageModel($rows);
  $c->index();
  $out = $c->out['storage'];

  check('every storage area is still listed', count($out), 3);
  check('local area disk total is measured', $out[0]['Storage']['DiskTotalSpace'], 1000);
  check('local area disk used is measured', $out[0]['Storage']['DiskUsedSpace'], 100);
  check('unassigned area disk total is measured', $out[1]['Storage']['DiskTotalSpace'], 2000);
  check('other server disk total is null', $out[2]['Storage']['DiskTotalSpace'], null);
  check('other server disk used is null', $out[2]['Storage']['DiskUsedSpace'], null);
  check('other server area is not measured',
    in_array('3:total', $GLOBALS['disk_calls'], true) || in_array('3:used', $GLOBALS['disk_calls'], true),
    false);

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
?>