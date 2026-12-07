<?php
// SnapshotsController::edit() and TagsController::edit() replace the record's event links with the
// Event list in the request. An entry that is no id, such as {"Event":["not-an-id"]}, was skipped,
// so the edit answered Saved and removed every link. Both now pass refuseNonIds=true to
// requestAssociatedIds(), as GroupsController::edit() does, and answer 400 and save nothing.
// A valid list and an empty list still save.
//
// The controllers can't be loaded without CakePHP, so edit() and the real requestAssociatedIds()
// and eventLinksToSave() helpers are taken from the source and run against stubs.
// Run as: php tests/php/test_api_snapshot_tag_edit_non_ids.php [root]   (root defaults to the repo)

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
if (!function_exists('__')) { function __($s) { return $s; } }
// eventLinksToSave() asks the database for the current links.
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
  function exists($id = null) { return true; }
  function save($data = null) {
    $this->saved = $data;
    if ($this->saveResult) { if (!$this->id) $this->id = 42; }
    return $this->saveResult;
  }
  function findById($id) { return array($this->alias => array('Id' => $id)); }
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

$app = $root.'/web/api/app/Controller/AppController.php';
$requestAssociatedIds = is_file($app) ? extract_method($app, 'requestAssociatedIds') : null;
$eventLinksToSave = is_file($app) ? extract_method($app, 'eventLinksToSave') : null;
$requestField = is_file($app) ? extract_method($app, 'requestField') : null;

$controllers = array(
  'SnapshotsHarness' => array($root.'/web/api/app/Controller/SnapshotsController.php', 'Snapshot', 'SnapshotId'),
  'TagsHarness' => array($root.'/web/api/app/Controller/TagsController.php', 'Tag', 'TagId'),
);
if ($requestAssociatedIds === null or $eventLinksToSave === null or $requestField === null) {
  $failures++;
  echo "FAIL - no requestAssociatedIds()/eventLinksToSave() in $app\n";
  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit(1);
}

$classes = array();
foreach ($controllers as $class => $c) {
  list($file, $alias, $foreignKey) = $c;
  $edit = is_file($file) ? extract_method($file, 'edit') : null;
  if ($edit === null) {
    $failures++;
    echo "FAIL - no edit() in $file\n";
    continue;
  }
  eval('class '.$class.' {
    public $request, $'.$alias.', $vars = array();
    function set($v, $value = null) { $this->vars = array_merge($this->vars, is_array($v) ? $v : array($v => $value)); }
    function pinRequestId($model, $id) { $model->id = $id; }
    private function requireEventsView($ids) {}
    private function requireTagEventsView($id) {}
    '.$requestAssociatedIds.' '.$eventLinksToSave.' '.$requestField.' '.$edit.' }');
  $classes[] = array($class, $alias, $foreignKey);
}
if ($failures) { echo $failures ? "\n$failures failed\n" : "\nall passed\n"; exit(1); }

function outcome($class, $alias, $foreignKey, $data) {
  global $user, $warnings;
  $user = null;
  $warnings = array();
  $h = new $class();
  $h->request = new FakeRequest('PUT', $data);
  $h->$alias = new FakeModel($alias);
  $h->$alias->hasAndBelongsToMany = array('Event' => array('foreignKey' => $foreignKey, 'associationForeignKey' => 'EventId'));
  try {
    $h->edit(7);
  } catch (Throwable $e) {
    return array(get_class($e), null, null, $warnings);
  }
  return array('ok', isset($h->$alias->saved['Event']) ? $h->$alias->saved['Event'] : null,
               isset($h->vars['message']) ? $h->vars['message'] : null, $warnings);
}

foreach ($classes as $c) {
  list($class, $alias, $foreignKey) = $c;
  $label = $alias;
  $refused = array('BadRequestException', null, null, array());
  check("$label: a non-id entry is refused and saves nothing", outcome($class, $alias, $foreignKey, array('Event' => array('not-an-id'))), $refused);
  check("$label: a non-id among ids is refused", outcome($class, $alias, $foreignKey, array('Event' => array(3, 'abc', 4))), $refused);
  check("$label: ids are saved", outcome($class, $alias, $foreignKey, array('Event' => array(3, '4'))), array('ok', array('Event' => array(3, 4)), 'Saved', array()));
  check("$label: an empty list still saves", outcome($class, $alias, $foreignKey, array('Event' => array())), array('ok', array('Event' => array()), 'Saved', array()));
}

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
