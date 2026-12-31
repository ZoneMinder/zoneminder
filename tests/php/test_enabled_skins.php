<?php
// ZM_SKINS_ENABLED limits the skins a visitor can use. index.php took any directory under
// skins/, and sent an invalid name to the first of them, not to ZM_SKIN_DEFAULT.
// Run as: php tests/php/test_enabled_skins.php

$root = __DIR__.'/../..';
$functions = file_get_contents($root.'/web/includes/functions.php');
$index = file_get_contents($root.'/web/index.php');
$start = strpos($index, "if ( defined('ZM_FORCE_SKIN_DEFAULT') )");
$end = strpos($index, 'global $css;');
if (preg_match_all('/^function (?:installedSkins|skinNames|skinsEnabledError|enabledSkins|defaultSkin)\(.*?^}/ms', $functions, $function) != 5
    or $start === false or $end === false) {
  echo "FAIL - code not found\n";
  exit(1);
}

$tmp = sys_get_temp_dir().'/zmenabledskins_'.getmypid();
$dirs = array('/skins/aaa', '/skins/classic', '/skins/modern');
foreach ($dirs as $dir) mkdir($tmp.$dir, 0777, true);
register_shutdown_function(function() use ($tmp, $dirs) {
  foreach ($dirs as $dir) rmdir($tmp.$dir);
  rmdir($tmp.'/skins');
  rmdir($tmp);
});

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

// Runs $code in a PHP of its own, as the settings are constants.
function runWith(array $settings, string $code) {
  global $tmp, $function;
  $script = 'namespace ZM { function Error($m) { $GLOBALS["logged"] = true; } } namespace { ini_set("display_errors", "stderr"); chdir('.var_export($tmp, true).');';
  foreach ($settings as $name => $value) $script .= 'define('.var_export($name, true).','.var_export($value, true).');';
  return json_decode((string)shell_exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($script.implode($function[0]).$code.' }')), true);
}
function enabled(array $settings) {
  return runWith($settings, 'echo json_encode(enabledSkins());');
}
function chosen(array $settings, $get, $cookie = null) {
  global $index, $start, $end;
  return runWith($settings, '$_GET = '.var_export($get === null ? array() : array('skin' => $get), true).';'
    .'$_COOKIE = '.var_export($cookie === null ? array() : array('zmSkin' => $cookie), true).';'
    .substr($index, $start, $end - $start).' echo json_encode($skin);');
}

$all = array('aaa', 'classic', 'modern');
check('option missing: every installed skin', enabled(array()), $all);
check('empty list: every installed skin', enabled(array('ZM_SKINS_ENABLED' => ' ')), $all);
check('one skin', enabled(array('ZM_SKINS_ENABLED' => 'classic')), array('classic'));
check('two skins, spaces and a trailing comma', enabled(array('ZM_SKINS_ENABLED' => ' modern , classic,')), array('classic', 'modern'));
check('a skin that is not installed is ignored', enabled(array('ZM_SKINS_ENABLED' => 'gone,modern')), array('modern'));
check('a path is not a skin', enabled(array('ZM_SKINS_ENABLED' => '../skins/modern,classic')), array('classic'));
check('no installed skin in the list: classic', enabled(array('ZM_SKINS_ENABLED' => 'clasic')), array('classic'));
check('ZM_FORCE_SKIN_DEFAULT wins over the list',
  enabled(array('ZM_SKINS_ENABLED' => 'classic', 'ZM_FORCE_SKIN_DEFAULT' => 'modern')), array('modern'));

$default = array('ZM_SKIN_DEFAULT' => 'modern');
check('an installed skin can be chosen', chosen($default, 'classic'), 'classic');
check('an invalid name gets ZM_SKIN_DEFAULT, not the first directory', chosen($default, 'nosuchskin'), 'modern');
check('an invalid name gets classic when the default is not installed', chosen(array('ZM_SKIN_DEFAULT' => 'gone'), 'nosuchskin'), 'classic');
check('a forced skin that is not installed gets the default',
  chosen($default + array('ZM_FORCE_SKIN_DEFAULT' => 'gone'), 'aaa'), 'modern');
$only = array('ZM_SKIN_DEFAULT' => 'classic', 'ZM_SKINS_ENABLED' => 'classic');
check('a disabled skin in ?skin= gets the default', chosen($only, 'modern'), 'classic');
check('a disabled skin in the cookie gets the default', chosen($only, null, 'modern'), 'classic');
check('a disabled default skin is not used', chosen(array('ZM_SKIN_DEFAULT' => 'modern', 'ZM_SKINS_ENABLED' => 'classic'), null), 'classic');
check('classic can be disabled', chosen(array('ZM_SKIN_DEFAULT' => 'modern', 'ZM_SKINS_ENABLED' => 'modern'), 'classic'), 'modern');

// Whether the choice is logged as an error
function logged(array $settings, $get) {
  global $index, $start, $end;
  return runWith($settings, '$_GET = '.var_export($get === null ? array() : array('skin' => $get), true).'; $_COOKIE = array();'
    .substr($index, $start, $end - $start).' echo json_encode(isset($logged));');
}
check('asking for a disabled skin is logged', logged($only, 'modern'), true);
check('a disabled default skin is not logged on every visit',
  logged(array('ZM_SKIN_DEFAULT' => 'modern', 'ZM_SKINS_ENABLED' => 'classic'), null), false);

check('names are split on commas, spaces and empty names dropped',
  runWith(array(), 'echo json_encode(array_values(skinNames(" classic, my skin,,")));'), array('classic', 'my skin'));

// Saving the option
function refused(string $list, string $default) {
  return runWith(array(), 'echo json_encode(skinsEnabledError('.var_export($list, true).','.var_export($default, true).'));');
}
check('an empty list can be saved', refused(' , ', 'modern'), '');
check('installed skins with the default can be saved', refused('classic, modern,', 'modern'), '');
check('an unknown name is refused and named', refused('classic, gone', 'classic'), 'these skins are not installed: gone');
check('a list without the default skin is refused', refused('classic', 'modern'),
  'it leaves out the default skin. Keep modern in the list until ZM_SKIN_DEFAULT is changed');

exit($failures ? 1 : 0);
