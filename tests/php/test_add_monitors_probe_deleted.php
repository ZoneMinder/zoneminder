<?php
// web/ajax/add_monitors.php probe() matched soft-deleted monitors by Path
// (missing 'Deleted'=>0) and printed "stream width" for a height mismatch.
//
// Run as: php tests/php/test_add_monitors_probe_deleted.php

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$src = file_get_contents($root.'/web/ajax/add_monitors.php');

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

check('probe() filters out soft-deleted monitors',
  str_contains($src, "ZM\\Monitor::find(array('Path'=>\$stream['url'], 'Deleted'=>0))"), true);
check('height mismatch warning says stream height',
  str_contains($src, "and stream height ('.\$stream['Height'].\")"), true);
check('height mismatch warning no longer says stream width',
  str_contains($src, "and stream width ('.\$stream['Height'].\")"), false);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
