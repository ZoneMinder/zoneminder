<?php
// Event::getImageSrc() makes a scaled thumbnail from the frame's JPEG. A source
// whose header can't be read, gives a zero side, or doesn't decode must not throw:
// the frame keeps its full size image instead, and no thumbnail file is written.
//
// Run as: php tests/php/test_event_thumbnail_bad_source.php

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

if (!function_exists('imagecreatefromjpeg')) {
  echo "skip - php-gd is not installed\n";
  exit(0);
}

$stubdir = sys_get_temp_dir().'/zm_event_thumb_stubs_'.getmypid();
@mkdir($stubdir, 0700, true);
foreach (array('database.php', 'Storage.php', 'functions.php', 'Event_Tag.php', 'Tag.php') as $stub) {
  file_put_contents($stubdir.'/'.$stub, "<?php\n");
}
set_include_path($stubdir.PATH_SEPARATOR.__DIR__.'/../../web/includes'.PATH_SEPARATOR.get_include_path());

define('ZM_EVENT_IMAGE_DIGITS', 5);
define('ZM_WEB_SCALE_THUMBS', true);
define('SCALE_BASE', 100);

function Warning($s) {}
function Error($s) {}
function Debug($s) {}
function Info($s) {}

class Storage {
  public function __construct($id = null) {}
  public static function find_one($params) { return new Storage(); }
}
class Monitor {}

require_once __DIR__.'/../../web/includes/Event.php';

class TestEvent extends Event {
  public $dir;
  public function Path() { return $this->dir; }
  public function Storage($new = null) { return new Storage(); }
}

$dir = sys_get_temp_dir().'/zm_event_thumb_'.getmypid();
@mkdir($dir, 0700, true);

$im = imagecreatetruecolor(64, 48);
ob_start();
imagejpeg($im);
$good = ob_get_clean();
$zeroHeight = $good;
$sof = strpos($zeroHeight, "\xFF\xC0");
$zeroHeight[$sof + 5] = "\0";
$zeroHeight[$sof + 6] = "\0";

function thumbnail_for($content) {
  global $dir;
  foreach (glob($dir.'/*') as $f) unlink($f);
  file_put_contents($dir.'/00001-capture.jpg', $content);
  $event = new TestEvent(array('Id' => 1));
  $event->dir = $dir;
  $frame = array('FrameId' => 1, 'Type' => 'Normal', 'Delta' => 0);
  try {
    return $event->getImageSrc($frame, 50);
  } catch (\Throwable $e) {
    return get_class($e).': '.$e->getMessage();
  }
}

$r = thumbnail_for($good);
$size = is_array($r) ? @getimagesize($r['thumbPath']) : false;
check('a good source gets a 32x24 thumbnail', $size ? array($size[0], $size[1]) : $r, array(32, 24));

foreach (array(
  'a source whose header gives a zero height' => $zeroHeight,
  'a source with no readable header' => 'not a jpeg',
  'a source that has a header but does not decode' => substr($good, 0, 300),
) as $name => $content) {
  $r = thumbnail_for($content);
  check("$name keeps the full size image", is_array($r) ? $r['thumbPath'] : $r, $dir.'/00001-capture.jpg');
  check("$name writes no thumbnail", file_exists($dir.'/00001-capture-50.jpg'), false);
}

foreach (glob($dir.'/*') as $f) unlink($f);
rmdir($dir);
foreach (glob($stubdir.'/*') as $f) unlink($f);
rmdir($stubdir);
echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
