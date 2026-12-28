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

class WatchFakeMonitorAction {
  public static function find($parameters = array(), $options = array()) { return array(); }
}

class_alias('WatchFakeMonitorAction', 'ZM\MonitorAction');

$ptzCalls = array();

function canView($area, $mid = null) { return true; }
function validHtmlStr($s) { return htmlspecialchars($s); }
function ptzControls($m) {
  global $ptzCalls;
  $ptzCalls[] = $m->Id();
  return '<div class="controlsPanel">PTZ'.$m->Id().'</div>';
}

class WatchFakeMonitor {
  private $id;
  private $controllable;
  public function __construct($id, $controllable) {
    $this->id = $id;
    $this->controllable = $controllable;
  }
  public function Id() { return $this->id; }
  public function Name() { return 'Monitor '.$this->id; }
  public function Controllable() { return $this->controllable; }
  public function getStreamHTML($options) { return ''; }
  public function JanusEnabled() { return false; }
}

$source = file_get_contents(__DIR__.'/../../web/skins/classic/views/watch.php');
if (!preg_match('/\n  foreach \(\$monitors as \$m\) \{.*?\n  \}\n/s', $source, $m)) {
  echo "FAIL - could not find the monitor extra data loop in watch.php\n";
  exit(1);
}

$monitors = array(new WatchFakeMonitor(1, true), new WatchFakeMonitor(2, false));
$monitor = $monitors[1];
$hasPtzControls = true;
$options = array();
$monitorsExtraData = array();
$monitorJanusUsed = false;
$dataMonIdx = 0;

ob_start();
eval($m[0]);
ob_end_clean();

check('a controllable monitor gets its panel', $monitorsExtraData[1]['ptzControls'], '<div class="controlsPanel">PTZ1</div>');
check('a non-controllable monitor without manual actions gets no panel', $monitorsExtraData[2]['ptzControls'], '');
check('ptzControls is built only for the monitor whose own flags allow it', $ptzCalls, array(1));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
