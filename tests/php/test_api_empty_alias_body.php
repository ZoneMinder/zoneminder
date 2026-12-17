<?php
// EventDataController::requireRequestEventDataEdit() and ZonesController::requestMonitorId()
// read the ids to check from $data[<alias>] whenever it was an array, an empty one
// included. Cake's Model::set() does the opposite with an empty alias: it moves the
// top-level fields under it and saves those. So {"EventData":[],"EventId":<denied>,
// "MonitorId":<denied>} passed the checks with nothing to check and re-pointed the row
// onto a denied event and monitor; {"Zone":[],"MonitorId":<denied>} moved a zone onto
// a denied monitor (GHSA-vgq7-r9mf-hr64).
//
// The helpers and AppController::requestField() are taken from the source, and so are
// Cake's own Model::set() and _setAliasData(), so the test compares the id the check saw
// with the id save() would write.
//
// Run as: php tests/php/test_api_empty_alias_body.php [root]   (root defaults to the repo)

namespace {

$root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';

class BadRequestException extends Exception {}
class UnauthorizedException extends Exception {}
class NotFoundException extends Exception {}
function __($s) { return $s; }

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

function extract_method($source, $signature) {
  $start = strpos($source, $signature);
  if ($start === false) {
    echo "FAIL - cannot find $signature\n";
    exit(1);
  }
  // Back up to the start of the line so the visibility keyword comes along.
  $start = strrpos(substr($source, 0, $start), "\n") + 1;
  $depth = 0;
  for ($i = strpos($source, '{', $start); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  return substr($source, $start, $i - $start + 1);
}

$app = file_get_contents($root.'/web/api/app/Controller/AppController.php');
$eventData = file_get_contents($root.'/web/api/app/Controller/EventDataController.php');
$zones = file_get_contents($root.'/web/api/app/Controller/ZonesController.php');
$model = file_get_contents($root.'/web/api/lib/Cake/Model/Model.php');

$requestField = extract_method($app, 'function requestField(');
$requireRequestEventDataEdit = extract_method($eventData, 'function requireRequestEventDataEdit(');
$requestMonitorId = extract_method($zones, 'function requestMonitorId(');
$set = extract_method($model, 'public function set(');
$setAliasData = extract_method($model, 'protected function _setAliasData(');

// Cake's set() and _setAliasData() on a model with the given alias and columns.
eval('class CakeModelSet { public $alias, $primaryKey = "Id", $id, $data = array(), $validationErrors = array();
  private $columns;
  function __construct($alias, $columns) { $this->alias = $alias; $this->columns = $columns; }
  function getAssociated() { return array("Event" => "belongsTo", "Monitor" => "belongsTo"); }
  function schema() { return array_fill_keys($this->columns, array()); }
  function deconstruct($field, $value) { return $value; }
  '.$set.' '.$setAliasData.' }');

// What save() would write for $field of $alias, from the request body.
function saved($alias, $columns, $body, $field) {
  $m = new CakeModelSet($alias, $columns);
  $m->set($body);
  return isset($m->data[$alias][$field]) ? $m->data[$alias][$field] : null;
}

class FakeEventModel {
  public $recursive;
  function find($type, $options) {
    $id = $options['conditions']['Event.Id'];
    return in_array($id, array(100, 200)) ? array('Event' => array('Id' => $id, 'MonitorId' => $id == 100 ? 1 : 2)) : null;
  }
}

// User 3 may see monitor 1 only: event 100 is on monitor 1, event 200 on monitor 2.
class FakeUser {
  function unviewableMonitorIds() { return array(2); }
  function viewableMonitorIds() { return array(1); }
}

eval('class EventDataHarness { public $request, $Event; public $checked = array();
  function loadModel($name) { $this->Event = new FakeEventModel(); }
  '.$requestField.' '.$requireRequestEventDataEdit.'
  function call($required) { $this->requireRequestEventDataEdit($required); } }');

eval('class ZonesHarness { public $request; '.$requestField.' '.$requestMonitorId.'
  function call() { return $this->requestMonitorId(); } }');

}

namespace ZM {
class Event {
  private $row;
  function __construct($row) { $this->row = $row; }
  function canEdit() { return $this->row['MonitorId'] == 1; }
}
}

namespace {

$user = new FakeUser();
$eventDataColumns = array('Id', 'EventId', 'MonitorId', 'FrameId', 'Timestamp', 'Data');
$zoneColumns = array('Id', 'MonitorId', 'Name', 'Type', 'Coords');

function event_data_check($body, $required = false) {
  $h = new EventDataHarness();
  $h->request = new stdClass();
  $h->request->data = $body;
  try {
    $h->call($required);
    return 'allowed';
  } catch (Exception $e) {
    return get_class($e);
  }
}

function zone_monitor($body) {
  $h = new ZonesHarness();
  $h->request = new stdClass();
  $h->request->data = $body;
  try {
    return $h->call();
  } catch (Exception $e) {
    return get_class($e);
  }
}

echo "EventData: the body is checked as save() will read it\n";
$cases = array(
  'nested ids' => array('EventData' => array('EventId' => 200, 'MonitorId' => 2)),
  'top-level ids' => array('EventId' => 200, 'MonitorId' => 2),
  'an empty EventData before the ids' => array('EventData' => array(), 'EventId' => 200, 'MonitorId' => 2),
  'an empty EventData object before the ids' => json_decode('{"EventData":{},"EventId":200,"MonitorId":2}', true),
);
foreach ($cases as $name => $body) {
  check("$name: save() would write the denied event", saved('EventData', $eventDataColumns, $body, 'EventId'), 200);
  check("$name: a denied event and monitor are refused", event_data_check($body), 'UnauthorizedException');
}
$body = array('EventData' => array(), 'EventId' => 100, 'MonitorId' => 1);
check('an empty EventData with allowed ids is allowed', event_data_check($body), 'allowed');
$body = array('EventData' => array(), 'EventId' => 100, 'MonitorId' => 2);
check('an empty EventData with an allowed event on a denied monitor is refused', event_data_check($body), 'UnauthorizedException');
$body = array('EventId' => 200, 'MonitorId' => 2, 'EventData' => array());
check('an empty EventData after the ids: save() writes nothing', saved('EventData', $eventDataColumns, $body, 'EventId'), null);
check('an empty EventData after the ids is still checked, and refused', event_data_check($body), 'UnauthorizedException');
check('add: an empty EventData and no EventId is a bad request', event_data_check(array('EventData' => array()), true), 'BadRequestException');

echo "Zones: the MonitorId checked is the one save() will write\n";
$cases = array(
  'nested MonitorId' => array('Zone' => array('MonitorId' => '2')),
  'top-level MonitorId' => array('MonitorId' => '2'),
  'an empty Zone before the MonitorId' => array('Zone' => array(), 'MonitorId' => '2'),
);
foreach ($cases as $name => $body) {
  check("$name: save() would write monitor 2", saved('Zone', $zoneColumns, $body, 'MonitorId'), '2');
  check("$name: requestMonitorId() returns it", zone_monitor($body), '2');
}
check('no MonitorId gives null', zone_monitor(array('Zone' => array('Name' => 'x'))), null);
check('an array MonitorId inside Zone is still a bad request', zone_monitor(array('Zone' => array('MonitorId' => array('Id' => 5)))), 'BadRequestException');
check('an array MonitorId beside an empty Zone is a bad request', zone_monitor(array('Zone' => array(), 'MonitorId' => array('Id' => 5))), 'BadRequestException');

exit($failures ? 1 : 0);
}
