<?php
// The REST API checked only an option's type, so it stored 0 in ZM_WATCH_CHECK_INTERVAL and
// ZM_WATCH_MAX_DELAY, which the Options page refuses: zmwatch then loops on sleep(0) and restarts
// every capture daemon on every pass. The Cake model is stubbed over an in-memory Config table,
// and its Value rules are run the way Cake runs them:
//   php tests/php/test_api_config_minimums.php [repo root]

class App { public static function uses($class, $package) {} }
class Model {
  public $alias = 'Config';
  public $id = null;
  public $validate = array();
  public static $rows = array();
  public function find($type, $options) {
    $name = $options['conditions']['Config.Name'];
    return isset(self::$rows[$name]) ? array('Config' => self::$rows[$name] + array('Name' => $name)) : array();
  }
}
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
require_once $root.'/web/api/app/Model/AppModel.php';
require_once $root.'/web/api/app/Model/Config.php';

$passes = 0;
$failures = 0;
function check($name, $got, $expected) {
  global $passes, $failures;
  if ($got === $expected) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".var_export($got, true)." expected ".var_export($expected, true).")\n"; }
}

// Whether the Value rules accept $value for the option $name, as Cake's validation does.
function accepted($name, $value) {
  $config = new Config();
  $config->id = $name;
  $rules = isset($config->validate['Value']) ? $config->validate['Value'] : array();
  foreach ($rules as $rule) {
    $method = $rule['rule'][0];
    if ($config->$method(array('Value' => $value)) !== true) return false;
  }
  return true;
}

Model::$rows = array(
  'ZM_WATCH_CHECK_INTERVAL' => array('Value' => '10', 'Type' => 'integer', 'DefaultValue' => '10'),
  'ZM_WATCH_MAX_DELAY' => array('Value' => '45', 'Type' => 'decimal', 'DefaultValue' => '45'),
  'ZM_SOME_INTEGER' => array('Value' => '5', 'Type' => 'integer', 'DefaultValue' => '5'),
);

check('0 is refused for ZM_WATCH_CHECK_INTERVAL', accepted('ZM_WATCH_CHECK_INTERVAL', '0'), false);
check('-5 is refused for ZM_WATCH_CHECK_INTERVAL', accepted('ZM_WATCH_CHECK_INTERVAL', '-5'), false);
check('the minimum 1 is accepted for ZM_WATCH_CHECK_INTERVAL', accepted('ZM_WATCH_CHECK_INTERVAL', '1'), true);
check('the stored 10 is accepted for ZM_WATCH_CHECK_INTERVAL', accepted('ZM_WATCH_CHECK_INTERVAL', '10'), true);
check('0 is refused for ZM_WATCH_MAX_DELAY', accepted('ZM_WATCH_MAX_DELAY', '0'), false);
check('0.5 is refused for ZM_WATCH_MAX_DELAY', accepted('ZM_WATCH_MAX_DELAY', '0.5'), false);
check('the minimum 1 is accepted for ZM_WATCH_MAX_DELAY', accepted('ZM_WATCH_MAX_DELAY', '1'), true);
check('the stored 45 is accepted for ZM_WATCH_MAX_DELAY', accepted('ZM_WATCH_MAX_DELAY', '45'), true);
check('an unrelated integer option still accepts 0', accepted('ZM_SOME_INTEGER', '0'), true);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
