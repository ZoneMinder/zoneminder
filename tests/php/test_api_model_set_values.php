<?php
// AppModel::beforeValidate() must refuse a SET value with a member that is not in the column's
// list, so an invalid Monitors.Triggers gets a field error rather than a MySQL 500.
//   php tests/php/test_api_model_set_values.php

class App { public static function uses($class, $package) {} }
class Model {
  public $alias = 'Thing';
  public $primaryKey = 'Id';
  public $data = array();
  public $invalid = array();
  public function schema() {
    return array(
      'Triggers' => array('type' => "set('X10')", 'null' => false),
      'Flags' => array('type' => "set('a','b','c')", 'null' => false),
    );
  }
  public function invalidate($field, $message) { $this->invalid[$field] = $message; }
}
require_once __DIR__.'/../../web/api/app/Model/AppModel.php';

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

function accepted($field, $value) {
  $m = new AppModel();
  $m->data = array('Thing' => array($field => $value));
  $m->beforeValidate();
  return !isset($m->invalid[$field]);
}

check('empty SET value is accepted', accepted('Triggers', ''), true);
check('SET member is accepted', accepted('Triggers', 'X10'), true);
check('SET member matches without regard to case', accepted('Triggers', 'x10'), true);
check('unknown SET member is refused', accepted('Triggers', 'Bogus'), false);
check('list with an unknown SET member is refused', accepted('Triggers', 'X10,Bogus'), false);
check('numeric SET bitmask in range is accepted', accepted('Triggers', '1'), true);
check('numeric SET bitmask out of range is refused', accepted('Triggers', '2'), false);
check('SET list is accepted', accepted('Flags', 'a,c'), true);
check('padded SET list members are accepted', accepted('Flags', 'a, c'), true);
check('SET list with an unknown member is refused', accepted('Flags', 'a,d'), false);
check('three member SET bitmask in range is accepted', accepted('Flags', '7'), true);
check('three member SET bitmask out of range is refused', accepted('Flags', '8'), false);

echo "\n".($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
