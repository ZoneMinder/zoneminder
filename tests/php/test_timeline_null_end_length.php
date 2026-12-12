<?php
// timeline.php gave an event without EndDateTime an end of time(), so a crashed
// event that still has a known Length was drawn all the way to the right edge
// (now) instead of at its recorded end. The range query and the API already use
// StartDateTime + Length; the per-event index must too.
//
// Run: php tests/php/test_timeline_null_end_length.php [root]

date_default_timezone_set('UTC');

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

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$src = file_get_contents($root.'/web/skins/classic/views/timeline.php');

$start = strpos($src, '$startTimeT = strtotime($event[\'StartDateTime\']);');
$end = ($start === false) ? false : strpos($src, '  for ( $i = $startIndex;', $start);
if ($start === false || $end === false) {
  echo "FAIL - timeline event index block not found\n";
  exit(1);
}
$block = substr($src, $start, $end - $start);

// One window pixel per minute, starting a day before now.
$now = time();
$chart = array(
  'data' => array('x' => array('lo' => $now - 86400, 'density' => 60)),
  'graph' => array('width' => 2000),
);

function run_block($block, $event, $chart) {
  eval($block);
  return array($startIndex, $endIndex);
}

$startT = $now - 7200;

// A crashed event with Length 600 must stop ten minutes after it started.
list($startIndex, $endIndex) = run_block($block, array(
  'StartDateTime' => date('Y-m-d H:i:s', $startT),
  'EndDateTime' => null,
  'Length' => 600,
), $chart);
$wantEndIndex = (int)((($startT + 600) - $chart['data']['x']['lo']) / $chart['data']['x']['density']);
check('a missing EndDateTime with a Length ends at StartDateTime + Length', $endIndex, $wantEndIndex);
check('the event does not run to now', $endIndex === (int)((($now - $chart['data']['x']['lo']) / $chart['data']['x']['density'])), false);

// An orphaned event with no Length either has no span: it ends at its start.
list($startIndex, $endIndex) = run_block($block, array(
  'StartDateTime' => date('Y-m-d H:i:s', $startT),
  'EndDateTime' => null,
  'Length' => 0,
), $chart);
check('an event with no EndDateTime and no Length ends at its start', $endIndex, $startIndex);

// A closed event still uses its EndDateTime.
list($startIndex, $endIndex) = run_block($block, array(
  'StartDateTime' => date('Y-m-d H:i:s', $startT),
  'EndDateTime' => date('Y-m-d H:i:s', $startT + 300),
  'Length' => 600,
), $chart);
$wantClosed = (int)((($startT + 300) - $chart['data']['x']['lo']) / $chart['data']['x']['density']);
check('a closed event uses its EndDateTime, not its Length', $endIndex, $wantClosed);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
