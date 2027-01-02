<?php
// A session started with an auth hash (?auth=...&user=...) is a normal web
// session: it stores the username, so after ZM_AUTH_HASH_LOGINS is turned off
// (or the relay changes) userFromSession() loads the user by name. It must also
// store the password hash, as the password login does, so a later password
// change ends the session instead of leaving the old auth-hash session valid.
//
// The auth-hash login branch and userFromSession() are taken from auth.php and
// run against stubs.
//
// Run as: php tests/php/test_auth_hash_login_password_change.php

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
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
$source = file_get_contents($root.'/web/includes/auth.php');

$loginBlock = extractBracedBlock($source, 'if (ZM_AUTH_HASH_LOGINS && empty($user) && !empty($requestAuth))');
if ($loginBlock === false) {
  echo "FAIL - could not find the auth-hash login branch in auth.php\n";
  exit(1);
}
$body = substr($loginBlock, strpos($loginBlock, '{') + 1, -1);

$methodStart = strpos($source, 'function userFromSession()');
$methodOpen = strpos($source, '{', $methodStart);
$depth = 0;
for ($i = $methodOpen; $i < strlen($source); $i++) {
  if ($source[$i] === '{') $depth++;
  else if ($source[$i] === '}' && --$depth === 0) break;
}
if ($methodStart === false || $methodOpen === false) {
  echo "FAIL - userFromSession() not found in auth.php\n";
  exit(1);
}
$method = substr($source, $methodStart, $i - $methodStart + 1);

define('ZM_AUTH_HASH_LOGINS', false); // turned off after the hash login, as in the report
define('ZM_AUTH_RELAY', 'none');
define('ZM_AUTH_HASH_IPS', false);
define('ZM_AUTH_TYPE', 'builtin');
define('ZM_CASE_INSENSITIVE_USERNAMES', false);

$row = array('Id' => 5, 'Username' => 'bob', 'Password' => 'h1', 'Enabled' => 1);

function dbFetchOne($sql, $col = null, $params = array()) {
  global $row;
  return $row;
}
function getAuthUser($hash) {
  global $row;
  return new ZM\User($row);
}
function authHashSessionAddrs() {
  return array();
}
// release-1.38 checks for a session before regenerating its id
function is_session_started() {
  return true;
}

eval('namespace ZM;
function Debug($m) {}
function Info($m) {}
class User {
  private $row;
  function __construct($row) { $this->row = $row ?: array(); }
  function Id() { return $this->row[\'Id\'] ?? null; }
  function Password() { return $this->row[\'Password\'] ?? null; }
  function Username() { return $this->row[\'Username\'] ?? null; }
}');

eval($method);

// Simulate the auth-hash login: the branch body runs with a valid user.
$_SESSION = array('remoteAddr' => '127.0.0.1');
$_COOKIE = array();
$requestAuth = 'validhash';
$user = null;
eval($body);

check('auth-hash login loads the user', $user instanceof ZM\User && $user->Id() === 5, true);
check('auth-hash login stores the username', $_SESSION['username'] ?? null, 'bob');
check('auth-hash login stores the password hash', $_SESSION['passwordHash'] ?? null, 'h1');

// The password is changed elsewhere. With the hash logins now off, the session
// is loaded by username and must be ended by the stored hash.
$row['Password'] = 'h2';
check('a password change ends the old auth-hash session', userFromSession(), null);

echo $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
