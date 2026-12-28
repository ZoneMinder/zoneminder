<?php
// An API edit must not clear a monitor's Groups_Monitors links when the body is the
// record that GET returned (its Group list is the associated Group rows, not join rows).
//
// EventsController::edit() and MonitorsController::edit() passed the request body straight
// to Model::save(). Cake's _saveMulti() only recognises a Group entry that carries the
// associationForeignKey (or a nested join row); a Group row read back from GET has Id and
// Name only, so no newJoins are collected and, with unique => true, every Groups_Monitors
// row for the save id is deleted while the API answers Saved.
//
// The controllers can't be loaded without CakePHP, so edit() and the real
// requestAssociatedIds() helper are taken from the source and run against stubs. The model
// stub mirrors Model::_saveMulti() for the Group association so the assertions are about the
// links that remain, not about the shape of the array handed to save().
//
// Run as: php tests/php/test_api_edit_keeps_group_links.php [root]

error_reporting(E_ALL);
$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
foreach (array('NotFoundException', 'UnauthorizedException', 'BadRequestException', 'MethodNotAllowedException') as $c) {
  if (!class_exists($c)) eval("class $c extends Exception {}");
}
if (!function_exists('__')) { function __($s) { return $s; } }

// Model::_saveMulti() for one HABTM association. $data is the top-level entry after save()
// unwrapped a nested same-name list. A non-numeric row is a join id only when it carries the
// associationForeignKey (or a nested $join row that does), exactly as Cake reads it.
function save_multi($links, $id, $habtm, $data, $join = 'GroupsMonitor') {
  if (!array_key_exists('Group', $data)) return $links;
  $rows = $data['Group'];
  if (is_array($rows) && array_key_exists('Group', $rows)) $rows = $rows['Group'];
  $afk = $habtm['associationForeignKey'];
  $new = array();
  foreach ((array)$rows as $row) {
    if (is_numeric($row)) {
      $new[] = (int)$row;
    } elseif (is_array($row)) {
      if (isset($row[$afk])) {
        if (!empty($row['Id'])) $new[] = (int)$row[$afk];
      } elseif (isset($row[$join][$afk])) {
        if (!empty($row[$join]['Id'])) $new[] = (int)$row[$join][$afk];
      }
    }
  }
  if (!empty($habtm['unique'])) {
    $old = isset($links[$id]) ? $links[$id] : array();
    $kept = array_values(array_intersect($old, $new));
    foreach ($new as $j) if (!in_array($j, $kept)) $kept[] = $j;
    $links[$id] = $kept;
  }
  return $links;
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

class FakeRequest {
  public $data;
  private $method;
  function __construct($method, $data) { $this->method = $method; $this->data = $data; }
  function is($type) { return in_array(strtolower($this->method), array_map('strtolower', (array)$type)); }
  function allowMethod() { return true; }
}
class FakeResponse {
  public $status = 200;
  function statusCode($c = null) { if ($c) $this->status = $c; return $this->status; }
}

// ------------------------------- MonitorsController::edit() -------------------------------
$monitorEdit = extract_method($root.'/web/api/app/Controller/MonitorsController.php', 'edit');
$requestAssociatedIds = extract_method($root.'/web/api/app/Controller/AppController.php', 'requestAssociatedIds');
if ($monitorEdit === null or $requestAssociatedIds === null) {
  echo "FAIL - no MonitorsController::edit() or AppController::requestAssociatedIds()\n";
  exit(1);
}
// The real ZM\Monitor is replaced by the stub below; drop the require of includes/Monitor.php.
$monitorEdit = preg_replace('/^\s*require_once\b.*;\s*$/m', '', $monitorEdit);

if (!class_exists('ZM\Monitor')) {
  eval('namespace ZM; class Monitor {
    private $row;
    function __construct($row = array()) { $this->row = is_array($row) ? $row : array(); }
    function canEdit() { return true; }
    function commandFieldChangesNotAllowed($fields) { return array(); }
    function Type() { return isset($this->row["Type"]) ? $this->row["Type"] : "WebSite"; }
    function Capturing() { return "None"; }
    function Deleted() { return false; }
    function Controllable() { return false; }
    function zmcControl($cmd) {}
    function sendControlCommand($cmd) {}
  }');
}

class FakeMonitorModel {
  public $id = null;
  public $alias = 'Monitor';
  public $primaryKey = 'Id';
  public $validationErrors = array();
  public $hasAndBelongsToMany = array('Group' => array(
    'foreignKey' => 'MonitorId', 'associationForeignKey' => 'GroupId', 'unique' => true));
  public $row = array('Id' => 7, 'Name' => 'Front', 'Type' => 'WebSite', 'Width' => 640, 'Height' => 480);
  public $links = array();
  public $saved = null;
  function exists($id = null) { return true; }
  function find($type, $options = array()) { return array('Monitor' => $this->row); }
  function save($data = null) {
    $this->saved = $data;
    $this->links = save_multi($this->links, $this->id, $this->hasAndBelongsToMany['Group'], $data);
    return true;
  }
}

function monitor_harness($links, $data) {
  static $code = null;
  global $monitorEdit, $requestAssociatedIds;
  if ($code === null) {
    $code = 'class MonitorsHarness {
      public $request, $response, $Monitor, $vars = array();
      function set($v, $value = null) { $this->vars = array_merge($this->vars, is_array($v) ? $v : array($v => $value)); }
      function pinRequestId($model, $id) { $model->id = $id; }
      function requestCommandFields() { return array(); }
      function resizeZones($id, $old, $new) {}
      '.$requestAssociatedIds.' '.$monitorEdit.' }';
    eval($code);
  }
  $h = new MonitorsHarness();
  $h->request = new FakeRequest('put', $data);
  $h->response = new FakeResponse();
  $h->Monitor = new FakeMonitorModel();
  $h->Monitor->id = 7;
  $h->Monitor->links = $links;
  return $h;
}

