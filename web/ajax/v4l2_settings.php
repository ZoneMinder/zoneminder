<?php
// Monitor control actions, require a monitor id and control permissions for that monitor
if (empty($_REQUEST['mid'])) {
  ZM\Warning('Settings requires a monitor id');
  return;
}
if (!canView('Control', $_REQUEST['mid']) or !canEdit('Control')) {
  ZM\Warning('Settings requires the Control edit permission');
  return;
}

require_once('includes/Monitor.php');
$mid = validInt($_REQUEST['mid']);
$args = ' -m ' . escapeshellarg($mid);
$data = ['controls'=>[]];
$runZmu = function($zmuCommand, $control) use (&$data, $mid): void {
  $output = [];
  $rc = 0;
  $zmuOutput = exec($zmuCommand, $output, $rc);
  if ($rc != 0) {
    ajaxError('zmu failed (exit '.$rc.') for monitor '.$mid.', is it running?');
  }
  $data['controls'][]=['control'=>$control, 'value'=>$zmuOutput];
};
if (isset($_REQUEST['newBrightness'])) {
  $zmuCommand = getZmuCommand($args . ' -B' . escapeshellarg(validInt($_REQUEST['newBrightness'])));
  $runZmu($zmuCommand, 'Brightness');
}
if (isset($_REQUEST['newContrast'])) {
  $zmuCommand = getZmuCommand($args . ' -C' . escapeshellarg(validInt($_REQUEST['newContrast'])));
  $runZmu($zmuCommand, 'Contrast');
}
if (isset($_REQUEST['newHue'])) {
  $zmuCommand = getZmuCommand($args . ' -H' . escapeshellarg(validInt($_REQUEST['newHue'])));
  $runZmu($zmuCommand, 'Hue');
  }
if (isset($_REQUEST['newColour'])) {
  $zmuCommand = getZmuCommand($args . ' -O' . escapeshellarg(validInt($_REQUEST['newColour'])));
  $runZmu($zmuCommand, 'Colour');
}
ajaxResponse($data);
?>
