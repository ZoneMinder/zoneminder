<?php
// Verify Display tab skin/css selection and force config handling (#9080).
// Run as: php tests/php/test_options_skin_css.php

$root = $argv[1] ?? __DIR__ . '/../..';

$optSrc = file_get_contents($root . '/web/skins/classic/views/options.php');
$dispStart = strpos($optSrc, '$rawFileConfig = loadConfigFiles();');
$dispEnd = strpos($optSrc, '<div class="form-group row">', $dispStart);
$cssStart = strpos($optSrc, '$activeCssList = isset(', $dispEnd);
$cssEnd = strpos($optSrc, '<select id="css"', $cssStart);
if ($dispStart === false || $dispEnd === false || $cssStart === false || $cssEnd === false) {
  echo "FAIL - display tab skin/css block not found in web/skins/classic/views/options.php\n";
  exit(1);
}
$dispSnippet = preg_replace('/\?>\s*$/', '', substr($optSrc, $dispStart, $dispEnd - $dispStart))
  . "\n"
  . preg_replace('/\?>\s*$/', '', substr($optSrc, $cssStart, $cssEnd - $cssStart));

$passes = 0;
$failures = 0;
function check($name, $got, $want) {
  global $passes, $failures;
  if ($got === $want) {
    $passes++;
    echo "  ok $name\n";
  } else {
    $failures++;
    echo "  FAIL $name\n    got:  " . var_export($got, true) . "\n    want: " . var_export($want, true) . "\n";
  }
}

function rrmdir($dir) {
  if (!is_dir($dir)) {
    return;
  }
  foreach (scandir($dir) as $item) {
    if ($item === '.' || $item === '..') {
      continue;
    }
    $path = $dir . '/' . $item;
    if (is_dir($path)) {
      rrmdir($path);
    } else {
      unlink($path);
    }
  }
  rmdir($dir);
}

$tmpRoot = sys_get_temp_dir() . '/zmskins_' . getmypid();
$tmpSkins = $tmpRoot . '/skins';
rrmdir($tmpRoot);
mkdir($tmpSkins . '/classic/css/base', 0777, true);
mkdir($tmpSkins . '/classic/css/classic', 0777, true);
mkdir($tmpSkins . '/classic/css/dark', 0777, true);
mkdir($tmpSkins . '/modern/css/dark', 0777, true);
mkdir($tmpSkins . '/modern/css/light', 0777, true);
mkdir($tmpSkins . '/bare', 0777, true);
touch($tmpSkins . '/README.txt');
touch($tmpSkins . '/classic/css/not_a_dir.css');

$mockCfg = array();
function loadConfigFiles() { global $mockCfg; return $mockCfg; }
function applyForceSkinConfig($cfg) {
  foreach (array('ZM_SKIN_DEFAULT' => 'ZM_FORCE_SKIN_DEFAULT', 'ZM_CSS_DEFAULT' => 'ZM_FORCE_CSS_DEFAULT') as $k => $fk) {
    if (isset($cfg[$fk])) $cfg[$k] = $cfg[$fk];
  }
  return $cfg;
}

if (!preg_match_all('/^function (?:installedSkins|skinNames|enabledSkins|defaultSkin)\(.*?^}/ms', file_get_contents($root . '/web/includes/functions.php'), $m)) {
  echo "FAIL - enabledSkins() not found\n";
  exit(1);
}
eval(implode($m[0]));

$oldDir = getcwd();
chdir($tmpRoot);

echo "Display tab skin/css resolution\n";

// Case 1: Array in $_REQUEST / $_COOKIE must not throw TypeError, falls back safely
$_REQUEST = array('skin' => array('x'), 'css' => array('y'));
$_COOKIE = array('zmSkin' => array('x'), 'zmCSS' => array('y'));
$skin = 'classic';
$css = 'nonexistent';
$threw = null;
try {
  eval($dispSnippet);
} catch (Throwable $e) {
  $threw = get_class($e) . ': ' . $e->getMessage();
}
check('array request/cookie params do not throw TypeError', $threw, null);
check('ignores non-dir entries and keeps skin without css dir', $skinCssMap, array(
  'bare' => array(),
  'classic' => array('base', 'classic', 'dark'),
  'modern' => array('dark', 'light'),
));
check('falls back to $skin and $css when request/cookie are arrays', array($selectedSkin, $selectedCss), array('classic', 'nonexistent'));

// Case 2: Cookie zmSkin and zmCSS resolve active custom skin when $skin fell back to classic
$_REQUEST = array();
$_COOKIE = array('zmSkin' => 'modern', 'zmCSS' => 'light');
$skin = 'classic';
$css = 'base';
eval($dispSnippet);
check('cookie zmSkin and zmCSS resolve active custom skin and css', array($selectedSkin, $selectedCss), array('modern', 'light'));

// Case 3: Invalid cookie zmCSS for custom skin falls back to current $css (and leaves $activeCssList intact)
$_COOKIE = array('zmSkin' => 'modern', 'zmCSS' => 'classic');
$skin = 'classic';
$css = 'dark';
eval($dispSnippet);
check('invalid cookie css for custom skin keeps valid $css', array($selectedSkin, $selectedCss), array('modern', 'dark'));
check('activeCssList contains only modern styles', $activeCssList, array('dark', 'light'));

// Case 4: ZM_FORCE_CSS_DEFAULT locks CSS while keeping skin selectable
$mockCfg = array('ZM_FORCE_CSS_DEFAULT' => array('Value' => 'dark', 'File' => '/etc/zm/conf.d/test.conf'));
eval($dispSnippet);
check('forced CSS sets $forceCssEntry', $forceCssEntry, array('Value' => 'dark', 'File' => '/etc/zm/conf.d/test.conf'));
check('unforced skin keeps $forceSkinEntry null', $forceSkinEntry, null);

chdir($oldDir);
rrmdir($tmpRoot);

echo ($failures === 0 ? "PASS ($passes checks)\n" : "FAIL ($failures failed, $passes passed)\n");
exit($failures === 0 ? 0 : 1);
