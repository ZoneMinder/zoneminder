<?php
// Security regression test: the configs API must not leak a secret option's value.
//
// The passwords and secrets kept in the Config table are listed by name in
// ConfigsController::SECRET_NAMES and marked Private in ConfigData.pm.in. index() leaves both out
// of a filter on Value, which test_config_value_filter.php covers.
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
if (!preg_match('/const SECRET_NAMES = array\((.*?)\);/s', $source, $m)) {
  echo "FAIL - could not find SECRET_NAMES in ConfigsController.php\n";
  exit(1);
}
$secretNames = eval('return array('.$m[1].');');
foreach (array('ZM_DB_HOST', 'ZM_DB_NAME', 'ZM_DB_USER', 'ZM_DB_PASS', 'ZM_DB_TYPE',
    'ZM_AUTH_HASH_SECRET', 'ZM_UPLOAD_PASS', 'ZM_MQTT_PASSWORD', 'ZM_JANUS_SECRET',
    'ZM_OPT_GOOG_RECAPTCHA_SECRETKEY') as $name) {
  check("$name is in SECRET_NAMES", in_array($name, $secretNames, true), true);
}

// Passwords and secrets stored in the Config table must be marked Private: the Private flag is
// what keeps a value out of the API answers, out of the Options page for users without System
// Edit, and out of the config constants skin.js.php gives every logged-in user.
$configData = file_get_contents(__DIR__.'/../../scripts/ZoneMinder/lib/ZoneMinder/ConfigData.pm.in');
foreach (array('ZM_AUTH_HASH_SECRET', 'ZM_UPLOAD_PASS', 'ZM_MQTT_PASSWORD', 'ZM_JANUS_SECRET',
    'ZM_OPT_GOOG_RECAPTCHA_SECRETKEY') as $name) {
  $private = null;
  if (preg_match("/name\s*=>\s*'$name',(.*?)\n  },/s", $configData, $m)) {
    $private = (bool)preg_match('/^\s*private\s*=>\s*1,/m', $m[1]);
  }
  check("$name is private in ConfigData.pm.in", $private, true);
}

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
