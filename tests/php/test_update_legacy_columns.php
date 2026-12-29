<?php

/**
 * zm_update-1.28.103.1.sql adds the columns that databases created by 1.27.0 or older lack.
 * It must run before zm_update-1.28.104.sql, which places a column after MotionFrameSkip.
 * It reads the SQL text only.
 * Usage: php test_update_legacy_columns.php [repo_root]
 */

$root = $argv[1] ?? __DIR__ . '/../..';
$failures = 0;
function check($ok, $msg) {
  global $failures;
  echo ($ok ? 'ok' : 'FAIL') . ' - ' . $msg . "\n";
  if (!$ok) $failures++;
}

$path = $root . '/db/zm_update-1.28.103.1.sql';
$update = is_file($path) ? file_get_contents($path) : '';
check($update !== '', 'zm_update-1.28.103.1.sql exists');

$columns = [
  ['Monitors', 'MotionFrameSkip'], ['Monitors', 'Options'],
  ['Monitors', 'V4LMultiBuffer'], ['Monitors', 'V4LCapturesPerFrame'],
  ['Zones', 'ExtendAlarmFrames'], ['ZonePresets', 'ExtendAlarmFrames'],
];
foreach ($columns as [$table, $column]) {
  $guarded = "/table_name = '$table'\s+AND table_schema = DATABASE\(\)\s+AND column_name = '$column'\s+\) > 0,\s+"
    . "\"SELECT [^\"]*\",\s+\"ALTER TABLE `$table` ADD `$column` /";
  check(preg_match($guarded, $update) === 1, "$table.$column is added only when it is missing");
}

exit($failures ? 1 : 0);
