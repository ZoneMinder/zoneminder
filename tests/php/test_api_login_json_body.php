<?php
// POST /api/host/login.json with {"user":...,"pass":...} and Content-Type: application/json
// answered 401 although the same login form-encoded worked. CakePHP's RequestHandler
// decodes a JSON body in its startup(), which runs after AppController::beforeFilter(), so
// beforeFilter() found the request data empty and authenticated nobody. It now decodes the
// body itself when the request is JSON and nothing is decoded yet.
//
// The controllers can't be loaded without CakePHP, so the real beforeFilter() is taken
// from the source and run against stubs.
// Run as: php tests/php/test_api_login_json_body.php

error_reporting(E_ALL & ~E_DEPRECATED);

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

define('ZM_OPT_USE_API', 1);
define('ZM_OPT_USE_AUTH', 1);
define('ZM_OPT_USE_LEGACY_API_AUTH', 0);
define('ZM_AUTH_TYPE', 'builtin');

class UnauthorizedException extends Exception {}
class ForbiddenException extends Exception {}
class Configure { static function read($k) { return null; } static function write($k, $v) {} }
function __($s) { return $s; }
function zm_authenticate_request() {}
function corsAllowedOrigin() { return null; }
function migrateHash($u, $p) {}
function mayBeForgedRequest($own) { return false; }
function validateUser($u, $p) {
  return ($u == 'admin' and $p == 's3cret') ? array(new ZM\User(), 'OK') : array(null, 'Invalid username or password');
}
eval('namespace ZM; function Debug($s) {} function Warning($s) {} function Error($s) {}
class User { function Username() { return "admin"; } function __call($f, $a) { return 1; } }');

// Like CakeRequest: data is only filled from a form body, input() reads the raw body.
class FakeRequest {
  public $params, $query = array(), $data = array();
  public $body;
  function __construct($params, $body) { $this->params = $params; $this->body = $body; }
  function is($types) { return in_array(strtolower($_SERVER['REQUEST_METHOD']), (array)$types); }
  function query($k) { return isset($this->query[$k]) ? $this->query[$k] : null; }
  function data($k) { return isset($this->data[$k]) ? $this->data[$k] : null; }
  function input($callback, $options = null) { return $callback($this->body, $options); }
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
  $code = substr($source, $start, $i - $start + 1);
  return preg_replace("#require_once __DIR__ ?\\.'/../../../includes/\\w+\\.php';#", '', $code)."\n";
}

eval('class App_ {
  public $request, $response, $params, $RequestHandler;
  public $ownCredentials = false;
  protected function requireOwnRequest() {}
  '.method('AppController.php', 'beforeFilter').' }');

// $type is the Content-Type of the body: RequestHandler::requestedWith('json') says yes
// for a JSON one, and CakeRequest fills data from a form-encoded body only.
function login($type, $body) {
  global $user;
  $user = null;
  $_SERVER = array('REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'zm.lan');
  $c = new App_();
  $c->request = new FakeRequest(array('controller' => 'host', 'action' => 'login'), $body);
  if ($type == 'form') parse_str($body, $c->request->data);
  $c->params = (object)$c->request->params;
  $c->response = new class { function header($h) {} };
  $c->RequestHandler = new class($type) {
    private $type;
    function __construct($t) { $this->type = $t; }
    function requestedWith($t) { return $this->type == $t; }
  };
  try { $c->beforeFilter(); return $user ? 'logged in' : 'nobody'; } catch (Throwable $e) { return get_class($e); }
}

check('JSON body, good credentials', login('json', '{"user":"admin","pass":"s3cret"}'), 'logged in');
check('JSON body, wrong password', login('json', '{"user":"admin","pass":"nope"}'), 'UnauthorizedException');
check('JSON body that is not an object', login('json', '"admin"'), 'UnauthorizedException');
check('JSON body that is not JSON', login('json', 'user=admin&pass=s3cret'), 'UnauthorizedException');
check('empty JSON body', login('json', ''), 'UnauthorizedException');
check('form body, good credentials', login('form', 'user=admin&pass=s3cret'), 'logged in');
check('form body, wrong password', login('form', 'user=admin&pass=nope'), 'UnauthorizedException');

echo $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
