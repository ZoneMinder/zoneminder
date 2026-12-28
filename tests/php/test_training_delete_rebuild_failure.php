<?php
// ajax/training.php delete and browse_delete removed the requested files, then
// ignored a failed rebuild of the remaining label files or data.yaml and still
// answered success. A rebuild that cannot reindex a label file, write data.yaml
// or remove a data.yaml that no longer has classes must now be an error.
//
// Run as: php tests/php/test_training_delete_rebuild_failure.php [root]   (root defaults to the repo)

namespace ZM {
  class Event {
    static function find_one($f) { return in_array((int)$f['Id'], array(7, 8)) ? new Event() : null; }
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
function ajaxError($m) { echo 'error'; throw new Done(); }
function ajaxResponse($r = array()) { echo 'ok:'.json_encode($r['deleted']); throw new Done(); }

if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
  echo "skip - running as root, read-only files are not enforced\n";
  exit(0);
}

$tmp = getenv('ZM_TRAIN_TMP') ?: sys_get_temp_dir().'/zm_train_rebuild_'.getmypid();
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
$_SERVER['REQUEST_METHOD'] = 'POST';

// training.php declares functions, so each request runs in a child process (argv[2] = action).
if (isset($argv[2])) {
  $req = array('action' => $argv[2], 'eid' => '7', 'fid' => 'alarm');
  if ($argv[2] === 'browse_delete') {
    $req['path'] = 'images/all/event_7_frame_alarm.jpg';
  }
  $_REQUEST = $req;
  try { include $file; } catch (Done $e) {}
  exit(0);
}

function setup($mode) {
  $d = ZM_TRAINING_DATA_DIR;
  exec('chmod -R u+w '.escapeshellarg($d).' 2>/dev/null; rm -rf '.escapeshellarg($d));
  mkdir($d.'/images/all', 0700, true);
  mkdir($d.'/labels/all', 0700, true);
  file_put_contents($d.'/images/all/event_7_frame_alarm.jpg', 'x');
  file_put_contents($d.'/labels/all/event_7_frame_alarm.txt', "0 0.5 0.5 0.2 0.2\n");
  file_put_contents($d.'/data.yaml',
    "path: .\ntrain: images/all\nval: images/all\nnames:\n  0: \"car\"\n  1: \"truck\"\n");
  if ($mode !== 'yaml_unlink_fails') {
    file_put_contents($d.'/labels/all/event_8_frame_alarm.txt', "1 0.2 0.2 0.1 0.1\n");
  }
  if ($mode === 'label_write_fails') {
    chmod($d.'/labels/all/event_8_frame_alarm.txt', 0400);
  } else if ($mode === 'yaml_write_fails') {
    chmod($d.'/data.yaml', 0400);
  } else if ($mode === 'yaml_unlink_fails') {
    chmod($d, 0500);
  }
}

function run($action) {
  global $root, $argv;
  return trim(shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($argv[0]).' '.escapeshellarg($root).' '.
    escapeshellarg($action).' 2>/dev/null'));
}

register_shutdown_function(function () {
  global $tmp;
  @chmod($tmp.'/train', 0700);
  exec('chmod -R u+w '.escapeshellarg($tmp).' 2>/dev/null; rm -rf '.escapeshellarg($tmp));
});

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $n\n";
  else { $failures++; echo "FAIL - $n (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$modes = array(
  'label_write_fails' => 'a remaining label file that cannot be rewritten',
  'yaml_write_fails' => 'a data.yaml that cannot be rewritten',
  'yaml_unlink_fails' => 'a data.yaml that cannot be removed',
);
foreach (array('delete', 'browse_delete') as $action) {
  foreach ($modes as $mode => $what) {
    setup($mode);
    check("$action reports an error for $what", run($action), 'error');
  }
  setup('ok');
  check("$action still succeeds when the rebuild works", substr(run($action), 0, 2), 'ok');
}

exit($failures ? 1 : 0);
}
