<?php
// ajax/training.php wrote the class names of data.yaml bare, so a label like `on`, `no`, `null`, `123`
// or `-` was read back by YOLO as a boolean, null, number or list marker. They are now double-quoted,
// and a data.yaml an older version wrote bare is still read.
//
// Run as: php tests/php/test_training_data_yaml_quoting.php [root]   (root defaults to the repo)

namespace ZM {
  class Event {
    static function find_one($f) { return new Event(); }
    function Path() { return $GLOBALS['evdir']; }
    function Width() { return 100; }
    function Height() { return 100; }
    function MonitorId() { return 1; }
    // training.php refuses events of monitors the user cannot view (#7431).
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

$tmp = getenv('ZM_TRAIN_TMP') ?: sys_get_temp_dir().'/zm_train_yaml_'.getmypid();
putenv('ZM_TRAIN_TMP='.$tmp);
$evdir = $tmp.'/ev';
@mkdir($evdir, 0700, true);
file_put_contents($evdir.'/alarm.jpg', 'x');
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

// training.php declares functions, so each save runs in a child process (argv[2] = label).
if (isset($argv[2])) {
  if ($argv[2] === '--labels') {
    $_REQUEST = array('action' => 'save');
    try { include $file; } catch (Done $e) {}
    echo json_encode(getClassLabels());
    exit(0);
  }
  $_REQUEST = array('action' => 'save', 'eid' => '7', 'fid' => $argv[3] ?? 'alarm', 'width' => '100', 'height' => '100',
    'annotations' => json_encode(array(array('x1' => 10, 'y1' => 20, 'x2' => 30, 'y2' => 60, 'label' => $argv[2]))));
  try { include $file; } catch (Done $e) {}
  exit(0);
}

function save($label, $fid = 'alarm') {
  global $root, $argv, $evdir;
  if ($fid !== 'alarm') {
    file_put_contents($evdir.'/'.sprintf('%0'.ZM_EVENT_IMAGE_DIGITS.'d-capture.jpg', intval($fid)), 'x');
  }
  shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($argv[0]).' '.escapeshellarg($root).' '.
    escapeshellarg($label).' '.escapeshellarg($fid).' 2>/dev/null');
}

function read_labels() {
  global $root, $argv;
  $out = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($argv[0]).' '.escapeshellarg($root).' --labels 2>/dev/null');
  return json_decode((string)$out, true);
}

function names() {
  $yaml = @file_get_contents(ZM_TRAINING_DATA_DIR.'/data.yaml');
  return preg_replace('/^.*?names:\n/s', '', (string)$yaml);
}

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $n\n";
  else { $failures++; echo "FAIL - $n (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

foreach (array('on', 'no', 'null', '123', '-') as $idx => $label) save($label, (string)($idx + 1));
check('labels YAML would read as a boolean, null, number or list marker are quoted',
  names(), "  0: \"on\"\n  1: \"no\"\n  2: \"null\"\n  3: \"123\"\n  4: \"-\"\n");

// The labels already in the file are read back without their quotes, so a later save keeps one pair.
save('car', '6');
check('a quoted label is not quoted twice by the next save',
  names(), "  0: \"on\"\n  1: \"no\"\n  2: \"null\"\n  3: \"123\"\n  4: \"-\"\n  5: \"car\"\n");

// A data.yaml written by an older version has its names bare.
file_put_contents(ZM_TRAINING_DATA_DIR.'/data.yaml', "path: .\ntrain: images/all\nval: images/all\nnames:\n  0: person\n  1: dog\n");
save('cat', '7');
check('a bare data.yaml is read and rewritten quoted',
  names(), "  0: \"person\"\n  1: \"dog\"\n  2: \"cat\"\n");

// A hand-edited data.yaml with single-quoted names keeps the bare name without adding quotes.
file_put_contents(ZM_TRAINING_DATA_DIR.'/data.yaml', "path: .\ntrain: images/all\nval: images/all\nnames:\n  0: 'person'\n  1: \"dog\"\n");
save('cat', '8');
check('a single-quoted data.yaml is read without its quotes',
  names(), "  0: \"person\"\n  1: \"dog\"\n  2: \"cat\"\n");

// Special characters in an existing double-quoted entry round-trip via json_decode/json_encode.
file_put_contents(ZM_TRAINING_DATA_DIR.'/data.yaml', "path: .\ntrain: images/all\nval: images/all\nnames:\n  0: \"a\\\"b\\\\c\"\n  1: \"a/b\"\n");
check('getClassLabels() decodes escaped quotes, backslashes and slashes',
  read_labels(), array("a\"b\\c", "a/b"));
save('cat', '9');
check('escaped quotes, backslashes and slashes round-trip cleanly',
  names(), "  0: \"a\\\"b\\\\c\"\n  1: \"a/b\"\n  2: \"cat\"\n");

// Single-quoted YAML escapes an apostrophe by doubling it ('it''s' -> it's).
file_put_contents(ZM_TRAINING_DATA_DIR.'/data.yaml', "path: .\ntrain: images/all\nval: images/all\nnames:\n  0: 'it''s'\n");
check('getClassLabels() unescapes doubled single quotes',
  read_labels(), array("it's"));
save('cat', '10');
check('single-quoted apostrophe is rewritten quoted cleanly',
  names(), "  0: \"it's\"\n  1: \"cat\"\n");

// Invalid UTF-8 bytes in a hand-edited data.yaml do not make json_encode() drop the class name.
file_put_contents(ZM_TRAINING_DATA_DIR.'/data.yaml', "path: .\ntrain: images/all\nval: images/all\nnames:\n  0: \"caf\xe9\"\n");
save('cat', '11');
check('invalid UTF-8 is substituted instead of dropping the class name',
  names(), "  0: \"caf\xef\xbf\xbd\"\n  1: \"cat\"\n");

exec('rm -rf '.escapeshellarg($tmp));
exit($failures ? 1 : 0);
}
