<?php
// An event that is still recording has NULL Frames, AlarmFrames and MaxScore
// until zmc first updates it. views/js/event.js.php wrote empty strings into
// eventData for those counters, so the details table showed nothing instead of
// 0. A real count must still reach the page unchanged.
//
// Run as: php tests/php/test_event_js_null_counters.php   (from the repo root)

$failures = 0;
$passes = 0;
function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) {
    $passes++;
    echo "  ok $name\n";
  } else {
    $failures++;
    echo "  FAIL $name\n";
    echo "    got:  ".var_export($got, true)."\n";
    echo "    want: ".var_export($want, true)."\n";
  }
}

define('ZM_WEB_REFRESH_STATUS', 5);
define('ZM_WEB_LIST_THUMB_WIDTH', 100);
define('ZM_WEB_LIST_THUMB_HEIGHT', 75);
function validJsStr($v) { return is_null($v) ? '' : strip_tags(addslashes($v)); }
function validHtmlStr($v) { return is_null($v) ? '' : htmlspecialchars($v, ENT_QUOTES); }
require_once __DIR__.'/fixtures/json_for_script.php';
function translate($s) { return $s; }
function canStreamNative() { return true; }
function human_filesize($v) { return is_null($v) ? '' : (string)$v; }

class FakeName {
  private $n;
  public function __construct($n) { $this->n = $n; }
  public function Name() { return $this->n; }
  public function UrlToIndex() { return 'https://zm.example/zm/index.php'; }
}
class FakeFormatter {
  public function format($t) { return 'formatted'; }
}
class FakeEvent {
  public $Archived = 0;
  public $Emailed = 0;
  private $row;
  public function __construct($row) { $this->row = $row; }
  public function Id() { return 5; }
  public function Name() { return 'Event 5'; }
  public function MonitorId() { return 1; }
  public function Cause() { return 'Motion'; }
  public function Tags() { return array(); }
  public function Notes() { return ''; }
  public function Width() { return 640; }
  public function Height() { return 480; }
  public function Length() { return 10; }
  public function StartDateTime() { return '2026-01-01 00:00:00'; }
  public function EndDateTime() { return null; }
  public function Frames() { return $this->row['Frames']; }
  public function AlarmFrames() { return $this->row['AlarmFrames']; }
  public function TotScore() { return 0; }
  public function AvgScore() { return 0; }
  public function MaxScore() { return $this->row['MaxScore']; }
  public function DiskSpace($x = null) { return null; }
  public function Storage() { return new FakeName('Default'); }
  public function SecondaryStorageId() { return 0; }
  public function SecondaryStorage() { return new FakeName(''); }
  public function DefaultVideo() { return ''; }
  public function Path() { return '1/2026-01-01/5'; }
  public function Latitude() { return ''; }
  public function Longitude() { return ''; }
  public function Server() { return new FakeName(''); }
}
class FakeMonitor {
  public function Name() { return 'Front'; }
  public function WhatDisplay() { return 'Events'; }
  public function LabelFormat() { return ''; }
}

// The counter literals the page script carries, decoded the way a browser reads
// them. A NULL value used to become the empty string, not 0.
function countersInPage($row) {
  global $dateTimeFormatter, $connkey, $Event, $monitor, $filterQuery, $sortQuery,
    $rates, $rate, $scale, $streamMode, $popup;
  $dateTimeFormatter = new FakeFormatter();
  $connkey = 1234;
  $Event = new FakeEvent($row);
  $monitor = new FakeMonitor();
  $filterQuery = '';
  $sortQuery = '';
  $rates = array(100 => '1x');
  $rate = 100;
  $scale = 0;
  $streamMode = 'jpeg';
  $popup = 0;
  ob_start();
  require __DIR__.'/../../web/skins/classic/views/js/event.js.php';
  $js = ob_get_clean();

  $out = array();
  foreach (array('Frames', 'AlarmFrames', 'MaxScore') as $key) {
    if (!preg_match('/^\s*'.$key.': (.*),$/m', $js, $m)) return null;
    $lit = trim($m[1]);
    if (!preg_match("/^'((?:[^'\\\\]|\\\\.)*)'$/", $lit, $q)) return null;
    $out[$key] = stripcslashes($q[1]);
  }
  return $out;
}

$fresh = countersInPage(array('Frames' => null, 'AlarmFrames' => null, 'MaxScore' => null));
check('NULL Frames is written as 0', $fresh['Frames'], '0');
check('NULL AlarmFrames is written as 0', $fresh['AlarmFrames'], '0');
check('NULL MaxScore is written as 0', $fresh['MaxScore'], '0');

$done = countersInPage(array('Frames' => 12, 'AlarmFrames' => 3, 'MaxScore' => 40));
check('a real Frames count is kept', $done['Frames'], '12');
check('a real AlarmFrames count is kept', $done['AlarmFrames'], '3');
check('a real MaxScore is kept', $done['MaxScore'], '40');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
