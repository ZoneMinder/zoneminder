<?php
// logState() must stop counting log rows once a level reaches its larger
// threshold, and must still report the same state.
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';

eval('namespace ZM {
  class Logger {
    const INFO = 0; const WARNING = -1; const ERROR = -2; const FATAL = -3; const PANIC = -4; const AUDIT = -5;
  }
  function Error($m) {}
}');

define('ZM_LOG_CHECK_PERIOD', 900);
define('ZM_LOG_ALERT_FAT_COUNT', 0);
define('ZM_LOG_ALARM_FAT_COUNT', 1);
define('ZM_LOG_ALERT_ERR_COUNT', 0);
define('ZM_LOG_ALARM_ERR_COUNT', 10);
define('ZM_LOG_ALERT_WAR_COUNT', 0);
define('ZM_LOG_ALARM_WAR_COUNT', 100);

// Fake table: number of recent rows per level.
$GLOBALS['rows'] = array();
$GLOBALS['examined'] = 0;
function dbFetchAll($sql) {
  $out = array();
  if (strpos($sql, 'GROUP BY Level') !== false) {
    // Whole-window aggregate: every matching row is counted.
    ksort($GLOBALS['rows']);
    foreach ($GLOBALS['rows'] as $level => $n) {
      if ($n) {
        $GLOBALS['examined'] += $n;
        $out[] = array('Level' => $level, 'LevelCount' => $n);
      }
    }
    return $out;
  }
  $stmts = preg_split('/\) UNION ALL \(/', $sql);
  foreach ($stmts as $stmt) {
    if (!preg_match('/Level = (-?\d+)/', $stmt, $m)) continue;
    $level = (int)$m[1];
    $have = isset($GLOBALS['rows'][$level]) ? $GLOBALS['rows'][$level] : 0;
    if (preg_match('/LIMIT (\d+)/', $stmt, $l)) $have = min($have, (int)$l[1]);
    $GLOBALS['examined'] += $have;
    $out[] = array('Level' => $level, 'LevelCount' => $have);
  }
  return $out;
}

$src = file_get_contents($root.'/web/includes/functions.php');
if (!preg_match('/^function logState\(\) \{.*?^\}\n/ms', $src, $m)) {
  echo "FAIL: logState not found\n";
  exit(1);
}
eval($m[0]);

$failures = 0;
function check($label, $got, $want) {
  global $failures;
  if ($got === $want) {
    echo "ok   $label\n";
  } else {
    echo "FAIL $label: got ".var_export($got, true).' want '.var_export($want, true)."\n";
    $failures++;
  }
}

$GLOBALS['rows'] = array(-1 => 45000, -2 => 9, -3 => 0, -4 => 0);
$GLOBALS['examined'] = 0;
check('warnings over alarm threshold give alarm', logState(), 'alarm');
check('rows examined stop at the threshold', $GLOBALS['examined'] <= 100 + 9, true);

$GLOBALS['rows'] = array(-1 => 99, -2 => 9, -3 => 0, -4 => 0);
check('below every threshold stays ok', logState(), 'ok');

$GLOBALS['rows'] = array(-1 => 0, -2 => 0, -3 => 0, -4 => 6);
$GLOBALS['examined'] = 0;
check('panic rows give alarm', logState(), 'alarm');
check('panic examined capped', $GLOBALS['examined'] <= 1, true);

exit($failures ? 1 : 0);
