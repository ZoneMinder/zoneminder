<?php
// Security regression test: a failed login in auth.php must not cut the API's $user off
// from the global $user.
//
// AppController::beforeFilter() declares `global $user` and includes auth.php, so the
// file's top-level code runs inside that method. For a bad username/password, user/pass or
// token, auth.php ran `unset($user)`. Inside a method that only drops the method's link to
// the global, and from then on $user is a variable of the method. beforeFilter() went on to
// load the user of the session cookie into it and to run its own checks against it, while
// the global stayed empty. The controllers read the global and take an empty one to mean
// that authentication is off, so they skipped their permission checks: any API user with a
// session could read and change the configuration by adding username=x&password=x to a
// request. refs GHSA-wcm7-r6x4-2vq6
//
// CakePHP can't be loaded here, so the top-level block of auth.php and beforeFilter() are
// taken from the source and run with stand-ins.
//
// Run as: php tests/php/test_api_auth_global_user.php [web root]

namespace ZM {
  function Debug($m) {}
  function Info($m) {}
  function Warning($m) {}
  function Error($m) {}
}

namespace {
  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web';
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

  define('ZM_OPT_USE_API', true);
  define('ZM_OPT_USE_AUTH', true);
  define('ZM_OPT_USE_LEGACY_API_AUTH', true);
  define('ZM_AUTH_HASH_LOGINS', false);
  define('ZM_AUTH_HASH_IPS', false);
  define('ZM_AUTH_TYPE', 'builtin');

  class UnauthorizedException extends Exception {}
  class Configure {
    static function read($k) { return null; }
    static function write($k, $v) {}
  }
  function __($s) { return $s; }
  function requestString($key) {
    return (isset($_REQUEST[$key]) and is_string($_REQUEST[$key])) ? $_REQUEST[$key] : '';
  }
  function validateUser($username, $password) { return array(false, 'Could not retrieve user details'); }
  function validateToken($token, $type, $from_api = false) { return array(false, 'Bad token'); }
  function getAuthUser($auth) { return null; }
  function generateAuthHash($ips) {}
  function is_session_started() { return true; }
  function zm_session_start() {}
  function corsAllowedOrigin() { return ''; }

  // The user the session cookie belongs to. release-1.36 keeps the user in an array, later
  // branches in an object; this stands in for both.
  class SessionUser implements ArrayAccess {
    private $row = array('Username' => 'viewer', 'Enabled' => 1, 'APIEnabled' => 1, 'System' => 'None');
    public function Username() { return $this->row['Username']; }
    public function Enabled() { return $this->row['Enabled']; }
    public function APIEnabled() { return $this->row['APIEnabled']; }
    public function System() { return $this->row['System']; }
    #[\ReturnTypeWillChange]
    public function offsetExists($k) { return isset($this->row[$k]); }
    #[\ReturnTypeWillChange]
    public function offsetGet($k) { return $this->row[$k]; }
    #[\ReturnTypeWillChange]
    public function offsetSet($k, $v) {}
    #[\ReturnTypeWillChange]
    public function offsetUnset($k) {}
  }
  function userFromSession() { return new SessionUser(); }

  // --- auth.php: its top-level block, included from a function the way the API does ---

  $auth = file_get_contents($root.'/includes/auth.php');
  $start = strpos($auth, "\nif (ZM_OPT_USE_AUTH) {\n");
  if ($start === false) {
    echo "FAIL - could not find the top-level block of auth.php\n";
    exit(1);
  }
  $auth_block = tempnam(sys_get_temp_dir(), 'zmauth');
  file_put_contents($auth_block, '<?php'.substr($auth, $start));

  // What beforeFilter() does: bind the global, include auth.php, then put the session's user
  // in $user. The global must hold that user afterwards.
  function user_after_failed_login(array $request) {
    $GLOBALS['user'] = null;
    $_REQUEST = $request;
    $_SERVER['REMOTE_USER'] = '';
    $in_method = function () {
      global $user;
      include $GLOBALS['auth_block'];
      $user = userFromSession();
    };
    $in_method();
    $_REQUEST = array();
    return is_object($GLOBALS['user']) ? $GLOBALS['user']->Username() : $GLOBALS['user'];
  }

  check('a bad username/password leaves $user bound to the global',
    user_after_failed_login(array('username' => 'zzz', 'password' => 'zzz')), 'viewer');
  check('a bad token leaves $user bound to the global',
    user_after_failed_login(array('token' => 'zzz')), 'viewer');
  if (strpos($auth, "requestString('user')") !== false) {
    check('a bad user/pass leaves $user bound to the global',
      user_after_failed_login(array('user' => 'zzz', 'pass' => 'zzz')), 'viewer');
  }
  check('auth.php has no unset($user) at file level',
    preg_match('/^\s*unset\(\$user\);/m', substr($auth, $start)), 0);
  unlink($auth_block);

  // --- beforeFilter(): the global holds the user it checked, whatever an include did ---

  $source = file_get_contents($root.'/api/app/Controller/AppController.php');
  if (!preg_match('/^  public function beforeFilter\(\) \{.*?^  \}/ms', $source, $m)) {
    echo "FAIL - could not find beforeFilter() in AppController.php\n";
    exit(1);
  }
  // In place of auth.php, an include that unsets $user: the worst an included file can do
  // to the method's binding.
  $unset_user = tempnam(sys_get_temp_dir(), 'zmauth');
  file_put_contents($unset_user, '<?php unset($user); $user = null; return;');
  $method = preg_replace('#require_once __DIR__ \.\'/\.\./\.\./\.\./includes/auth\.php\';#',
    'include $GLOBALS["unset_user"];', $m[0], -1, $replaced);
  $method = preg_replace('#require_once __DIR__ \.\'/\.\./\.\./\.\./includes/session\.php\';#', '', $method);
  if ($replaced !== 1) {
    echo "FAIL - could not find where beforeFilter() includes auth.php\n";
    exit(1);
  }

  // A GET with no parameters of its own.
  class ApiRequest {
    public $params = array('controller' => 'configs', 'action' => 'index');
    public function query($k) { return null; }
    public function data($k) { return null; }
    public function is($type) { return in_array('get', (array)$type); }
  }
  class ApiResponse {
    public function header($h) {}
  }
  // Properties beforeFilter() sets on the controller are of no interest here.
  eval('#[AllowDynamicProperties]
  class BeforeFilterHarness {
    public $request; public $response; public $params;
    public function __construct() {
      $this->request = new ApiRequest();
      $this->response = new ApiResponse();
      $this->params = (object)array("action" => "index");
    }
    '.$method.' }');

  $GLOBALS['user'] = null;
  $_COOKIE['ZMSESSID'] = 'abc';
  $h = new BeforeFilterHarness();
  $h->beforeFilter();
  check('beforeFilter() leaves the session\'s user in the global $user',
    is_object($GLOBALS['user']) ? $GLOBALS['user']->Username() : $GLOBALS['user'], 'viewer');
  unlink($unset_user);

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
