<?php
// The timeline overlay must keep a usable activity area when many monitors are
// shown, and the generated JS must survive invalid UTF-8 in event data.
$root = isset($argv[1]) ? $argv[1] : dirname(__DIR__, 2);

$ok = true;

// ---- Part 1: overlay geometry ----
$src = file_get_contents($root.'/web/skins/classic/views/timeline.php');
if ($src === false) {
  echo "FAIL cannot read timeline.php\n";
  exit(1);
}

$startMarker = '$graphHeight = $chart[\'graph\'][\'height\'];';
$endMarker = '$chart[\'eventBars\'] = array();';
$start = strpos($src, $startMarker);
$end = strpos($src, $endMarker);
if ($start === false || $end === false || $end <= $start) {
  echo "FAIL overlay markers not found\n";
  exit(1);
}
// The sliced block deliberately stops before the eventBars line, leaving the
// outer "if ( $mode == 'overlay' ) {" open; close it so the snippet parses.
$block = substr($src, $start, $end - $start)."\n}\n";

foreach (array(1, 3, 14, 15, 20, 40) as $n) {
  $mode = 'overlay';
  $monitors = array_fill(1, $n, 1);
  $chart = array(
    'graph' => array('height' => 160),
    'data' => array('y' => array('range' => 1000)),
  );

  try {
    eval($block);
  } catch (\Throwable $e) {
    echo 'FAIL overlay N='.$n.' threw '.get_class($e).': '.$e->getMessage()."\n";
    $ok = false;
    continue;
  }

  $activityHeight = isset($chart['graph']['activityHeight']) ? $chart['graph']['activityHeight'] : null;
  $eventsHeight = isset($chart['graph']['eventsHeight']) ? $chart['graph']['eventsHeight'] : null;
  $density = isset($chart['data']['y']['density']) ? $chart['data']['y']['density'] : null;

  $pass = ($activityHeight !== null && $activityHeight >= 1
        && $activityHeight >= 30
        && $density !== null && $density > 0
        && $eventsHeight !== null && ($eventsHeight + $activityHeight) == 160);

  if ($n == 3) {
    $pass = $pass
      && isset($chart['graph']['eventBarHeight']) && $chart['graph']['eventBarHeight'] == 13
      && $eventsHeight == 41;
  }

  echo ($pass ? 'ok   ' : 'FAIL ')
    .'overlay N='.$n
    .' activityHeight='.var_export($activityHeight, true)
    .' eventsHeight='.var_export($eventsHeight, true)
    .' eventBarHeight='.(isset($chart['graph']['eventBarHeight']) ? $chart['graph']['eventBarHeight'] : 'unset')
    .' density='.var_export($density, true)
    ."\n";
  if (!$pass) $ok = false;
}

// ---- Part 2: the event data the page prints ----
require_once __DIR__.'/fixtures/json_for_script.php';
function validJsStr($s) { return addslashes($s); }
function translate($s) { return $s; }
class FakeMonitor {
  public function __call($field, $args) { return $field == 'Id' ? 1 : $field; }
}
$filterQuery = $navFilterQuery = $minTime = $midTime = $maxTime = '';
$range = 1;
$majXScale = array('zoomout' => 1);
$monitors = array(new FakeMonitor());
$monEventSlots = array(1 => array(array('event' =>
  array('Id' => 5, 'Name' => '<!--<script>', 'Notes' => "bad\xB1utf8"))));
$monFrameSlots = array();
ob_start();
include $root.'/web/skins/classic/views/js/timeline.js.php';
$out = ob_get_clean();

$jsonOk = true;
preg_match('/^events\[5\]=(.*);$/m', $out, $m);
$event = json_decode($m[1] ?? 'null', true);
if ($event !== array('Id' => 5, 'Name' => '<!--<script>', 'Notes' => "bad\u{FFFD}utf8")) {
  echo 'FAIL the event reads back as '.var_export($event, true)."\n";
  $jsonOk = false;
} else {
  echo "ok   an event with invalid UTF-8 is printed with a substitute\n";
}
if (strpos($out, '<!--') !== false) {
  echo "FAIL an event name can change where the script block ends\n";
  $jsonOk = false;
} else {
  echo "ok   an event name cannot change where the script block ends\n";
}

if (!$jsonOk) $ok = false;

exit($ok ? 0 : 1);
