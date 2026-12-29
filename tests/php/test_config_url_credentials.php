<?php
// An option that holds a URL, such as ZM_UPDATE_CHECK_PROXY, may carry
// credentials. A user with System=View may read the options in the API and on the
// Options page, but gets such a URL without them. skin.js.php, which every
// logged-in user loads, leaves out user:password@.
//
// ConfigsController can't be loaded without CakePHP, so redactSecret() is taken
// from the source and run in a stand-in.
// Run as: php tests/php/test_config_url_credentials.php [root]

$failures = 0;
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
require_once $root.'/web/includes/log_redact.php';
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$proxy = 'http://proxy:Pw0rd123@proxy.example.com:3128/';
$proxy_bare = 'http://proxy.example.com:3128/';
$tiles = 'https://tiles.example.com/{z}/{x}/{y}?access_token=abc';

echo "configValueWithoutCredentials\n";
foreach (array(
  array('userinfo removed', $proxy, $proxy_bare),
  array('token parameter emptied', $tiles, 'https://tiles.example.com/{z}/{x}/{y}?access_token='),
  array('URL without credentials kept', $proxy_bare, $proxy_bare),
  array('userinfo without a scheme removed', 'demo:demo@127.0.0.1:8083', '127.0.0.1:8083'),
  array('non-URL text kept, even name=value', 'user=admin pass=x', 'user=admin pass=x'),
  array('ffmpeg options kept', '-c:v libx264 -preset veryfast', '-c:v libx264 -preset veryfast'),
  array('mail address kept', 'zm@example.com', 'zm@example.com'),
  array('host and port kept', '127.0.0.1:8083', '127.0.0.1:8083'),
  array('integer kept', 5, 5),
  array('empty kept', '', ''),
) as $c) check($c[0], ZM\configValueWithoutCredentials($c[1]), $c[2]);

$source = file_get_contents($root.'/web/api/app/Controller/ConfigsController.php');
if (!preg_match('/^  (?:private|public|protected) function redactSecret\(.*?^  \}/ms', $source, $m)) {
  check('redactSecret found in ConfigsController.php', false, true);
  exit(1);
}
eval('class RedactHarness { '.preg_replace('/^  (private|protected)/', '  public', $m[0]).' }');
function apiValue($system, $value, $private = 0) {
  global $user;
  $user = $system ? array('System' => $system) : null;
  $h = new RedactHarness();
  $out = $h->redactSecret(array('Name' => 'ZM_UPDATE_CHECK_PROXY', 'Value' => $value, 'Private' => $private));
  return $out['Value'];
}

echo "\nAPI: ConfigsController::redactSecret\n";
check('System=View: without credentials', apiValue('View', $proxy), $proxy_bare);
check('System=Edit: as stored', apiValue('Edit', $proxy), $proxy);
check('authentication off: as stored', apiValue(null, $proxy), $proxy);
check('System=View: another option as stored', apiValue('View', 'ZoneMinder'), 'ZoneMinder');
check('Private still emptied for System=Edit', apiValue('Edit', 's3cr3t', 1), '');

echo "\nskin.js.php\n";
$skin = file_get_contents($root.'/web/skins/classic/js/skin.js.php');
$start = strpos($skin, 'foreach ($config as $name=>$c) {');
$depth = 0;
for ($i = strpos($skin, '{', $start); $i < strlen($skin); $i++) {
  if ($skin[$i] == '{') $depth++;
  else if ($skin[$i] == '}' && --$depth == 0) break;
}
$config = array(
  'ZM_UPDATE_CHECK_PROXY' => array('Value' => $proxy, 'Type' => 'string', 'Private' => 0),
  'ZM_OPT_GEOLOCATION_TILE_PROVIDER' => array('Value' => $tiles, 'Type' => 'string', 'Private' => 0),
  'ZM_WEB_TITLE' => array('Value' => 'ZoneMinder', 'Type' => 'string', 'Private' => 0),
);
ob_start();
eval(substr($skin, $start, $i - $start + 1));
$js = ob_get_clean();
check('the proxy has no user:password@', strpos($js, 'const ZM_UPDATE_CHECK_PROXY = '.json_encode($proxy_bare).';') !== false, true);
check('the map key the browser needs is kept', strpos($js, 'const ZM_OPT_GEOLOCATION_TILE_PROVIDER = '.json_encode($tiles).';') !== false, true);
check('another option is as stored', strpos($js, 'const ZM_WEB_TITLE = "ZoneMinder";') !== false, true);

echo "\nOptions page\n";
$options = file_get_contents($root.'/web/skins/classic/views/options.php');
check('the value and the overriding value go without credentials when !$canEdit',
  preg_match('/if \( !\$canEdit \) \{\s*\$value\[\'Value\'\] = ZM\\\\configValueWithoutCredentials\(\$value\[\'Value\'\]\);\s*\$effectiveValue = ZM\\\\configValueWithoutCredentials\(\$effectiveValue\);/', $options), 1);
check('the override note does not print the constant itself', strpos($options, "'.constant(\$name).'"), false);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
