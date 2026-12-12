<?php

/**
 * Monitors.MaxFPS in zm_create.sql.in must hold everything an upgraded database holds.
 * zm_update-1.33.13.sql widens it to decimal(5,3) (so 0.017 is kept) and a fresh install
 * has decimal(5,2) (so 999.99 is kept); decimal(6,3) is the narrowest column with both
 * ranges, and zm_update-1.39.58.sql brings an older column to it.
 * Usage: php test_create_monitors_maxfps_precision.php [repo_root]
 */

$root = $argv[1] ?? __DIR__ . '/../..';

function parse($sql, $re, $what) {
  if (!preg_match($re, $sql, $m)) {
    echo "FAIL: $what\n";
    exit(1);
  }
  return [(int)$m[1], (int)$m[2]];
}

$update = file_get_contents($root . '/db/zm_update-1.33.13.sql');
list($op, $os) = parse($update, '/ALTER TABLE `Monitors` MODIFY `MaxFPS`\s+decimal\((\d+),(\d+)\)/i',
  'zm_update-1.33.13.sql does not modify Monitors.MaxFPS');

$create = file_get_contents($root . '/db/zm_create.sql.in');
if (!preg_match('/CREATE TABLE `Monitors` \((.*?)\) ENGINE=/s', $create, $table)) {
  echo "FAIL: zm_create.sql.in has no Monitors table\n";
  exit(1);
}
list($cp, $cs) = parse($table[1], '/`MaxFPS`\s+decimal\((\d+),(\d+)\)/i',
  'zm_create.sql.in Monitors has no MaxFPS decimal column');

$migration = file_get_contents($root . '/db/zm_update-1.39.58.sql');
list($mp, $ms) = parse($migration, '/MODIFY `MaxFPS` decimal\((\d+),(\d+)\)/i',
  'zm_update-1.39.58.sql does not modify Monitors.MaxFPS');

if ($cs < $os || $cp - $cs < $op - $os) {
  echo "FAIL: zm_create.sql.in Monitors.MaxFPS is decimal($cp,$cs), an upgraded database has decimal($op,$os)\n";
  exit(1);
}
if ($cs < 3 || $cp - $cs < 3) {
  echo "FAIL: zm_create.sql.in Monitors.MaxFPS decimal($cp,$cs) cannot hold 999.999\n";
  exit(1);
}
if ($cp !== $mp || $cs !== $ms) {
  echo "FAIL: zm_create.sql.in has decimal($cp,$cs), the migration makes decimal($mp,$ms)\n";
  exit(1);
}
echo "SUMMARY: Monitors.MaxFPS is decimal($cp,$cs) in zm_create.sql.in and after zm_update-1.39.58.sql\n";
exit(0);
