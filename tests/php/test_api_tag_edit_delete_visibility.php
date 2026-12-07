<?php
// A tag is shared by every event that carries it. Renaming or deleting it changes
// what events on monitors the caller cannot view show, as web/ajax/tags.php
// renametag and deletetag already protect. TagsController edit() and delete()
// only checked the global Events edit permission, so a monitor restricted editor
// could rename or delete a tag through the API even when it was on hidden events.
//
// The controller cannot be loaded without CakePHP, so edit() and delete() are
// taken from the source and run against stubs. The visibility helper is taken
// from the source when present; a no-op stands in before the fix so the
// behaviour checks below fail rather than the harness.
// Run as: php tests/php/test_api_tag_edit_delete_visibility.php [root]

error_reporting(E_ALL);
$warnings = array();
set_error_handler(function($no, $str) use (&$warnings) { $warnings[] = $str; return true; });

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$root = isset($argv[1]) ? rtrim($argv[1], '/\\') : dirname(__DIR__, 2);

if (!class_exists('BadRequestException')) { class BadRequestException extends Exception {} }
if (!class_exists('UnauthorizedException')) { class UnauthorizedException extends Exception {} }
if (!class_exists('NotFoundException')) { class NotFoundException extends Exception {} }
if (!class_exists('InternalErrorException')) { class InternalErrorException extends Exception {} }
if (!class_exists('MethodNotAllowedException')) { class MethodNotAllowedException extends Exception {} }
if (!function_exists('__')) { function __($s) { return $s; } }

