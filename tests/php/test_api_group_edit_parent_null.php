<?php
// GroupsController::edit() requires edit on every monitor of a group, its children's
// included, before it re-parents the group. It ran that check only for a non-null
// ParentId, but {"Group":{"ParentId":null}} still saves ParentId = NULL. So a Groups
// editor could move a child group out from under a parent whose None permission hid
// its monitors, and then see them (GHSA-92wc-2pcv-rvxw). A ParentId present in the
// body, null included, is now a move.
//
// The controller can't be loaded without CakePHP, so edit() and the real request
// helpers are taken from the source and run against stubs.
// Run as: php tests/php/test_api_group_edit_parent_null.php [root]   (root defaults to the repo)

error_reporting(E_ALL);

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';

class BadRequestException extends Exception {}
class UnauthorizedException extends Exception {}
class NotFoundException extends Exception {}
class MethodNotAllowedException extends Exception {}
function __($s) { return $s; }
function dbFetchAll($sql = '', $key = '', $params = array()) { return array(); }

// Group 9 is under group 7 and holds monitor 4 (directly or through a child group).
eval('namespace ZM; function Error($s) {}
class Group {
  public static $parentId = 7;
  private $id;
  function __construct($id = null) { $this->id = $id; }
  function ParentId() { return self::$parentId; }
  function MonitorIds() { return array(4); }
}');

class FakeRequest {
  public $data;
  function __construct($data) { $this->data = $data; }
  function is($type) { return in_array('put', (array)$type); }
  function allowMethod() { return true; }
}

class FakeModel {
  public $id = null, $alias = 'Group', $primaryKey = 'Id', $validationErrors = array();
  public $hasAndBelongsToMany = array('Monitor' => array('associationForeignKey' => 'MonitorId'));
  function exists($id = null) { return true; }
  function field($field, $conditions = array()) { return null; }
  function save($data = null) { return true; }
  function findById($id) { return array('Group' => array('Id' => $id)); }
}

function extract_method($file, $name) {
  $source = file_get_contents($file);
  $pos = strpos($source, "function $name(");
  if ($pos === false) return '';
  $start = strrpos(substr($source, 0, $pos), "\n") + 1;
  $depth = 0;
  for ($i = strpos($source, '{', $pos); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  return substr($source, $start, $i - $start + 1);
}

$controller = $root.'/web/api/app/Controller/GroupsController.php';
$app = $root.'/web/api/app/Controller/AppController.php';
$methods = '';
foreach (array('requestField', 'requestHasField', 'requestAssociatedIds') as $name) {
  $methods .= extract_method($app, $name)."\n";
}
$methods .= extract_method($controller, 'edit');

eval('class GroupsHarness {
  public $request, $Group, $vars = array(), $membershipChecked = null;
  function set($v, $value = null) { $this->vars = array_merge($this->vars, is_array($v) ? $v : array($v => $value)); }
  function pinRequestId($model, $id) { $model->id = $id; }
  private function requireMembershipEdit($ids) { $this->membershipChecked = array_values($ids); }
  '.$methods.' }');

// The monitors whose membership edit() checks before it saves group 9.
function checked($data, $storedParent = 7) {
  global $user;
  $user = null;
  ZM\Group::$parentId = $storedParent;
  $h = new GroupsHarness();
  $h->request = new FakeRequest($data);
  $h->Group = new FakeModel();
  try {
    $h->edit(9);
  } catch (Throwable $e) {
    return get_class($e).': '.$e->getMessage();
  }
  return $h->membershipChecked;
}

echo "a ParentId in the body is a move, null included\n";
check('ParentId null moves group 9 to the top level: its monitors are checked',
  checked(array('Group' => array('ParentId' => null))), array(4));
check('a top-level ParentId null is checked too',
  checked(array('ParentId' => null)), array(4));
check('ParentId null beside an empty Group (save() reads the top level) is checked',
  checked(array('Group' => array(), 'ParentId' => null)), array(4));
check('an empty ParentId from a group under 7 is a move',
  checked(array('Group' => array('ParentId' => ''))), array(4));
check('another parent is checked, as before',
  checked(array('Group' => array('ParentId' => 3))), array(4));

echo "no move, no check\n";
check('the same parent is not a move',
  checked(array('Group' => array('ParentId' => 7))), array());
check('ParentId null for a group already at the top level is not a move',
  checked(array('Group' => array('ParentId' => null)), null), array());
check('a body without ParentId is not a move',
  checked(array('Group' => array('Name' => 'x'))), array());
check('a top-level ParentId beside a non-empty Group is not saved, so not a move',
  checked(array('Group' => array('Name' => 'x'), 'ParentId' => null)), array());

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
