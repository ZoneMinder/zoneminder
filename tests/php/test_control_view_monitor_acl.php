<?php
// The control view checked only the global Control view permission. It left
// monitors the user may not see out of its list, but then rendered the PTZ
// panel (control capabilities and preset labels) for whatever mid was asked
// for. A hidden or unknown mid must now give the error view.
//
// mid=02 loads monitor 2, but "02" is not the key 2 in the per-monitor
// permission lookup, so the deny was missed and the global permission let it
// through. The stubs below keep that behaviour: validInt() leaves "02" as it
// is and visibleMonitor() looks its argument up as an array key.
// refs GHSA-q3p6-4jqx-r5x2
//
// Run as: php tests/php/test_control_view_monitor_acl.php

$failures = 0;
$passes = 0;

function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

// Monitors 1 and 2 exist and are controllable; the user may see only 1.
// As in auth.php, the user views every monitor unless a per-monitor
// permission, keyed by monitor id, says None.
const EXISTING = array(1, 2);
const MONITOR_PERMISSIONS = array(2 => 'None');

class ControlAclFakeMonitor {
  private $id;
  public function __construct($id) { $this->id = in_array((int)$id, EXISTING, true) ? (int)$id : 0; }
  public function Id() { return $this->id; }
  public function Deleted() { return false; }
  public function Name() { return 'Monitor '.$this->id; }
  public function __call($n, $a) { return ''; }
}
class_alias('ControlAclFakeMonitor', 'ZM\Monitor');

$ptzCalls = array();

function canView($area, $mid = null) { return true; }
function validInt($v) { return is_scalar($v) ? preg_replace('/[^\-\d]/', '', $v) : ''; }
function visibleMonitor($mid) {
  if (isset(MONITOR_PERMISSIONS[$mid])) return MONITOR_PERMISSIONS[$mid] != 'None';
  return true;
}
function translate($s) { return $s; }
function buildSelect($name, $contents, $behaviours = false) { return ''; }
function getSkinIncludes($file, $includeBase = false, $asOverride = false) { return array(); }
function getBodyTopHTML() {}
function getNavBarHTML() { return ''; }
function xhtmlHeaders($file, $title) {}
function xhtmlFooter() {}
function dbFetchAll($sql, $col = false, $params = null) {
  return array(array('Id' => 1, 'Name' => 'Monitor 1'), array('Id' => 2, 'Name' => 'Monitor 2'));
}
function ptzControls($monitor) {
  global $ptzCalls;
  $ptzCalls[] = $monitor->Id();
  return '<div class="controlsPanel">PTZ'.$monitor->Id().'</div>';
}

function render_control_view($mid) {
  global $ptzCalls;
  $ptzCalls = array();
  $view = 'control';
  $_REQUEST = $mid === null ? array() : array('mid' => (string)$mid);
  ob_start();
  include __DIR__.'/../../web/skins/classic/views/control.php';
  $out = ob_get_clean();
  return array($view, $out);
}

list($view, $out) = render_control_view(2);
check('a monitor the user may not see gives the error view', $view, 'error');
check('a monitor the user may not see gets no PTZ panel', in_array(2, $ptzCalls, true), false);

list($view, $out) = render_control_view('02');
check('a zero padded id of a monitor the user may not see gives the error view', $view, 'error');
check('a zero padded id of a monitor the user may not see gets no PTZ panel', in_array(2, $ptzCalls, true), false);

list($view, $out) = render_control_view('01');
check('a zero padded id of a visible monitor renders', $view, 'control');
check('a zero padded id of a visible monitor gets its PTZ panel', strpos($out, 'PTZ1') !== false, true);

list($view, $out) = render_control_view(99);
check('an unknown monitor gives the error view', $view, 'error');

list($view, $out) = render_control_view(1);
check('a visible monitor renders', $view, 'control');
check('a visible monitor gets its PTZ panel', strpos($out, 'PTZ1') !== false, true);

list($view, $out) = render_control_view(null);
check('without mid the first visible monitor is shown', strpos($out, 'PTZ1') !== false, true);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
