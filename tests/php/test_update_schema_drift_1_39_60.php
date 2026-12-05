<?php

/**
 * An upgraded database must match zm_create.sql.in. zm_update-1.39.60.sql adds
 * ExtendAlarmFrames to Zones and ZonePresets, adds Monitors.V4LMultiBuffer and
 * Monitors.V4LCapturesPerFrame, and gives Events.Scheme the fresh default.
 * This only reads the SQL text; the update is not run here. To check it against
 * a database: load zm_create.sql, drop the columns named below, run the update
 * scripts and compare SHOW CREATE TABLE with a fresh schema.
 * Usage: php test_update_schema_drift_1_39_60.php [repo_root]
 */

$root = $argv[1] ?? __DIR__ . '/../..';
$failures = 0;
function check($ok, $msg) {
  global $failures;
  echo ($ok ? 'ok' : 'FAIL') . ' - ' . $msg . "\n";
  if (!$ok) $failures++;
}

$create = file_get_contents($root . '/db/zm_create.sql.in');
function table($create, $name) {
  return preg_match('/CREATE TABLE `' . $name . '` \((.*?)\) ENGINE=/s', $create, $m) ? $m[1] : '';
}

$path = $root . '/db/zm_update-1.39.60.sql';
$update = is_file($path) ? file_get_contents($path) : '';
check($update !== '', 'zm_update-1.39.60.sql exists');
check(trim(file_get_contents($root . '/version.txt')) === '1.39.60', 'version.txt is 1.39.60');

foreach (['Zones', 'ZonePresets'] as $t) {
  check(preg_match('/`ExtendAlarmFrames` smallint\(5\) unsigned not null default 0/i', table($create, $t)) === 1,
    "zm_create.sql.in has $t.ExtendAlarmFrames");
  check(preg_match('/table_name = \'' . $t . '\'.*?column_name = \'ExtendAlarmFrames\'.*?ALTER TABLE `' . $t . '` ADD COLUMN `ExtendAlarmFrames` smallint\(5\) unsigned NOT NULL default 0/is', $update) === 1,
    "the update adds $t.ExtendAlarmFrames only when it is missing");
}

$monitors = table($create, 'Monitors');
check(preg_match('/`V4LMultiBuffer`\s+tinyint\(1\) unsigned,/i', $monitors) === 1,
  'zm_create.sql.in has Monitors.V4LMultiBuffer');
check(preg_match('/`V4LCapturesPerFrame`\s+tinyint\(3\) unsigned,/i', $monitors) === 1,
  'zm_create.sql.in has Monitors.V4LCapturesPerFrame');
check(preg_match('/table_name = \'Monitors\'.*?column_name = \'V4LMultiBuffer\'.*?ALTER TABLE `Monitors` ADD COLUMN `V4LMultiBuffer` tinyint\(1\) unsigned/is', $update) === 1,
  'the update adds Monitors.V4LMultiBuffer only when it is missing');
check(preg_match('/is_nullable = \'NO\' OR column_default IS NOT NULL.*?MODIFY `V4LMultiBuffer` tinyint\(1\) unsigned/is', $update) === 1,
  'the update makes an older Monitors.V4LMultiBuffer nullable without a default');
check(preg_match('/table_name = \'Monitors\'.*?column_name = \'V4LCapturesPerFrame\'.*?ALTER TABLE `Monitors` ADD COLUMN `V4LCapturesPerFrame` tinyint\(3\) unsigned/is', $update) === 1,
  'the update adds Monitors.V4LCapturesPerFrame only when it is missing');
check(preg_match('/is_nullable = \'NO\' OR column_default IS NOT NULL.*?MODIFY `V4LCapturesPerFrame` tinyint\(3\) unsigned/is', $update) === 1,
  'the update makes an older Monitors.V4LCapturesPerFrame nullable without a default');

$legacy = file_get_contents($root . '/db/zm_update-1.31.0.sql');
check(preg_match('/column_name = \'V4LMultiBuffer\'.*?ALTER TABLE `Monitors` ADD COLUMN `V4LMultiBuffer` tinyint\(1\) unsigned/is', $legacy) === 1,
  'zm_update-1.31.0.sql adds Monitors.V4LMultiBuffer when it is missing');

// The removed script also added Options and MotionFrameSkip, which later
// scripts use, so the guards have to come before the first use.
$before = function($sql, $guard, $use) {
  $a = strpos($sql, $guard);
  $b = strpos($sql, $use);
  return $a !== false && $b !== false && $a < $b;
};
check($before($legacy, 'ADD COLUMN `Options` varchar(255)', 'ALTER TABLE Monitors MODIFY Options'),
  'zm_update-1.31.0.sql adds Monitors.Options before modifying it');
check($before($legacy, 'ADD COLUMN `V4LMultiBuffer`', 'ALTER TABLE Monitors MODIFY Host'),
  'zm_update-1.31.0.sql guards V4LMultiBuffer before the allow NULLs block');
check($before(file_get_contents($root . '/db/zm_update-1.28.104.sql'),
  'ADD `MotionFrameSkip`', 'AFTER `MotionFrameSkip`'),
  'zm_update-1.28.104.sql adds Monitors.MotionFrameSkip before placing a column after it');
foreach (['Options', 'MotionFrameSkip'] as $c) {
  check(preg_match('/column_name = \'' . $c . '\'.*?ALTER TABLE `Monitors` ADD COLUMN `' . $c . '`/is', $update) === 1,
    "the update adds Monitors.$c only when it is missing");
}

$events = table($create, 'Events');
check(preg_match('/`Scheme`\s+enum\(\'Deep\',\'Medium\',\'Shallow\'\) NOT NULL default \'Medium\'/i', $events) === 1,
  'zm_create.sql.in defaults Events.Scheme to Medium');
check(preg_match('/table_name = \'Events\'.*?column_name = \'Scheme\'.*?ALTER TABLE `Events` MODIFY `Scheme` enum\(\'Deep\',\'Medium\',\'Shallow\'\) NOT NULL default \'Medium\'/is', $update) === 1,
  'the update gives Events.Scheme the Medium default');
check(!preg_match('/ALTER TABLE `Events`[^;]*default \'Deep\'/is', $update),
  'the update does not give Events.Scheme the Deep default');

exit($failures ? 1 : 0);
