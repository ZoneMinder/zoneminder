<?php
// The console Source column shows a camera host and port. Sorting it with
// strcasecmp treated the address as text, so 192.168.1.10 came before
// 192.168.1.9. The Source comparison must read the embedded numbers.
//
// Run as: php tests/php/test_console_source_sort.php [root]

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

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$path = $root.'/web/ajax/console.php';
$src = file_get_contents($path);
if (preg_match('/^function compareMonitorSortValues\(.*?\n\}/ms', $src, $m)) {
  eval($m[0]);
  $compare = function($a, $b, $sort) {
    return compareMonitorSortValues($a, $b, $sort);
  };
} else if (preg_match('/usort\(\$filtered_monitors, (function\(\$a, \$b\).*?\n  \})\);/ms', $src, $m)) {
  $closure = $m[1];
  $compare = function($a, $b, $sort) use ($closure) {
    $sort_values = array('a' => $a, 'b' => $b);
    $order = 'ASC';
    $cmp = eval('return '.$closure.';');
    return $cmp(array('Id' => 'a'), array('Id' => 'b'));
  };
} else {
  echo "Could not find the monitor sort comparison in $path\n";
  exit(1);
}

$sign = function($a, $b, $sort) use ($compare) {
  return $compare($a, $b, $sort) <=> 0;
};

check('192.168.1.9 sorts before 192.168.1.10', $sign('192.168.1.9', '192.168.1.10', 'Source'), -1);
check('192.168.1.10 sorts after 192.168.1.9', $sign('192.168.1.10', '192.168.1.9', 'Source'), 1);
check('equal sources compare equal', $sign('192.168.1.9', '192.168.1.9', 'Source'), 0);
check('ports are compared as numbers', $sign('cam1:9', 'cam1:10', 'Source'), -1);
check('source order ignores case', $sign('CAMERA2', 'camera10', 'Source'), -1);

check('other text columns keep plain text order', $sign('item10', 'item9', 'Name'), -1);
check('numeric columns keep numeric order', $sign(9, 10, 'ZoneCount'), -1);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
