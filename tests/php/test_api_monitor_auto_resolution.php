<?php
// A Width and Height of 0 mean that zmc takes the size from the camera (issue #14). The API
// accepts that for an Ffmpeg or Local monitor and refuses it for any other type. LastWidth and
// LastHeight are zmc's: a client that reads a monitor, edits a field and sends the whole row
// back must not undo a size detected in between.
//
// The model runs against a stub AppModel.
//
//   php tests/php/test_api_monitor_auto_resolution.php [repo-root]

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

list($errors) = validate(false, $none + $ffmpeg);
check('a new Ffmpeg monitor may leave the size to the camera', $errors, array());
list($errors) = validate(false, $none + array('Type' => 'Local'));
check('and so may a Local one', $errors, array());
foreach (array('', null) as $blank) {
  list($errors, $saved) = validate(false, array('Width' => $blank, 'Height' => $blank) + $ffmpeg);
  check(var_export($blank, true).' is saved as 0', array($errors, $saved['Width'], $saved['Height']), array(array(), 0, 0));
}
list($errors, $saved) = validate(false, array('Width' => 640, 'Height' => 480) + $ffmpeg);
check('a size is kept', array($errors, $saved['Width']), array(array(), 640));
list($errors) = validate(false, array('Width' => -5, 'Height' => -5) + $ffmpeg);
check('a negative size is refused', $errors, $both);
list($errors) = validate(false, array('Width' => 'wide', 'Height' => 'high') + $ffmpeg);
check('and so is a word', $errors, $both);
list($errors) = validate(false, $none + array('Type' => 'Remote'));
check('another type needs a size', $errors, $both);
list($errors) = validate(false, $none);
check('a monitor of no given type needs a size', $errors, $both);

$auto = $none + $ffmpeg + array('LastWidth' => 1920, 'LastHeight' => 1080);
$manual = array('Width' => 640, 'Height' => 480) + $auto;
list($errors, $saved) = validate(3, array('Name' => 'Door', 'LastWidth' => 640, 'LastHeight' => 480) + $auto, $auto);
check('a whole row sent back is accepted', array($errors, $saved['Name']), array(array(), 'Door'));
check('without the last size', array_intersect_key($saved, array('LastWidth' => 1, 'LastHeight' => 1)), array());
list($errors, $saved) = validate(false, array('LastWidth' => 640, 'LastHeight' => 480) + $auto);
check('nor can a new monitor be given one', array_intersect_key($saved, array('LastWidth' => 1, 'LastHeight' => 1)), array());
list($errors, $saved) = validate(3, $none, $manual);
check('a typed size can be made automatic', array($errors, $saved['Width']), array(array(), 0));
list($errors, $saved) = validate(3, array('Width' => 640, 'Height' => 480), $auto);
check('and back', array($errors, $saved['Width']), array(array(), 640));
list($errors) = validate(3, $none, array('Type' => 'Remote') + $manual);
check('a stored monitor of another type still needs a size', $errors, $both);
list($errors) = validate(3, $none, array('Type' => 'Local') + $manual);
check('but a stored Local one does not', $errors, array());
list($errors) = validate(3, array('Type' => 'Remote'), $auto);
check('changing the type of an automatic monitor needs a size', $errors, $both);
list($errors) = validate(3, array('Type' => 'Remote', 'Width' => 640, 'Height' => 480), $auto);
check('which can be sent with it', $errors, array());
list($errors) = validate(3, array('Type' => 'Remote'), $manual);
check('a typed size will do', $errors, array());
list($errors, $saved) = validate(3, array('Name' => 'Door'), array('Type' => 'Local') + $auto);
check('an edit of something else is not refused', array($errors, $saved), array(array(), array('Name' => 'Door')));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
