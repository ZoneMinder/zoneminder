<?php

/**
 * An upgraded database must match zm_create.sql.in. zm_update-1.39.58.sql brings
 * Zones.MonitorId to ON DELETE CASCADE, the EventId of the Events_Hour, Day,
 * Week, Month and Archived tables to bigint and Monitors.MaxFPS to decimal(6,3).
 * This only reads the SQL text; the migration itself was run on mysql:8.0 and
 * mariadb:10.11 (the commands are in the PR description).
 * Usage: php test_update_schema_drift.php [repo_root]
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

$path = $root . '/db/zm_update-1.39.58.sql';
$update = is_file($path) ? file_get_contents($path) : '';
check($update !== '', 'zm_update-1.39.58.sql exists');

check(preg_match('/FOREIGN KEY \(`MonitorId`\) REFERENCES `Monitors` \(`Id`\) ON DELETE CASCADE/', table($create, 'Zones')) === 1,
  'zm_create.sql.in cascades Zones.MonitorId');
check(preg_match("/GROUP_CONCAT\\(CONCAT\\('DROP FOREIGN KEY/", $update) === 1 && preg_match("/delete_rule <> 'CASCADE'/", $update) === 1,
  'the update drops every Zones foreign key that does not cascade');
check(preg_match("/SET SESSION group_concat_max_len = \\d{5,};\\s+SET @fk_plain = .*?SET SESSION group_concat_max_len = @gcml;/s", $update) === 1
  && strpos($update, 'SET @gcml = @@SESSION.group_concat_max_len;') !== false,
  'the list of keys to drop is built with a raised group_concat_max_len that is restored afterwards');
check(strpos($update, "REPLACE(k.constraint_name, '`', '``')") !== false, 'a backtick in a foreign key name is escaped');
check(preg_match('/WHEN @fk_plain IS NULL\s+THEN \'ALTER TABLE `Zones` ADD FOREIGN KEY \(`MonitorId`\) REFERENCES `Monitors` \(`Id`\) ON DELETE CASCADE\'/', $update) === 1
  && preg_match('/WHEN @fk_cascade > 0\s+THEN CONCAT\(\'ALTER TABLE `Zones` \', @fk_plain\)/', $update) === 1,
  'the update adds the cascading key only when none exists');
check(preg_match('/WHEN @fk_orphans > 0\s+THEN CONCAT\("SELECT /', $update) === 1, 'orphan zones give a SELECT message, not a failed ALTER');

foreach (['Hour', 'Day', 'Week', 'Month', 'Archived'] as $bucket) {
  $t = 'Events_' . $bucket;
  check(preg_match('/`EventId` BIGINT unsigned/i', table($create, $t)) === 1, "zm_create.sql.in has $t.EventId bigint");
  check(preg_match('/ALTER TABLE `' . $t . '` MODIFY `EventId` BIGINT unsigned NOT NULL/i', $update) === 1, "the update widens $t.EventId");
}

check(preg_match('/`MaxFPS` decimal\(6,3\)/', table($create, 'Monitors')) === 1, 'zm_create.sql.in has Monitors.MaxFPS decimal(6,3)');
check(preg_match('/numeric_precision < 6 OR numeric_scale < 3.*MODIFY `MaxFPS` decimal\(6,3\)/s', $update) === 1, 'the update widens a narrower Monitors.MaxFPS to decimal(6,3)');

// MySQL 8 reports bigint without a display width, so a column_type comparison never matches there.
check(!preg_match('/column_type\s*=\s*.int/i', $update), 'the update tests data_type, not column_type');

exit($failures ? 1 : 0);
