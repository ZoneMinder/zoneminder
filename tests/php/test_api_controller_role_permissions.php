<?php
// Zones, Groups and Snapshots applied only the user's own permission field in the API, so a
// user whose own Monitors/Groups/Snapshots was None but whose role granted View or Edit was
// turned away with 401 even though the web pages (canView/canEdit) let them in.
//
// The controllers now ask the role-aware ZM\User::canView()/canEdit() helpers, as
// EventsController and ControlsController do. This drives the real ZM\User, so the role
// fallback under test is the one the web UI uses.
//
// Run as: php tests/php/test_api_controller_role_permissions.php [root]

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

$root = realpath(isset($argv[1]) ? $argv[1] : __DIR__.'/../..');

// User.php and User_Role.php only read their own fields and the role for these checks; the
// models they load at include time are stubbed empty.
$stubdir = sys_get_temp_dir().'/zm_api_controller_role_perms_'.getmypid();
@mkdir($stubdir, 0700, true);
foreach (array('database.php', 'Group.php', 'Group_Permission.php', 'Monitor_Permission.php',
               'User_Preference.php') as $stub) {
  file_put_contents($stubdir.'/'.$stub, "<?php\n");
}
set_include_path($stubdir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());

function Warning($s) { /* noop */ }
function Error($s)   { /* noop */ }
function Debug($s)   { /* noop */ }
function Info($s)    { /* noop */ }
function __($s) { return $s; }

require_once $root.'/web/includes/User.php';
require_once $root.'/web/includes/User_Role.php';

foreach (array('UnauthorizedException', 'BadRequestException', 'NotFoundException',
               'InternalErrorException', 'MethodNotAllowedException') as $class) {
  if (!class_exists($class)) eval("class $class extends Exception {}");
}

class FakeRequest {
  public $data;
  private $method;
  function __construct($method, $data = array()) { $this->method = $method; $this->data = $data; }
  function is($type) { return in_array(strtolower($this->method), array_map('strtolower', (array)$type)); }
  function allowMethod() {}
}

class FakeResponse {
  function statusCode($code = null) { return $code; }
}

class StubDataSource {
  function begin() {}
  function commit() {}
  function rollback() {}
}

class StubModel {
  public $alias; public $primaryKey = 'Id'; public $id = null;
  public $validationErrors = array(); public $saveCalls = 0;
  function __construct($alias) { $this->alias = $alias; }
  function create() {}
  function exists($id = null) { return true; }
  function save($data) {
    $this->saveCalls++;
    return array($this->alias => array('Id' => 1, 'MonitorId' => 1, 'Name' => 'x', 'ParentId' => null));
  }
  function saveAssociated($data, $options = array()) { $this->saveCalls++; return true; }
  function find($type, $options = null) {
    return array($this->alias => array('Id' => 1, 'MonitorId' => 1, 'Name' => 'x', 'ParentId' => null));
  }
  function findById($id) {
    return array($this->alias => array('Id' => $id, 'MonitorId' => 1, 'Name' => 'x', 'ParentId' => null));
  }
  function delete() { return true; }
  function field($field, $conditions = null) { return null; }
  function query($sql, $params = array()) { return true; }
  function getDataSource() { return new StubDataSource(); }
}

