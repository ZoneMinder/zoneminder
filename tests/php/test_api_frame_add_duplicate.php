<?php
// A frame is keyed on (EventId, FrameId), so POST /frames with a pair that already exists, or a second add that
// leaves FrameId out (saved as the column default, 0), hit MySQL's duplicate key error and answered a 500. Frame
// now refuses the pair with a validation error. An edit leaves EventId out and is not checked, and a frame with
// a new pair, a new EventId or a new FrameId is accepted as before.
// The Cake model is stubbed (find() counts rows of an in-memory table) and Cake's own Validation class is used:
//   php tests/php/test_api_frame_add_duplicate.php

class App { public static function uses($class, $package) {} }
class AppModel {
  public $alias = '';
  public $validate = array();
  public $data = array();
  public $rows = array();
  public function schema($field = null) {
    $schema = array('EventId' => array('type' => 'integer', 'default' => null), 'FrameId' => array('type' => 'integer', 'default' => '0'));
    return $field === null ? $schema : $schema[$field];
  }
  public function find($type, $options) {
    $n = 0;
    foreach ($this->rows as $row) {
      foreach ($options['conditions'] as $key => $value) {
        if ($row[substr($key, strlen('Frame.'))] != $value) continue 2;
      }
      $n++;
    }
    return $n;
  }
}
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
require_once $root.'/web/api/lib/Cake/Utility/Validation.php';
require_once $root.'/web/api/app/Model/Frame.php';

$passes = 0;
$failures = 0;
function check($name, $got, $expected) {
  global $passes, $failures;
  if ($got === $expected) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".var_export($got, true)." expected ".var_export($expected, true).")\n"; }
}

// Whether every rule on $field accepts the request $data, run the way Cake runs them.
function accepts($model, $field, $data) {
  $model->data = array('Frame' => $data);
  foreach ($model->validate[$field] as $set) {
    if (!array_key_exists($field, $data)) continue;
    $rule = (array)$set['rule'];
    $method = array_shift($rule);
    if (method_exists($model, $method)) $ok = $model->$method(array($field => $data[$field]), ...$rule);
    else $ok = Validation::$method($data[$field], ...$rule);
    if ($ok !== true) return false;
  }
  return true;
}

$frame = new Frame();
$frame->alias = 'Frame';
$frame->rows = array(array('EventId' => 1, 'FrameId' => 1), array('EventId' => 1, 'FrameId' => 2), array('EventId' => 2, 'FrameId' => 1));

check('a new FrameId in a known event is accepted', accepts($frame, 'EventId', array('EventId' => 1, 'FrameId' => 3, 'Type' => 'Normal')), true);
check('the same FrameId in another event is accepted', accepts($frame, 'EventId', array('EventId' => 3, 'FrameId' => 1)), true);
check('an existing pair is refused', accepts($frame, 'EventId', array('EventId' => 1, 'FrameId' => 1)), false);
check('an existing pair given as strings is refused', accepts($frame, 'EventId', array('EventId' => '2', 'FrameId' => '1')), false);
check('a missing FrameId is the default 0, free the first time', accepts($frame, 'EventId', array('EventId' => 1)), true);
$frame->rows[] = array('EventId' => 1, 'FrameId' => 0);
check('a missing FrameId is refused once frame 0 exists', accepts($frame, 'EventId', array('EventId' => 1)), false);
check('an explicit 0 is refused once frame 0 exists', accepts($frame, 'EventId', array('EventId' => 1, 'FrameId' => 0)), false);
check('an edit without EventId is not checked', accepts($frame, 'EventId', array('FrameId' => 1, 'Score' => 5)), true);
check('a blank EventId is left to the notBlank rule', accepts($frame, 'EventId', array('EventId' => '', 'FrameId' => 1)), false);
// The rule called on its own, for values accepts() would stop on; null when the model has no such rule.
function rule_on($frame, $data, $check) {
  $frame->data = array('Frame' => $data);
  return method_exists($frame, 'frameKeyFree') ? $frame->frameKeyFree($check) : null;
}
check('a blank FrameId is not a duplicate', rule_on($frame, array('EventId' => 1, 'FrameId' => ''), array('EventId' => 1)), true);
check('a list FrameId is left to AppModel', rule_on($frame, array('EventId' => 1, 'FrameId' => array(1)), array('EventId' => 1)), true);
check('a list EventId is left to AppModel', rule_on($frame, array('EventId' => array(1), 'FrameId' => 1), array('EventId' => array(1))), true);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
?>
