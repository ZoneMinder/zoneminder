<?php
// The bulk monitor edit checks edit permission on each posted mid, then saves the posted
// newMonitor fields. A newMonitor[Id] among them replaced the row that was written, so a user
// who may edit only one monitor could overwrite any other.
//
// php tests/php/test_monitors_bulk_save_posted_id.php [action-file]

namespace ZM {
  function Warning($s) {}
  function AuditAction() {}
  class Monitor {
    static $current = array();
    static $calls = array();
    private $id;
    function __construct($id) { $this->id = $id; }
    function Id() { return $this->id; }
    function Deleted() { return false; }
    function Type() { return 'Ffmpeg'; }
    function Capturing() { return 'Always'; }
    function commandFieldChangesNotAllowed($v) { return array(); }
    function changes($new) {
      $changes = array();
      foreach ($new as $k => $v) if ((self::$current[$this->id][$k] ?? null) != $v) $changes[$k] = $v;
      return $changes;
    }
    function save($v) { self::$calls[] = "save ".($v['Id'] ?? $this->id); return true; }
    function get_last_error() { return ''; }
    function zmcControl($m) { self::$calls[] = "zmc $m $this->id"; }
    function Controllable() { return false; }
    function zmtrackControl($m) { self::$calls[] = "zmtrack $m $this->id"; }
  }
}

namespace {
  // The user may edit monitor 1 only
  function canEdit($p, $id = null) { return $id === null or $id === 1; }
  function ValidInt($v) { return (int)$v; }

  $action_file = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web/includes/actions/monitors.php';

  $failures = 0;
  function check($n, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $n\n";
    else { $failures++; echo "FAIL - $n (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  function run($newMonitor) {
    global $action_file, $action, $error_message, $redirect, $view;
    ZM\Monitor::$calls = array();
    ZM\Monitor::$current = array(
      1 => array('Capturing' => 'Always', 'Importance' => 'Normal'),
      2 => array('Capturing' => 'Always', 'Importance' => 'Less'),
    );
    $action = 'save';
    $error_message = '';
    $redirect = null;
    $_REQUEST = array('action' => 'save', 'mids' => array('1'), 'newMonitor' => $newMonitor);
    include $action_file;
    return ZM\Monitor::$calls;
  }

  $calls = run(array('Id' => '2', 'Importance' => 'Less'));
  check('a posted Id does not move the save to another monitor',
    $calls, array('zmc stop 1', 'save 1', 'zmc start 1', 'zmtrack start 1'));

  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
