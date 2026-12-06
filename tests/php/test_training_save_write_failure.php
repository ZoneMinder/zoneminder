<?php
// ajax/training.php save answered "saved" when the label file or data.yaml could not be written, leaving
// an image with no label (which a trainer reads as a background image) or class ids that data.yaml does
// not name. A failed write is now an error.
//
// Run as: php tests/php/test_training_save_write_failure.php [root]   (root defaults to the repo)

namespace ZM {
  class Event {
    static function find_one($f) { return new Event(); }
    function Path() { return $GLOBALS['evdir']; }
    function canView() { return true; }
  }
  function Debug($m) {}
  function Warning($m) {}
  function Error($m) {}
}

namespace {
class Done extends \Exception {}
function canView($a) { return true; }
function canEdit($a) { return true; }
function validCardinal($v) { return preg_replace('/\D/', '', $v); }
function validHtmlStr($v) { return $v; }
function translate($k) { return $k; }
function ajaxError($m) { $GLOBALS['out'] = 'error'; throw new Done(); }
function ajaxResponse($r = array()) { $GLOBALS['out'] = 'ok'; throw new Done(); }

$tmp = getenv('ZM_TRAIN_TMP') ?: sys_get_temp_dir().'/zm_train_wfail_'.getmypid();
putenv('ZM_TRAIN_TMP='.$tmp);
$evdir = $tmp.'/ev';
define('ZM_OPT_TRAINING', true);
define('ZM_TRAINING_DATA_DIR', $tmp.'/train');
define('ZM_EVENT_IMAGE_DIGITS', 5);
$stubdir = $tmp.'/stub';
@mkdir($stubdir.'/includes', 0700, true);
file_put_contents($stubdir.'/includes/Event.php', "<?php\n");
set_include_path($stubdir.PATH_SEPARATOR.get_include_path());

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$file = $root.'/web/ajax/training.php';
$user = null;
$_SERVER['REQUEST_METHOD'] = 'POST';

// training.php declares functions, so each save runs in a child process (argv[2] = annotations JSON).
if (isset($argv[2])) {
  $_REQUEST = array('action' => 'save', 'eid' => '7', 'fid' => 'alarm', 'width' => '100', 'height' => '100',
    'annotations' => $argv[2]);
  try { include $file; } catch (Done $e) {}
  echo $GLOBALS['out'];
  exit(0);
}

function reset_data() {
  global $tmp, $evdir;
  exec('rm -rf '.escapeshellarg($tmp.'/train'));
  @mkdir($evdir, 0700, true);
  file_put_contents($evdir.'/alarm.jpg', 'x');
}

function save($annotations) {
  global $root, $argv;
  return trim(shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($argv[0]).' '.escapeshellarg($root).' '.
    escapeshellarg(json_encode($annotations)).' 2>/dev/null'));
}

function box($label) {
  return array('label' => $label, 'x1' => 10, 'y1' => 10, 'x2' => 20, 'y2' => 20);
}

function data($name) {
  return @file_get_contents(ZM_TRAINING_DATA_DIR.'/'.$name);
}

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $n\n";
  else { $failures++; echo "FAIL - $n (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$yaml = function($names) {
  $y = "path: .\ntrain: images/all\nval: images/all\nnames:\n";
  foreach ($names as $i => $n) $y .= "  $i: \"$n\"\n";
  return $y;
};

reset_data();
save(array(box('car'), box('traffic light')));
save(array(box('car')));
check('labels still reuse their class, spaces become underscores', data('data.yaml'), $yaml(array('car', 'traffic_light')));
check('a second save of car points at class 0', data('labels/all/event_7_frame_alarm.txt'), "0 0.150000 0.150000 0.100000 0.100000\n");
check('0 is a usable label', save(array(box('0'))), 'ok');
reset_data();
check('no annotations saves a background image', save(array()), 'ok');
check('as an empty label file', data('labels/all/event_7_frame_alarm.txt'), '');
check('and no data.yaml', data('data.yaml'), false);

reset_data();
mkdir(ZM_TRAINING_DATA_DIR.'/labels/all/event_7_frame_alarm.txt', 0700, true);
check('a label file that cannot be written is an error', save(array(box('a'))), 'error');
check('a failed label write leaves no image behind',
  file_exists(ZM_TRAINING_DATA_DIR.'/images/all/event_7_frame_alarm.jpg'), false);

reset_data();
mkdir(ZM_TRAINING_DATA_DIR.'/data.yaml', 0700, true);
check('a data.yaml that cannot be written is an error', save(array(box('a'))), 'error');
check('a failed data.yaml write leaves no image behind',
  file_exists(ZM_TRAINING_DATA_DIR.'/images/all/event_7_frame_alarm.jpg'), false);
check('a failed data.yaml write leaves no label behind',
  file_exists(ZM_TRAINING_DATA_DIR.'/labels/all/event_7_frame_alarm.txt'), false);

// A failed save of an existing sample keeps what was there, image included.
reset_data();
save(array(box('car')));
$label = data('labels/all/event_7_frame_alarm.txt');
file_put_contents($evdir.'/alarm.jpg', 'changed');
unlink(ZM_TRAINING_DATA_DIR.'/data.yaml');
mkdir(ZM_TRAINING_DATA_DIR.'/data.yaml', 0700);
check('re-saving with an unwritable data.yaml is an error', save(array(box('bike'), box('car'))), 'error');
check('the existing image is put back', data('images/all/event_7_frame_alarm.jpg'), 'x');
check('the existing label is put back', data('labels/all/event_7_frame_alarm.txt'), $label);

exec('rm -rf '.escapeshellarg($tmp));
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
}
