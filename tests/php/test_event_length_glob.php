<?php
// ZM\Event::Length() reads the length of an event without a stored one from
// its video file. PHP before 8.5 only has GLOB_BRACE where the C library
// does, so on musl (Alpine) looking for the file with it was a fatal error.
//
// Run as: php tests/php/test_event_length_glob.php [repo-root]

namespace ZM;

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
$stubdir = sys_get_temp_dir().'/zm_event_length_'.getmypid();
@mkdir($stubdir, 0700, true);
foreach (array('database.php', 'Storage.php', 'functions.php', 'Event_Tag.php', 'Tag.php') as $stub) {
  file_put_contents($stubdir.'/'.$stub, "<?php\n");
}
set_include_path($stubdir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());

// ffprobe stand-in: the "video" holds its own duration
define('ZM_PATH_FFMPEG', $stubdir.'/ffmpeg');
file_put_contents($stubdir.'/ffprobe', "#!/bin/sh\nfor f; do :; done\ncat \"\$f\"\n");
chmod($stubdir.'/ffprobe', 0700);

function Warning($s) {}
function Error($s) {}
function Debug($s) {}
function Info($s) {}

// Event.php's glob() calls land here
$brace = false;
function glob($pattern, $flags = 0) {
  global $brace;
  if (defined('GLOB_BRACE') and ($flags & \GLOB_BRACE)) $brace = true;
  return \glob($pattern, $flags);
}

class Storage {
  public function __construct($id = null) {}
  public static function find_one($params) { return new Storage(); }
  public function Id() { return 3; }
  public function Path() { global $stubdir; return $stubdir.'/storage'; }
  public function Scheme($s = null) { return 'Shallow'; }
}
class Monitor {}

require_once $root.'/web/includes/Event.php';

function event($length) {
  return new Event(array('Id'=>88, 'MonitorId'=>1, 'StorageId'=>3, 'Scheme'=>'Shallow', 'Length'=>$length));
}

$dir = $stubdir.'/storage/1/88';
mkdir($dir, 0700, true);

check('no video: 0', event('0.00')->Length(), 0);
check('GLOB_BRACE not used', $brace, false);

file_put_contents($dir.'/88-video.h264.mp4', '12.5');
check('finished video is measured', event('0.00')->Length(), 12.5);

file_put_contents($dir.'/incomplete.mp4', '3.5');
check('incomplete video comes first', event('0.00')->Length(), 3.5);

array_map('unlink', \glob($dir.'/*'));
@rmdir($dir);
@rmdir($stubdir.'/storage/1');
@rmdir($stubdir.'/storage');
array_map('unlink', \glob($stubdir.'/*'));
@rmdir($stubdir);
exit($failures ? 1 : 0);
