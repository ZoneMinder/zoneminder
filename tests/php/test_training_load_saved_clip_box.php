<?php
// ajax/training.php load_saved turned YOLO centre+size back into pixels without clipping, so a label
// whose box overhangs the image was returned with coordinates outside the frame and the editor drew it
// there. The corners are now ordered and clipped to the image, matching save.
//
// Run as: php tests/php/test_training_load_saved_clip_box.php [root]   (root defaults to the repo)

namespace ZM {
  class Event {
    static function find_one($f) { return new Event(); }
    function Width() { return 100; }
    function Height() { return 100; }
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
function detaintPath($p) { return $p; }
function translate($k) { return $k; }
function ajaxError($m) { $GLOBALS['out'] = 'error: '.$m; throw new Done(); }
function ajaxResponse($r = array()) { $GLOBALS['out'] = $r; throw new Done(); }

$tmp = getenv('ZM_TRAIN_TMP') ?: sys_get_temp_dir().'/zm_train_load_clip_'.getmypid();
putenv('ZM_TRAIN_TMP='.$tmp);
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
$_SERVER['REQUEST_METHOD'] = 'GET';

// training.php declares functions, so each load runs in a child process (argv[2] = label line).
if (isset($argv[2])) {
  $labelFile = ZM_TRAINING_DATA_DIR.'/labels/all/event_7_frame_alarm.txt';
  @mkdir(dirname($labelFile), 0700, true);
  file_put_contents($labelFile, $argv[2]."\n");
  $_REQUEST = array('action' => 'load_saved', 'eid' => '7', 'fid' => 'alarm');
  try { include $file; } catch (Done $e) {}
  echo json_encode($GLOBALS['out']);
  exit(0);
}

function load($line) {
  global $root, $argv;
  return json_decode(trim(shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($argv[0]).' '.
    escapeshellarg($root).' '.escapeshellarg($line).' 2>/dev/null')), true);
}

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $n\n";
  else { $failures++; echo "FAIL - $n (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

function box($ann) {
  return array($ann['x1'], $ann['y1'], $ann['x2'], $ann['y2']);
}

check('box inside the image is unchanged',
  box(load('0 0.2 0.4 0.2 0.4')['annotations'][0]), array(10, 20, 30, 60));
check('box overhanging the right and bottom edge is clipped',
  box(load('0 0.9 0.95 0.4 0.3')['annotations'][0]), array(70, 80, 100, 100));
check('box overhanging the left and top edge is clipped',
  box(load('0 0.1 0.1 0.4 0.3')['annotations'][0]), array(0, 0, 30, 25));
check('box with swapped corners keeps its size',
  box(load('0 0.5 0.5 -0.4 -0.3')['annotations'][0]), array(30, 35, 70, 65));

exec('rm -rf '.escapeshellarg($tmp));
exit($failures ? 1 : 0);
}
