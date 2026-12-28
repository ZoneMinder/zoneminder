<?php

/**
 * An upgraded database must give a monitor added without these fields the same values
 * as a new one. zm_update-1.39.59.sql sets the defaults of Monitors.ImageBufferCount,
 * WarmupCount, StreamReplayBuffer and LabelFormat to those of zm_create.sql.in. This only
 * reads the SQL text; the update was run on mysql:8.0 and mariadb:10.11 (the commands are
 * in the PR description).
 * Usage: php test_update_monitors_column_defaults.php [repo_root]
 */

$root = $argv[1] ?? __DIR__ . '/../..';
$failures = 0;
function check($ok, $msg) {
  global $failures;
  echo ($ok ? 'ok' : 'FAIL') . ' - ' . $msg . "\n";
  if (!$ok) $failures++;
}

$create = file_get_contents($root . '/db/zm_create.sql.in');
preg_match('/CREATE TABLE `Monitors` \((.*?)\) ENGINE=/s', $create, $m);
$monitors = $m[1] ?? '';

$path = $root . '/db/zm_update-1.39.59.sql';
$update = is_file($path) ? file_get_contents($path) : '';
check($update !== '', 'zm_update-1.39.59.sql exists');

$expect = ['ImageBufferCount' => '3', 'WarmupCount' => '0', 'StreamReplayBuffer' => '0'];
foreach ($expect as $column => $value) {
  check(preg_match("/`$column` [a-z]+\\(\\d+\\) unsigned NOT NULL default '$value',/", $monitors) === 1,
    "zm_create.sql.in defaults Monitors.$column to $value");
  check(preg_match("/ALTER `$column` SET DEFAULT $value\\b/", $update) === 1, "the update sets the default of Monitors.$column to $value");
}
check(preg_match('/`LabelFormat` varchar\(64\),/', $monitors) === 1, 'zm_create.sql.in gives Monitors.LabelFormat no default');
check(preg_match('/ALTER `LabelFormat` SET DEFAULT NULL\b/', $update) === 1, 'the update sets the default of Monitors.LabelFormat to NULL');
check(!preg_match('/UPDATE\s+`?Monitors/i', $update), 'the update does not change existing monitors');

exit($failures ? 1 : 0);
