<?php
// Groups_Monitors, Users.RoleId, User_Preferences.UserId and Notifications.UserId are foreign keys.
// An API request naming an id that matches no row reached MySQL, which refused the write, and the
// client got a 500: a group add or edit with a monitor id that does not exist, a user add or edit
// with a RoleId, a user preference or notification add or edit with a UserId (with authentication
// off the UserId taken from the session is 0, which no user has). The group actions now answer 404
// "Invalid monitor" and the three models refuse the id as a validation error. None and an existing
// id are still accepted.
//
// The Cake model and controller are stubbed or taken from the source, so this runs from a checkout:
//   php tests/php/test_api_missing_ref_ids.php [repo-root]

error_reporting(E_ALL);

$passes = 0;
$failures = 0;
function check($name, $got, $want) {
  global $passes, $failures;
  if ($got === $want) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$root = isset($argv[1]) ? $argv[1] : realpath(__DIR__.'/../..');

class App { public static function uses($class, $package) {} }
class AppModel {
  public $id = false;
  public $data = array();
  public $Role;
  public $User;
  public function __construct() {
    $this->Role = new FakeTable('Role', array('1', '4'));
    $this->User = new FakeTable('User', array('1', '2'));
  }
}
class FakeTable {
  public $alias;
  public $ids;
  public $counted = array();
  public function __construct($alias, $ids) { $this->alias = $alias; $this->ids = $ids; }
  public function find($type, $options) {
    if ($type == 'count') {
      $this->counted[] = $options['conditions'][$this->alias.'.Id'];
      return count(array_intersect(array_map('strval', (array)$options['conditions'][$this->alias.'.Id']), $this->ids));
    }
    $id = $options['conditions'][$this->alias.'.Id'];
    return in_array((string)$id, $this->ids, true) ? array($this->alias => array('Id' => $id)) : array();
  }
}
foreach (array('BadRequestException', 'UnauthorizedException', 'NotFoundException', 'MethodNotAllowedException', 'InternalErrorException') as $c) {
  if (!class_exists($c)) eval("class $c extends Exception {}");
}
if (!function_exists('__')) { function __($s) { return $s; } }
if (!function_exists('ZM\Error')) { eval('namespace ZM; function Error($s) {}'); }
if (!class_exists('ZM\Group')) {
  eval('namespace ZM; class Group {
    function __construct($id = null) {}
    function ParentId() { return null; }
    function MonitorIds() { return array(); }
    static function canEditMembership($ids) { return true; }
  }');
}
if (!function_exists('dbFetchAll')) {
  function dbFetchAll($sql = '', $key = '', $params = array()) { return array(); }
}

foreach (array('User', 'UserPreference', 'Notification') as $class) require_once "$root/web/api/app/Model/$class.php";

// The models refuse an id that matches no row, and accept none, an empty list and an existing id.
foreach (array(
  array('User', 'RoleId', 'roleExists', array('1', '4'), '77'),
  array('UserPreference', 'UserId', 'userExists', array('1', '2'), '77'),
  array('Notification', 'UserId', 'userExists', array('1', '2'), '77'),
) as $case) {
  list($class, $field, $method, $existing, $missing) = $case;
  $m = new $class();
  $rule = null;
  foreach ((array)(isset($m->validate[$field]) ? $m->validate[$field] : array()) as $name => $def) {
    if (is_array($def) and isset($def['rule']) and is_array($def['rule']) and $def['rule'][0] == $method) $rule = $def['rule'];
  }
  check("$class validates $field with $method", $rule !== null, true);
  if ($rule === null or !method_exists($m, $method)) continue;
  $ok = function($value) use ($m, $method, $field) { return $m->$method(array($field => $value)); };
  check("$class $field null is accepted", $ok(null), true);
  check("$class $field empty string is accepted", $ok(''), true);
  check("$class $field empty list is left to AppModel", $ok(array()), true);
  check("$class $field nested list is left to AppModel", $ok(array('a' => array('b' => 1))), true);
  check("$class $field $existing[0] that exists is accepted", $ok($existing[0]), true);
  check("$class $field $existing[1] that exists is accepted", $ok($existing[1]), true);
  check("$class $field $missing that does not exist is refused", $ok($missing), false);
  check("$class $field 0 is refused, no row has that Id", $ok('0'), false);
  check("$class $field 0 as a number is refused", $ok(0), false);
}

// A group add or edit names monitors that must exist.
class FakeRequest {
  public $data;
  private $method;
  function __construct($method, $data = array()) { $this->method = $method; $this->data = $data; }
  function is($type) { return in_array(strtolower($this->method), array_map('strtolower', (array)$type)); }
  function allowMethod() {
    foreach (func_get_args() as $m) if ($this->is($m)) return true;
    throw new MethodNotAllowedException();
  }
}
class FakeGroup {
  public $id = null;
  public $alias = 'Group';
  public $primaryKey = 'Id';
  public $validationErrors = array();
  public $hasAndBelongsToMany = array('Monitor' => array('associationForeignKey' => 'MonitorId'));
  public $Monitor;
  public $saved = null;
  function __construct() { $this->Monitor = new FakeTable('Monitor', array('3', '4', '5')); }
  function create() {}
  function exists($id = null) { return true; }
  function field($field, $conditions = array()) { return null; }
  function saveAssociated($data, $options = array()) { $this->saved = $data; $this->id = 31; return true; }
  function save($data = null) { $this->saved = $data; return true; }
  function validates($options = array()) { return true; }
  function findById($id) { return array('Group' => array('Id' => $id)); }
}

function extract_method($file, $name) {
  $source = file_get_contents($file);
  $pos = strpos($source, "function $name(");
  if ($pos === false) return null;
  $lineStart = strrpos(substr($source, 0, $pos), "\n");
  $start = ($lineStart === false) ? 0 : $lineStart + 1;
  $depth = 0;
  for ($i = strpos($source, '{', $pos); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  return substr($source, $start, $i - $start + 1);
}

$controller = "$root/web/api/app/Controller/GroupsController.php";
$app = "$root/web/api/app/Controller/AppController.php";
$parts = '';
foreach (array(array($controller, 'add'), array($controller, 'edit'), array($controller, 'requireMembershipEdit'),
    array($app, 'requestField'), array($app, 'requestHasField'), array($app, 'requestAssociatedIds'), array($app, 'pinRequestId')) as $p) {
  $m = extract_method($p[0], $p[1]);
  if ($m === null) { echo "not ok - no $p[1]() in $p[0]\n"; exit(1); }
  $parts .= $m."\n";
}
eval('class GroupsHarness {
  public $request, $Group, $vars = array();
  function set($v, $value = null) { $this->vars = array_merge($this->vars, is_array($v) ? $v : array($v => $value)); }
  '.$parts.' }');

function run($action, $data, $method) {
  global $user;
  $user = null;
  $h = new GroupsHarness();
  $h->request = new FakeRequest($method, $data);
  $h->Group = new FakeGroup();
  try {
    $action == 'add' ? $h->add() : $h->edit(7);
  } catch (Throwable $e) {
    return array(get_class($e).': '.$e->getMessage(), $h);
  }
  return array('ok', $h);
}

list($r, $h) = run('add', array('Name' => 'Front', 'Monitor' => array(3, 4)), 'POST');
check('add: monitors that exist are saved', array($r, $h->Group->saved['Monitor']), array('ok', array('Monitor' => array(3, 4))));
list($r, $h) = run('add', array('Name' => 'Front', 'Monitor' => array(3, 99)), 'POST');
check('add: a monitor that does not exist answers 404 and saves nothing', array($r, $h->Group->saved), array('NotFoundException: Invalid monitor', null));
list($r, $h) = run('add', array('Group' => array('Name' => 'Front', 'MonitorIds' => '4,99')), 'POST');
check('add: MonitorIds with a monitor that does not exist answers 404 and saves nothing', array($r, $h->Group->saved), array('NotFoundException: Invalid monitor', null));
list($r, $h) = run('add', array('Name' => 'Front', 'Monitor' => array(0)), 'POST');
check('add: monitor 0 answers 404 and saves nothing', array($r, $h->Group->saved), array('NotFoundException: Invalid monitor', null));
list($r, $h) = run('add', array('Name' => 'Front', 'Monitor' => array(3, 3)), 'POST');
check('add: a monitor named twice is one monitor', $r, 'ok');
list($r, $h) = run('add', array('Name' => 'Front'), 'POST');
check('add: no monitors saves', array($r, $h->Group->Monitor->counted), array('ok', array()));
list($r, $h) = run('add', array('Name' => 'Front', 'Monitor' => array()), 'POST');
check('add: an empty monitor list saves', array($r, $h->Group->Monitor->counted), array('ok', array()));

list($r, $h) = run('edit', array('Monitor' => array(5)), 'PUT');
check('edit: a monitor that exists is saved', array($r, $h->Group->saved['Monitor']), array('ok', array('Monitor' => array(5))));
list($r, $h) = run('edit', array('Monitor' => array(5, 99)), 'PUT');
check('edit: a monitor that does not exist answers 404 and saves nothing', array($r, $h->Group->saved), array('NotFoundException: Invalid monitor', null));
list($r, $h) = run('edit', array('Group' => array('MonitorIds' => array(99))), 'PUT');
check('edit: MonitorIds with a monitor that does not exist answers 404 and saves nothing', array($r, $h->Group->saved), array('NotFoundException: Invalid monitor', null));
list($r, $h) = run('edit', array('Monitor' => array()), 'PUT');
check('edit: an empty monitor list saves', $r, 'ok');
list($r, $h) = run('edit', array('Name' => 'Back'), 'PUT');
check('edit: no monitors saves', array($r, $h->Group->saved), array('ok', array('Name' => 'Back')));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
