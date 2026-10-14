<?php
// Security regression test: the configs API must not leak a secret option's value.
//
// configs/index/Name:ZM_AUTH_HASH_SECRET/Value LIKE:a%.json answered a row for a right guess
// and none for a wrong one: the answer's Value was blanked, but the WHERE clause still tested
// it. ConfigsController::index() now adds Private = 0 and Name NOT IN SECRET_NAMES whenever the
// filter tests Value; conditionsTestValue() decides that, so it must recognise every spelling
// FilterComponent::buildFilter() lets through.
//
// ConfigsController can't be loaded without CakePHP, so the method is taken from the source and
// run in a stand-in.
//
// Run as: php tests/php/test_api_config_secrets.php

$failures = 0;
$passes = 0;

function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

$source = file_get_contents(__DIR__.'/../../web/api/app/Controller/ConfigsController.php');
if (!preg_match('/^  private static function conditionsTestValue\(.*?^  }\n/ms', $source, $m)) {
  echo "FAIL - could not find conditionsTestValue in ConfigsController.php\n";
  exit(1);
}
eval('class ConfigsHarness { '.str_replace('private static function', 'public static function', $m[0]).' }');

function testsValue($conditions) {
  return ConfigsHarness::conditionsTestValue($conditions);
}

// Shapes as buildFilter() returns them.
check('Value LIKE', testsValue(array('Name' => 'ZM_AUTH_HASH_SECRET', 'Value LIKE' => 'a%')), true);
check('bare Value', testsValue(array('Value' => 'abc')), true);
check('Config.Value REGEXP', testsValue(array('Config.Value REGEXP' => '^a')), true);
check('lower case value <', testsValue(array('value <' => 'b')), true);
check('upper case CONFIG.VALUE', testsValue(array('CONFIG.VALUE >=' => 'a')), true);
check('Value IN (nested by buildFilter)', testsValue(array(array('Value IN' => array('a', 'b')))), true);
check('Name only', testsValue(array('Name' => 'ZM_AUTH_HASH_SECRET')), false);
check('Name LIKE only', testsValue(array('Name LIKE' => '%SECRET%')), false);
check('DefaultValue is another column', testsValue(array('DefaultValue' => 'x')), false);
check('Category IN', testsValue(array(array('Category IN' => array('system')))), false);
check('no conditions', testsValue(array()), false);

if (!preg_match('/const SECRET_NAMES = array\((.*?)\);/s', $source, $m)) {
  echo "FAIL - could not find SECRET_NAMES in ConfigsController.php\n";
  exit(1);
}
$secretNames = eval('return array('.$m[1].');');
foreach (array('ZM_DB_HOST', 'ZM_DB_NAME', 'ZM_DB_USER', 'ZM_DB_PASS', 'ZM_DB_TYPE',
    'ZM_AUTH_HASH_SECRET', 'ZM_UPLOAD_PASS', 'ZM_MQTT_PASSWORD', 'ZM_JANUS_SECRET') as $name) {
  check("$name is in SECRET_NAMES", in_array($name, $secretNames, true), true);
}

// Passwords and secrets stored in the Config table must be marked Private: the Private flag is
// what keeps a value out of the API answers, out of the Options page for users without System
// Edit, and out of the config constants skin.js.php gives every logged-in user.
$configData = file_get_contents(__DIR__.'/../../scripts/ZoneMinder/lib/ZoneMinder/ConfigData.pm.in');
foreach (array('ZM_AUTH_HASH_SECRET', 'ZM_UPLOAD_PASS', 'ZM_MQTT_PASSWORD', 'ZM_JANUS_SECRET') as $name) {
  $private = null;
  if (preg_match("/name\s*=>\s*'$name',(.*?)\n  },/s", $configData, $m)) {
    $private = (bool)preg_match('/^\s*private\s*=>\s*1,/m', $m[1]);
  }
  check("$name is private in ConfigData.pm.in", $private, true);
}

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
