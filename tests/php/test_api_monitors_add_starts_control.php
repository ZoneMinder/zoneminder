<?php
// POST /api/monitors created a controllable monitor and started zmc and zmtrack, but not
// zmcontrol.pl. The edit path and the console's new-monitor save both start the control
// server when Controllable is set, so PTZ and presets work immediately. The add path
// must do the same.
//
// MonitorsController can't be loaded without CakePHP, so add() is taken from the source
// and run against stubs.
// Run as: php tests/php/test_api_monitors_add_starts_control.php [root]

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$file = $root.'/web/api/app/Controller/MonitorsController.php';
if (!is_file($file)) {
  echo "FAIL - controller not found at $file\n";
  exit(1);
}
$source = file_get_contents($file);

$start = strpos($source, 'public function add(');
if ($start === false) {
  echo "FAIL - add() not found in $file\n";
  exit(1);
}
$open = strpos($source, '{', $start);
$depth = 0;
for ($i = $open; $i < strlen($source); $i++) {
  if ($source[$i] == '{') $depth++;
  else if ($source[$i] == '}' && --$depth == 0) break;
}
$method = substr($source, $start, $i - $start + 1);

$scratch = '/tmp/numes-tests';
if (!is_dir($scratch)) @mkdir($scratch, 0777, true);
$empty = tempnam($scratch, 'maddcontrol');
$method = str_replace(
  array('__DIR__ .\'/../../../includes/Monitor.php\'', '__DIR__ .\'/../../../includes/Zone.php\''),
  array(var_export($empty, true), var_export($empty, true)), $method);

if (!class_exists('BadRequestException')) { class BadRequestException extends Exception {} }
if (!class_exists('UnauthorizedException')) { class UnauthorizedException extends Exception {} }
if (!function_exists('__')) { function __($s) { return $s; } }

eval('namespace ZM;
class Monitor {
  static $calls = array();
  private $row;
  function __construct($row = null) { $this->row = is_array($row) ? $row : array(); }
  function commandFieldChangesNotAllowed($fields) { return array(); }
  function Type() { return isset($this->row["Type"]) ? $this->row["Type"] : "Ffmpeg"; }
  function Controllable() { return !empty($this->row["Controllable"]); }
  function Capturing() { return isset($this->row["Capturing"]) ? $this->row["Capturing"] : "Always"; }
  function zmcControl($cmd) { self::$calls[] = "zmc:".$cmd; }
  function sendControlCommand($cmd) { self::$calls[] = "ctl:".$cmd; }
  function zmtrackControl($cmd) { self::$calls[] = "zmtrack:".$cmd; }
}
class Zone {
  function save($data) { return true; }
}');

class FakeModel {
  public $id = null;
  public $row;
  public function __construct($row) { $this->row = $row; }
  function create() {}
  function save($data) { $this->id = 77; return true; }
  function find($type, $options) { return array('Monitor' => $this->row); }
  function exists($id = null) { return true; }
}
class FakeRequest {
  public $data;
  function __construct($data) { $this->data = $data; }
  function is($type) { return $type === 'post'; }
}
class FakeController {
  public $Monitor;
  public $request;
  public $out;
  function set($a) { $this->out = $a; }
  function requestCommandFields() { return array(); }
  function pinRequestId($model, $id) { $model->id = $id; }
}
eval('class FakeControllerWithAdd extends FakeController { '.$method.' }');

function run($controllable) {
  ZM\Monitor::$calls = array();
  $c = new FakeControllerWithAdd();
  $c->Monitor = new FakeModel(array(
    'Id' => 77, 'Name' => 'ptz', 'Type' => 'Ffmpeg', 'Capturing' => 'Always',
    'Controllable' => $controllable,
  ));
  $c->request = new FakeRequest(array('Monitor' => array('Name' => 'ptz')));
  global $user;
  $user = null;
  $c->add();
  return array($c->out, ZM\Monitor::$calls);
}

// A controllable new monitor starts its control server, after zmc and before zmtrack.
list($out, $calls) = run(1);
check('controllable add answers Saved', isset($out['message']) ? $out['message'] : null, 'Saved');
check('controllable add starts zmc', in_array('zmc:start', $calls, true), true);
check('controllable add starts zmcontrol', in_array('ctl:start', $calls, true), true);
check('controllable add starts zmtrack', in_array('zmtrack:start', $calls, true), true);
check('zmcontrol starts after zmc', array_search('ctl:start', $calls, true) > array_search('zmc:start', $calls, true), true);

// A monitor that is not controllable is not given a control server.
list($out, $calls) = run(0);
check('plain add starts zmc', in_array('zmc:start', $calls, true), true);
check('plain add starts no zmcontrol', in_array('ctl:start', $calls, true), false);

@unlink($empty);
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
