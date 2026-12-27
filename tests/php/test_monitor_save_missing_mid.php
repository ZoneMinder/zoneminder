<?php
// A monitor save with mid set is an edit, checked with canEdit('Monitors', $mid).
// For a mid with no monitor row that check passes for any Monitors=Edit user,
// and the save fell through to the insert branch, creating a monitor with
// Id = mid without Monitors create permission. The save must now be refused.
// refs GHSA-3hqq-jpvj-5m86
//
// Runs the real web/includes/actions/monitor.php up to the point where it
// starts using the loaded monitor; the stub monitor throws PastGuard there.
//
// Run as: php tests/php/test_monitor_save_missing_mid.php [repo-root]

namespace ZM {
  class PastGuard extends \Exception {}
  function Warning($s) { $GLOBALS['warnings'][] = $s; }
  function Debug($s) {}
  function Error($s) {}
  function Info($s) {}

  class Monitor {
    private $id = null;
    public function __construct($id = null) {
      if ($id and in_array((int)$id, $GLOBALS['existing'], true)) $this->id = (int)$id;
    }
    public function Id() { return $this->id; }
    public function __call($name, $args) { throw new PastGuard($name); }
    public static function find_one($p) { return null; }
  }
  class Manufacturer {
    public static function find_one($p) { return null; }
  }
  class Model {
    public static function find_one($p) { return null; }
  }
}

namespace {
  $root = isset($argv[1]) ? rtrim($argv[1], '/') : realpath(__DIR__.'/../..');

  // The action file requires these; the stubs above stand in for them.
  $stubs = sys_get_temp_dir().'/zm_monitor_save_missing_'.getmypid();
  @mkdir($stubs.'/includes', 0700, true);
  foreach (array('Monitor.php', 'Zone.php') as $f) file_put_contents("$stubs/includes/$f", "<?php\n");
  set_include_path($stubs.PATH_SEPARATOR.get_include_path());
  register_shutdown_function(function() use ($stubs) {
    foreach (glob("$stubs/includes/*") as $f) unlink($f);
    rmdir("$stubs/includes");
    rmdir($stubs);
  });

  define('ZM_OPT_X10', false);
  function canEdit($area, $mid = null) { return true; }    // Monitors=Edit
  function canCreate($area) { return false; }             // but not Create
  function validInt($v) { return (int)$v; }
  function validCardinal($v) { return (int)$v; }
  function validDevicePath($v) { return $v; }
  class StubUser {
    public function unviewableMonitorIds() { return array(); }
    public function viewableMonitorIds() { return array(); }
  }

  $existing = array(5);

  // Returns 'refused' when the action returns before using the monitor, and
  // 'continued' when it goes on to save it.
  function run($mid) {
    global $root, $error_message;
    $GLOBALS['warnings'] = array();
    $error_message = '';
    $action = 'save';
    $user = new StubUser();
    $_REQUEST = array(
      'action' => 'save',
      'mid' => (string)$mid,
      'newMonitor' => array('Name' => 'x', 'ManufacturerId' => 1, 'ModelId' => 1,
        'Manufacturer' => '', 'Model' => '', 'ServerId' => ''),
    );
    try {
      include $root.'/web/includes/actions/monitor.php';
    } catch (ZM\PastGuard $e) {
      return 'continued';
    }
    return 'refused';
  }

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) {
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
    }
  }

  check('saving a mid with no monitor is refused', run(50), 'refused');
  check('the refusal says the monitor no longer exists',
    strpos($error_message, 'no longer exists') !== false, true);
  check('saving an existing monitor goes on to save it', run(5), 'continued');

  exit($failures ? 1 : 0);
}