function extract_method($file, $name) {
  $source = file_get_contents($file);
  $start = strpos($source, "function $name(");
  if ($start === false) return null;
  $start = strrpos(substr($source, 0, $start), "\n") + 1;
  $depth = 0;
  for ($i = strpos($source, '{', $start); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  return substr($source, $start, $i - $start + 1);
}

class FakeResponse { public $status = 200; function statusCode($c = null) { if ($c) $this->status = $c; return $this->status; } }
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

class FakeTagModel {
  public $id = null;
  public $alias = 'Tag';
  public $primaryKey = 'Id';
  public $validationErrors = array();
  public $saved = null;
  public $deleted = false;
  public $saveResult = true;
  public $deleteResult = true;
  function exists($id = null) { return true; }
  function unbindModel($params, $reset = true) {}
  function save($data = null) { $this->saved = $data; return $this->saveResult; }
  function delete($id = null) { $this->deleted = true; return $this->deleteResult; }
  function findById($id) { return array('Tag' => array('Id' => $id)); }
}

$GLOBALS['canEdit'] = true;
$GLOBALS['tagMonitors'] = array();
$GLOBALS['visibleMonitors'] = array();
$GLOBALS['queries'] = array();

function dbFetchAll($sql, $col = false, $params = null) {
  if (strpos($sql, 'FROM Events_Tags AS ET') !== false) {
    $tagId = intval($params[0]);
    return isset($GLOBALS['tagMonitors'][$tagId]) ? $GLOBALS['tagMonitors'][$tagId] : array();
  }
  return array();
}
// delete() refuses a tag a filter uses (#8834); no filter uses these tags.
function dbFetchOne($sql, $col = false, $params = null) { return false; }
function dbQuery($sql, $params = null, $debug = false) { $GLOBALS['queries'][] = array($sql, $params); return true; }
function visibleMonitor($mid) {
  return isset($GLOBALS['visibleMonitors'][$mid]) && $GLOBALS['visibleMonitors'][$mid];
}
$user = new class { function canEdit($a) { return $GLOBALS['canEdit']; } };

$file = $root.'/web/api/app/Controller/TagsController.php';
$edit = is_file($file) ? extract_method($file, 'edit') : null;
$delete = is_file($file) ? extract_method($file, 'delete') : null;
$helper = is_file($file) ? extract_method($file, 'requireTagEventsView') : null;
if ($edit === null or $delete === null) {
  echo "FAIL - TagsController has no edit()/delete()\n";
  exit(1);
}
if ($helper === null) {
  $helper = 'private function requireTagEventsView($tagId) {}';
}

eval('class TagsHarness {
  public $request, $response, $Tag, $vars = array();
  function __construct() { $this->Tag = new FakeTagModel(); }
  function set($v, $value = null) { $this->vars = array_merge($this->vars, is_array($v) ? $v : array($v => $value)); }
  function pinRequestId($model, $id) { $model->id = $id; }
  function requestField($alias, $field) {
    $data = $this->request->data;
    if (!empty($data[$alias])) $data = is_array($data[$alias]) ? $data[$alias] : array();
    return isset($data[$field]) ? $data[$field] : null;
  }
  function requestAssociatedIds($alias, $assoc) {
    if (!isset($this->request->data[$assoc]) or !is_array($this->request->data[$assoc])) return null;
    $rows = $this->request->data[$assoc];
    if (isset($rows[$assoc])) $rows = $rows[$assoc];
    $ids = array();
    foreach ((array)$rows as $row) if (is_numeric($row)) $ids[] = intval($row);
    return $ids;
  }
  function eventLinksToSave($table, $key, $id, $eventIds) { return $eventIds; }
  '.$helper.' '.$edit.' '.$delete.' }');

function run($action, $method, $data) {
  global $user, $warnings;
  $user = new class { function canEdit($a) { return $GLOBALS['canEdit']; } };
  $warnings = array();
  $h = new TagsHarness();
  $h->request = new FakeRequest($method, $data);
  $h->response = new FakeResponse;
  try {
    if ($action == 'edit') $h->edit(7); else $h->delete(7);
  } catch (Throwable $e) {
    return array(get_class($e), $h, $warnings);
  }
  return array('ok', $h, $warnings);
}

$GLOBALS['canEdit'] = true;

# Renaming a tag on a hidden event is refused and changes nothing.
$GLOBALS['tagMonitors'] = array(7 => array(2));
$GLOBALS['visibleMonitors'] = array(1 => true, 2 => false);
$GLOBALS['queries'] = array();
list($r, $h, $w) = run('edit', 'PUT', array('Tag' => array('Name' => 'new')));
check('rename of a tag on a hidden event is refused', $r, 'UnauthorizedException');
check('refused rename does not save', $h->Tag->saved, null);
check('refused rename writes nothing', $GLOBALS['queries'], array());

# Renaming a tag whose events are all on visible monitors still saves.
$GLOBALS['tagMonitors'] = array(7 => array(1));
$GLOBALS['queries'] = array();
list($r, $h, $w) = run('edit', 'PUT', array('Tag' => array('Name' => 'new')));
check('rename of a tag on a visible event saves', $r, 'ok');
check('visible rename answers Saved', isset($h->vars['message']) ? $h->vars['message'] : null, 'Saved');
check('visible rename saves the name', $h->Tag->saved, array('Tag' => array('Name' => 'new')));

# An event list edit is not a rename: hidden links are preserved, not refused.
$GLOBALS['tagMonitors'] = array(7 => array(2));
$GLOBALS['queries'] = array();
list($r, $h, $w) = run('edit', 'PUT', array('Event' => array(1)));
check('an event list edit of a tag on a hidden event is allowed', $r, 'ok');
check('an event list edit does not rename', $h->Tag->saved, array('Event' => array('Event' => array(1))));

# Deleting a tag on a hidden event is refused and changes nothing.
$GLOBALS['tagMonitors'] = array(7 => array(1, 2));
$GLOBALS['queries'] = array();
list($r, $h, $w) = run('delete', 'DELETE', array());
check('delete of a tag on a hidden event is refused', $r, 'UnauthorizedException');
check('refused delete does not delete the tag', $h->Tag->deleted, false);
check('refused delete writes nothing', $GLOBALS['queries'], array());

# Deleting a tag whose events are all on visible monitors still works.
$GLOBALS['tagMonitors'] = array(7 => array(1));
$GLOBALS['queries'] = array();
list($r, $h, $w) = run('delete', 'DELETE', array());
check('delete of a tag on a visible event succeeds', $r, 'ok');
check('visible delete deletes the tag', $h->Tag->deleted, true);
check('visible delete answers Deleted', isset($h->vars['message']) ? $h->vars['message'] : null, 'Deleted');
check('visible delete removes the event links', $GLOBALS['queries'],
  array(array('DELETE FROM `Events_Tags` WHERE `TagId`=?', array(7))));

# An unused tag has no monitors to check and can be deleted.
$GLOBALS['tagMonitors'] = array(7 => array());
$GLOBALS['queries'] = array();
list($r, $h, $w) = run('delete', 'DELETE', array());
check('delete of an unused tag succeeds', $r, 'ok');
check('unused delete deletes the tag', $h->Tag->deleted, true);

# With authentication off there is no user, and the checks above treat that as
# unrestricted, as the controller's other permission checks do.
$GLOBALS['tagMonitors'] = array(7 => array(2));
$GLOBALS['queries'] = array();
$h = new TagsHarness();
$h->request = new FakeRequest('PUT', array('Tag' => array('Name' => 'new')));
$h->response = new FakeResponse;
$user = null;
try {
  $h->edit(7);
  $r = 'ok';
} catch (Throwable $e) {
  $r = get_class($e);
}
check('with no authenticated user the rename is allowed', $r, 'ok');

# Events=Edit is still required.
$GLOBALS['tagMonitors'] = array(7 => array(1));
$GLOBALS['visibleMonitors'] = array(1 => true);
$GLOBALS['canEdit'] = false;
list($r) = run('edit', 'PUT', array('Tag' => array('Name' => 'new')));
check('rename still needs Events edit', $r, 'UnauthorizedException');
list($r) = run('delete', 'DELETE', array());
check('delete still needs Events edit', $r, 'UnauthorizedException');

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
