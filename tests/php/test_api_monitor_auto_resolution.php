<?php
// A monitor with AutoResolution takes its size from the camera (issue #14). The API accepts a
// Width and Height of 0 for one, which means not detected yet, and refuses it for any other.
// Once the monitor exists its size is zmc's to change: a client that reads a monitor, edits a
// field and sends the whole row back must not undo a size detected in between.
//
// The model runs against a stub AppModel. MonitorsController can't be loaded without CakePHP,
// so edit() is taken from the source.
//
//   php tests/php/test_api_monitor_auto_resolution.php [repo-root]

namespace ZM {
  class Monitor {
    function __construct($row) {}
    function canEdit() { return true; }
    function commandFieldChangesNotAllowed($fields) { return array(); }
    function Type() { return 'WebSite'; }
    function Capturing() { return 'None'; }
  }
}

namespace {
class App { public static function uses($class, $package) {} }
class AppModel {
  public $id = false;
  public $data = array();
  public $validationErrors = array();
  public static $stored = array();
  public function field($name) { return isset(self::$stored[$name]) ? self::$stored[$name] : false; }
  public function invalidate($field, $message) { $this->validationErrors[$field][] = $message; }
  public function beforeValidate($options = array()) { return true; }
}

$root = isset($argv[1]) ? $argv[1] : realpath(__DIR__.'/../..');
require_once "$root/web/api/app/Model/Monitor.php";

$passes = 0;
$failures = 0;
function check($name, $got, $want) {
  global $passes, $failures;
  if ($got === $want) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

// Validates as Cake does: beforeValidate(), then each rule whose field was sent.
// Returns the errors and what would be saved.
function validate($id, $data, $stored = array()) {
  $m = new Monitor();
  $m->id = $id;
  $m->data = array('Monitor' => $data);
  AppModel::$stored = $stored;
  $m->beforeValidate();
  foreach (array('Width', 'Height') as $field) {
    if (!array_key_exists($field, $m->data['Monitor'])) continue;
    $rule = $m->validate[$field]['rule'];
    $value = $m->data['Monitor'][$field];
    $ok = $rule[0] == 'comparison' ? $value > $rule[2] : $m->{$rule[0]}(array($field => $value));
    if (!$ok) $m->invalidate($field, $m->validate[$field]['message']);
  }
  return array($m->validationErrors, $m->data['Monitor']);
}

$none = array('Width' => 0, 'Height' => 0);
$both = array('Width' => array('Width must be greater than 0'), 'Height' => array('Height must be greater than 0'));
$ffmpeg = array('Type' => 'Ffmpeg');

list($errors) = validate(false, $none + $ffmpeg + array('AutoResolution' => 1));
check('a new Auto monitor may have no size', $errors, array());
list($errors) = validate(false, $none + $ffmpeg + array('AutoResolution' => true));
check('a JSON true turns Auto on', $errors, array());
list($errors, $saved) = validate(false, array('Width' => '', 'Height' => '') + $ffmpeg + array('AutoResolution' => 1));
check('a blank size of a new Auto monitor is accepted', $errors, array());
check('and saved as 0', array($saved['Width'], $saved['Height']), array(0, 0));
list($errors, $saved) = validate(false, array('Width' => 640, 'Height' => 480) + $ffmpeg + array('AutoResolution' => 1));
check('a size given to a new Auto monitor is kept', array($errors, $saved['Width']), array(array(), 640));

list($errors) = validate(false, $none + $ffmpeg + array('AutoResolution' => 0));
check('a new manual monitor needs a size', $errors, $both);
list($errors) = validate(false, $none + $ffmpeg);
check('a client that does not know about Auto needs a size', $errors, $both);
list($errors) = validate(false, array('Width' => -5, 'Height' => -5) + $ffmpeg + array('AutoResolution' => 1));
check('a negative size is refused with Auto too', $errors, $both);

$only = array('AutoResolution' => array('AutoResolution is only supported for Ffmpeg monitors'));
list($errors) = validate(false, array('Type' => 'Remote', 'Width' => 640, 'Height' => 480, 'AutoResolution' => 1));
check('Auto is refused for another type', $errors, $only);
list($errors) = validate(3, array('AutoResolution' => 1), array('Type' => 'Local', 'AutoResolution' => 0));
check('Auto is refused for a stored monitor of another type', $errors, $only);

$auto = array('Type' => 'Ffmpeg', 'AutoResolution' => 1, 'Width' => 1920, 'Height' => 1080);
list($errors, $saved) = validate(3, array('Width' => 640), $auto);
check('a Width sent for an Auto monitor is ignored', array($errors, $saved), array(array(), array()));
list($errors, $saved) = validate(3, array('Name' => 'Door', 'Width' => 0, 'Height' => 0) + $auto, $auto);
check('a whole row sent back does not undo the detected size',
  array($errors, isset($saved['Width']), isset($saved['Height']), $saved['Name']), array(array(), false, false, 'Door'));
list($errors, $saved) = validate(3, array('AutoResolution' => 0, 'Width' => 640, 'Height' => 480), $auto);
check('turning Auto off takes the size sent', array($errors, $saved['Width']), array(array(), 640));
list($errors) = validate(3, array('AutoResolution' => 0) + $none, $auto);
check('turning Auto off with no size is refused', $errors, $both);
$undetected = $none + $auto;
list($errors) = validate(3, array('AutoResolution' => 0), $undetected);
check('turning Auto off before the camera was seen needs a size', $errors, $both);
list($errors) = validate(3, array('Type' => 'Remote'), $undetected);
check('and so does changing the type', $errors, $both);
list($errors) = validate(3, array('AutoResolution' => 0), $auto);
check('turning Auto off keeps a detected size', $errors, array());
list($errors) = validate(3, array('Name' => 'Door'), array('AutoResolution' => 0) + $undetected);
check('an edit of something else is not refused', $errors, array());
list($errors, $saved) = validate(3, array('Type' => 'Remote', 'Width' => 640, 'Height' => 480), $auto);
check('changing the type turns Auto off', array($errors, isset($saved['AutoResolution']) ? $saved['AutoResolution'] : null, $saved['Width']), array(array(), 0, 640));
list($errors) = validate(3, array('Width' => 0), array('AutoResolution' => 0) + $auto);
check('a manual monitor still refuses a Width of 0', $errors, array('Width' => $both['Width']));

// edit() converts pixel zones when Auto is turned on.
function extractFunction($source, $signature) {
  $start = strpos($source, $signature);
  if ($start === false) { echo "FAIL - $signature not found\n"; exit(1); }
  $depth = 0;
  for ($i = strpos($source, '{', $start); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' and --$depth == 0) break;
  }
  return substr($source, $start, $i - $start + 1);
}
function __($s) { return $s; }
$converted = array();
function convertLegacyPixelZones($monitorId, $width, $height) {
  global $converted;
  $converted[] = array($monitorId, $width, $height);
}
class NotFoundException extends Exception {}
class FakeRequest {
  public $data = array();
  function is($types) { return true; }
}
class FakeModel {
  public $id;
  public $rows;
  function exists($id = null) { return true; }
  function find($type, $options) { return array('Monitor' => count($this->rows) > 1 ? array_shift($this->rows) : $this->rows[0]); }
  function save($data) { return true; }
}
$edit = extractFunction(file_get_contents("$root/web/api/app/Controller/MonitorsController.php"), 'public function edit(');
$edit = preg_replace("#require_once __DIR__ .'[^']*';#", '', $edit);
eval('class EditController {
  public $Monitor; public $request;
  function set($a) {}
  function requestCommandFields() { return array(); }
  function requestAssociatedIds($alias, $assoc, $refuse = false) {}
  function pinRequestId($model, $id) {}
  function resizeZones($id, $old, $new) {}
  '.$edit.'
}');
function conversions($before, $after) {
  global $converted;
  $converted = array();
  $c = new EditController();
  $c->Monitor = new FakeModel();
  $c->Monitor->rows = array($before, $after);
  $c->request = new FakeRequest();
  $c->edit(3);
  return $converted;
}
$manual = array('AutoResolution' => 0, 'Width' => 640, 'Height' => 480);
check('turning Auto on converts pixel zones at the stored size',
  conversions($manual, array('AutoResolution' => 1) + $manual), array(array(3, 640, 480)));
check('an edit that leaves Auto on does not', conversions(array('AutoResolution' => 1) + $manual, array('AutoResolution' => 1) + $manual), array());
check('nor does one of a manual monitor', conversions($manual, $manual), array());

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
}
