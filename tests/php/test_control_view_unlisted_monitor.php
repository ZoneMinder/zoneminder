<?php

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

class ControlViewFakeControl {
  public function Id() { return 5; }
}

class ControlViewFakeMonitor {
  private $id;
  public function __construct($id) { $this->id = (int)$id; }
  public function Id() { return $this->id; }
  public function Deleted() { return false; }
  public function Name() { return 'Monitor '.$this->id; }
  public function Control() { return $this->id ? new ControlViewFakeControl() : null; }
}

class_alias('ControlViewFakeMonitor', 'ZM\Monitor');

$ptzCalls = array();

define('ZM_OPT_CONTROL', 1);
function canView($area, $mid = null) { return true; }
function validInt($v) { return (int)$v; }
function visibleMonitor($mid) { return true; }
function translate($s) { return $s; }
function buildSelect($name, $contents, $behaviours = false) { return ''; }
function getSkinIncludes($file, $includeBase = false, $asOverride = false) { return array(); }
function getBodyTopHTML() {}
function getNavBarHTML() { return ''; }
function xhtmlHeaders($file, $title) {}
function xhtmlFooter() {}
function dbFetchAll($sql, $col = false, $params = null) {
  return array(array('Id' => 1, 'Name' => 'Visible controllable'));
}
function ptzControls($monitor) {
  global $ptzCalls;
  $id = $monitor->Id();
  $ptzCalls[] = $id;
  return $monitor->Control() ? '<div class="controlsPanel">PTZ'.$id.'</div>' : '';
}

function render_control_view($mid) {
  global $ptzCalls;
  $ptzCalls = array();
  $view = 'control';
  $_REQUEST = array('mid' => (string)$mid);
  ob_start();
  include __DIR__.'/../../web/skins/classic/views/control.php';
  return ob_get_clean();
}

$out = render_control_view(2);
check('a monitor absent from the list gets no PTZ panel', strpos($out, 'controlsPanel'), false);
check('a monitor absent from the list is not passed to ptzControls', in_array(2, $ptzCalls, true), false);

$out = render_control_view(1);
check('a listed monitor still gets its PTZ panel', strpos($out, 'PTZ1') !== false, true);
check('a listed monitor is passed to ptzControls', $ptzCalls, array(1));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
