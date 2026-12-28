<?php
// A failed API add or edit answered with each validation message twice, for example
// {"Name":["A role name is required","A role name is required"]}. Roles, Users, Zones, Groups (edit) and
// Monitors asked $Model->validates() or invalidFields() for the reason after save() had already failed, and Cake's
// validates() and invalidFields() add their messages to the errors the model already holds. The controllers now
// answer with $Model->validationErrors, which the failed save() has filled.
//
// The Cake model is stubbed the way Cake behaves: save() validates and leaves its messages in validationErrors,
// and a later validates() or invalidFields() appends the same messages again. The controllers can't be loaded
// without CakePHP, so each add() and edit() is taken from the source and run against stubs, for a save that fails
// validation, a save that fails for another reason (no messages) and a save that works.
//   php tests/php/test_api_validation_errors_once.php [root]

error_reporting(E_ALL);
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';

$passes = 0;
$failures = 0;
function check($name, $got, $want) {
  global $passes, $failures;
  if ($got === $want) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".json_encode($got)." want ".json_encode($want).")\n"; }
}

eval('namespace ZM {
  class Monitor {
    public static $commandFields = array();
    public function __construct($row = null) {}
    public function Id() { return 1; } public function Type() { return "Ffmpeg"; } public function Deleted() { return false; }
    public function Capturing() { return "Always"; } public function Controllable() { return false; }
    public function canEdit() { return true; }
    public function commandFieldChangesNotAllowed($fields) { return array(); }
    public function zmcControl($c) {} public function zmtrackControl($c) {} public function sendControlCommand($c) {}
  }
  class Zone { public function save($d) { return true; } }
  class Group { public function __construct($id) {} public function ParentId() { return null; } public function MonitorIds() { return array(); } }
}');
foreach (array('BadRequestException', 'UnauthorizedException', 'NotFoundException', 'MethodNotAllowedException') as $c) {
  if (!class_exists($c)) eval("class $c extends Exception {}");
}
function __($s) { return $s; }
function dbFetchAll() { return array(); }
define('ZM_USER_SELF_EDIT', 0);

class FakeResponse { public $status = 200; function statusCode($c = null) { if ($c) $this->status = $c; return $this->status; } }
class FakeRequest {
  public $data, $params = array('named' => array());
  private $method;
  function __construct($method, $data) { $this->method = $method; $this->data = $data; }
  function is($type) { return in_array(strtolower($this->method), array_map('strtolower', (array)$type)); }
  function allowMethod() { return true; }
}

// A model with Cake's accumulating validates() and invalidFields().
class FakeModel {
  public $id = false, $alias, $primaryKey = 'Id', $validationErrors = array(), $data = array();
  public $mode = 'invalid';   // invalid: save() fails validation; plain: save() fails with no message; valid
  public $errors = array('Name' => array('A name is required'));
  public $revalidated = 0;
  public $hasAndBelongsToMany = array();
  function __construct($alias) { $this->alias = $alias; }
  function create() { $this->id = false; }
  function exists($id = null) { return true; }
  function save($data = null, $validate = true, $fieldList = array()) {
    if ($this->mode == 'invalid') { $this->addErrors(); return false; }
    if ($this->mode == 'plain') return false;
    $this->id = 5;
    return array($this->alias => array('MonitorId' => 1));
  }
  function addErrors() { foreach ($this->errors as $f => $m) foreach ($m as $msg) $this->validationErrors[$f][] = $msg; }
  function validates($options = array()) { $this->revalidated++; if ($this->mode == 'invalid') $this->addErrors(); return !$this->validationErrors; }
  function invalidFields($options = array()) { $this->revalidated++; if ($this->mode == 'invalid') $this->addErrors(); return $this->validationErrors; }
  function find($type, $options = array()) { return array($this->alias => array('Id' => 1, 'MonitorId' => 1, 'Width' => 640, 'Height' => 480)); }
  function findById($id) { return array($this->alias => array('Id' => $id)); }
  function field($name, $conditions = array()) { return null; }
  function read($a = null, $id = null) { return array(); }
}

