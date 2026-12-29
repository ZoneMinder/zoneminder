<?php
// The zone test takes a lock file in ZM_DIR_TEMP so that each monitor has one
// run at a time. When that file couldn't be opened, the user was told a test
// was already running. Only a lock that someone holds may say so.
// Run: php tests/php/test_ajax_zone_test_lock.php   (from the repo root)

namespace ZM {
  function Debug($m) {}
  function Error($m) { $GLOBALS['errors'][] = $m; }
  class Monitor {
    public function __construct($id) {}
    public function Id() { return 1; }
    public function canEdit() { return true; }
  }
  class Event {
    public function __construct($id) {}
    public function Id() { return 5; }
    public function MonitorId() { return 1; }
    public function canView() { return true; }
  }
  class Zone {
    public static function find_one($p) { return new self(); }
  }
}

namespace {
  class AjaxErrorThrown extends \Exception {}
  function ajaxError($m) { throw new AjaxErrorThrown($m); }
  function ajaxResponse($d) { throw new \Exception('answered with data'); }
  function validCardinal($v) { return (int)$v; }

  // zone.php declares a constant, so each case needs its own process.
  if (!isset($argv[1])) {
    $fail = 0;
    foreach (array('held', 'unopenable') as $case) {
      passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$case, $rc);
      if ($rc) $fail++;
    }
    exit($fail ? 1 : 0);
  }
  $case = $argv[1];

  $dir = sys_get_temp_dir().'/zm_zone_lock_'.getmypid();
  mkdir($dir);
  mkdir("$dir/includes");
  foreach (array('Monitor', 'Event', 'Zone') as $class) file_put_contents("$dir/includes/$class.php", '<?php');
  // Never reached: both cases stop at the lock.
  file_put_contents("$dir/zma", "#!/bin/sh\nexit 1\n");
  chmod("$dir/zma", 0755);
  set_include_path($dir);
  define('ZM_PATH_BIN', $dir);
  define('ZM_DIR_TEMP', $case == 'held' ? $dir : "$dir/missing");

  $errors = array();
  $warnings = array();
  set_error_handler(function($no, $str) {
    if (error_reporting() & $no) $GLOBALS['warnings'][] = $str;
    return true;
  });
  if ($case == 'held') {
    $held = fopen("$dir/zm_zone_test_1.lock", 'c');
    flock($held, LOCK_EX);
  }

  $_REQUEST = array('mid' => '1', 'zid' => '2', 'eid' => '5', 'command' => 'test');
  $got = 'no error';
  try {
    include __DIR__.'/../../web/ajax/zone.php';
  } catch (AjaxErrorThrown $e) {
    $got = $e->getMessage();
  }

  foreach (glob("$dir/includes/*") as $file) unlink($file);
  rmdir("$dir/includes");
  foreach (glob("$dir/*") as $file) unlink($file);
  rmdir($dir);

  if ($case == 'held') {
    $ok = $got === 'A test is already running for this monitor' and !$errors;
  } else {
    // The log names the directory. The browser is not told the path.
    $ok = $got === 'Unable to create the lock file for the test, see the ZoneMinder log'
      and count($errors) == 1 and strpos($errors[0], "$dir/missing") !== false;
  }
  $ok = ($ok and !$warnings);
  echo ($ok ? 'ok' : 'FAIL')." $case: $got\n";
  if (!$ok) echo '  errors: '.json_encode($errors).' warnings: '.json_encode($warnings)."\n";
  exit($ok ? 0 : 1);
}
