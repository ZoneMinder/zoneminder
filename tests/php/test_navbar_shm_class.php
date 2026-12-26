<?php
// getShmHTML() joined its warning class onto "mx-2" with no space between them, so
// a filling /dev/shm got the class "mx-2text-warning" and never changed colour.
//
//   php tests/php/test_navbar_shm_class.php   (from the repo root)

$failures = 0;
$passes = 0;

function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) {
    $passes++;
    echo "  ok $name\n";
  } else {
    $failures++;
    echo "  FAIL $name\n";
    echo '    got:  '.var_export($got, true)."\n";
    echo '    want: '.var_export($want, true)."\n";
  }
}

function canView($p) { return true; }
function human_filesize($bytes) { return $bytes; }
$percent = 0;
function getDiskPercent($path) { global $percent; return $percent; }
define('ZM_PATH_MAP', sys_get_temp_dir());

$path = __DIR__.'/../../web/skins/classic/includes/functions.php';
if (!preg_match('/^function getShmHTML\(.*?\n\}/ms', file_get_contents($path), $m)) {
  echo "Could not find getShmHTML() in $path\n";
  exit(1);
}
eval($m[0]);

function classes() {
  preg_match('/class="([^"]*)"/', getShmHTML(), $m);
  return preg_split('/\s+/', trim($m[1]));
}

$base = array('nav-item', 'dropdown', 'mx-2');

$percent = 50;
check('no warning class at 50%', classes(), $base);
$percent = 95;
check('warning class at 95%', classes(), array_merge($base, array('text-warning')));
$percent = 99;
check('danger class at 99%', classes(), array_merge($base, array('text-danger')));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
