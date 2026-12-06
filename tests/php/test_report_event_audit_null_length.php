<?php
// report_event_audit.php treated a NULL EndDateTime as "open ended". For an
// event that stopped being updated mid-recording the recorded end is
// StartDateTime + Length, so it must not be selected for windows it does not
// overlap, and the gap to the next event must be measured from that end.
//
// Run: php tests/php/test_report_event_audit_null_length.php [view]

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) {
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

$path = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web/skins/classic/views/report_event_audit.php';
$src = file_get_contents($path);

// Part 1: the window overlap query. An event whose real end is before minTime
// must not be selected; a still recording event must stay selected.
$block = null;
if ( preg_match('/if \( isset\(\$minTime\) && isset\(\$maxTime\) \) \{.*?\n\}/s', $src, $m) )
  $block = $m[0];
check('found the audit window SQL block', $block !== null, true);
if ( $block !== null ) {
  $eventsSql = 'SELECT * FROM Events AS E WHERE 1 > 0';
  $minTime = '2026-01-01 10:00:00';
  $maxTime = '2026-01-01 12:00:00';
  eval($block);

  // Translate the MySQL date arithmetic so SQLite can run the same condition.
  $where = substr($eventsSql, strpos($eventsSql, 'WHERE 1 > 0') + strlen('WHERE 1 > 0'));
  $where = preg_replace(
    '/DATE_ADD\(\s*(?:E\.)?StartDateTime\s*,\s*INTERVAL\s+FLOOR\(\s*COALESCE\(\s*(?:E\.)?Length\s*,\s*0\s*\)\s*\)\s+SECOND\s*\)/i',
    "datetime(StartDateTime, '+' || CAST(CAST(Length AS INTEGER) AS TEXT) || ' seconds')",
    $where
  );

  if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "skip - the SQL selection check needs pdo_sqlite\n";
  } else {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE Events (Id INTEGER, MonitorId INTEGER, StartDateTime TEXT, EndDateTime TEXT, Length REAL)');
    $insert = $pdo->prepare('INSERT INTO Events VALUES (?, ?, ?, ?, ?)');
    $insert->execute(array(1, 5, '2026-01-01 09:00:00', null, 600)); // crashed, ended 09:10
    $insert->execute(array(2, 5, '2026-01-01 11:00:00', '2026-01-01 11:05:00', 300));
    $insert->execute(array(3, 5, '2026-01-01 11:30:00', null, 0)); // still recording
    $insert->execute(array(4, 5, '2025-06-01 08:00:00', null, 0)); // orphan from a crash long ago
    $selected = array_map('intval', $pdo->query(
      'SELECT Id FROM Events AS E WHERE 1 > 0 '.$where.' ORDER BY Id'
    )->fetchAll(PDO::FETCH_COLUMN));

    check('a crashed event that ended before the window is not selected', in_array(1, $selected), false);
    check('a closed event inside the window is selected', in_array(2, $selected), true);
    check('a still recording event with no Length is selected', in_array(3, $selected), true);
    check('an old orphan with no end and no Length is not selected', in_array(4, $selected), false);
  }
}

// Part 2: the gap calculation, with real ZM\Event objects built from rows as the
// view builds them. EndTimeSecs is then a column read through __call, not a method.
$stubdir = sys_get_temp_dir().'/zm_audit_gap_'.getmypid();
@mkdir($stubdir, 0700);
file_put_contents($stubdir.'/logger.php', "<?php\nnamespace ZM;\nfunction Debug(\$s){}\nfunction Warning(\$s){}\nfunction Error(\$s){}\n");
file_put_contents($stubdir.'/database.php', "<?php\n");
file_put_contents($stubdir.'/functions.php', "<?php\n");
set_include_path($stubdir.PATH_SEPARATOR.__DIR__.'/../../web/includes'.PATH_SEPARATOR.get_include_path());
require_once __DIR__.'/../../web/includes/Event.php';

function audit_event($start, $end, $length) {
  return new ZM\Event(array('Id'=>1, 'MonitorId'=>5, 'StartDateTime'=>$start, 'EndDateTime'=>$end,
    'StartTimeSecs'=>strtotime($start), 'EndTimeSecs'=>$end === null ? null : strtotime($end), 'Length'=>$length));
}

$gapBlock = null;
if ( preg_match('/if \( count\(\$EventsByMonitor.*?\n  \} # end if has previous events/s', $src, $m) )
  $gapBlock = $m[0];
check('found the audit gap block', $gapBlock !== null, true);
if ( $gapBlock !== null ) {
  $monitorId = 5;
  $EventsByMonitor = array($monitorId => array(
    'Events' => array(audit_event('2026-01-01 09:00:00', null, 600)),
    'MinGap' => null,
    'MaxGap' => null,
  ));
  // The crashed event really ended at 09:10, so the next event at 11:00 is 6600s later.
  $event = array('MonitorId' => $monitorId, 'StartTimeSecs' => strtotime('2026-01-01 11:00:00'));
  $Event = new stdClass();
  eval($gapBlock);
  check('the gap from a crashed event ends at StartDateTime + Length', $EventsByMonitor[$monitorId]['MinGap'], 6600);
  check('the maximum gap uses the same end', $EventsByMonitor[$monitorId]['MaxGap'], 6600);

  // An event that is genuinely still recording (no Length) has no end to measure.
  $EventsByMonitor[$monitorId]['Events'][] = audit_event('2026-01-01 13:00:00', null, 0);
  $event = array('MonitorId' => $monitorId, 'StartTimeSecs' => strtotime('2026-01-01 14:00:00'));
  $Event = new stdClass();
  eval($gapBlock);
  check('an open event with no Length does not change the minimum gap', $EventsByMonitor[$monitorId]['MinGap'], 6600);
  check('an open event with no Length does not change the maximum gap', $EventsByMonitor[$monitorId]['MaxGap'], 6600);
}

foreach (glob($stubdir.'/*') as $f) unlink($f);
rmdir($stubdir);
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
