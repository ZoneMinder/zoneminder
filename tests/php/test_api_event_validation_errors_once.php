<?php
// A failed API event add answered with each validation message twice, for example
// {"DefaultVideo":["DefaultVideo must be a filename without a path","DefaultVideo must be a filename without a path"]}.
// add() asked $this->Event->validates() for the reason after save() had already failed, and Cake's validates() adds
// its messages to the errors the model already holds. add() now answers with $this->Event->validationErrors, which
// the failed save() has filled, as edit() does.
//
// EventsController can't be loaded without CakePHP, so add() and edit() are taken from the source and run against a
// model that behaves as Cake does: save() validates and leaves its messages in validationErrors, and a later
// validates() appends the same messages again. Run for a save that fails validation, one that fails with no message
// and one that works.
//   php tests/php/test_api_event_validation_errors_once.php [root]

error_reporting(E_ALL);
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';

$passes = 0;
$failures = 0;
function check($name, $got, $want) {
  global $passes, $failures;
  if ($got === $want) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".json_encode($got)." want ".json_encode($want).")\n"; }
}

eval('namespace ZM {
  class Event {
    public function __construct($row = null) {}
    public function canEdit() { return true; }
  }
}');
foreach (array('BadRequestException', 'UnauthorizedException', 'NotFoundException') as $c) {
  if (!class_exists($c)) eval("class $c extends Exception {}");
}
function __($s) { return $s; }

class FakeResponse { public $status = 200; function statusCode($c = null) { if ($c) $this->status = $c; return $this->status; } }
class FakeRequest {
  public $data, $params = array('named' => array());
  private $method;
  function __construct($method, $data) { $this->method = $method; $this->data = $data; }
  function is($type) { return in_array(strtolower($this->method), array_map('strtolower', (array)$type)); }
  function allowMethod() { return true; }
}

// A model with Cake's accumulating validates().
class FakeModel {
  public $id = false, $recursive = -1, $primaryKey = 'Id', $validationErrors = array();
  public $mode = 'invalid';   // invalid: save() fails validation; plain: save() fails with no message; valid
  public $errors = array('DefaultVideo' => array('DefaultVideo must be a filename without a path'));
  public $revalidated = 0;
  function create() { $this->id = false; }
  function exists($id = null) { return true; }
  function save($data = null) {
    if ($this->mode == 'invalid') { $this->addErrors(); return false; }
    if ($this->mode == 'plain') return false;
    $this->id = 5;
    return array('Event' => array('Id' => 5));
  }
  function addErrors() { foreach ($this->errors as $f => $m) foreach ($m as $msg) $this->validationErrors[$f][] = $msg; }
  function validates($options = array()) { $this->revalidated++; if ($this->mode == 'invalid') $this->addErrors(); return !$this->validationErrors; }
  function find($type, $options = array()) { return array('Event' => array('Id' => 1, 'MonitorId' => 1)); }
}

function source_of($file, $name) {
  $source = file_get_contents($file);
  $pos = strpos($source, "function $name(");
  if ($pos === false) return null;
  $depth = 0;
  for ($i = strpos($source, '{', $pos); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  $code = substr($source, $pos, $i - $pos + 1);
  return preg_replace('/^\s*require_once\b.*;\s*$/m', '', $code);
}

$dir = "$root/web/api/app/Controller";
$code = '';
foreach (array('add', 'edit') as $m) {
  $src = source_of("$dir/EventsController.php", $m);
  if ($src === null) { echo "not ok - no $m() in EventsController.php\n"; exit(1); }
  $code .= 'public '.$src."\n";
}
eval("class EventsHarness { public \$request, \$response, \$Event, \$vars = array();
  function set(\$v, \$value = null) { \$this->vars = array_merge(\$this->vars, is_array(\$v) ? \$v : array(\$v => \$value)); }
  function pinRequestId(\$model, \$id) { \$model->id = \$id; }
  function requestField(\$alias, \$field) { return isset(\$this->request->data[\$field]) ? \$this->request->data[\$field] : null; }
  function requireMonitorView(\$id) {}
  $code }");

function run($method, $mode) {
  global $user;
  $user = null;
  $h = new EventsHarness();
  $h->request = new FakeRequest('POST', array('MonitorId' => 1, 'Name' => 'x'));
  $h->response = new FakeResponse();
  $h->Event = new FakeModel();
  $h->Event->mode = $mode;
  try { $h->$method($method == 'add' ? null : 1); } catch (Throwable $e) { return array(get_class($e).': '.$e->getMessage(), $h); }
  return array('ok', $h);
}

$once = array('DefaultVideo' => array('DefaultVideo must be a filename without a path'));
foreach (array('add', 'edit') as $method) {
  list($res, $h) = run($method, 'invalid');
  check("$method with a failed validation runs", $res, 'ok');
  check("$method with a failed validation answers 400", $h->response->status, 400);
  check("$method with a failed validation does not validate again", $h->Event->revalidated, 0);
  check("$method with a failed validation lists each message once", $h->vars['message'], $once);

  list($res, $h) = run($method, 'plain');
  check("$method with a failed save and no message runs", $res, 'ok');
  check("$method with a failed save and no message answers 400", $h->response->status, 400);
  check("$method with a failed save and no message answers Error", $h->vars['message'], 'Error');

  list($res, $h) = run($method, 'valid');
  check("$method with a good save runs", $res, 'ok');
  check("$method with a good save answers 200", $h->response->status, 200);
  check("$method with a good save answers Saved", $h->vars['message'], 'Saved');
}

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
