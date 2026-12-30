<?php
// A password change sets the user's TokenMinExpiry to the current second. A token
// issued earlier in that same second passed, so whoever kept asking for new tokens
// while the password was changed could keep one. Replacing the default password at the
// web login did not end older tokens at all. refs GHSA-5w6w-qp25-2qqh
//
// The functions are taken from auth.php into a file of their own, as auth.php needs a
// database. The tokens are real ones.
//
// Run as: php tests/php/test_token_issue_time.php

namespace ZM { function Debug($s) {} function Info($s) {} function Warning($s) { $GLOBALS['warnings'][] = $s; } function Error($s) {} function AuditAction() {}
  class User extends \TestUser {} }

namespace {
error_reporting(E_ALL & ~E_DEPRECATED);
require_once __DIR__.'/../../web/vendor/autoload.php';
$src = file_get_contents(__DIR__.'/../../web/includes/auth.php');
$part = "<?php\nuse \\Firebase\\JWT\\JWT;\nuse \\Firebase\\JWT\\Key;\n";
foreach (array('tokenIssueTime', 'validateToken', 'replaceDefaultPassword') as $f) {
  if (preg_match('/^function '.$f.'\(.*?^}/ms', $src, $m)) $part .= $m[0]."\n";
}
$file = tempnam(sys_get_temp_dir(), 'zm_auth_');
file_put_contents($file, $part);

define('ZM_AUTH_HASH_SECRET', 'a-secret-of-this-test-0123456789abcdef');
define('ZM_AUTH_HASH_SECRET_MIN_LENGTH', 32);
define('ZM_CASE_INSENSITIVE_USERNAMES', false);
function authHashSecretIsSet() { return true; }
function requestString($k) { return isset($_REQUEST[$k]) ? $_REQUEST[$k] : null; }
function newPasswordProblem($a, $b) { return null; }
function dbFetchOne($sql, $col = null, $args = array()) { return $GLOBALS['row']; }
function dbQuery($sql, $args = array()) { $GLOBALS['query'] = array($sql, $args); return true; }
// Both a row (release-1.36) and an object.
class TestUser extends ArrayObject {
  public function __call($f, $a) { if ($a) $this[$f] = $a[0]; return $this[$f]; }
}
include $file;
unlink($file);

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n (got ".var_export($got, true).")\n"; }
}
function row($min) { return array('Id' => 2, 'Username' => 'low', 'Password' => 'x', 'Enabled' => 1, 'TokenMinExpiry' => $min); }
function token($iat) {
  return \Firebase\JWT\JWT::encode(array('iss' => 'ZoneMinder', 'iat' => $iat, 'exp' => time() + 600, 'user' => 'low', 'type' => 'access'), ZM_AUTH_HASH_SECRET, 'HS256');
}
function accepted($iat, $min) {
  $GLOBALS['row'] = row($min);
  $ret = validateToken(token($iat), 'access');
  return (bool)$ret[0];
}

$t = time() - 10;
check('a token from before the change is refused', accepted($t - 1, $t), false);
check('a token from the second of the change is refused', accepted($t, $t), false);
check('a token from after the change is accepted', accepted($t + 1, $t), true);
check('a user whose password never changed keeps their tokens', accepted($t, 0), true);

if (!function_exists('tokenIssueTime')) {
  $failures++;
  echo "FAIL - tokenIssueTime() not found in auth.php\n";
} else {
  $now = time();
  $user = new TestUser(row(0));
  $_SERVER['REQUEST_TIME'] = $now - 3;
  check('a token is issued at the time of the request', tokenIssueTime(), $now - 3);
  // The user was loaded before the change, which came in the second the request started.
  check('a request under way when the change comes gets a token the change ends', accepted(tokenIssueTime(), $now - 3), false);

  $min = time();
  $user = new TestUser(row($min));
  $_SERVER['REQUEST_TIME'] = $min;
  $warnings = array();
  $iat = tokenIssueTime();
  check('a wait that ends in time logs no warning', $warnings, array());
  check('a login in the second of the change waits for the next', $iat > $min and $iat <= $min + 2, true);
  check('and its token is accepted', accepted($iat, $min), true);

  $user = new TestUser(row(time() + 1000));
  $start = microtime(true);
  $warnings = array();
  tokenIssueTime();
  check('a revocation time far ahead does not hold up the login', microtime(true) - $start < 1, true);
  check('and the log names the user and the clocks', count($warnings) === 1 and strpos($warnings[0], 'low') !== false and strpos($warnings[0], 'clock') !== false, true);
}

if (function_exists('replaceDefaultPassword')) {
  $_SESSION = array('passwordChangeNonce' => 'n');
  $_REQUEST = array('new_password' => 'new', 'new_password_confirm' => 'new', 'password_change_nonce' => 'n');
  $account = new TestUser(row(0));
  $before = time();
  check('the default password is replaced', replaceDefaultPassword($account), true);
  check('that ends older tokens in the database', strpos($query[0], 'TokenMinExpiry=?') !== false and $query[1][1] >= $before and $query[1][2] === 2, true);
  check('and in the account the login goes on with', $account['TokenMinExpiry'] >= $before, true);
}
exit($failures ? 1 : 0);
}
