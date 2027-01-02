<?php
// Remote authentication (ZM_AUTH_TYPE=remote with REMOTE_USER) must only log in a
// user that exists and is enabled, which validateUser() requires. An absent or
// disabled row used to become a valid empty ZM\User and pass index.php's
// instanceof check.
//
// The real branch is taken from auth.php and run against stubs.
//
// Run as: php tests/php/test_session_remote_user_revoked.php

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
$authSource = file_get_contents($root.'/web/includes/auth.php');
$remoteBlock = extractBracedBlock($authSource, "if ((ZM_AUTH_TYPE == 'remote')");
if ($remoteBlock === false) {
  echo "FAIL - could not find the remote auth branch in auth.php\n";
  exit(1);
}

define('ZM_AUTH_TYPE', 'remote');
define('ZM_CASE_INSENSITIVE_USERNAMES', false);

function dbFetchOne($sql, $col = null, $params = array()) {
  global $dbRow;
  return $dbRow;
}

eval('namespace ZM;
class User {
  private $row;
  function __construct($row = null) { $this->row = is_array($row) ? $row : array(); }
  function Id() { return $this->row["Id"] ?? null; }
  function Username() { return $this->row["Username"] ?? null; }
}');

function remoteLogin($block) {
  $user = null;
  eval($block);
  return $user;
}

$_SERVER['REMOTE_USER'] = 'bob';

// The row exists and is enabled: this is a login.
$dbRow = array('Id' => 5, 'Username' => 'bob', 'Enabled' => 1);
$u = remoteLogin($remoteBlock);
check('remote user that exists loads', $u instanceof ZM\User && $u->Id() === 5, true);

// The row is disabled or gone (the query matches only Enabled=1).
$dbRow = false;
check('remote user with no enabled row is not authenticated', remoteLogin($remoteBlock), null);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
