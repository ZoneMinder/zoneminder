<?php
// Verify getSkinCssMap() and Display tab skin/css selection (#PR).
// Run as: php tests/php/test_options_skin_css.php

$root = $argv[1] ?? __DIR__ . '/../..';

$funcSrc = file_get_contents($root . '/web/includes/functions.php');
$fnStart = strpos($funcSrc, 'function getSkinCssMap(');
if ($fnStart === false) {
  echo "FAIL - getSkinCssMap() not found in web/includes/functions.php\n";
  exit(1);
}
$fnEnd = strpos($funcSrc, "\n}\n", $fnStart);
if ($fnEnd === false) {
  echo "FAIL - end of getSkinCssMap() not found\n";
  exit(1);
}
eval(substr($funcSrc, $fnStart, $fnEnd - $fnStart + 3));

$optSrc = file_get_contents($root . '/web/skins/classic/views/options.php');
$dispStart = strpos($optSrc, '$skinCssMap = getSkinCssMap();');
$dispEnd = strpos($optSrc, '<select id="skin"', $dispStart);
if ($dispStart === false || $dispEnd === false) {
  echo "FAIL - display tab skin/css block not found in web/skins/classic/views/options.php\n";
  exit(1);
}
$dispSnippet = substr($optSrc, $dispStart, $dispEnd - $dispStart);
// Remove closing PHP tag if present at the end of the snippet
$dispSnippet = preg_replace('/\?>\s*$/', '', $dispSnippet);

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

$tmpSkins = sys_get_temp_dir() . '/zmskins_' . getmypid();
rrmdir($tmpSkins);
mkdir($tmpSkins . '/classic/css/base', 0777, true);
mkdir($tmpSkins . '/classic/css/classic', 0777, true);
mkdir($tmpSkins . '/classic/css/dark', 0777, true);
mkdir($tmpSkins . '/modern/css/dark', 0777, true);
mkdir($tmpSkins . '/modern/css/light', 0777, true);
mkdir($tmpSkins . '/bare', 0777, true);
touch($tmpSkins . '/README.txt');
touch($tmpSkins . '/classic/css/not_a_dir.css');

echo "getSkinCssMap\n";
$map = getSkinCssMap($tmpSkins);
check('ignores non-directory entries and includes skin without css dir',
  $map,
  array(
    'bare' => array(),
    'classic' => array('base', 'classic', 'dark'),
    'modern' => array('dark', 'light'),
  )
);

$forcedMap = getSkinCssMap($tmpSkins, 'dark');
check('forcedCss overrides CSS lists per skin',
  $forcedMap,
  array(
    'bare' => array('dark'),
    'classic' => array('dark'),
    'modern' => array('dark'),
  )
);

echo "Display tab skin/css resolution\n";
$evalSnippet = str_replace('getSkinCssMap()', 'getSkinCssMap(' . var_export($tmpSkins, true) . ')', $dispSnippet);

// Case 1: Array in $_REQUEST / $_COOKIE must not throw TypeError, falls back safely
$_REQUEST = array('skin' => array('x'), 'css' => array('y'));
$_COOKIE = array('zmSkin' => array('x'), 'zmCSS' => array('y'));
$skin = 'classic';
$css = 'nonexistent';
$threw = null;
try {
  eval($evalSnippet);
} catch (Throwable $e) {
  $threw = get_class($e) . ': ' . $e->getMessage();
}
check('array request/cookie params do not throw TypeError', $threw, null);
check('falls back to classic and base when css is invalid', array($selectedSkin, $selectedCss), array('classic', 'base'));

// Case 2: ZM_SKIN_NAME takes precedence when $skin fell back to classic
define('ZM_SKIN_NAME', 'modern');
$skin = 'classic';
$css = 'light';
eval($evalSnippet);
check('ZM_SKIN_NAME resolves active custom skin and validated css', array($selectedSkin, $selectedCss), array('modern', 'light'));

// Case 3: Invalid css for ZM_SKIN_NAME falls back to first available style
$css = 'classic';
eval($evalSnippet);
check('invalid css for custom skin falls back to first available style', array($selectedSkin, $selectedCss), array('modern', 'dark'));

rrmdir($tmpSkins);

echo ($failures === 0 ? "PASS ($passes checks)\n" : "FAIL ($failures failed, $passes passed)\n");
exit($failures === 0 ? 0 : 1);
