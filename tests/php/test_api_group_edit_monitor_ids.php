<?php
// GroupsController::edit() replaces a group's monitors with the Monitor list in the request. An entry
// that is no id, such as a monitor name, was skipped, so {"Monitor":["Front Door"]} answered Saved and
// left the group with no monitors. edit() now answers 400 for such an entry and leaves the group alone.
// An empty list, an empty string, null, join rows and numeric ids behave as before, and add() and the
// Tags and Snapshots controllers, which call the helper without the new argument, keep skipping them.
//
// The controller can't be loaded without CakePHP, so edit() and the real requestField() and
// requestAssociatedIds() helpers are taken from the source and run against stubs.
// Run as: php tests/php/test_api_group_edit_monitor_ids.php [root]   (root defaults to the repo)

error_reporting(E_ALL);
$warnings = array();
set_error_handler(function($no, $str) use (&$warnings) { $warnings[] = $str; return true; });

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';

if (!class_exists('BadRequestException')) { class BadRequestException extends Exception {} }
if (!class_exists('UnauthorizedException')) { class UnauthorizedException extends Exception {} }
if (!class_exists('NotFoundException')) { class NotFoundException extends Exception {} }
if (!class_exists('MethodNotAllowedException')) { class MethodNotAllowedException extends Exception {} }
if (!class_exists('InternalErrorException')) { class InternalErrorException extends Exception {} }
if (!function_exists('__')) { function __($s) { return $s; } }
if (!function_exists('ZM\Error')) { eval('namespace ZM; function Error($s) {}'); }
if (!class_exists('ZM\Group')) {
  eval('namespace ZM; class Group {
    private $id;
    function __construct($id = null) { $this->id = $id; }
    function ParentId() { return null; }
    function MonitorIds() { return array(); }
  }');
}
// The fixed edit() asks for the current links to work out which monitors move.
if (!function_exists('dbFetchAll')) {
  function dbFetchAll($sql = '', $key = '', $params = array()) { return array(); }
}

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

class FakeModel {
  public $id = null;
  public $alias;
  public $primaryKey = 'Id';
  public $validationErrors = array();
  public $saveResult = true;
  public $saved = null;
  public $hasAndBelongsToMany = array();
  function __construct($alias) { $this->alias = $alias; }
  function create() { $this->id = null; }
  function exists($id = null) { return true; }
  function field($field, $conditions = array()) { return null; }
  function save($data = null) {
    $this->saved = $data;
    if ($this->saveResult) { if (!$this->id) $this->id = 42; }
    return $this->saveResult;
  }
  function validates($options = array()) { return !$this->validationErrors; }
  function findById($id) { return array($this->alias => array('Id' => $id)); }
}

// Brace-match a method from its declaration line, keeping the public/protected modifier.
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

function run_edit($class, $data, $method = 'PUT', $id = 7) {
  global $user, $warnings;
  $user = null;
  $warnings = array();
  $h = new $class();
  $h->request = new FakeRequest($method, $data);
  $h->Group = new FakeModel('Group');
  $h->Group->hasAndBelongsToMany = array('Monitor' => array('foreignKey' => 'GroupId', 'associationForeignKey' => 'MonitorId'));
  try {
    $h->edit($id);
  } catch (Throwable $e) {
    return array(get_class($e), $h, $warnings);
  }
  return array('ok', $h, $warnings);
}

$controller = $root.'/web/api/app/Controller/GroupsController.php';
$app = $root.'/web/api/app/Controller/AppController.php';
$edit = is_file($controller) ? extract_method($controller, 'edit') : null;
$requestField = is_file($app) ? extract_method($app, 'requestField') : null;
$requestHasField = is_file($app) ? extract_method($app, 'requestHasField') : null;
$requestAssociatedIds = is_file($app) ? extract_method($app, 'requestAssociatedIds') : null;

