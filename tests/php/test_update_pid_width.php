<?php

/**
 * zm_update-1.39.64.sql widens Logs.Pid to int(10) for databases stamped up to 1.39.64.
 * It reads the SQL text only. The upgrade itself is evidenced in the PR, not by this test.
 * Usage: php test_update_pid_width.php [repo_root]
 */

$root = $argv[1] ?? __DIR__ . '/../..';
$failures = 0;
function check($ok, $msg) {
  global $failures;
  echo ($ok ? 'ok' : 'FAIL') . ' - ' . $msg . "\n";
  if (!$ok) $failures++;
}

$path = $root . '/db/zm_update-1.39.64.sql';
$update = is_file($path) ? file_get_contents($path) : '';
check($update !== '', 'zm_update-1.39.64.sql exists');
check(preg_match("/SELECT DATA_TYPE .*COLUMN_NAME = 'Pid'\\) = 'smallint'/s", $update) === 1, 'the widening is guarded on data_type = smallint');
$create = file_get_contents($root . '/db/zm_create.sql.in');
$pid = preg_match('/CREATE TABLE `Logs` \\(.*?`Pid` ([^,]+),/s', $create, $m) ? $m[1] : '';
check($pid !== '' && strpos($update, "MODIFY `Pid` $pid'") !== false, "Logs.Pid becomes $pid, as in zm_create.sql.in");

exit($failures ? 1 : 0);
