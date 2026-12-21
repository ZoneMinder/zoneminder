<?php
// A user who may view the options (System=View) but not change them does not get the
// credentials an option's URL carries for zmc, such as ZM_GO2RTC_PATH's
// https://user:password@host/go2rtc/api. The API's Config endpoints and the Options
// page showed it to them as stored; skin.js.php already left the userinfo out.
//
// ConfigsController can't be loaded without CakePHP, so redactSecret() and
// isSecretConfig() are taken from the source and run in a stand-in.
//
// Run as: php tests/php/test_config_url_credentials.php [root]

$failures = 0;
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
require_once $root.'/web/includes/log_redact.php';
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$go2rtc = 'https://go2rtc:Pw0rd123@zm.example.com/go2rtc/api';
$go2rtc_bare = 'https://zm.example.com/go2rtc/api';

if (!function_exists('ZM\\configValueWithoutCredentials')) {
  check('ZM\\configValueWithoutCredentials exists', false, true);
} else {
  echo "configValueWithoutCredentials\n";
  check('userinfo removed', ZM\configValueWithoutCredentials($go2rtc), $go2rtc_bare);
  check('token parameter emptied', ZM\configValueWithoutCredentials('http://h:8083/stream?token=abc&x=1'), 'http://h:8083/stream?token=&x=1');
  check('URL without credentials kept', ZM\configValueWithoutCredentials($go2rtc_bare), $go2rtc_bare);
  check('non-URL text kept, even name=value', ZM\configValueWithoutCredentials('user=admin pass=x'), 'user=admin pass=x');
  check('ffmpeg options kept', ZM\configValueWithoutCredentials('-c:v libx264 -preset veryfast'), '-c:v libx264 -preset veryfast');
  check('integer kept', ZM\configValueWithoutCredentials(5), 5);
  check('empty kept', ZM\configValueWithoutCredentials(''), '');
}

$source = file_get_contents($root.'/web/api/app/Controller/ConfigsController.php');
$methods = '';
foreach (array('isSecretConfig', 'redactSecret') as $method) {
  if (!preg_match('/^  private function '.$method.'\(.*?^  }\n/ms', $source, $m)) {
    check("$method found in ConfigsController.php", false, true);
    exit(1);
  }
  $methods .= str_replace('private function', 'public function', $m[0]);
}
eval('class RedactHarness { '.$methods.' }');

class StubUser {
  private $systemEdit;
  function __construct($systemEdit) { $this->systemEdit = $systemEdit; }
  function canEdit($section) { return $section == 'System' and $this->systemEdit; }
  function canView($section) { return true; }
}

function apiValue($u, $name, $value, $private = 0) {
  global $user, $zm_config;
  $user = $u;
  $zm_config = array($name => array('Name' => $name, 'Value' => $value, 'Private' => $private));
  $h = new RedactHarness();
  $out = $h->redactSecret(array('Name' => $name, 'Value' => $value));
  return $out['Value'];
}

echo "\nAPI: ConfigsController::redactSecret\n";
check('System=View: GO2RTC_PATH without userinfo', apiValue(new StubUser(false), 'ZM_GO2RTC_PATH', $go2rtc), $go2rtc_bare);
check('System=Edit: GO2RTC_PATH as stored', apiValue(new StubUser(true), 'ZM_GO2RTC_PATH', $go2rtc), $go2rtc);
check('auth off: GO2RTC_PATH as stored', apiValue(null, 'ZM_GO2RTC_PATH', $go2rtc), $go2rtc);
check('System=View: a plain option as stored', apiValue(new StubUser(false), 'ZM_WEB_TITLE', 'ZoneMinder'), 'ZoneMinder');
check('Private still emptied for System=Edit', apiValue(new StubUser(true), 'ZM_AUTH_HASH_SECRET', 's3cr3t', 1), '');

echo "\nOptions page\n";
$options = file_get_contents($root.'/web/skins/classic/views/options.php');
check('options.php strips option credentials when !$canEdit',
  (bool)preg_match('/if \(!\$canEdit\) \$value\[\'Value\'\] = ZM\\\\configValueWithoutCredentials\(\$value\[\'Value\'\]\);/', $options), true);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
