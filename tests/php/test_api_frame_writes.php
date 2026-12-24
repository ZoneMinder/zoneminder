<?php
// FramesController (API) let any user who could view events add, edit and delete frames of
// any event. Each needs edit on the frame's event, and on the event the request moves the
// frame to. The frame written is the one in the URL. refs GHSA-993c-fc6p-hpxg
//
// The methods are taken from the source and run against a Frame model whose save() goes
// through Cake's own set() and _setAliasData(), taken from lib/Cake.
//
// Run as: php tests/php/test_api_frame_writes.php [root]   (root defaults to the repo)

namespace {
error_reporting(E_ALL & ~E_DEPRECATED);
$root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';

class BadRequestException extends Exception {}
class UnauthorizedException extends Exception {}
class NotFoundException extends Exception {}
function __($s) { return $s; }

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).")\n"; }
}
function extract_method($source, $signature) {
  $start = strpos($source, $signature);
  if ($start === false) return '';
  $start = strrpos(substr($source, 0, $start), "\n") + 1;
  $depth = 0;
  for ($i = strpos($source, '{', $start); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  return substr($source, $start, $i - $start + 1);
}

$frames = file_get_contents($root.'/web/api/app/Controller/FramesController.php');
$model = file_get_contents($root.'/web/api/lib/Cake/Model/Model.php');
$eventphp = file_get_contents($root.'/web/includes/Event.php');

eval('class CakeFrameSet { public $alias = "Frame", $primaryKey = "Id", $id, $data = array(), $validationErrors = array();
  function getAssociated() { return array("Event" => "belongsTo"); }
  function schema() { return array_fill_keys(array("Id", "EventId", "FrameId", "Type", "Score"), array()); }
  function deconstruct($field, $value) { return $value; }
  '.extract_method($model, 'public function set(').' '.extract_method($model, 'protected function _setAliasData(').' }');

// Events 1 and 2 are on monitors 1 and 2. Frame 10 is of event 1, frame 20 of event 2.
class FakeEventModel {
  public $recursive;
  function find($type, $options = array()) {
    if ($type == 'list') return array();
    $id = $options['conditions']['Event.Id'];
    return ($id == 1 or $id == 2) ? array('Event' => array('Id' => $id, 'MonitorId' => $id)) : array();
  }
}
class FakeFrame {
  public $id, $primaryKey = 'Id', $recursive, $Event, $done = 'nothing';
  function __construct() { $this->Event = new FakeEventModel(); }
  function exists($id = null) { return in_array($id === null ? $this->id : $id, array(10, 20)); }
  function create() { $this->id = false; }
  function find($type, $options) {
    $id = $options['conditions']['Frame.Id'];
    return array('Frame' => array('Id' => $id, 'EventId' => $id == 10 ? 1 : 2));
  }
  function save($data) {
    $m = new CakeFrameSet();
    $m->id = $this->id;
    $m->set($data);
    $this->done = array('save', $m->id, isset($m->data['Frame']['EventId']) ? $m->data['Frame']['EventId'] : null);
    return true;
  }
  function delete() { $this->done = array('delete', $this->id); return true; }
}
class FakeRequest {
  public $data;
  private $method;
  function __construct($method, $data) { $this->method = $method; $this->data = $data; }
  function is($types) { return in_array($this->method, (array)$types); }
  function allowMethod() {}
}

$methods = '';
foreach (array('function requireEventEdit(', 'function frameEventId(', 'function requestEventId(', 'function pinRequestId(',
    'public function add(', 'public function edit(', 'public function delete(') as $sig) {
  $methods .= extract_method($frames, $sig)."\n";
}
eval('class FramesHarness { public $request, $Frame, $Event;
  function set($v) {}
  function flash($m, $o) { return $m; }
  function loadModel($m) { $this->$m = new FakeEventModel(); }
  '.$methods.' }');

eval('namespace ZM; class Event { public $MonitorId, $Id;
  function __construct($row) { $this->Id = $row["Id"]; $this->MonitorId = $row["MonitorId"]; }
  '.extract_method($eventphp, 'function canEdit($u=null)').' }');

function run($action, $body, $id = null, $events = 'Edit') {
  $GLOBALS['user'] = $events === null ? null : array('Events' => $events, 'MonitorIds' => '1');
  $h = new FramesHarness();
  $h->request = new FakeRequest($action == 'edit' ? 'put' : 'post', $body);
  $h->Frame = new FakeFrame();
  try {
    if ($action == 'add') $h->add(); else $h->$action($id);
  } catch (Exception $e) {
    return get_class($e);
  }
  return $h->Frame->done;
}

$denied = 'UnauthorizedException';
check('add: a viewer cannot add a frame', run('add', array('Frame' => array('EventId' => 1)), null, 'View'), $denied);
check('add: refused for an event of another monitor', run('add', array('Frame' => array('EventId' => 2))), $denied);
check('add: refused for a top-level EventId of another monitor', run('add', array('EventId' => 2)), $denied);
check('add: refused with an empty Frame and an EventId of another monitor', run('add', array('Frame' => array(), 'EventId' => 2)), $denied);
check('add: needs an EventId', run('add', array('Frame' => array('Score' => 1))), 'BadRequestException');
check('add: an array EventId is a bad request', run('add', array('Frame' => array('EventId' => array(1, 2)))), 'BadRequestException');
check('add: an event that does not exist is refused', run('add', array('Frame' => array('EventId' => 7))), 'NotFoundException');
check('add: works for an event the user may edit', run('add', array('Frame' => array('EventId' => 1))), array('save', false, 1));
check('add: an Id naming an existing frame saves a new one', run('add', array('Frame' => array('Id' => 20, 'EventId' => 1))), array('save', false, 1));

check('edit: a viewer cannot edit a frame', run('edit', array('Frame' => array('Score' => 1)), 10, 'View'), $denied);
check('edit: refused for a frame of another monitor', run('edit', array('Frame' => array('Score' => 1)), 20), $denied);
check('edit: a frame cannot be moved to an event of another monitor', run('edit', array('Frame' => array('EventId' => 2)), 10), $denied);
check('edit: an Id naming another frame still saves frame 10', run('edit', array('Frame' => array('Id' => 20, 'Score' => 1)), 10), array('save', 10, null));
check('edit: works for a frame the user may edit', run('edit', array('Frame' => array('Score' => 1)), 10), array('save', 10, null));

check('delete: a viewer cannot delete a frame', run('delete', array(), 10, 'View'), $denied);
check('delete: refused for a frame of another monitor', run('delete', array(), 20), $denied);
check('delete: works for a frame the user may edit', run('delete', array(), 10), array('delete', 10));

check('with auth off a frame can still be added', run('add', array('Frame' => array('EventId' => 1)), null, null), array('save', false, 1));
check('with auth off a frame can still be deleted', run('delete', array(), 20, null), array('delete', 20));

exit($failures ? 1 : 0);
}