function source_of($file, $name) {
  $source = file_get_contents($file);
  $pos = strpos($source, "function $name(");
  if ($pos === false) return null;
  $depth = 0;
  for ($i = strpos($source, '{', $pos); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  $code = substr($source, $pos, $i - $pos + 1);
  return preg_replace('/^\s*require_once\b.*;\s*$/m', '', $code);
}

$dir = "$root/web/api/app/Controller";
$app = "$dir/AppController.php";
$helpers = '';
foreach (array('requestField', 'requestHasField', 'requestAssociatedIds') as $name) $helpers .= source_of($app, $name)."\n";

// controller => [model alias, methods to take, message in the plain-failure case]
$plan = array(
  'Roles' => array('Role', array('add', 'edit')),
  'Users' => array('User', array('add', 'edit')),
  'Zones' => array('Zone', array('add', 'edit', 'requestMonitorId', 'zoneMonitorId')),
  'Groups' => array('Group', array('edit')),
  'Monitors' => array('Monitor', array('add', 'edit', 'requestCommandFields')),
);
$runs = array(
  array('Roles', 'add'), array('Roles', 'edit'), array('Users', 'add'), array('Users', 'edit'),
  array('Zones', 'add'), array('Zones', 'edit'), array('Groups', 'edit'),
  array('Monitors', 'add'), array('Monitors', 'edit'),
);
$once = array('Name' => array('A name is required'));
$bodies = array('Roles' => array('Name' => 'x'), 'Users' => array('Username' => 'x'), 'Zones' => array('MonitorId' => 1, 'Name' => 'x'),
  'Groups' => array('Name' => 'x'), 'Monitors' => array('Name' => 'x'));

foreach ($plan as $name => $p) {
  list($alias, $methods) = $p;
  $code = '';
  foreach ($methods as $m) {
    $src = source_of("$dir/{$name}Controller.php", $m);
    if ($src === null) { $failures++; echo "not ok - no $m() in {$name}Controller.php\n"; continue 2; }
    $code .= 'public '.$src."\n";
  }
  eval("class {$name}Harness { public \$request, \$response, \$$alias, \$vars = array();
    function set(\$v, \$value = null) { \$this->vars = array_merge(\$this->vars, is_array(\$v) ? \$v : array(\$v => \$value)); }
    function pinRequestId(\$model, \$id) { \$model->id = \$id; }
    function requireMonitorEdit(\$id) {} function requireMembershipEdit(\$ids) {} function resizeZones(\$id, \$old, \$new) {}
    $helpers
    $code }");
}

function run($name, $method, $mode) {
  global $bodies, $plan;
  global $user;
  $user = null;
  $alias = $plan[$name][0];
  $class = $name.'Harness';
  $h = new $class();
  $h->request = new FakeRequest('POST', $bodies[$name]);
  $h->response = new FakeResponse();
  $h->$alias = new FakeModel($alias);
  $h->$alias->mode = $mode;
  try { $h->$method($method == 'add' ? null : 1); } catch (Throwable $e) { return array(get_class($e).': '.$e->getMessage(), $h, $h->$alias); }
  return array('ok', $h, $h->$alias);
}

foreach ($runs as $r) {
  list($name, $method) = $r;
  if (!class_exists($name.'Harness')) continue;
  $what = "$name $method";
  $printed = ($name == 'Zones' || $name == 'Monitors') && $method == 'edit';

  list($res, $h, $model) = run($name, $method, 'invalid');
  check("$what with a failed validation runs", $res, 'ok');
  check("$what with a failed validation answers 400", $h->response->status, 400);
  check("$what with a failed validation does not validate again", $model->revalidated, 0);
  $msg = $h->vars['message'];
  check("$what with a failed validation lists each message once", $msg, $printed ? 'Error '.print_r($once, true) : $once);

  list($res, $h, $model) = run($name, $method, 'plain');
  check("$what with a failed save and no message runs", $res, 'ok');
  check("$what with a failed save and no message answers 400", $h->response->status, 400);
  $plain = $printed ? 'Error '.print_r(array(), true) : ($name == 'Zones' ? 'Error: ' : 'Error');
  check("$what with a failed save and no message answers its generic text", $h->vars['message'], $plain);

  list($res, $h, $model) = run($name, $method, 'valid');
  check("$what with a good save runs", $res, 'ok');
  check("$what with a good save answers 200", $h->response->status, 200);
  check("$what with a good save does not validate again", $model->revalidated, 0);
  $ok = isset($h->vars['message']) ? $h->vars['message'] : null;
  check("$what with a good save answers Saved", $ok === 'Saved' || $ok === 'The zone has been saved.', true);
}

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
