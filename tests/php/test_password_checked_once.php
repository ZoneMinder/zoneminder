<?php
// An API login checks the same password two or three times in one request: when it logs the
// user in, and again before it gives a refresh token. bcrypt is slow on purpose, so only the
// first check may cost anything. What was remembered must never let another password in, nor
// outlive a change of the stored one. refs GHSA-qrhf-49w7-qj7j
//
// validateUser() is taken from auth.php into a file of its own, as auth.php needs a database.
//
// Run as: php tests/php/test_password_checked_once.php

namespace ZM { function Debug($s) {} function Info($s) {} function Warning($s) {} function Error($s) {}
  class User extends \ArrayObject {} }

namespace {
error_reporting(E_ALL & ~E_DEPRECATED);
$src = file_get_contents(__DIR__.'/../../web/includes/auth.php');
$part = "<?php\n";
foreach (array('password_type', 'isDefaultPassword', 'validateUser') as $f) {
  if (preg_match('/^function '.$f.'\(.*?^}/ms', $src, $m)) $part .= $m[0]."\n";
}
$file = tempnam(sys_get_temp_dir(), 'zm_auth_');
file_put_contents($file, $part);
define('ZM_CASE_INSENSITIVE_USERNAMES', false);
define('ZM_DEFAULT_PASSWORD', 'admin');
define('ZM_DEFAULT_PASSWORD_REFUSED', 'refused');
function dbFetchOne($sql, $col = null, $args = array()) {
  return isset($GLOBALS['rows'][$args[0]]) ? $GLOBALS['rows'][$args[0]] : false;
}
include $file;
unlink($file);

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n (got ".var_export($got, true).")\n"; }
}
// array(let in, seconds it took)
function login($name, $password) {
  $start = microtime(true);
  $ret = validateUser($name, $password);
  return array((bool)$ret[0], microtime(true) - $start);
}

$cost = array('cost' => 12); // slow enough to tell a check from none
$hash = password_hash('right', PASSWORD_BCRYPT, $cost);
$overlay = '-ZM-'.password_hash('*'.strtoupper(sha1(sha1('old', true))), PASSWORD_BCRYPT, $cost);
$rows = array(
  'low' => array('Id' => 2, 'Username' => 'low', 'Password' => $hash),
  'other' => array('Id' => 3, 'Username' => 'other', 'Password' => password_hash('other', PASSWORD_BCRYPT, $cost)),
  'overlay' => array('Id' => 4, 'Username' => 'overlay', 'Password' => $overlay),
);

foreach (array('low' => 'right', 'overlay' => 'old') as $name => $password) {
  $first = login($name, $password);
  $again = login($name, $password);
  check("$name: the right password is accepted", $first[0], true);
  check("$name: and accepted again", $again[0], true);
  check("$name: without another bcrypt", $again[1] < $first[1] / 5, true);
}

login('low', 'right');
$ret = login('low', 'wrong');
check('a wrong password after the right one is refused', $ret[0], false);
login('low', 'right');
$ret = login('other', 'right');
check('the password of one user does not let another in', $ret[0], false);
login('low', 'right');
$rows['low']['Password'] = password_hash('new', PASSWORD_BCRYPT, $cost);
$ret = login('low', 'right');
check('the old password is refused once the stored one has changed', $ret[0], false);
login('low', 'new');
unset($rows['low']);
$ret = login('low', 'new');
check('a user who is gone or disabled is refused', $ret[0], false);
exit($failures ? 1 : 0);
}
