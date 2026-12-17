<?php
// ZonesController (API) checked the MonitorId in $data['Zone'] whenever it was an array,
// an empty one included, but Cake's Model::set() moves the top-level fields under an
// empty Zone and saves those: {"Zone":[],"MonitorId":<denied>} moved a zone onto a
// monitor the user may not edit (GHSA-vgq7-r9mf-hr64). set() also takes the row id from
// an Id in the body, so an edit authorized for one zone, or an add, could be written over
// another zone. And an array MonitorId was checked as a made-up monitor.
//
// add() and edit() are taken from the source and run against a Zone model whose save()
// goes through Cake's own set() and _setAliasData(), taken from lib/Cake.
//
// Run as: php tests/php/test_api_zone_body_ids.php [root]   (root defaults to the repo)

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
  if ($start === false) return '';
  $start = strrpos(substr($source, 0, $start), "\n") + 1;
  $depth = 0;
  for ($i = strpos($source, '{', $start); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  return substr($source, $start, $i - $start + 1);
}

$zones = file_get_contents($root.'/web/api/app/Controller/ZonesController.php');
$zones = preg_replace('/^\s*require_once\b.*$/m', '', $zones);
$model = file_get_contents($root.'/web/api/lib/Cake/Model/Model.php');

$methods = '';
foreach (array('function requestMonitorId(', 'function pinRequestId(', 'public function add(', 'public function edit(') as $sig) {
  $methods .= extract_method($zones, $sig)."\n";
}
$set = extract_method($model, 'public function set(');
$setAliasData = extract_method($model, 'protected function _setAliasData(');

// Cake's set() and _setAliasData() on the Zone model.
eval('class CakeZoneSet { public $alias = "Zone", $primaryKey = "Id", $id, $data = array(), $validationErrors = array();
  function getAssociated() { return array("Monitor" => "belongsTo"); }
  function schema() { return array_fill_keys(array("Id", "MonitorId", "Name", "Type", "Coords"), array()); }
  function deconstruct($field, $value) { return $value; }
  '.$set.' '.$setAliasData.' }');

// Zone 10 is on monitor 1, zone 20 on monitor 2.
class FakeZone {
  public $id, $alias = 'Zone', $primaryKey = 'Id', $recursive, $validationErrors = array();
  public $savedId = 'not saved', $savedMonitorId;
  function exists($id) { return in_array($id, array(10, 20)); }
  function create() { $this->id = false; }
  function validates() { return true; }
  function find($type, $options) {
    $id = $options['conditions']['Zone.Id'];
    return array('Zone' => array('Id' => $id, 'MonitorId' => $id == 10 ? 1 : 2));
  }
  function save($data) {
    $m = new CakeZoneSet();
    $m->id = $this->id;
    $m->set($data);
    $this->savedId = $m->id;
    $this->savedMonitorId = isset($m->data['Zone']['MonitorId']) ? $m->data['Zone']['MonitorId'] : null;
    return array('Zone' => array('Id' => $m->id ? $m->id : 30, 'MonitorId' => $this->savedMonitorId));
  }
}

class FakeRequest {
  public $data;
  private $method;
  function __construct($method, $data) { $this->method = $method; $this->data = $data; }
  function is($types) { return in_array($this->method, (array)$types); }
}

eval('class ZonesHarness { public $request, $Zone, $vars;
  function set($v) { $this->vars = $v; }
  // The user may edit monitor 1 only.
  private function requireMonitorEdit($monitorId) {
    if ($monitorId != 1) throw new UnauthorizedException("Insufficient Privileges");
  }
  private function zoneMonitorId($id) { return $id == 10 ? 1 : 2; }
  '.$methods.' }');

}

namespace ZM {
class Monitor {
  function __construct($id) {}
  function zmcControl($mode) {}
}
}

namespace {

$user = array('Monitors' => 'Edit');

function run($action, $body, $id = null) {
  $h = new ZonesHarness();
  $h->request = new FakeRequest($action == 'add' ? 'post' : 'put', $body);
  $h->Zone = new FakeZone();
  try {
    if ($action == 'add') $h->add(); else $h->edit($id);
  } catch (Exception $e) {
    return get_class($e);
  }
  return array($h->Zone->savedId, $h->Zone->savedMonitorId);
}

echo "the MonitorId checked is the one save() writes\n";
check('edit: a nested MonitorId the user may not edit is refused', run('edit', array('Zone' => array('MonitorId' => 2)), 10), 'UnauthorizedException');
check('edit: a top-level MonitorId the user may not edit is refused', run('edit', array('MonitorId' => 2), 10), 'UnauthorizedException');
check('edit: an empty Zone and a MonitorId the user may not edit is refused', run('edit', array('Zone' => array(), 'MonitorId' => 2), 10), 'UnauthorizedException');
check('add: an empty Zone and a MonitorId the user may not edit is refused', run('add', array('Zone' => array(), 'MonitorId' => 2)), 'UnauthorizedException');
check('edit: an empty Zone and an allowed MonitorId saves zone 10 on monitor 1', run('edit', array('Zone' => array(), 'MonitorId' => 1), 10), array(10, 1));
check('add: an array MonitorId is a bad request', run('add', array('Zone' => array('MonitorId' => array('Id' => 1)))), 'BadRequestException');

echo "the zone written is the one in the URL\n";
check('edit: a nested Id naming another zone still saves zone 10', run('edit', array('Zone' => array('Id' => 20, 'MonitorId' => 1)), 10), array(10, 1));
check('edit: a top-level Id naming another zone still saves zone 10', run('edit', array('Id' => 20, 'Name' => 'x'), 10), array(10, null));
check('add: an Id naming an existing zone saves a new zone', run('add', array('Zone' => array('Id' => 20, 'MonitorId' => 1))), array(false, 1));

exit($failures ? 1 : 0);
}
