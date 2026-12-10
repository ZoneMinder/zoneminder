<?php
// zm_authenticate_request() decided "a username and password were supplied"
// with empty(), which is true for the string "0". A user whose password is
// "0" therefore never reached validateUser(): the request fell through to the
// session branch and the login page was shown again.
//
// Run: php tests/php/test_auth_login_password_zero.php
//
// Including auth.php needs a database, so requestString() and
// zm_authenticate_request() are lifted out of the file and evaluated with the
// database, session and logger calls stubbed, as the other auth tests do.

namespace ZM {
  class User {
    private $row;
    function __construct($row) { $this->row = $row; }
    function Password() { return $this->row['Password']; }
    function Username() { return $this->row['Username']; }
    function Id() { return $this->row['Id']; }
  }
  function Warning($m) {}
  function Info($m) {}
  function Error($m) {}
}

namespace {
  $auth_src = file_get_contents(__DIR__.'/../../web/includes/auth.php');
  if ($auth_src === false) {
    echo "FAIL could not read auth.php\n";
    exit(1);
  }
  foreach (array('requestString', 'zm_authenticate_request') as $fn) {
    if (!preg_match('/^function '.$fn.'\(.*?^}/ms', $auth_src, $matches)) {
      echo "FAIL $fn() not found in auth.php\n";
      exit(1);
    }
    eval($matches[0]);
  }

  define('ZM_OPT_USE_AUTH', true);
  define('ZM_AUTH_HASH_LOGINS', false);
  define('ZM_AUTH_HASH_IPS', false);
  define('ZM_AUTH_TYPE', 'builtin');
  define('ZM_AUTH_RELAY', 'plain');
  define('ZM_CASE_INSENSITIVE_USERNAMES', false);

  $GLOBALS['validate_calls'] = array();
  function validateUser($u, $p) {
    $GLOBALS['validate_calls'][] = array($u, $p);
    if (($u === 'cam') and ($p === '0')) {
      return array(new ZM\User(array('Id' => 7, 'Username' => 'cam', 'Password' => '0')), 'OK');
    }
    return array(false, 'Invalid username or password');
  }
  function migrateHash($u, $p) {}
  function is_session_started() { return false; }
  function zm_session_start() {}
  function getAuthUser($a) { return null; }
  function userFromSession() { return null; }
  function zm_session_regenerate_id_login() {}
  function generateAuthHash($a) {}
  function password_type($p) { return 'plain'; }
  function applyFirstRunSetup() { return null; }

  function login($request) {
    global $user;
    $user = null;
    $_SESSION = array();
    $_COOKIE = array();
    $_REQUEST = $request;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $GLOBALS['validate_calls'] = array();
    return zm_authenticate_request();
  }

  $passes = 0;
  $failures = 0;
  function check($name, $got, $expected) {
    global $passes, $failures;
    if ($got === $expected) { $passes++; echo "ok - $name\n"; }
    else { $failures++; echo "not ok - $name (got ".var_export($got, true)." expected ".var_export($expected, true).")\n"; }
  }

  $u = login(array('user' => 'cam', 'pass' => '0'));
  check('short form with password "0" logs in', $u instanceof ZM\User, true);
  check('short form passes "cam" and "0" to validateUser', $GLOBALS['validate_calls'], array(array('cam', '0')));

  $u = login(array('username' => 'cam', 'password' => '0'));
  check('login form with password "0" logs in', $u instanceof ZM\User, true);
  check('login form passes "cam" and "0" to validateUser', $GLOBALS['validate_calls'], array(array('cam', '0')));

  $u = login(array('username' => 'cam', 'password' => ''));
  check('an empty password still does not log in', $u, null);
  check('an empty password does not call validateUser', $GLOBALS['validate_calls'], array());

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
