<?php
// ZM\Event::getImageSrc() accepts a bare frame id and loads the Frames row.
// Frames has no Id column (its key is EventId,FrameId), so a lookup by Id
// errors and the frame metadata is lost: an alarm frame then reads as a normal
// one and its analysis JPEG is not recognised. The row must be looked up by
// FrameId, constrained to the event's own EventId when it is known.
//
// Run as: php tests/php/test_event_image_src_frame_lookup.php

namespace ZM;

$failures = 0;
$passes = 0;
function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

$errors = array();
function Error($s) { global $errors; $errors[] = $s; }
function Warning($s) {}
function Debug($s) {}
function Info($s) {}

$frameRows = array();
$findParams = array();
function dbFetchOne($sql, $col = null, $values = null) { return null; }

$stubdir = sys_get_temp_dir().'/zm_event_src_lookup_stubs_'.getmypid();
@mkdir($stubdir, 0700, true);
foreach (array('database.php', 'Storage.php', 'functions.php', 'Event_Tag.php', 'Tag.php') as $stub) {
  file_put_contents($stubdir.'/'.$stub, "<?php\n");
}

$eventFile = __DIR__.'/../../web/includes/Event.php';
if (!is_file($eventFile)) {
  echo "FAIL - cannot read $eventFile\n";
  exit(1);
}
$eventFile = realpath($eventFile);
set_include_path(
  $stubdir.PATH_SEPARATOR.
  dirname($eventFile).PATH_SEPARATOR.
  __DIR__.'/../../web/includes'.PATH_SEPARATOR.
  get_include_path()
);

if (!defined('ZM_EVENT_IMAGE_DIGITS')) define('ZM_EVENT_IMAGE_DIGITS', 5);
if (!defined('SCALE_BASE')) define('SCALE_BASE', 100);
if (!defined('ZM_WEB_SCALE_THUMBS')) define('ZM_WEB_SCALE_THUMBS', false);

class Frame {
  public $EventId = 0;
  public $FrameId = 0;
  public $Type = 'Normal';
  public $Delta = 0;
  public function __construct($row = array()) {
    foreach ($row as $k => $v) $this->$k = $v;
  }
  public static function find_one($params = array(), $options = array()) {
    global $frameRows, $findParams;
    $findParams[] = $params;
    // Frames has no Id column: such a query errors, so no row comes back.
    if (array_key_exists('Id', $params)) return null;
    foreach ($frameRows as $row) {
      $ok = true;
      foreach ($params as $k => $v) {
        if (!isset($row[$k]) or $row[$k] != $v) $ok = false;
      }
      if ($ok) return new Frame($row);
    }
    return null;
  }
}

class Storage {
  public function __construct($id = null) {}
  public static function find_one($params = array()) { return new Storage(); }
  public function Path() { return ''; }
  public function Scheme($s = null) { return 'Medium'; }
}

require_once $eventFile;

class TestEvent extends Event {
  public $dir = '';
  public function Path() { return $this->dir; }
  public function Storage($new = null) { return new Storage(); }
  public function DefaultVideo() { return ''; }
  public function find_virtual_frame($fid) { return null; }
}

$dir = sys_get_temp_dir().'/zm_event_src_lookup_'.getmypid();
@mkdir($dir, 0700, true);
file_put_contents($dir.'/00005-analyse.jpg', 'not-really-a-jpeg');

function run_lookup($event, $dir, $frameId, $row) {
  global $frameRows, $findParams, $errors;
  $frameRows = $row === null ? array() : array($row);
  $findParams = array();
  $errors = array();
  $event->dir = $dir;
  $imageData = $event->getImageSrc($frameId, SCALE_BASE, false);
  return array('data' => $imageData, 'params' => $findParams, 'errors' => $errors);
}

$row = array('EventId' => 7, 'FrameId' => 5, 'Type' => 'Alarm', 'Delta' => 0.5);

echo "case A: event id known, alarm frame\n";
$r = run_lookup(new TestEvent(array('Id' => 7)), $dir, 5, $row);
check('lookup happened', count($r['params']), 1);
check('lookup uses FrameId', isset($r['params'][0]['FrameId']) && $r['params'][0]['FrameId'] == 5, true);
check('lookup scopes to the event', isset($r['params'][0]['EventId']) && $r['params'][0]['EventId'] == 7, true);
check('lookup does not use the missing Id column', array_key_exists('Id', $r['params'][0]), false);
check('alarm frame metadata survives', $r['data']['imageClass'], 'alarm');
check('analysis JPEG is recognised', $r['data']['hasAnalysisImage'], true);
check('analysis JPEG is served', $r['data']['isAnalysisImage'], true);
check('analysis JPEG path used', $r['data']['imagePath'], $dir.'/00005-analyse.jpg');

echo "case B: event id unknown, alarm frame\n";
$r = run_lookup(new TestEvent(), $dir, 5, $row);
check('lookup uses FrameId', isset($r['params'][0]['FrameId']) && $r['params'][0]['FrameId'] == 5, true);
check('lookup does not use the missing Id column', array_key_exists('Id', $r['params'][0]), false);
check('analysis JPEG is recognised', $r['data']['hasAnalysisImage'], true);
check('analysis JPEG is served', $r['data']['isAnalysisImage'], true);

echo "\n$passes passed, $failures failed\n";
array_map('unlink', glob($dir.'/*'));
@rmdir($dir);
array_map('unlink', glob($stubdir.'/*'));
@rmdir($stubdir);
exit($failures ? 1 : 0);
