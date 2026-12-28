<?php
// TagsController::index() adds the Events_Tags and Events joins when the filter holds Events.Id, but
// looked for the bare key. buildFilter() puts an operator into the key and writes a list as
// array('Events.Id IN' => list) under a numeric key, so tags/index/Events.Id >=:2 or Events.Id IN:1,2
// left Events.Id in the WHERE clause with no join: "Unknown column 'Events.Id'", a 500. Any Events.Id
// term now adds the join, and the comma list given to a plain Events.Id still becomes a list.
// index() is run against stubs and the conditions and joins given to find() are checked.
//   php tests/php/test_api_tags_index_events_id_operator.php

$root = dirname(__DIR__, 2);

class BadRequestException extends Exception {}
class UnauthorizedException extends Exception {}
class Component {}
class App { static function uses() {} }
function __($s) { return $s; }

class StubTag {
  public $recursive;
  public $calls = array();
  function schema() {
    $cols = array('Id', 'Name', 'CreateDate', 'CreatedBy', 'LastAssignedDate');
    return array_combine($cols, $cols);
  }
  function find($type, $settings) { $this->calls[] = $settings; return array(); }
}
class StubComponents {
  function load($name) { return new FilterComponent(); }
}
class StubRequest {
  public $params = array('named' => array());
}
class AppController {
  public $request;
  public $Components;
  public $FilterComponent;
  public $Tag;
  function __construct() {
    $this->request = new StubRequest();
    $this->Components = new StubComponents();
    $this->Tag = new StubTag();
  }
  function viewableMonitorCondition($f) { return array(); }
  function set($v) {}
}

function load_php($file) {
  $src = file_get_contents($file);
  if ($src === false) {
    fwrite(STDERR, "cannot read $file\n");
    exit(2);
  }
  $src = preg_replace('/^<\?php/', '', $src);
  return preg_replace('/\?>\s*$/', '', $src);
}
eval('namespace ZM; function Debug($m) {}');
eval(load_php($root . '/web/api/app/Controller/Component/FilterComponent.php'));
eval(load_php($root . '/web/api/app/Controller/TagsController.php'));

$failures = 0;
$passes = 0;
function check($name, $ok, $detail = '') {
  global $failures, $passes;
  if ($ok) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name" . ($detail !== '' ? ": $detail" : '') . "\n"; }
}

// Run index() with named parameters; the settings of the tag find, or the exception message.
function run_index($named) {
  $c = new TagsController();
  $c->request->params['named'] = $named;
  try {
    $c->index();
  } catch (Exception $e) {
    return get_class($e) . ': ' . $e->getMessage();
  }
  return end($c->Tag->calls);
}

function joins_of($settings, $table) {
  $n = 0;
  foreach (isset($settings['joins']) ? $settings['joins'] : array() as $j) {
    if ($j['table'] === $table) $n++;
  }
  return $n;
}

foreach (array(
  'a plain value' => array('Events.Id' => '5'),
  'a comma list' => array('Events.Id' => '5,6'),
  'an operator' => array('Events.Id >=' => '5'),
  'IN' => array('Events.Id IN' => '5,6'),
  '!=' => array('Events.Id !=' => '5'),
) as $label => $named) {
  $r = run_index($named);
  check("Events.Id with $label is accepted", is_array($r), is_string($r) ? $r : '');
  if (is_array($r)) {
    check("Events.Id with $label joins Events once", joins_of($r, 'Events') === 1 and joins_of($r, 'Events_Tags') === 1, var_export($r['joins'], true));
  }
}

$r = run_index(array('Events.Id' => '5,6'));
check('a comma list on a plain Events.Id is still a list', is_array($r) and $r['conditions']['Events.Id'] === array(5, 6), is_array($r) ? var_export($r['conditions'], true) : $r);

$r = run_index(array('Name' => 'car'));
check('a filter without Events.Id adds no join', is_array($r) and joins_of($r, 'Events') === 0 and joins_of($r, 'Events_Tags') === 0);
$r = run_index(array());
check('no filter adds no join', is_array($r) and joins_of($r, 'Events') === 0);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
