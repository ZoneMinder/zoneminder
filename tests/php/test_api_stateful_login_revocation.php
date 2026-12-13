<?php
// The legacy stateful API login (POST /host/login.json with user=&pass=&stateful=1)
// must record the same password hash the web login does, so userFromSession() ends
// the session when the password changes. It must also not accept a session whose
// Users row was removed or disabled, which validateUser() refuses.
//
// The real stateful block is taken from AppController.php and run against stubs,
// and userFromSession() is taken from auth.php (which needs a database).
//
// Run as: php tests/php/test_api_stateful_login_revocation.php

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

function extractBracedBlock($source, $needle) {
  $start = strpos($source, $needle);
  if ($start === false) return false;
  $open = strpos($source, '{', $start);
  if ($open === false) return false;
  $depth = 0;
  for ($i = $open; $i < strlen($source); $i++) {
    if ($source[$i] === '{') $depth++;
    else if ($source[$i] === '}' && --$depth === 0) return substr($source, $start, $i - $start + 1);
  }
  return false;
}

$root = realpath($argv[1] ?? __DIR__.'/../..');

$apiSource = file_get_contents($root.'/web/api/app/Controller/AppController.php');
$statefulBlock = extractBracedBlock($apiSource, 'if ( $stateful ) {');
if ($statefulBlock === false) {
  echo "FAIL - could not find the stateful login block in AppController.php\n";
  exit(1);
}

$authSource = file_get_contents($root.'/web/includes/auth.php');
$sessionFunction = extractBracedBlock($authSource, 'function userFromSession()');
if ($sessionFunction === false) {
  echo "FAIL - could not find userFromSession() in auth.php\n";
  exit(1);
}

define('ZM_AUTH_TYPE', 'builtin');
define('ZM_AUTH_HASH_LOGINS', false);
define('ZM_AUTH_RELAY', 'none');
define('ZM_AUTH_HASH_IPS', false);
define('ZM_CASE_INSENSITIVE_USERNAMES', false);

function zm_session_start() {}
function zm_session_persist() {}
function zm_session_regenerate_id_login() { $_SESSION = array(); }
function generateAuthHash($useRemoteAddr, $force = false) {
  $GLOBALS['authHashCalls'] = (isset($GLOBALS['authHashCalls']) ? $GLOBALS['authHashCalls'] : 0) + 1;
  return 'authhash';
}
function dbFetchOne($sql, $col = null, $params = array()) {
  global $dbRow;
  return $dbRow;
}
function authHashSessionAddrs() {
  return array();
}

eval('namespace ZM;
function Debug($m) {}
function Info($m) {}
class User {
  private $row;
  function __construct($row = null) { $this->row = is_array($row) ? $row : array(); }
  function Id() { return $this->row["Id"] ?? null; }
  function Password() { return $this->row["Password"] ?? null; }
  function Username() { return $this->row["Username"] ?? null; }
}');

eval($sessionFunction);

function statefulLogin($block, $username, $password, $user) {
  $_SESSION = array();
  $stateful = '1';
  set_error_handler(function() { return true; });
  eval($block);
  restore_error_handler();
  return $_SESSION;
}

$account = new ZM\User(array('Id' => 5, 'Username' => 'bob', 'Password' => 'h1', 'Enabled' => 1));

// A password login through the legacy stateful API stores the hash it logged in with.
$session = statefulLogin($statefulBlock, 'bob', 'oldpass', $account);
check('stateful login stores the password hash in the session',
  isset($session['passwordHash']) ? $session['passwordHash'] : null, 'h1');

// The session still works while the password is unchanged.
$_SESSION = $session;
$dbRow = array('Id' => 5, 'Username' => 'bob', 'Password' => 'h1', 'Enabled' => 1);
$u = userFromSession();
check('stateful session with the same password loads its user',
  $u instanceof ZM\User && $u->Id() === 5, true);

// Once the password changes, the session it was issued for is over.
$_SESSION = $session;
$dbRow = array('Id' => 5, 'Username' => 'bob', 'Password' => 'h2', 'Enabled' => 1);
check('stateful session ends when the password changes', userFromSession(), null);

// A disabled or deleted account is not a login, as validateUser() refuses it.
$_SESSION = $session;
$dbRow = false;
check('stateful session ends when the user row is gone', userFromSession(), null);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
