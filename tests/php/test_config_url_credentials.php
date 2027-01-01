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

echo "configValueWithoutCredentials\n";
check('userinfo removed', ZM\configValueWithoutCredentials($go2rtc), $go2rtc_bare);
check('token parameter emptied', ZM\configValueWithoutCredentials('http://h:8083/stream?token=abc&x=1'), 'http://h:8083/stream?token=&x=1');
check('URL without credentials kept', ZM\configValueWithoutCredentials($go2rtc_bare), $go2rtc_bare);
check('non-URL text kept, even name=value', ZM\configValueWithoutCredentials('user=admin pass=x'), 'user=admin pass=x');
check('ffmpeg options kept', ZM\configValueWithoutCredentials('-c:v libx264 -preset veryfast'), '-c:v libx264 -preset veryfast');
check('userinfo without a scheme removed', ZM\configValueWithoutCredentials('demo:demo@127.0.0.1:8083'), '127.0.0.1:8083');
check('mail address kept', ZM\configValueWithoutCredentials('zm@example.com'), 'zm@example.com');
check('host and port kept', ZM\configValueWithoutCredentials('127.0.0.1:8083'), '127.0.0.1:8083');
check('integer kept', ZM\configValueWithoutCredentials(5), 5);
check('empty kept', ZM\configValueWithoutCredentials(''), '');

$source = file_get_contents($root.'/web/api/app/Controller/ConfigsController.php');
if (!preg_match('/^  const SECRET_NAMES = array\(.*?\);\n/ms', $source, $m)) {
  check('SECRET_NAMES found in ConfigsController.php', false, true);
  exit(1);
}
$methods = $m[0];
foreach (array('isSecretConfig', 'redactSecret', 'filterReferencesValue', 'index') as $method) {
  if (!preg_match('/^  (?:private|public) function '.$method.'\(.*?^  }\n/ms', $source, $m)) {
    check("$method found in ConfigsController.php", false, true);
    exit(1);
  }
  $methods .= str_replace('private function', 'public function', $m[0]);
}
eval('class RedactHarness {
  public $request, $Config, $Components, $FilterComponent, $out;
  function requireSystemView() {}
  function set($vars) { $this->out = $vars["configs"]; }
  '.$methods.' }');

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
// A Config table from before these options were marked Private has 0 there until zmupdate.pl runs.
foreach (array('ZM_AUTH_HASH_SECRET', 'ZM_UPLOAD_PASS', 'ZM_MQTT_PASSWORD', 'ZM_JANUS_SECRET',
    'ZM_OPT_GOOG_RECAPTCHA_SECRETKEY') as $name) {
  check("$name emptied although its Private flag is 0", apiValue(new StubUser(true), $name, 's3cr3t', 0), '');
}

// Model, components and filter as index() uses them. The WHERE clause runs on the
// stored value, so find() returns the matching rows as stored.
class StubFind {
  public $recursive;
  private $rows;
  function __construct($rows) { $this->rows = $rows; }
  function schema() { return array('Name' => 1, 'Value' => 1); }
  function find($type, $options) { return $this->rows; }
}
class StubLoader {
  function load($name) { return $this; }
  function buildFilter($named, $columns) { return $named; }
}

function indexNames($u, $named, $matched) {
  global $user, $zm_config;
  $user = $u;
  $zm_config = array();
  $rows = array();
  foreach ($matched as $name => $value) $rows[] = array('Config' => array('Name' => $name, 'Value' => $value));
  $h = new RedactHarness();
  $h->request = (object)array('params' => array('named' => $named));
  $h->Config = new StubFind($rows);
  $h->Components = new StubLoader();
  $h->index();
  return array_map(function($c) { return $c['Config']['Name']; }, $h->out);
}

echo "\nAPI: a filter on Value finds no row the user gets without its credentials\n";
$rows = array('ZM_GO2RTC_PATH' => $go2rtc, 'ZM_JANUS_PATH' => $go2rtc_bare);
$by_value = array('Value LIKE' => 'https://%');
check('System=View, filter on Value: row dropped, the URL without credentials kept',
  indexNames(new StubUser(false), $by_value, $rows), array('ZM_JANUS_PATH'));
check('System=View, filter on Config.Value: the same',
  indexNames(new StubUser(false), array('Config.Value LIKE' => 'https://%'), $rows), array('ZM_JANUS_PATH'));
check('System=View, filter on Name: both rows', indexNames(new StubUser(false), array('Name LIKE' => 'ZM_%'), $rows), array_keys($rows));
check('System=Edit, filter on Value: both rows', indexNames(new StubUser(true), $by_value, $rows), array_keys($rows));
check('auth off, filter on Value: both rows', indexNames(null, $by_value, $rows), array_keys($rows));
check('filter on Value: a secret whose Private flag is 0 is dropped',
  indexNames(new StubUser(true), $by_value, array('ZM_UPLOAD_PASS' => 'https://x')), array());

echo "\nOptions page\n";
$options = file_get_contents($root.'/web/skins/classic/views/options.php');
check('options.php strips option credentials when !$canEdit',
  (bool)preg_match('/if \(!\$canEdit\)\s*\$value\[\'Value\'\] = ZM\\\\configValueWithoutCredentials\(\$value\[\'Value\'\]\)/', $options), true);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
