<?php
// web/ajax/v4l2_settings.php must report an error when zmu fails (zmc stopped,
// device busy or not readable), not {"result":"Ok"} with an empty control value.
// The real script is run with the web helpers stubbed and exec() replaced, so
// the test checks behaviour, not source text.
//
// Run as: php tests/php/test_ajax_v4l2_settings_zmu_failure.php [repo root]

$root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';
$script = $root.'/web/ajax/v4l2_settings.php';
if (!is_file($script)) {
  fwrite(STDERR, "no such file: $script\n");
  exit(2);
}

class V4L2TestStop extends Exception {
  public $kind;
  public $data;
  public $httpCode;
  public function __construct($kind, $data = null, $httpCode = 200) {
    parent::__construct($kind);
    $this->kind = $kind;
    $this->data = $data;
    $this->httpCode = $httpCode;
  }
}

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

$source = file_get_contents($script);
$source = preg_replace('/^<\?php/', '', $source);
$source = preg_replace('/^\s*require_once\s*\(.*?\);\s*$/m', '', $source);
$source = preg_replace('/\?>\s*$/', '', $source);

function run_v4l2($request, $rc, $lines) {
  global $source;
  static $n = 0;
  $ns = 'V4L2Run'.(++$n);
  $GLOBALS['v4l2_commands'] = array();
  $GLOBALS['v4l2_args'] = array();
  $GLOBALS['v4l2_warnings'] = array();
  $GLOBALS['v4l2_rc'] = $rc;
  $GLOBALS['v4l2_lines'] = $lines;
  $_REQUEST = $request;
  $prelude = <<<PHP
namespace {$ns}\ZM;
function Warning(\$m) { \$GLOBALS['v4l2_warnings'][] = \$m; }
namespace {$ns};
function canView(\$area, \$mid = false) { return true; }
function canEdit(\$area) { return true; }
function validInt(\$v) { return (int)\$v; }
function getZmuCommand(\$args) { \$GLOBALS['v4l2_args'][] = \$args; return 'fake-zmu'; }
function exec(\$command, &\$output = null, &\$result_code = null) {
  \$GLOBALS['v4l2_commands'][] = \$command;
  \$output = \$GLOBALS['v4l2_lines'];
  \$result_code = \$GLOBALS['v4l2_rc'];
  return \$output ? end(\$output) : '';
}
function ajaxError(\$message, \$code = 200, \$reason = null) { throw new \\V4L2TestStop('error', \$message, \$code); }
function ajaxResponse(\$result = false) { throw new \\V4L2TestStop('response', \$result); }
PHP;
  try {
    eval($prelude.$source);
  } catch (V4L2TestStop $e) {
    return array('kind' => $e->kind, 'data' => $e->data, 'code' => $e->httpCode,
      'commands' => $GLOBALS['v4l2_commands'], 'warnings' => $GLOBALS['v4l2_warnings']);
  }
  return array('kind' => 'none', 'data' => null, 'code' => null,
    'commands' => $GLOBALS['v4l2_commands'], 'warnings' => $GLOBALS['v4l2_warnings']);
}

$controls = array(
  'newBrightness' => 'Brightness',
  'newContrast' => 'Contrast',
  'newHue' => 'Hue',
  'newColour' => 'Colour',
);

foreach ($controls as $field => $name) {
  $r = run_v4l2(array('mid' => '1', $field => '50'), 1, array());
  check("$name: failing zmu reports an error", $r['kind'], 'error');
  check("$name: the error keeps HTTP 200 for the JSON client", $r['code'], 200);
  check("$name: the zmu command was run", count($r['commands']), 1);
}

$r = run_v4l2(array('mid' => '1', 'newBrightness' => '50'), 0, array('50'));
check('successful zmu answers Ok', $r['kind'], 'response');
check('successful zmu returns the control value', $r['data']['controls'],
  array(array('control' => 'Brightness', 'value' => '50')));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
