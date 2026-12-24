<?php
// MonitorsController::alarm() answered HTTP 200 even when zmu failed (rc != 0),
// with status false only in the body. A REST client that follows the status code
// treated a failed arm/disarm as delivered. The method is taken from the source
// and run against stubs: a failed command must answer 4xx/5xx, a successful one 200.
//
// Run as: php tests/php/test_api_monitor_alarm_failure_status.php [repo root]

$root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';
$file = $root.'/web/api/app/Controller/MonitorsController.php';
if (!is_file($file)) {
  fwrite(STDERR, "no such file: $file\n");
  exit(2);
}
$source = file_get_contents($file);

function extract_method($source, $name) {
  $start = strpos($source, 'function '.$name.'(');
  if ($start === false) return '';
  $open = strpos($source, '{', $start);
  $depth = 0;
  for ($i = $open; $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  return substr($source, $start, $i - $start + 1);
}

$method = preg_replace('/^\s*require_once\b.*$/m', '', extract_method($source, 'alarm'));
$cause_method = preg_replace('/^\s*require_once\b.*$/m', '', extract_method($source, 'alarmCause'));
// alarm() reads the password with AppController::requestPassword(); take the real one.
$password_method = extract_method(file_get_contents($root.'/web/api/app/Controller/AppController.php'), 'requestPassword');
if ($method === '' or $cause_method === '' or $password_method === '') {
  fwrite(STDERR, "could not find alarm()/alarmCause()/requestPassword()\n");
  exit(2);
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

$prelude = <<<'PHP'
namespace AlarmApiHarness\ZM;
function Debug($m) {}
class Monitor {
  public static $deleted = false;
  public static $can_edit = true;
  public function __construct($id = null) {}
  public function Deleted() { return self::$deleted; }
  public function canEdit() { return self::$can_edit; }
  public function canView() { return true; }
}
namespace AlarmApiHarness;
define('ZM_PATH_BIN', '/fake/bin');
class NotFoundException extends \Exception {}
class BadRequestException extends \Exception {}
class UnauthorizedException extends \Exception {}
function __($s) { return $s; }
function zmuCredentials($password = null) { return ''; }
function exec($command, &$output = null, &$result_code = null) {
  $GLOBALS['alarm_commands'][] = $command;
  $output = $GLOBALS['alarm_output'];
  $result_code = $GLOBALS['alarm_rc'];
  return $output ? end($output) : '';
}
class FakeModel {
  public function exists($id = null) { return true; }
}
class FakeRequest {
  public $params = array('named' => array());
  public $query = array();
  public $data = array();
  public function query($k) { return array_key_exists($k, $this->query) ? $this->query[$k] : null; }
  public function data($k) { return array_key_exists($k, $this->data) ? $this->data[$k] : null; }
}
class FakeResponse {
  public $status = 200;
  public function statusCode($code = null) {
    if ($code !== null) $this->status = $code;
    return $this->status;
  }
}
class HarnessBase {
  protected function requireOwnRequest() {} // see test_api_own_request.php
  public $request;
  public $response;
  public $Monitor;
  public $vars = array();
  public function __construct($named) {
    $this->request = new FakeRequest();
    $this->request->params['named'] = $named;
    $this->response = new FakeResponse();
    $this->Monitor = new FakeModel();
  }
  public function set($vars) { $this->vars = $vars; }
}
PHP;
eval($prelude.'class Harness extends HarnessBase { '.$method.$cause_method.' protected '.$password_method.' }');

function run_alarm($named, $rc, $output) {
  $GLOBALS['alarm_commands'] = array();
  $GLOBALS['alarm_rc'] = $rc;
  $GLOBALS['alarm_output'] = $output;
  $h = new AlarmApiHarness\Harness($named);
  $thrown = null;
  try {
    $h->alarm();
  } catch (\Throwable $e) {
    $thrown = $e;
  }
  if ($thrown) {
    echo '  (alarm threw '.get_class($thrown).': '.$thrown->getMessage().")\n";
  }
  return array('status' => $h->response->status, 'vars' => $h->vars,
    'thrown' => $thrown, 'commands' => $GLOBALS['alarm_commands']);
}

$r = run_alarm(array('id' => '1', 'command' => 'on'), 255, array('zmu: connect failed'));
check('failed alarm command is not reported as HTTP success', $r['status'] >= 400, true);
check('failed alarm command keeps the error body', $r['vars']['status'], 'false');
check('failed alarm command keeps the exit code', $r['vars']['code'], 255);
check('failed alarm command runs zmu once', count($r['commands']), 1);

$r = run_alarm(array('id' => '1', 'command' => 'on'), 0, array('Alarmed event id: 5'));
check('successful alarm command still answers 200', $r['status'], 200);
check('successful alarm command returns zmu output', $r['vars']['status'], 'Alarmed event id: 5');
check('successful alarm command serializes status and output', $r['vars']['_serialize'],
  array('status', 'output'));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
