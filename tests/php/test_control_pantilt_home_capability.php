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

function translate($s) { return $s; }

require_once __DIR__.'/../../web/skins/classic/includes/control_functions.php';

class PanTiltFakeControl {
  private array $caps;
  public function __construct(array $caps) { $this->caps = $caps; }
  public function __call($fn, $args) { return isset($this->caps[$fn]) ? $this->caps[$fn] : 0; }
  public function Id() { return 1; }
}

class PanTiltFakeMonitor {
  private $control;
  public function __construct($control) { $this->control = $control; }
  public function Id() { return 1; }
  public function Control() { return $this->control; }
}

$cmds = array(
  'Center' => 'presetHome',
  'MoveUpLeft' => 'moveRelUpLeft',
  'MoveUp' => 'moveRelUp',
  'MoveUpRight' => 'moveRelUpRight',
  'MoveLeft' => 'moveRelLeft',
  'MoveRight' => 'moveRelRight',
  'MoveDownLeft' => 'moveRelDownLeft',
  'MoveDown' => 'moveRelDown',
  'MoveDownRight' => 'moveRelDownRight',
);

function render_pantilt($caps, $cmds) {
  return controlPanTilt(new PanTiltFakeMonitor(new PanTiltFakeControl($caps)), $cmds);
}

$relativeNoHome = render_pantilt(array(
  'CanMove' => 1, 'CanMoveRel' => 1, 'CanPan' => 1, 'CanTilt' => 1, 'HasHomePreset' => 0,
), $cmds);
check('relative control without a home preset has no centre command button', strpos($relativeNoHome, 'arrowBtn centerBtn'), false);
check('relative control without a home preset keeps the empty centre placeholder', strpos($relativeNoHome, 'NocenterBtn') !== false, true);

$relativeHome = render_pantilt(array(
  'CanMove' => 1, 'CanMoveRel' => 1, 'CanPan' => 1, 'CanTilt' => 1, 'HasHomePreset' => 1,
), $cmds);
check('relative control with a home preset has a centre command button', strpos($relativeHome, 'arrowBtn centerBtn') !== false, true);
check('relative control with a home preset sends presetHome from the centre', strpos($relativeHome, 'value="presetHome"') !== false, true);

$continuousNoHome = render_pantilt(array(
  'CanMove' => 1, 'CanMoveCon' => 1, 'CanPan' => 1, 'CanTilt' => 1, 'HasHomePreset' => 0,
), array_merge($cmds, array('Center' => 'moveStop')));
check('continuous control still has a stop centre button without a home preset', strpos($continuousNoHome, 'value="moveStop"') !== false, true);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
