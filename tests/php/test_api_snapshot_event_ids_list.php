<?php
// POST /api/snapshots reads EventIds as a comma separated string and links those events. A JSON list,
// {"EventIds":[1,2]}, was not read: the snapshot was saved with no events and the answer was "Saved". A list now
// takes the path the string takes: the numeric entries are linked, after the check that the user may view each event.
//
// SnapshotsController can't be loaded without CakePHP, so add() and the AppController helpers it calls are taken
// from the source and run against stubs that record the event ids checked and the data saved.
//   php tests/php/test_api_snapshot_event_ids_list.php [root]

error_reporting(E_ALL);
$root = isset($argv[1]) ? rtrim($argv[1], '/\\') : dirname(__DIR__, 2);

$passes = 0;
$failures = 0;
function check($name, $got, $want) {
  global $passes, $failures;
  if ($got === $want) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".json_encode($got)." want ".json_encode($want).")\n"; }
}

foreach (array('BadRequestException', 'UnauthorizedException', 'NotFoundException') as $c) {
  if (!class_exists($c)) eval("class $c extends Exception {}");
}
function __($s) { return $s; }

class FakeRequest {
  public $data;
  function __construct($data) { $this->data = $data; }
  function is($type) { return in_array('post', array_map('strtolower', (array)$type)); }
}
class FakeResponse { public $status = 200; function statusCode($c = null) { if ($c) $this->status = $c; return $this->status; } }
class FakeSnapshot {
  public $id = 7, $validationErrors = array(), $saved = null;
  public $hasAndBelongsToMany = array('Event' => array('associationForeignKey' => 'EventId'));
  function create() {}
  function saveAssociated($data, $options = array()) { $this->saved = $data; return true; }
}

function source_of($file, $name) {
  $source = file_get_contents($file);
  $pos = strpos($source, "function $name(");
  if ($pos === false) { echo "not ok - no $name() in $file\n"; exit(1); }
  $depth = 0;
  for ($i = strpos($source, '{', $pos); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  return preg_replace('/^\s*require_once\b.*;\s*$/m', '', substr($source, $pos, $i - $pos + 1));
}

$dir = "$root/web/api/app/Controller";
$helpers = '';
foreach (array('requestField', 'requestAssociatedIds') as $name) $helpers .= 'protected '.source_of("$dir/AppController.php", $name)."\n";
$add = 'public '.source_of("$dir/SnapshotsController.php", 'add');
eval("class SnapshotsHarness { public \$request, \$response, \$Snapshot, \$vars = array(), \$checked = null;
  function set(\$v, \$value = null) { \$this->vars = array_merge(\$this->vars, is_array(\$v) ? \$v : array(\$v => \$value)); }
  function pinRequestId(\$model, \$id) {}
  function requireEventsView(\$ids) { \$this->checked = \$ids; }
  $helpers
  $add }");

// What add() saves and checks for a request body
function run($data) {
  global $user;
  $user = null;
  $h = new SnapshotsHarness();
  $h->request = new FakeRequest($data);
  $h->response = new FakeResponse();
  $h->Snapshot = new FakeSnapshot();
  try { $h->add(); } catch (Throwable $e) { return array(get_class($e).': '.$e->getMessage(), null, null); }
  return array($h->vars['message'], $h->checked, isset($h->Snapshot->saved['Event']) ? $h->Snapshot->saved['Event'] : null);
}

$linked = array('Saved', array(1, 2), array('Event' => array(1, 2)));
$none = array('Saved', null, null);
$cases = array(
  'a string' => array(array('Name' => 'x', 'EventIds' => '1,2'), $linked),
  'a list' => array(array('Name' => 'x', 'EventIds' => array(1, 2)), $linked),
  'a list of strings' => array(array('Name' => 'x', 'EventIds' => array('1', '2')), $linked),
  'a list under Snapshot' => array(array('Snapshot' => array('Name' => 'x', 'EventIds' => array(1, 2))), $linked),
  'a list with entries that are not ids' => array(array('Name' => 'x', 'EventIds' => array(1, 'x', array(2), null, 2, true)), $linked),
  'an Event list' => array(array('Name' => 'x', 'Event' => array(1, 2)), $linked),
  'a list with no id' => array(array('Name' => 'x', 'EventIds' => array('x', array(1))), $none),
  'an empty list' => array(array('Name' => 'x', 'EventIds' => array()), $none),
  'an empty string' => array(array('Name' => 'x', 'EventIds' => ''), $none),
  'no EventIds' => array(array('Name' => 'x'), $none),
);
foreach ($cases as $name => $case) {
  list($data, $want) = $case;
  check("EventIds as $name: answer, ids checked, events saved", run($data), $want);
}

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
