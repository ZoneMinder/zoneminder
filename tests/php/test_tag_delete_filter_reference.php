<?php
// Deleting a tag must also consider Filters.AutoTagId. That column has no
// foreign key, so a filter can keep naming a tag after it is gone. zmfilter then
// runs an INSERT IGNORE into Events_Tags, the foreign key rejects the missing
// tag, and the event is never tagged on every match.
//
// Both the ajax tag delete and the REST API delete are exercised with a stubbed
// database.
//
// Run as: php tests/php/test_tag_delete_filter_reference.php [repo root]

class Done extends Exception {}

$GLOBALS['canEdit'] = true;
$GLOBALS['tags'] = array(2 => array('Id' => 2, 'Name' => 'used'));
$GLOBALS['event_tags'] = array();   // TagIds that are on events
$GLOBALS['filter_tags'] = array();  // AutoTagIds named by filters
$GLOBALS['queries'] = array();

function canView($area) { return true; }
function canEdit($area) { return $GLOBALS['canEdit']; }
function visibleMonitor($m) { return true; }
function validHtmlStr($s) { return $s; }
function validCardinal($v) { return is_scalar($v) ? preg_replace('/\D/', '', $v) : ''; }
function __($s) { return $s; }
function ajaxError($m) { $GLOBALS['out'] = array('error' => $m); throw new Done(); }
function ajaxResponse($r = false) { $GLOBALS['out'] = array('ok' => $r); throw new Done(); }
function dbFetchAll($sql, $col = null, $params = array()) { return array(); }
function dbQuery($sql, $params = array()) { $GLOBALS['queries'][] = array($sql, $params); return true; }
function dbFetchOne($sql, $col = null, $params = array()) {
  $id = isset($params[0]) ? $params[0] : null;
  if (strpos($sql, 'FROM Tags WHERE Id = ?') !== false) {
    return isset($GLOBALS['tags'][$id]) ? array('Id' => $id) : false;
  }
  if (strpos($sql, 'FROM Events_Tags WHERE TagId') !== false) {
    return in_array($id, $GLOBALS['event_tags']) ? array('TagId' => $id) : false;
  }
  // Only a filter with the AutoTag action on counts
  if (strpos($sql, 'FROM Filters WHERE AutoTag = 1 AND AutoTagId') !== false) {
    return in_array($id, $GLOBALS['filter_tags']) ? array('Id' => 1) : false;
  }
  return false;
}

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) {
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$user = new class { function Id() { return 1; } };

function runAjax($request) {
  global $user, $root;
  $GLOBALS['out'] = null;
  $GLOBALS['queries'] = array();
  $_REQUEST = $request;
  try {
    include $root.'/web/ajax/tags.php';
  } catch (Done $e) {
  }
  return $GLOBALS['out'];
}

$GLOBALS['filter_tags'] = array(2);
$out = runAjax(array('action' => 'deletetag', 'tid' => '2'));
check('ajax refuses a tag a filter still uses', isset($out['error']), true);
check('ajax does not delete a tag a filter still uses', $GLOBALS['queries'], array());

$GLOBALS['filter_tags'] = array();
$out = runAjax(array('action' => 'deletetag', 'tid' => '2'));
check('ajax deletes a tag no filter uses', isset($out['ok']), true);
check('ajax runs the delete when no filter uses the tag', count($GLOBALS['queries']), 1);

$GLOBALS['filter_tags'] = array(2);
$GLOBALS['event_tags'] = array(2);
$out = runAjax(array('action' => 'deletetag', 'tid' => '2'));
check('ajax still refuses a tag on events', isset($out['error']), true);

// The REST API checks the same filter reference.
class BadRequestException extends Exception {}
class NotFoundException extends Exception {}
class UnauthorizedException extends Exception {}
class InternalErrorException extends Exception {}

$source = file_get_contents($root.'/web/api/app/Controller/TagsController.php');
$start = strpos($source, 'public function delete(');
if ($start === false) { echo "FAIL - API delete() not found\n"; exit(1); }
$open = strpos($source, '{', $start);
$depth = 0;
for ($i = $open; $i < strlen($source); $i++) {
  if ($source[$i] == '{') $depth++;
  else if ($source[$i] == '}' && --$depth == 0) break;
}
$method = substr($source, $start, $i - $start + 1);

class FakeRequest {
  function allowMethod() {}
}
class FakeTagModel {
  public $id;
  public $deleted = false;
  function exists() { return true; }
  function unbindModel($a, $b) {}
  function delete() { $this->deleted = true; return true; }
}
class FakeUser {
  function canEdit($a) { return true; }
}

eval('class FakeTagCtl {
  public $Tag;
  public $request;
  public $deleted = false;
  function set($a) { $this->deleted = true; }
  // The per-monitor visibility check (#8917) is covered by test_api_tag_edit_delete_visibility.php.
  function requireTagEventsView($tagId) {}
  '.$method.'
}');

function apiDelete($id) {
  global $user;
  $user = new FakeUser();
  $c = new FakeTagCtl();
  $c->request = new FakeRequest();
  $c->Tag = new FakeTagModel();
  try {
    $c->delete($id);
  } catch (Exception $e) {
    return get_class($e);
  }
  return 'deleted';
}

$GLOBALS['filter_tags'] = array(2);
check('API refuses a tag a filter still uses', apiDelete(2), 'BadRequestException');
$GLOBALS['filter_tags'] = array();
check('API deletes a tag no filter uses', apiDelete(2), 'deleted');

// Removing the tag from its last event must not delete a tag a filter applies.
$event_source = file_get_contents($root.'/web/ajax/event.php');
preg_match('/case \'removetag\' :(.*?)\n    break;/s', $event_source, $m);
function dbNumRows($sql, $params = array()) {
  if (strpos($sql, 'DELETE FROM Tags') === 0) $GLOBALS['tag_rows_deleted'][] = $params[0];
  return strpos($sql, 'SELECT * FROM Events_Tags') === 0 ? 0 : 1;
}
function removeTag($tagId, $code) {
  $Event = new class { function Id() { return 3; } };
  $_REQUEST = array('tid' => $tagId);
  $GLOBALS['tag_rows_deleted'] = array();
  try { eval($code); } catch (Done $e) {}
  return $GLOBALS['tag_rows_deleted'];
}
$GLOBALS['filter_tags'] = array(7);
check('removing the last use keeps a tag a filter applies', removeTag(7, $m[1]), array());
check('removing the last use deletes a tag no filter applies', removeTag(8, $m[1]), array('8'));

exit($failures ? 1 : 0);
