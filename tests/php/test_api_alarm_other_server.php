<?php
// MonitorsController::alarm() ran zmu on this server for any monitor, so a
// monitor assigned to another server got a local zmu ("not running", or worse a
// local command) instead of being answered like daemonStatus() does. Alarm
// commands are recorded by the server the monitor belongs to, so the local zmu
// cannot reach it. This checks that the alarm of another server's monitor does
// not run zmu and answers with the same explanation as daemonStatus(), while a
// local monitor still runs zmu.
//
// The real controller, the real includes/Monitor.php and zmu are used; Cake, the
// database and the web helpers are stubbed, and ZM_PATH_BIN holds a fake zmu.
//
// Run as: php tests/php/test_api_alarm_other_server.php [MonitorsController.php]
// The optional argument points at the controller to load (used to show this
// test fails against the original, e.g. a copy of `git show <rev>:<path>` under
// a web/api/app/Controller/ tree whose web/includes links to this repo).

$root = __DIR__.'/../..';
$ctrl_file = isset($argv[1]) ? $argv[1] : $root.'/web/api/app/Controller/MonitorsController.php';

$failures = 0;
$passes = 0;
function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).', want '.var_export($want, true).")\n";
  }
}

$bin = sys_get_temp_dir().'/zm_alarm_other_server_bin_'.getmypid();
@mkdir($bin, 0700, true);
define('ZM_PATH_BIN', $bin);
define('ZM_SERVER_ID', 1);

// Stubs for the includes that web/includes/Monitor.php loads. The database,
// related ZM classes and log functions are stubbed; Object.php and Monitor.php
// are the real ones.
$stub_dir = sys_get_temp_dir().'/zm_alarm_other_server_stubs_'.getmypid();
@mkdir($stub_dir, 0700, true);
file_put_contents($stub_dir.'/database.php', <<<'STUB'
<?php
namespace {
function dbQuery($sql, $params = null) { return true; }
function dbLastError() { return ''; }
function dbError($sql) { return ''; }
function dbInsertId() { return 1; }
function dbFetchAll($sql, $col = null, $params = null) { return array(); }
function dbFetchOne($sql, $col = null, $params = null) { return $GLOBALS['monitor_row']; }
function translate($s) { return $s; }
}
namespace ZM { function Debug($m) {} function Warning($m) {} function Error($m) {} function Info($m) {} }
STUB
);
foreach (array('Control', 'Group', 'Manufacturer', 'Model', 'Server', 'Storage', 'Zone') as $class) {
  file_put_contents($stub_dir."/$class.php", "<?php namespace ZM; class $class extends ZM_Object { protected static \$table='{$class}s'; protected \$defaults=array('Id'=>null,'Name'=>''); }");
}
// Monitor::canEdit()/canView() ask these about the current user's access.
function editableMonitor($id) { return true; }
function visibleMonitor($id) { return true; }
set_include_path($stub_dir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());
require_once($root.'/web/includes/Object.php');
require_once($root.'/web/includes/Monitor.php');

// Cake, the controller base and the model base are stubbed.
class App { public static function uses($class, $package) {} }
class AppModel {
  public $useTable;
  public $primaryKey = 'Id';
}
function __($s) { return $s; }
class BadRequestException extends Exception {}
class NotFoundException extends Exception {}
class UnauthorizedException extends Exception {}

class StubMonitorModel extends AppModel {
  public function exists($id = null) { return true; }
}

// zmu credentials are appended to the command by the controller.
function zmuCredentials($password = null) { return ''; }

// requestPassword() lives in AppController, which this harness replaces with a stub, so the real
// method is read from its source.
$app_source = file_get_contents(__DIR__.'/../../web/api/app/Controller/AppController.php');
if (!preg_match('/^  protected function requestPassword\(\) \{.*?^  }\n/ms', $app_source, $rp)) {
  echo "FAIL - could not find requestPassword() in AppController.php\n";
  exit(1);
}
eval('trait RequestPasswordTrait { '.$rp[0].' }');

class AppController {
  protected function requireOwnRequest() {} // see test_api_own_request.php
  use RequestPasswordTrait;
  public $Monitor;
  public $request;
  public $viewVars = array();
  public function __construct() {
    $this->Monitor = new StubMonitorModel();
  }
  public function set($vars) { $this->viewVars = $vars; }
}

class StubRequest {
  public $params;
  public function __construct($named) {
    $this->params = array('named' => $named);
  }
  public function query($name = null) { return null; }
  public function data($name = null) { return null; }
}

require_once $ctrl_file;

$marker = $bin.'/ran';
function stub_zmu() {
  global $bin, $marker;
  file_put_contents($bin.'/zmu', "#!/bin/sh\necho ran > ".escapeshellarg($marker)."\necho 'Alarmed event id: 5'\n");
  chmod($bin.'/zmu', 0755);
}
function reset_marker() {
  global $marker;
  @unlink($marker);
}
function run_alarm($row, $command = 'on') {
  $GLOBALS['monitor_row'] = $row;
  $c = new MonitorsController();
  $c->request = new StubRequest(array('id' => $row['Id'], 'command' => $command));
  $c->alarm();
  return $c->viewVars;
}

stub_zmu();

reset_marker();
$r = run_alarm(array('Id' => 1, 'ServerId' => 1, 'Deleted' => 0));
check('local monitor runs zmu', file_exists($marker), true);
check('local monitor answers with the zmu status', $r['status'] ?? null, 'Alarmed event id: 5');

reset_marker();
$r = run_alarm(array('Id' => 1, 'ServerId' => 2, 'Deleted' => 0));
check('other server monitor does not run zmu', file_exists($marker), false);
check('other server monitor status is false', $r['status'] ?? null, false);
check('other server monitor is explained', $r['statustext'] ?? null, 'Monitor is assigned to a different server');

@unlink($bin.'/zmu');
@unlink($marker);
@rmdir($bin);
foreach (array('database.php','Control.php','Group.php','Manufacturer.php','Model.php','Server.php','Storage.php','Zone.php') as $f) @unlink($stub_dir.'/'.$f);
@rmdir($stub_dir);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
