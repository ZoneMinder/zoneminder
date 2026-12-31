<?php
// states/change/<name> answered 200 for a name that is neither a zmpkg.pl command nor a run state:
// zmpkg.pl prints its usage and exits, nothing changes, and the exit status is not checked. Such a name
// is now a 404. Commands and the names of existing run states are passed to zmpkg.pl as before.
// Run as: php tests/php/test_api_state_change_unknown.php [root]
error_reporting(E_ALL);
$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
foreach (array('BadRequestException','UnauthorizedException','NotFoundException','InternalErrorException') as $c) if (!class_exists($c)) eval("class $c extends Exception {}");
if (!function_exists('__')) { function __($s) { return $s; } }
class Configure { static function read($k) { return '/bin'; } }
class AppController {
  protected function requireOwnRequest() {} // see test_api_own_request.php
  public $request; public $vars;
  function beforeFilter() {}
  function set($v) { $this->vars = $v; }
}
$src = file_get_contents("$root/web/api/app/Controller/StatesController.php");
$src = preg_replace('/^<\?php/', '', $src);
$src = preg_replace('/^App::uses.*$/m', '', $src);
$src = str_replace('protected function packageControl(', 'protected function realPackageControl(', $src);
eval($src);
class TestStates extends StatesController {
  public $ran = array(); public $State;
  protected function packageControl($command) { $this->ran[] = $command; return 'ran'; }
}
class StubState {
  public $names;
  function __construct($names) { $this->names = $names; }
  function find($type, $o = array()) {
    $name = $o['conditions']['State.Name'];
    foreach ($this->names as $n) if (strcasecmp($n, $name) == 0) return array('State' => array('Name' => $n));
    return array();
  }
}
function change($name) {
  global $user;
  $user = null;
  $c = new TestStates();
  $c->request = new class($name) { public $params; function __construct($n) { $this->params = array('pass' => array($n)); } };
  $c->State = new StubState(array('default', 'night'));
  $thrown = '';
  try { $c->change(); } catch (Exception $e) { $thrown = get_class($e); }
  return array($thrown, $c->ran);
}
foreach (array('start', 'stop', 'restart', 'status', 'logrot', 'version') as $cmd) {
  check("command $cmd reaches zmpkg.pl", change($cmd), array('', array($cmd)));
}
check('existing state reaches zmpkg.pl', change('night'), array('', array('night')));
check('state name matched as the database does', change('Night'), array('', array('Night')));
check('unknown name is a 404 and runs nothing', change('nosuch'), array('NotFoundException', array()));
check('command in other case is not a command', change('STOP'), array('NotFoundException', array()));
check('name 0 is still a 400', change('0'), array('BadRequestException', array()));
exit($failures ? 1 : 0);
