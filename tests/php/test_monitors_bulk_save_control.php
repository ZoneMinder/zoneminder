<?php
// The multi-monitor edit (console, select monitors, Edit) stopped and started zmc
// and zmtrack but never the control daemon. Turning capture on for a controllable
// monitor left it without zmcontrol.pl, and turning it off left zmcontrol.pl
// running with the Control settings it read when it started. The single monitor
// save and the API stop and start it with zmc; the bulk save now does too.
//
// php tests/php/test_monitors_bulk_save_control.php [action-file]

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
    function Controllable() { return self::$current[$this->id]['Controllable']; }
    function Capturing() { return self::$current[$this->id]['Capturing']; }
    function commandFieldChangesNotAllowed($v) { return array(); }
    function changes($new) {
      $changes = array();
      foreach ($new as $k => $v) if ((self::$current[$this->id][$k] ?? null) != $v) $changes[$k] = $v;
      return $changes;
    }
    function save($v) {
      self::$calls[] = "save $this->id";
      self::$current[$this->id] = array_merge(self::$current[$this->id], $v);
      return true;
    }
    function get_last_error() { return ''; }
    function zmcControl($m) { self::$calls[] = "zmc $m $this->id"; }
    function zmtrackControl($m) { self::$calls[] = "zmtrack $m $this->id"; }
    function sendControlCommand($m) { self::$calls[] = "zmcontrol $m $this->id"; }
  }
}

namespace {
  function canEdit($p, $id = null) { return true; }
  function ValidInt($v) { return (int)$v; }

  $action_file = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web/includes/actions/monitors.php';

  $failures = 0;
  function check($n, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $n\n";
    else { $failures++; echo "FAIL - $n (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  function run($current, $newMonitor) {
    global $action_file, $action, $error_message, $redirect, $view;
    ZM\Monitor::$calls = array();
    ZM\Monitor::$current = $current;
    $action = 'save';
    $error_message = '';
    $redirect = null;
    $_REQUEST = array('action' => 'save', 'mids' => array_map('strval', array_keys($current)), 'newMonitor' => $newMonitor);
    include $action_file;
    return ZM\Monitor::$calls;
  }

  $calls = run(array(1 => array('Capturing' => 'None', 'Controllable' => 1)), array('Capturing' => 'Always'));
  check('turning capture on starts the control daemon of a controllable monitor', $calls,
    array('zmc stop 1', 'zmcontrol stop 1', 'save 1', 'zmc start 1', 'zmcontrol start 1', 'zmtrack start 1'));

  $calls = run(array(1 => array('Capturing' => 'Always', 'Controllable' => 1)), array('Capturing' => 'None'));
  check('turning capture off stops the control daemon', $calls,
    array('zmc stop 1', 'zmcontrol stop 1', 'save 1'));

  $calls = run(array(2 => array('Capturing' => 'None', 'Controllable' => 0)), array('Capturing' => 'Always'));
  check('a monitor that is not controllable gets no control commands', $calls,
    array('zmc stop 2', 'save 2', 'zmc start 2', 'zmtrack start 2'));

  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