eval('namespace ZM;
class Monitor {
  private $id;
  function __construct($id = null) { $this->id = is_array($id) ? (isset($id["Id"]) ? $id["Id"] : null) : $id; }
  function Id() { return $this->id; }
  function Deleted() { return false; }
  function Type() { return "Local"; }
  function zmcControl($cmd) {}
}
class Group {
  private $id;
  function __construct($id = null) { $this->id = is_array($id) ? (isset($id["Id"]) ? $id["Id"] : null) : $id; }
  function Id() { return $this->id; }
  function ParentId() { return null; }
  function MonitorIds() { return array(); }
  function canView($u = null) { return true; }
  static function canEditMembership($ids, $u = null) { return true; }
}');

class AppController {
  public $request; public $response;
  public function beforeFilter() {}
  public function set($vars) {}
  protected function pinRequestId($model, $id) { $model->id = $id; }
  // As AppController's: ZonesController reads the MonitorId to check through it.
  protected function requestField($alias, $field) {
    $data = $this->request->data;
    if (!empty($data[$alias])) $data = is_array($data[$alias]) ? $data[$alias] : array();
    return isset($data[$field]) ? $data[$field] : null;
  }
  // As AppController's: GroupsController asks whether a ParentId was sent at all.
  protected function requestHasField($alias, $field) {
    $data = $this->request->data;
    if (!empty($data[$alias])) $data = is_array($data[$alias]) ? $data[$alias] : array();
    return is_array($data) and array_key_exists($field, $data);
  }
  protected function requestAssociatedIds($alias, $assoc, $refuseNonIds = false) { return null; }
  protected function requireMonitorEdit($monitorId) {}
  protected function requireEventsView($eventIds) {}
}

$controllers = array(
  'ZonesController'     => array('model' => 'Zone',     'area' => 'Monitors',  'action_data' => array('Zone' => array('MonitorId' => 1, 'Name' => 'z'))),
  'GroupsController'    => array('model' => 'Group',    'area' => 'Groups',    'action_data' => array('Group' => array('Name' => 'g'))),
  'SnapshotsController' => array('model' => 'Snapshot', 'area' => 'Snapshots', 'action_data' => array('Snapshot' => array('Name' => 's'))),
);

$dir = $root.'/web/api/app/Controller';
foreach (array_keys($controllers) as $class) {
  $source = file_get_contents($dir.'/'.$class.'.php');
  $source = preg_replace('/^<\?php/', '', $source);
  $source = preg_replace('/^\s*App::uses\(.*$/m', '', $source);
  $source = preg_replace('/^\s*require_once\b.*$/m', '', $source);
  eval($source);
}

function make_user($id, array $own, $role = null) {
  $u = new ZM\User(array_merge(array('Id' => $id, 'Username' => 'u'.$id), $own));
  if ($role) $u->Role($role);
  return $u;
}
function make_role($id, array $perms) {
  return new ZM\User_Role(array_merge(array('Id' => $id, 'Name' => 'r'.$id), $perms));
}

$none = array('Monitors' => 'None', 'Groups' => 'None', 'Snapshots' => 'None');
$roleView = array('Monitors' => 'View', 'Groups' => 'View', 'Snapshots' => 'View');
$roleEdit = array('Monitors' => 'Edit', 'Groups' => 'Edit', 'Snapshots' => 'Edit');
$roleDeny = array('Monitors' => 'None', 'Groups' => 'None', 'Snapshots' => 'None');

$users = array(
  'own View'          => make_user(10, array('Monitors' => 'View', 'Groups' => 'View', 'Snapshots' => 'View')),
  'role View'         => make_user(11, $none, make_role(1, $roleView)),
  'role Edit'         => make_user(12, $none, make_role(2, $roleEdit)),
  'own None, role None' => make_user(13, $none, make_role(3, $roleDeny)),
  'no permission'     => make_user(14, $none),
  'auth off'          => null,
);

function run_before_filter($class, $user) {
  $GLOBALS['user'] = $user;
  $controller = new $class();
  try {
    $controller->beforeFilter();
    return 'ok';
  } catch (Throwable $e) {
    return get_class($e);
  }
}

// The view gate must accept a permission granted through the role, as the web pages do, and
// still refuse a user with no grant anywhere.
foreach ($controllers as $class => $info) {
  check("$class beforeFilter: role View is allowed", run_before_filter($class, $users['role View']), 'ok');
  check("$class beforeFilter: role Edit is allowed", run_before_filter($class, $users['role Edit']), 'ok');
  check("$class beforeFilter: own View is allowed", run_before_filter($class, $users['own View']), 'ok');
  check("$class beforeFilter: auth off is allowed", run_before_filter($class, $users['auth off']), 'ok');
  check("$class beforeFilter: role None is refused",
    run_before_filter($class, $users['own None, role None']), 'UnauthorizedException');
  check("$class beforeFilter: no permission is refused",
    run_before_filter($class, $users['no permission']), 'UnauthorizedException');
}

function run_write($class, $method, $user, $data, $id = null) {
  global $controllers;
  $GLOBALS['user'] = $user;
  $controller = new $class();
  $controller->request = new FakeRequest('POST', $data);
  $controller->response = new FakeResponse();
  $model = $controllers[$class]['model'];
  $controller->$model = new StubModel($model);
  try {
    if ($id === null) $controller->$method();
    else $controller->$method($id);
    return array('ok', $controller->$model);
  } catch (Throwable $e) {
    return array(get_class($e), $controller->$model);
  }
}

// add/edit/delete each applied the same direct-only edit check. A role Edit must complete the
// action; a role None must not get past the permission gate.
foreach ($controllers as $class => $info) {
  foreach (array('add' => null, 'edit' => 1, 'delete' => 1) as $method => $id) {
    $data = $info['action_data'];
    list($result) = run_write($class, $method, $users['role Edit'], $data, $id);
    check("$class $method: role Edit is allowed", $result, 'ok');
    list($result) = run_write($class, $method, make_user(20, array('Monitors' => 'Edit', 'Groups' => 'Edit', 'Snapshots' => 'Edit')), $data, $id);
    check("$class $method: own Edit is allowed", $result, 'ok');
    list($result) = run_write($class, $method, $users['own None, role None'], $data, $id);
    check("$class $method: role None is refused", $result, 'UnauthorizedException');
    list($result) = run_write($class, $method, $users['no permission'], $data, $id);
    check("$class $method: no permission is refused", $result, 'UnauthorizedException');
  }
}

array_map('unlink', glob($stubdir.'/*'));
@rmdir($stubdir);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
