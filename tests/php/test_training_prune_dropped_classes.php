<?php
// When an existing training frame is re-saved with different labels, classes
// that this frame stopped using (and that no other label file references) are
// dropped and remaining IDs are re-indexed. Prepared/unused classes that were
// never on the re-saved frame are kept intact.
//
// Run as: php tests/php/test_training_prune_dropped_classes.php [root]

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
function ajaxError($m) { $GLOBALS['out'] = 'error: '.$m; throw new Done(); }
function ajaxResponse($r = array()) { $GLOBALS['out'] = 'ok'; throw new Done(); }

$tmp = getenv('ZM_TRAIN_TMP') ?: sys_get_temp_dir().'/zm_train_prune_'.getmypid();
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

if (isset($argv[2]) && isset($argv[3])) {
  $_REQUEST = array('action' => 'save', 'eid' => '7', 'fid' => $argv[2], 'width' => '100', 'height' => '100',
    'annotations' => $argv[3]);
  try { include $file; } catch (Done $e) {}
  echo $GLOBALS['out'];
  exit(0);
}

function reset_data() {
  global $tmp, $evdir;
  exec('rm -rf '.escapeshellarg($tmp.'/train'));
  @mkdir($evdir, 0700, true);
  file_put_contents($evdir.'/alarm.jpg', 'a');
  file_put_contents($evdir.'/00001-capture.jpg', 'b');
}

function save($fid, $annotations) {
  global $root, $argv;
  return trim(shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($argv[0]).' '.escapeshellarg($root).' '.
    escapeshellarg($fid).' '.escapeshellarg(json_encode($annotations)).' 2>/dev/null'));
}

function box($label) {
  return array('label' => $label, 'x1' => 10, 'y1' => 10, 'x2' => 20, 'y2' => 20);
}

function data($name) {
  return @file_get_contents(ZM_TRAINING_DATA_DIR.'/'.$name);
}

function yaml_names($names) {
  $y = "path: .\ntrain: images/all\nval: images/all\nnames:\n";
  foreach ($names as $i => $n) $y .= "  $i: \"$n\"\n";
  return $y;
}

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $n\n";
  else { $failures++; echo "FAIL - $n (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

// 1. Single frame: cat -> dog drops cat and re-indexes dog to 0
reset_data();
check('save cat on frame alarm', save('alarm', array(box('cat'))), 'ok');
check('re-save frame alarm as dog', save('alarm', array(box('dog'))), 'ok');
check('unused cat is removed from data.yaml', data('data.yaml'), yaml_names(array('dog')));
check('dog label is re-indexed to 0', data('labels/all/event_7_frame_alarm.txt'), "0 0.150000 0.150000 0.100000 0.100000\n");

// 2. Two frames: frame alarm has cat, frame 1 has person; re-saving alarm as dog drops cat and re-indexes both
reset_data();
save('alarm', array(box('cat')));
save('1', array(box('person')));
save('alarm', array(box('dog')));
check('cat dropped, person and dog kept in order', data('data.yaml'), yaml_names(array('person', 'dog')));
check('frame 1 updated to class 0 (person)', data('labels/all/event_7_frame_1.txt'), "0 0.150000 0.150000 0.100000 0.100000\n");
check('frame alarm updated to class 1 (dog)', data('labels/all/event_7_frame_alarm.txt'), "1 0.150000 0.150000 0.100000 0.100000\n");

// 3. Shared class: cat on both frames; re-saving alarm as dog keeps cat
reset_data();
save('alarm', array(box('cat')));
save('1', array(box('cat')));
save('alarm', array(box('dog')));
check('cat kept because frame 1 still uses it', data('data.yaml'), yaml_names(array('cat', 'dog')));
check('frame 1 remains class 0 (cat)', data('labels/all/event_7_frame_1.txt'), "0 0.150000 0.150000 0.100000 0.100000\n");
check('frame alarm uses class 1 (dog)', data('labels/all/event_7_frame_alarm.txt'), "1 0.150000 0.150000 0.100000 0.100000\n");

// 4. Prepared/unused classes in data.yaml are preserved
reset_data();
@mkdir(ZM_TRAINING_DATA_DIR, 0700, true);
file_put_contents(ZM_TRAINING_DATA_DIR.'/data.yaml', yaml_names(array('person', 'dog')));
save('alarm', array(box('cat')));
check('saving new frame keeps prepared classes', data('data.yaml'), yaml_names(array('person', 'dog', 'cat')));
save('alarm', array(box('bird')));
check('re-saving drops only cat and keeps prepared classes', data('data.yaml'), yaml_names(array('person', 'dog', 'bird')));
check('frame alarm updated to class 2 (bird)', data('labels/all/event_7_frame_alarm.txt'), "2 0.150000 0.150000 0.100000 0.100000\n");

// 5. Re-saving sole annotated frame as background removes its dropped class and deletes data.yaml
reset_data();
save('alarm', array(box('cat')));
save('alarm', array());
check('background re-save leaves empty label file', data('labels/all/event_7_frame_alarm.txt'), '');
check('data.yaml removed when last class is dropped', data('data.yaml'), false);

exec('rm -rf '.escapeshellarg($tmp));
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
}
