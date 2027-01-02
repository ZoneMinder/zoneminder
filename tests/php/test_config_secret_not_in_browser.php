<?php
// skin.js.php, which every logged-in user loads, must never carry a secret option, such as
// ZM_AUTH_HASH_SECRET, which signs login tokens. Most of them aren't of type password, so on
// a Config table whose Private flags are still 0 (until zmupdate.pl runs) only their names
// keep them out.
//
// Runs the real export loop, taken from the source.
// Run as: php tests/php/test_config_secret_not_in_browser.php [root]

$failures = 0;
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
require_once $root.'/web/includes/log_redact.php';
// As in web/includes/functions.php, which needs far more than this test provides
function jsonForScript($value) {
  return json_encode($value, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE);
}
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$skin = file_get_contents($root.'/web/skins/classic/js/skin.js.php');
if (!preg_match('/^  foreach \(\$(?:zm_)?config as \$name=>\$c\) \{\n.*?^  }\n/ms', $skin, $m)) {
  check('export loop found in skin.js.php', false, true);
  exit(1);
}
$types = array('ZM_AUTH_HASH_SECRET' => 'string', 'ZM_UPLOAD_PASS' => 'string',
  'ZM_MQTT_PASSWORD' => 'password', 'ZM_JANUS_SECRET' => 'string',
  'ZM_OPT_GOOG_RECAPTCHA_SECRETKEY' => 'string');
// The API has a list of its own. A secret added there has to be kept out of here too. The
// database settings come from zm.conf, not from the table, and are always Private.
$controller = file_get_contents($root.'/web/api/app/Controller/ConfigsController.php');
preg_match('/const SECRET_NAMES = (array\(.*?\));/s', $controller, $list);
$apiNames = array_filter(isset($list[1]) ? eval('return '.$list[1].';') : array(),
  function($name) { return strpos($name, 'ZM_DB_') !== 0; });
check('the API lists the same secrets', array(array_diff(array_keys($types), $apiNames), array_diff($apiNames, array_keys($types))), array(array(), array()));
$config = array('ZM_WEB_TITLE' => array('Value' => 'ZoneMinder', 'Type' => 'string', 'Private' => 0));
foreach ($types as $name => $type) $config[$name] = array('Value' => 's3cr3t', 'Type' => $type, 'Private' => 0);
$zm_config = $config;
ob_start();
eval($m[0]);
$js = ob_get_clean();
check('a plain option is exported', strpos($js, 'const ZM_WEB_TITLE = "ZoneMinder";') !== false, true);
foreach ($types as $name => $type) {
  check("$name is not exported although its Private flag is 0", strpos($js, $name), false);
}

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
