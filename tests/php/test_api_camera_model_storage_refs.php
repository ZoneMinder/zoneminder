<?php
// Models.ManufacturerId and Storage.ServerId have no foreign key, so an API add or edit that named a manufacturer
// or a server that does not exist was saved (200) and left a model that no manufacturer lists, or a storage area
// whose load logs "No Server record found". CameraModel and Storage now refuse a new or changed id that matches no
// row, on add and on edit, with a validation error, as Monitor does for its ManufacturerId, ModelId, ServerId and
// StorageId. None and an existing id are accepted as before. An edit that sends back the value the row being edited
// already holds (a stored id that matches no row, or a stored 0) is not a change and is accepted. For Storage 0 is
// also none (the default row has ServerId 0), while a model's ManufacturerId of 0 matches no manufacturer.
//
// The Cake model is stubbed, so this runs from a source checkout:
//   php tests/php/test_api_camera_model_storage_refs.php [repo-root]

$passes = 0;
$failures = 0;
function check($name, $got, $want) {
  global $passes, $failures;
  if ($got === $want) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$root = isset($argv[1]) ? $argv[1] : realpath(__DIR__.'/../..');

class App { public static function uses($class, $package) {} }
class FakeTable {
  public $alias, $ids;
  public function __construct($alias, $ids) { $this->alias = $alias; $this->ids = $ids; }
  public function find($type, $options) {
    $id = $options['conditions'][$this->alias.'.Id'];
    return in_array((string)$id, $this->ids, true) ? array($this->alias => array('Id' => $id)) : array();
  }
}
class AppModel {
  public $id = false;
  public $data = array();
  public $alias = '';
  public $rows = array();
  public $Manufacturer;
  public $Server;
  public function __construct() {
    $this->Manufacturer = new FakeTable('Manufacturer', array('2', '5'));
    $this->Server = new FakeTable('Server', array('1', '3'));
  }
  // As Cake: with no id set the first row is read, a missing row or a NULL column gives false.
  public function field($name) {
    $row = in_array($this->id, array(false, null), true) ? reset($this->rows) : (isset($this->rows[$this->id]) ? $this->rows[$this->id] : false);
    return ($row !== false and isset($row[$name])) ? $row[$name] : false;
  }
}
foreach (array('CameraModel', 'Storage') as $class) require_once "$root/web/api/app/Model/$class.php";

// The rule the model's validation list holds for $field under the name $key, as Cake would call it.
function rule_of($model, $field, $key) {
  $def = isset($model->validate[$field][$key]) ? $model->validate[$field][$key] : null;
  return $def === null ? null : $def['rule'][0];
}

foreach (array(
  array('CameraModel', 'ManufacturerId', 'manufacturerExists', 'Manufacturer', false),
  array('Storage', 'ServerId', 'serverExists', 'Server', true),
) as $case) {
  list($class, $field, $method, $table, $zeroIsNone) = $case;
  $m = new $class();
  check("$class validates $field with $method", rule_of($m, $field, 'exists'), $method);
  // Row 1 holds an id that matches no row (777), row 2 holds 0, row 3 holds NULL, row 4 holds an existing id.
  $existing = $table == 'Manufacturer' ? array('2', '5') : array('1', '3');
  $m->rows = array(1 => array($field => 777), 2 => array($field => 0), 3 => array($field => null), 4 => array($field => (int)$existing[0]));
  $ok = function($value, $id = false) use ($m, $method, $field) {
    $m->id = $id;
    return method_exists($m, $method) ? $m->$method(array($field => $value)) : null;
  };
  // Add: no row is being edited, so a stored value is never compared (field() would read the first row).
  check("$class add $field null is accepted", $ok(null), true);
  check("$class add $field empty string is accepted", $ok(''), true);
  check("$class add $field empty list is left to AppModel", $ok(array()), true);
  check("$class add $field nested list is left to AppModel", $ok(array('a' => array('b' => 1))), true);
  check("$class add $field $existing[0] that exists is accepted", $ok($existing[0]), true);
  check("$class add $field $existing[1] given as a number is accepted", $ok((int)$existing[1]), true);
  check("$class add $field 77 that does not exist is refused", $ok('77'), false);
  check("$class add $field 77 given as a number is refused", $ok(77), false);
  check("$class add $field 777 is refused although the first row holds it", $ok(777), false);
  check("$class add $field 0 as a string is ".($zeroIsNone ? 'none, accepted' : 'no manufacturer, refused'), $ok('0'), $zeroIsNone);
  check("$class add $field 0 as a number is ".($zeroIsNone ? 'none, accepted' : 'no manufacturer, refused'), $ok(0), $zeroIsNone);
  // Edit of row 1 (stored 777), row 2 (stored 0), row 3 (stored NULL).
  check("$class edit sending back the stored unknown $field 777 is accepted", $ok(777, 1), true);
  check("$class edit sending back the stored unknown $field '777' is accepted", $ok('777', 1), true);
  check("$class edit changing the stored $field to another unknown id is refused", $ok(778, 1), false);
  check("$class edit changing a stored 0 to an unknown id is refused", $ok(777, 2), false);
  check("$class edit changing $field to an existing id is accepted", $ok($existing[1], 1), true);
  check("$class edit with stored 0 sending 0 is ".($zeroIsNone ? 'none, accepted' : 'accepted, unchanged'), $ok(0, 2), true);
  check("$class edit with stored 0 sending '0' is ".($zeroIsNone ? 'none, accepted' : 'accepted, unchanged'), $ok('0', 2), true);
  check("$class edit with stored NULL sending an unknown id is refused", $ok(777, 3), false);
  check("$class edit with stored NULL sending '0' is ".($zeroIsNone ? 'none, accepted' : 'refused, not a match'), $ok('0', 3), $zeroIsNone);
  check("$class edit of another row does not take 777 from row 1", $ok(777, 4), false);
  check("$class edit of a row that does not exist does not match", $ok(777, 99), false);
  check("$class edit with a list is left to AppModel", $ok(array(777), 1), true);
  check("$class edit keeping an existing id is accepted", $ok((int)$existing[0], 4), true);
}

// A model whose manufacturer does not exist stops at that rule instead of going on to the uniqueness lookup.
$m = new CameraModel();
check('CameraModel stops after the manufacturer rule fails', !empty($m->validate['ManufacturerId']['exists']['last']), true);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
