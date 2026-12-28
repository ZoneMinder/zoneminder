<?php
// A boolean column is written by Cake as 1 for every value that is not empty or 0, so the text
// "false" (what a form-encoded request sends), "0.0" or "maybe" switched a flag on, for example
// Storage Enabled. AppModel::beforeValidate() now turns the words true and false into 1 and 0
// and refuses any other value that is not 0, 1 or empty. JSON true and false, 0, 1 and "" are
// unchanged. The Cake model is stubbed, so this runs from a source checkout:
//   php tests/php/test_api_model_boolean_strings.php

class App { public static function uses($class, $package) {} }
class Model {
  public $alias = 'Thing';
  public $primaryKey = 'Id';
  public $data = array();
  public $invalid = array();
  public function schema() {
    return array(
      'Id' => array('type' => 'integer', 'null' => false),
      'Enabled' => array('type' => 'boolean', 'null' => false),
      'Count' => array('type' => 'integer', 'null' => true),
    );
  }
  public function invalidate($field, $message) { $this->invalid[$field] = $message; }
}
require_once __DIR__.'/../../web/api/app/Model/AppModel.php';

$passes = 0;
$failures = 0;
function check($name, $got, $expected) {
  global $passes, $failures;
  if ($got === $expected) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".var_export($got, true)." expected ".var_export($expected, true).")\n"; }
}

// [refused, value Cake will write]
function run($field, $value) {
  $m = new AppModel();
  $m->data = array('Thing' => array($field => $value));
  $m->beforeValidate();
  return array(isset($m->invalid[$field]), $m->data['Thing'][$field]);
}

check("'false' is written as 0", run('Enabled', 'false'), array(false, 0));
check("'FALSE' is written as 0", run('Enabled', 'FALSE'), array(false, 0));
check("'true' is written as 1", run('Enabled', 'true'), array(false, 1));
check("'True' is written as 1", run('Enabled', 'True'), array(false, 1));
check("'maybe' is refused", run('Enabled', 'maybe')[0], true);
check("'0.0' is refused", run('Enabled', '0.0')[0], true);
check("'2' is refused", run('Enabled', '2')[0], true);
check('2 is refused', run('Enabled', 2)[0], true);
check("'on' is refused", run('Enabled', 'on')[0], true);
check('JSON true is unchanged', run('Enabled', true), array(false, true));
check('JSON false is unchanged', run('Enabled', false), array(false, false));
check('1 is unchanged', run('Enabled', 1), array(false, 1));
check('0 is unchanged', run('Enabled', 0), array(false, 0));
check("'1' is unchanged", run('Enabled', '1'), array(false, '1'));
check("'0' is unchanged", run('Enabled', '0'), array(false, '0'));
check("'' is unchanged", run('Enabled', ''), array(false, ''));
check('other columns are unaffected', run('Count', 'false')[0], true);
check('a number column still takes 5', run('Count', '5'), array(false, '5'));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
