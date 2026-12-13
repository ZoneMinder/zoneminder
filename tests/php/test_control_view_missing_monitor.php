<?php
// views/control.php with a mid that is not a monitor (a stale Control link to a
// monitor purged since it was drawn) built an empty ZM\Monitor and rendered the
// PTZ panel around it, with no monitor selected. It shows the error view now,
// as watch.php does for the same case, and still renders the page when no mid
// was asked for (picking the first controllable monitor, or none).
//
// Run: php tests/php/test_control_view_missing_monitor.php   (from the repo root)

namespace ZM {
  class Monitor {
    public static $known = array();
    private $id = null;
    public static $deletedIds = array(4, 8);
    public function __construct($id = 0) {
      $id = (int)$id;
      if (isset(self::$known[$id])) $this->id = $id;
    }
    public function Id() { return $this->id; }
    public function Deleted() { return in_array($this->id, self::$deletedIds); }
  }
}

namespace {
  define('ZM_OPT_CONTROL', 1);
  $passed = 0;
  $failed = 0;
  function check($label, $got, $want) {
    global $passed, $failed;
    if ($got === $want) {
      $passed++;
      echo "  ok $label\n";
    } else {
      $failed++;
      echo "  FAIL $label\n";
      echo "       got:  ".var_export($got, true)."\n";
      echo "       want: ".var_export($want, true)."\n";
    }
  }

  function canView($a, $mid = null) { return true; }
  function visibleMonitor($mid) { return $mid != 5; }
  function validInt($v) { return preg_replace('/[^0-9\-]/', '', $v); }
  function translate($s) { return $s; }
  function getSkinIncludes($f) { return array(); }
  function dbFetchAll($sql, $col = null, $params = array()) { return $GLOBALS['monitorRows']; }
  function buildSelect($name, $values) { return ''; }
  function ptzControls($monitor) {
    $GLOBALS['ptzMonitorId'] = $monitor->Id();
    return 'PTZ';
  }
  function xhtmlHeaders($file, $title) {}
  function getBodyTopHTML() {}
  function getNavBarHTML() { return ''; }
  function xhtmlFooter() {}

  function run_view($mid) {
    $_REQUEST = $mid === null ? array() : array('mid' => $mid);
    $GLOBALS['ptzMonitorId'] = null;
    $view = 'control';
    ob_start();
    try {
      require __DIR__.'/../../web/skins/classic/views/control.php';
    } catch (Throwable $e) {
      // Past the guard the view needs the whole web layer; reaching it is the failure.
    }
    ob_end_clean();
    return $view;
  }

  $monitorRows = array(array('Id' => 3, 'Name' => 'Front'));
  ZM\Monitor::$known = array(3 => true, 4 => true, 5 => true);

  check('a mid that is not a monitor shows the error view', run_view('99'), 'error');
  check('an existing mid does not show the error view', run_view('3'), 'control');
  check('an existing mid loads that monitor\'s PTZ controls', $GLOBALS['ptzMonitorId'], 3);
  check('a deleted monitor shows the error view', run_view('4'), 'error');
  check('a monitor the user cannot see shows the error view', run_view('5'), 'error');
  check('no mid picks the first controllable monitor', run_view(null), 'control');
  check('no mid loads the first monitor\'s PTZ controls', $GLOBALS['ptzMonitorId'], 3);

  $monitorRows = array();
  ZM\Monitor::$known = array();
  check('no controllable monitors keeps the empty page', run_view(null), 'control');

  echo "\n$passed passed, $failed failed\n";
  exit($failed ? 1 : 0);
}
