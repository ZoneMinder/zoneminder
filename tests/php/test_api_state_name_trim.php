<?php
// State::beforeValidate() trims Name before the notBlank, reserved and duplicate rules run,
// as the web action (includes/actions/state.php) does. A padded reserved name such as
// "  stop  " was accepted by the API and saved with its padding.
//   php tests/php/test_api_state_name_trim.php [root]

class App { public static function uses($class, $package) {} }
class AppModel {
  public function beforeValidate($options = array()) { return true; }
}

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
require_once __DIR__.'/../../web/api/lib/Cake/Utility/Validation.php';
require_once $root.'/web/api/app/Model/State.php';

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$model = new State();
$model->alias = 'State';

function validated_name($model, $name) {
  $model->data = array('State' => array('Name' => $name));
  $model->beforeValidate();
  return $model->data['State']['Name'];
}

check('a padded ordinary name is trimmed', validated_name($model, '  night  '), 'night');
check('a padded reserved name is trimmed', validated_name($model, '  stop  '), 'stop');
check('whitespace-only name becomes blank', validated_name($model, '   '), '');

$rule = $model->validate['Name']['notReserved']['rule'];
$trimmed = validated_name($model, '  stop  ');
check('a padded reserved name is refused', preg_match($rule[1], $trimmed) === 1, false);
check('a blank name is refused', Validation::notBlank(validated_name($model, '   ')), false);

echo "\n".($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