if ($edit === null or $requestField === null or $requestHasField === null or $requestAssociatedIds === null) {
  $failures++;
  echo "FAIL - no edit()/requestField()/requestHasField()/requestAssociatedIds() in $controller or $app\n";
  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit(1);
}

$class = 'GroupsHarness';
eval('class '.$class.' {
  public $request, $Group, $vars = array(), $flashed = array(), $membershipChecked = array();
  function set($v, $value = null) { $this->vars = array_merge($this->vars, is_array($v) ? $v : array($v => $value)); }
  function flash($message, $url = null) { $this->flashed[] = $message; return "FLASH"; }
  function pinRequestId($model, $id) { $model->id = $id; }
  private function requireMembershipEdit($ids) { $this->membershipChecked[] = $ids; }
  '.$requestField.' '.$requestHasField.' '.$requestAssociatedIds.' '.$edit.' }');


function outcome($data) {
  list($r, $h, $w) = run_edit($GLOBALS['class'], $data);
  return array($r, isset($h->Group->saved['Monitor']) ? $h->Group->saved['Monitor'] : null, isset($h->vars['message']) ? $h->vars['message'] : null, $w);
}

$refused = array('BadRequestException', null, null, array());
check('a name is refused', outcome(array('Monitor' => array('Front Door'))), $refused);
check('a name among ids is refused', outcome(array('Monitor' => array(3, 'abc', 4))), $refused);
check('Monitor[Monitor] with a name is refused', outcome(array('Monitor' => array('Monitor' => array('abc')))), $refused);
check('Monitor[Monitor] as a name is refused', outcome(array('Monitor' => array('Monitor' => 'abc'))), $refused);
check('Group[MonitorIds] list of names is refused', outcome(array('Group' => array('MonitorIds' => array('abc')))), $refused);
check('Group[MonitorIds] string of names is refused', outcome(array('Group' => array('MonitorIds' => 'abc,def'))), $refused);
check('true is refused', outcome(array('Monitor' => array(true))), $refused);

$saved = function($ids) { return array('ok', array('Monitor' => $ids), 'Saved', array()); };
check('ids are saved', outcome(array('Monitor' => array(3, '4'))), $saved(array(3, 4)));
check('Monitor[Monitor] ids are saved', outcome(array('Monitor' => array('Monitor' => array(5)))), $saved(array(5)));
check('Group[MonitorIds] string is saved', outcome(array('Group' => array('MonitorIds' => '3,4'))), $saved(array(3, 4)));
check('an empty list still empties the group', outcome(array('Monitor' => array())), $saved(array()));
check('an empty string entry still empties the group', outcome(array('Monitor' => array(''))), $saved(array()));
check('null entries are skipped', outcome(array('Monitor' => array(null, 3))), $saved(array(3)));
check('a join row links its MonitorId', outcome(array('Monitor' => array(array('Id' => 100, 'MonitorId' => 4)))), $saved(array(4)));
check('a monitor row read back from GET links its Id', outcome(array('Monitor' => array(array('Id' => 7, 'Name' => 'Front')))), $saved(array(7)));
check('a row with an owner key and no MonitorId links nothing', outcome(array('Monitor' => array(array('Id' => 7, 'GroupId' => 1)))), $saved(array()));
check('no Monitor key leaves the links alone', outcome(array('Group' => array('Name' => 'g'))), array('ok', null, 'Saved', array()));
check('null leaves the links alone', outcome(array('Monitor' => null)), array('ok', null, 'Saved', array()));

// Other callers do not pass the new argument and keep skipping entries that are no id.
$h = new $class();
$h->request = new FakeRequest('PUT', array('Monitor' => array('abc', 3)));
$h->Group = new FakeModel('Group');
$h->Group->hasAndBelongsToMany = array('Monitor' => array('foreignKey' => 'GroupId', 'associationForeignKey' => 'MonitorId'));
check('the default still skips a name', (function() { return $this->requestAssociatedIds('Group', 'Monitor'); })->call($h), array(3));

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
