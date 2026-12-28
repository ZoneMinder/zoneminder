<?php
// The bulk monitor edit saves newMonitor into each monitor named in mids[].
// A mid with no monitor row (500, or "abc") loads as an empty object, and saving
// an empty object inserts a new monitor and starts zmc for it, without Monitors
// create permission. A soft-deleted monitor was edited and started as well.
// Both must now be skipped, before zmc is touched.
// refs GHSA-3hqq-jpvj-5m86
//
// Runs the real web/includes/actions/monitors.php against a stub monitor that
// records what the action does with it.
//
// Run as: php tests/php/test_monitors_bulk_save_missing_mid.php [repo-root]

namespace ZM {
  function Warning($s) { $GLOBALS['warnings'][] = $s; }
  function Debug($s) {}
  function Error($s) {}
  function Info($s) {}

  class Monitor {
    private $id = null;
    public function __construct($id = null) {
      if ($id and isset($GLOBALS['existing'][(int)$id])) $this->id = (int)$id;
    }
    public function Id() { return $this->id; }
    public function Deleted() { return $this->id !== null and $GLOBALS['existing'][$this->id]['Deleted']; }
    public function Type() { return 'Ffmpeg'; }
    public function Capturing() { return 'Always'; }
    public function commandFieldChangesNotAllowed($new) { return array(); }
    public function save($new) {
      $GLOBALS['calls'][] = $this->id === null ? 'insert' : 'update '.$this->id;
      return true;
    }
    public function get_last_error() { return ''; }
    public function zmcControl($mode) { $GLOBALS['calls'][] = 'zmc '.$mode; }
  }
}

namespace {
  $root = isset($argv[1]) ? rtrim($argv[1], '/') : realpath(__DIR__.'/../..');

  function canEdit($area, $mid = null) { return true; }    // Monitors=Edit
  function canCreate($area) { return false; }             // but not Create
  // As in includes/functions.php: anything but digits is dropped.
  function validInt($v) { return preg_replace('/\D/', '', $v); }
  function validHtmlStr($v) { return htmlspecialchars($v); }

  $existing = array(5 => array('Deleted' => false), 6 => array('Deleted' => true));

  // Returns what the action did with the monitors, in order.
  function run($mids) {
    global $root, $error_message;
    $GLOBALS['warnings'] = array();
    $GLOBALS['calls'] = array();
    $error_message = '';
    $action = 'save';
    $_REQUEST = array(
      'action' => 'save',
      'mids' => $mids,
      'newMonitor' => array('Name' => 'extra', 'Path' => 'rtsp://10.0.0.9/live'),
    );
    include $root.'/web/includes/actions/monitors.php';
    return $GLOBALS['calls'];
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

  check('a mid with no monitor is not inserted or started', run(array('500')), array());
  check('the page says the monitor no longer exists',
    strpos($error_message, 'Monitor 500 no longer exists') !== false, true);
  check('a non-numeric mid is not inserted or started', run(array('abc')), array());
  check('a missing mid does not stop the rest of the list', run(array('500', '5')),
    array('zmc stop', 'update 5', 'zmc start'));
  check('a soft-deleted monitor is not edited or started', run(array('6')), array());
  check('an existing monitor is still saved', run(array('5')),
    array('zmc stop', 'update 5', 'zmc start'));
  check('a clean save reports no error', $error_message, '');

  exit($failures ? 1 : 0);
}
