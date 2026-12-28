<?php
// Security regression test for the PTZ control path. refs GHSA-qcm7-vq92-f86f
//
// * buildControlCommand() must refuse a presetGoto preset that is not a number: control
//   modules (FOSCAMR2C) looked it up in SQL and sent the result to the camera.
// * It must refuse a control name that is not a plain method name: zmcontrol calls it as a
//   method, and the command string is split back into options on spaces.
// * It must refuse moveMap without both x and y rather than send empty coordinates.
// * The map moves must send whole numbers. x and y went into the command as they came, so
//   "1 --protocol=..." added an option to zmcontrol. refs GHSA-34jr-9rgv-mj6m
// * canView()/canEdit() with a monitor id must still require the area permission. They
//   returned only the monitor check, so canView('Control', $mid) passed for anyone who could
//   see the monitor.
//
// auth.php can't be included without a database, so its canView()/canEdit() are extracted
// from the source and evaluated against stubbed monitor checks.
//
// Run as: php tests/php/test_control_command.php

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

// ---- buildControlCommand() -------------------------------------------------

$stubdir = sys_get_temp_dir().'/zm_control_command_stubs_'.getmypid();
@mkdir($stubdir, 0700, true);
file_put_contents($stubdir.'/logger.php', "<?php\nnamespace ZM;\nfunction Warning(\$s) {}\nfunction Error(\$s) {}\nfunction Debug(\$s) {}\n");
set_include_path($stubdir.PATH_SEPARATOR.get_include_path());
require_once __DIR__.'/../../web/includes/control_functions.php';

class StubMonitor {
  public function Control() { return null; }
  public function Id() { return 1; }
  public function Orientation() { return $this->orientation; }
  private function turned() { return in_array($this->orientation, array('ROTATE_90', 'ROTATE_270')); }
  public function ViewWidth() { return $this->turned() ? 480 : 640; }
  public function ViewHeight() { return $this->turned() ? 640 : 480; }
  public $orientation = 'ROTATE_0';
}

function command_for(array $request) {
  $_REQUEST = $request;
  return buildControlCommand(new StubMonitor());
}

check('numbered presetGoto button is accepted',
  command_for(array('control' => 'presetGoto3')), ' --preset=3 --command=presetGoto');
check('presetGoto with a numeric preset is accepted',
  command_for(array('control' => 'presetGoto', 'preset' => '12')), ' --preset=12 --command=presetGoto');
check('presetGoto with SQL in the preset is refused',
  command_for(array('control' => 'presetGoto', 'preset' => "0/**/UNION/**/SELECT/**/Value/**/FROM/**/Config")), '');
check('presetGoto with extra options in the preset is refused',
  command_for(array('control' => 'presetGoto', 'preset' => '1 --command=quit')), '');
check('plain movement command is accepted',
  command_for(array('control' => 'moveConUp')), ' --command=moveConUp');
check('qualified method name is refused',
  command_for(array('control' => 'ZoneMinder::General::executeShellCommand')), '');
check('control with spaces is refused',
  command_for(array('control' => 'wake --preset=1')), '');
check('missing control is refused', command_for(array()), '');
check('moveMap without x and y is refused',
  command_for(array('control' => 'moveMap')), '');
check('moveMap with only x is refused',
  command_for(array('control' => 'moveMap', 'x' => '10')), '');

// ---- x and y of the map moves ----------------------------------------------

define('SCALE_BASE', 100);
$functions = file_get_contents(__DIR__.'/../../web/includes/functions.php');
if (!preg_match('/^function deScale\(.*?^}\n/ms', $functions, $m)) {
  echo "FAIL - could not find deScale in functions.php\n";
  exit(1);
}
eval($m[0]);

function map_command_for($x, $y, $scale, $orientation = 'ROTATE_0') {
  $_REQUEST = array('control' => 'moveMap', 'x' => $x, 'y' => $y, 'scale' => $scale);
  $monitor = new StubMonitor();
  $monitor->orientation = $orientation;
  return buildControlCommand($monitor);
}

check('moveMap sends x and y',
  map_command_for('12', '34', '100'), ' --xcoord=12 --ycoord=34 --command=moveMap');
check('moveMap scales x and y',
  map_command_for('12', '34', '50'), ' --xcoord=24 --ycoord=68 --command=moveMap');
check('moveMap turns x and y with the picture',
  map_command_for('12', '34', '100', 'ROTATE_180'), ' --xcoord=628 --ycoord=446 --command=moveMap');
foreach (array('100', '0', '') as $scale) {
  check("moveMap at scale '$scale' drops an option added to x",
    map_command_for('12 --protocol=Netcat', '34', $scale), ' --xcoord=12 --ycoord=34 --command=moveMap');
  check("moveMap at scale '$scale' drops an option added to y",
    map_command_for('12', '34 --address=192.0.2.1', $scale), ' --xcoord=12 --ycoord=34 --command=moveMap');
}

// ---- canView()/canEdit() with a monitor id ---------------------------------

$source = file_get_contents(__DIR__.'/../../web/includes/auth.php');
foreach (array('canView', 'canEdit') as $fn) {
  if (!preg_match('/^function '.$fn.'\(.*?^}\n/ms', $source, $m)) {
    echo "FAIL - could not find $fn in auth.php\n";
    exit(1);
  }
  eval($m[0]);
}

class StubUser {
  private $perms;
  public function __construct($perms) { $this->perms = $perms; }
  public function __call($area, $args) { return isset($this->perms[$area]) ? $this->perms[$area] : 'None'; }
  public function Role() { return null; }
}

$visible = array();
function visibleMonitor($mid) { global $visible; return in_array($mid, $visible); }
function editableMonitor($mid) { global $visible; return in_array($mid, $visible); }

$visible = array(1);
$user = new StubUser(array('Monitors' => 'View', 'Control' => 'None'));
check('Control=None viewer of the monitor cannot control it', canView('Control', 1), false);
check('Control=None viewer can still view the monitor', canView('Monitors', 1), true);

$user = new StubUser(array('Monitors' => 'View', 'Control' => 'View'));
check('Control=View viewer of the monitor can control it', canView('Control', 1), true);
check('Control=View user cannot control a monitor they cannot see', canView('Control', 2), false);
check('Control=View user cannot edit Control on the monitor', canEdit('Control', 1), false);

$user = new StubUser(array('Monitors' => 'Edit', 'Control' => 'Edit'));
check('Control=Edit editor of the monitor can edit Control', canEdit('Control', 1), true);
check('Monitors=Edit user can edit the monitor', canEdit('Monitors', 1), true);

array_map('unlink', glob($stubdir.'/*'));
@rmdir($stubdir);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
