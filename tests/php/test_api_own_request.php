<?php
// With authentication off, a web page on any site could make the browser of somebody on
// the network change ZoneMinder's configuration through the API and restart it, which ran
// the attacker's code (GHSA-cm32-7xgv-vp5r). AppController::beforeFilter() now refuses
// such a request when it isn't a GET, and the actions that change something for a GET ask
// requireOwnRequest() first. test_request_from_other_site.php covers how one is told apart.
//
// The controllers can't be loaded without CakePHP, so the real methods are taken from the
// source and run against stubs. ZM_OPT_USE_AUTH is a constant, so the cases with
// authentication on run in a second process, and those where the web server does the
// login in a third.
// Run as: php tests/php/test_api_own_request.php

error_reporting(E_ALL & ~E_DEPRECATED);

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$mode = isset($argv[1]) ? $argv[1] : '';
$auth = ($mode != '');
define('ZM_AUTH_TYPE', $mode == 'remote' ? 'remote' : 'builtin');
define('ZM_OPT_USE_API', 1);
define('ZM_OPT_USE_AUTH', $auth ? 1 : 0);
define('ZM_OPT_USE_LEGACY_API_AUTH', 0);
define('ZM_PATH_BIN', ': '); // so that exec() of zmdc.pl does nothing

class BadRequestException extends Exception {}
class ForbiddenException extends Exception {}
class NotFoundException extends Exception {}
class UnauthorizedException extends Exception {}
class Configure { static function read($k) { return null; } static function write($k, $v) {} }
function __($s) { return $s; }
function zm_authenticate_request() {}
eval('namespace ZM; function Debug($s) {} function Warning($s) {} function Error($s) {}
class Monitor { function Deleted() { return false; } }
class User implements \ArrayAccess {
  function __call($f, $a) { return $f == "System" ? "Edit" : 1; }
  function offsetExists($k): bool { return true; }
  #[\ReturnTypeWillChange]
  function offsetGet($k) { return $k == "System" ? "Edit" : 1; }
  function offsetSet($k, $v): void {}
  function offsetUnset($k): void {}
}');
eval('namespace ZM; class Server { static function find() { return array(new Server()); } function Hostname() { return "zm2.lan"; } function Name() { return "Two"; } }');
function validateToken($token, $type, $api) { return $token == 'good' ? array(new ZM\User(), 'OK') : array(null, 'Bad token'); }

class FakeRequest {
  public $params, $query = array(), $data = array();
  function __construct($params) { $this->params = $params; }
  function is($types) { return in_array(strtolower($_SERVER['REQUEST_METHOD']), (array)$types); }
  function query($k) { return isset($this->query[$k]) ? $this->query[$k] : null; }
  function data($k) { return isset($this->data[$k]) ? $this->data[$k] : null; }
}

function method($file, $name) {
  $source = file_get_contents(__DIR__.'/../../web/api/app/Controller/'.$file);
  $pos = strpos($source, "function $name(");
  if ($pos === false) { echo "FAIL - $file has no $name()\n"; exit(1); }
  $start = strrpos(substr($source, 0, $pos), "\n") + 1;
  for ($depth = 0, $i = strpos($source, '{', $pos); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  // Network.php is the real one. ZoneMinder's other includes are stubbed above.
  $code = str_replace("__DIR__ .'/../../../includes/Network.php'", "'".__DIR__."/../../web/includes/Network.php'", substr($source, $start, $i - $start + 1));
  return preg_replace("#require_once __DIR__ ?\\.'/../../../includes/\\w+\\.php';#", '', $code)."\n";
}

eval('class App_ {
  public $request, $response, $params;
  private $ownCredentials = false;
  '.method('AppController.php', 'beforeFilter').method('AppController.php', 'requireOwnRequest').' }');

$evil = array('HTTP_ORIGIN' => 'http://evil.example');
$own = array('HTTP_ORIGIN' => 'http://zm.lan');

function filter($verb, $headers, $token=null) {
  global $user;
  $user = $GLOBALS['remoteUser'];
  $_SERVER = $headers + array('REQUEST_METHOD' => $verb, 'HTTP_HOST' => 'zm.lan', 'HTTP_USER_AGENT' => 'Mozilla/5.0');
  $c = new App_();
  $c->request = new FakeRequest(array('controller' => 'configs', 'action' => 'edit'));
  $c->params = (object)$c->request->params;
  if ($token) $c->request->data['token'] = $token;
  // Only sends the headers that let a listed server's page read the answer.
  $c->response = new class { function header($h) {} };
  try { $c->beforeFilter(); return 'allowed'; } catch (Throwable $e) { return get_class($e); }
}

$remoteUser = null;
if ($auth) {
  check("$mode: a foreign page with nothing", filter('POST', $evil), 'UnauthorizedException');
  check("$mode: a foreign page with a made-up token", filter('POST', $evil, 'bad'), 'UnauthorizedException');
  check("$mode: an app in a web view, with its token", filter('POST', array('HTTP_ORIGIN' => 'http://localhost'), 'good'), 'allowed');
  check("$mode: a page on another site, with a token", filter('POST', $evil, 'good'), 'allowed');
  // With ZoneMinder's own login a request is somebody's only because it carries a token, a
  // hash or a password: the browser doesn't send our SameSite=Strict cookie for another
  // site. A web server's login it does send for any page.
  $remoteUser = new ZM\User();
  check("$mode: a page on another site, logged in", filter('POST', $evil), $mode == 'remote' ? 'ForbiddenException' : 'allowed');
  check("$mode: the logged in user", filter('POST', $own), 'allowed');
  exit($failures ? 1 : 0);
}

foreach (array('POST', 'PUT', 'DELETE') as $verb) {
  check("$verb from a foreign page", filter($verb, $evil), 'ForbiddenException');
  check("$verb from our own page", filter($verb, $own), 'allowed');
  check("$verb from a script", filter($verb, array('HTTP_USER_AGENT' => 'python-requests/2')), 'allowed');
}
check('POST from a page on our other server', filter('POST', array('HTTP_ORIGIN' => 'http://zm2.lan')), 'allowed');
check('a token means nothing with authentication off', filter('POST', $evil, 'good'), 'ForbiddenException');
check('GET is left to the actions', filter('GET', array('HTTP_SEC_FETCH_SITE' => 'cross-site')), 'allowed');

// The actions that change something for a GET.
class Asked extends Exception {}
class Controller_ {
  public $request, $Monitor, $State;
  function __call($f, $a) { if ($f == 'requireOwnRequest') throw new Asked(); if ($f == 'runDaemonControl' or $f == 'packageControl') throw new Exception('ran'); }
}
class Model_ { function exists($id) { return true; } function find($t, $o) { return true; } }
eval('class States_ extends Controller_ { '.method('StatesController.php', 'change').' }');
eval('class Host_ extends Controller_ { '.method('HostController.php', 'daemonControl').' }');
eval('class Monitors_ extends Controller_ { '.method('MonitorsController.php', 'daemonControl').method('MonitorsController.php', 'alarm').' }');

function asks($class, $action, $args, $params=array()) {
  global $user;
  $user = null;
  $c = new $class();
  $c->Monitor = $c->State = new Model_();
  $c->request = new FakeRequest($params);
  try { call_user_func_array(array($c, $action), $args); } catch (Asked $e) { return true; } catch (Throwable $e) { return $e->getMessage() == 'ran' ? 'ran without asking' : false; }
  return false;
}
check('states/change asks before it runs', asks('States_', 'change', array(), array('pass' => array('restart'))), true);
check('host/daemonControl restart asks', asks('Host_', 'daemonControl', array('zmc', 'restart')), true);
check('host/daemonControl status does not', asks('Host_', 'daemonControl', array('zmc', 'status')), false);
foreach (array('start', 'stop', 'restart', 'reload', 'logrot') as $cmd) {
  check("monitors/daemonControl $cmd asks before it runs", asks('Monitors_', 'daemonControl', array(1, $cmd, 'zmc')), true);
}
foreach (array('status', 'check') as $cmd) {
  check("monitors/daemonControl $cmd does not", asks('Monitors_', 'daemonControl', array(1, $cmd, 'zmc')), 'ran without asking');
}
foreach (array('on', 'off', 'disable') as $cmd) {
  check("monitors/alarm $cmd asks", asks('Monitors_', 'alarm', array(), array('named' => array('id' => 1, 'command' => $cmd))), true);
}

foreach (array('builtin', 'remote') as $mode) {
  passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$mode, $rc);
  if ($rc) $failures++;
}
exit($failures ? 1 : 0);