// GET /api/monitors.json carries its Group list as Group rows with Id, not GroupId.
$h = monitor_harness(array(7 => array(5, 6)), array(
  'Monitor' => array('Id' => 7, 'Name' => 'Front door'),
  'Group' => array(array('Id' => 5, 'Name' => 'Front'), array('Id' => 6, 'Name' => 'Back')),
));
$h->edit(7);
check('monitor edit: a GET body keeps its group links', $h->Monitor->links[7], array(5, 6));
check('monitor edit: a GET body still saves the changed field', $h->Monitor->saved['Monitor']['Name'], 'Front door');
check('monitor edit: a GET body answers Saved', isset($h->vars['message']) ? $h->vars['message'] : null, 'Saved');

// An edit that names another list really changes the links.
$h = monitor_harness(array(7 => array(5, 6)), array(
  'Monitor' => array('Name' => 'Front door'),
  'Group' => array(array('Id' => 6, 'Name' => 'Back')),
));
$h->edit(7);
check('monitor edit: a different group list is applied', $h->Monitor->links[7], array(6));

// An explicit empty list still removes every link.
$h = monitor_harness(array(7 => array(5, 6)), array('Monitor' => array('Name' => 'Front door'), 'Group' => array()));
$h->edit(7);
check('monitor edit: an explicit empty list clears the links', $h->Monitor->links[7], array());

// No Group key leaves the links alone.
$h = monitor_harness(array(7 => array(5, 6)), array('Monitor' => array('Name' => 'Front door')));
$h->edit(7);
check('monitor edit: no Group key leaves the links alone', $h->Monitor->links[7], array(5, 6));

// -------------------------------- EventsController::edit() -------------------------------
$eventEdit = extract_method($root.'/web/api/app/Controller/EventsController.php', 'edit');
if ($eventEdit === null) {
  echo "FAIL - no EventsController::edit()\n";
  exit(1);
}

if (!class_exists('ZM\Event')) {
  eval('namespace ZM; class Event {
    public function __construct($row = null) {}
    public function canEdit() { return true; }
    public function canView() { return true; }
  }');
}

class FakeEventModel {
  public $id = null;
  public $alias = 'Event';
  public $primaryKey = 'Id';
  public $validationErrors = array();
  public $recursive = -1;
  // Event->Group joins Groups_Monitors through MonitorId on both sides; unique => true.
  public $hasAndBelongsToMany = array('Group' => array(
    'foreignKey' => 'MonitorId', 'associationForeignKey' => 'MonitorId', 'unique' => true));
  public $row = array('Id' => 7, 'MonitorId' => 1, 'Notes' => 'old');
  public $links = array();
  public $saved = null;
  function exists($id = null) { return true; }
  function find($type, $options = array()) { return array('Event' => $this->row); }
  function save($data = null) {
    $this->saved = $data;
    $this->links = save_multi($this->links, $this->id, $this->hasAndBelongsToMany['Group'], $data);
    return true;
  }
}

function event_harness($links, $data) {
  static $code = null;
  global $eventEdit;
  if ($code === null) {
    $code = 'class EventsHarness {
      public $request, $response, $Event, $vars = array();
      function set($v, $value = null) { $this->vars = array_merge($this->vars, is_array($v) ? $v : array($v => $value)); }
      function pinRequestId($model, $id) { $model->id = $id; }
      function requestField($alias, $field) {
        $data = $this->request->data;
        if (!empty($data[$alias])) $data = is_array($data[$alias]) ? $data[$alias] : array();
        return isset($data[$field]) ? $data[$field] : null;
      }
      function requireMonitorView($id) {}
      '.$eventEdit.' }';
    eval($code);
  }
  $h = new EventsHarness();
  $h->request = new FakeRequest('put', $data);
  $h->response = new FakeResponse();
  $h->Event = new FakeEventModel();
  $h->Event->id = 7;
  $h->Event->links = $links;
  return $h;
}

// GET /api/events/<id>.json sets recursive = 1, so its body can carry a top-level Group list
// of Group rows (Id, Name) with no join key. The event Id is 7, the same number as a monitor
// that belongs to groups 5 and 6, which is what save() would clear.
$h = event_harness(array(7 => array(5, 6)), array(
  'Event' => array('Notes' => 'new'),
  'Group' => array(array('Id' => 5, 'Name' => 'Front'), array('Id' => 6, 'Name' => 'Back')),
));
$h->edit(7);
check('event edit: a GET body keeps the monitor group links', $h->Event->links[7], array(5, 6));
check('event edit: a GET body still saves the changed field', $h->Event->saved['Event']['Notes'], 'new');
check('event edit: a GET body answers Saved', isset($h->vars['message']) ? $h->vars['message'] : null, 'Saved');

// An event edit never changes group membership, so even a different list must not rewrite it.
$h = event_harness(array(7 => array(5, 6)), array(
  'Event' => array('Notes' => 'new'),
  'Group' => array(array('Id' => 9, 'Name' => 'Other')),
));
$h->edit(7);
check('event edit: a different group list leaves the links alone', $h->Event->links[7], array(5, 6));

// The empty list a GET can return is the case that cleared every link.
$h = event_harness(array(7 => array(5, 6)), array('Event' => array('Notes' => 'new'), 'Group' => array()));
$h->edit(7);
check('event edit: an empty Group list leaves the links alone', $h->Event->links[7], array(5, 6));

// No Group key stays fine.
$h = event_harness(array(7 => array(5, 6)), array('Event' => array('Notes' => 'new')));
$h->edit(7);
check('event edit: no Group key leaves the links alone', $h->Event->links[7], array(5, 6));

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
