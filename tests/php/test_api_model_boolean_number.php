<?php
// A JSON body can carry true and false. For a number column true counted as 1, but false was read
// as an empty string and AppModel::beforeValidate() refused it as "Enabled must be a number", so
// {"Enabled":false} could not be sent although {"Enabled":true} and {"Enabled":0} could. false is
// now the number 0 for a number column. Columns of other types, and every other value, are checked
// as before. The frames API writes its values without Model::save(), so its own copy of the request
// values goes through the same conversion.
// The Cake model is stubbed, so this runs from a source checkout:
//   php tests/php/test_api_model_boolean_number.php

class App { public static function uses($class, $package) {} }
class Model {
  public $alias = 'Thing';
  public $primaryKey = 'Id';
  public $data = array();
  public $invalid = array();
  public function schema() {
    return array(
      'Id' => array('type' => 'integer', 'null' => false),
      'Enabled' => array('type' => 'tinyinteger', 'null' => false, 'unsigned' => true),
      'Small' => array('type' => 'smallinteger', 'null' => true),
      'Count' => array('type' => 'integer', 'null' => true),
      'Big' => array('type' => 'biginteger', 'null' => true, 'unsigned' => true),
      'Ratio' => array('type' => 'float', 'null' => true),
      'Price' => array('type' => 'decimal', 'length' => '5,2', 'null' => true),
      'Seen' => array('type' => 'datetime', 'null' => false),
      'Method' => array('type' => "enum('Local','Remote')", 'null' => false),
      'Flag' => array('type' => 'boolean', 'null' => false),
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

function run($field, $value) {
  $m = new AppModel();
  $m->data = array('Thing' => array($field => $value));
  $m->beforeValidate();
  return array(isset($m->invalid[$field]), $m->data['Thing'][$field]);
}

foreach (array('Enabled', 'Small', 'Count', 'Big', 'Ratio', 'Price') as $field) {
  check("false for $field is accepted as 0", run($field, false), array(false, 0));
  check("true for $field is accepted", run($field, true)[0], false);
  check("0 for $field is accepted", run($field, 0), array(false, 0));
  check("'0' for $field is accepted", run($field, '0'), array(false, '0'));
  check("1 for $field is accepted", run($field, 1), array(false, 1));
  check("'abc' for $field is still refused", run($field, 'abc'), array(true, 'abc'));
}
check('an empty string for a NOT NULL number is still refused', run('Enabled', ''), array(true, ''));
check('null for a NOT NULL number is still refused', run('Enabled', null), array(true, null));
check('null for a nullable number is still accepted', run('Count', null), array(false, null));
check('an empty list for a nullable number is still accepted', run('Count', array()), array(false, array()));
check('a list for a number is still refused', run('Count', array(1)), array(true, array(1)));
check('a number out of range is still refused', run('Enabled', 300), array(true, 300));

check('false for a datetime is still refused', run('Seen', false)[0], true);
check('true for a datetime is still refused', run('Seen', true)[0], true);
check('false for an enum is still refused', run('Method', false)[0], true);
check('true for an enum is still refused', run('Method', true)[0], true);
check('false for a boolean column is left alone', run('Flag', false), array(false, false));
check('true for a boolean column is left alone', run('Flag', true), array(false, true));

// FramesController::requestColumns() hands the values to the datasource as they are.
$source = file_get_contents(__DIR__.'/../../web/api/app/Controller/FramesController.php');
$pos = strpos($source, 'function requestColumns(');
$depth = 0;
for ($i = strpos($source, '{', $pos); $i < strlen($source); $i++) {
  if ($source[$i] == '{') $depth++;
  else if ($source[$i] == '}' && --$depth == 0) break;
}
eval('class FramesHarness { public $request, $Frame; public '.substr($source, $pos, $i - $pos + 1).' }');
function columns($data) {
  $h = new FramesHarness();
  $h->request = new stdClass();
  $h->request->data = array('Frame' => $data);
  $h->Frame = new AppModel();
  $h->Frame->alias = 'Frame';
  return $h->requestColumns();
}
check('frames: false for a number column is 0', columns(array('Count' => false, 'Ratio' => false)), array('Count' => 0, 'Ratio' => 0));
check('frames: true for a number column is 1', columns(array('Count' => true)), array('Count' => 1));
check('frames: numbers and strings are passed as given', columns(array('Count' => '5', 'Ratio' => 0.5, 'Method' => 'Local')), array('Count' => '5', 'Ratio' => 0.5, 'Method' => 'Local'));
check('frames: false for an enum column is passed on to be refused', columns(array('Method' => false)), array('Method' => false));
check('frames: a list is passed on to be refused', columns(array('Count' => array(1))), array('Count' => array(1)));
check('frames: null is passed on', columns(array('Count' => null)), array('Count' => null));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
?>
