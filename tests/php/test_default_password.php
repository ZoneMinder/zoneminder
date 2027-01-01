<?php
namespace ZM { function Error($s) {} function Debug($s) {} function Info($s) {} function Warning($s) {} }

namespace {
// Tests the default-password helpers in web/includes/auth.php.
//
// db/zm_create.sql seeds the admin account with the password the user guide
// documents, so a login with it proves nothing. validateUser() refuses it as a
// credential (the API and user=/pass= get ZM_DEFAULT_PASSWORD_REFUSED), and the
// web login asks for a new password, which newPasswordProblem() checks before
// replaceDefaultPassword() stores it. Without that, somebody who turned
// authentication on with the default account was locked out.
//
// Run: php tests/php/test_default_password.php
//
// Including auth.php needs a database, so the functions and their constants are
// lifted out of the file. The login action and the login view are the real ones.
$auth_src = file_get_contents(__DIR__.'/../../web/includes/auth.php');
if ($auth_src === false) {
  echo "FAIL could not read auth.php\n";
  exit(1);
}
foreach (array(
  "/^define\('ZM_DEFAULT_PASSWORD',.*?;$/m",
  "/^define\('ZM_DEFAULT_PASSWORD_REFUSED',.*?;$/m",
  '/^function isDefaultPassword\(.*?^}$/ms',
  '/^function newPasswordProblem\(.*?^}$/ms',
  '/^function requestString\(.*?^}$/ms',
  '/^function isDefaultPasswordChangePost\(.*?^}$/ms',
  '/^function replaceDefaultPassword\(.*?^}$/ms',
) as $pattern) {
  if (!preg_match($pattern, $auth_src, $matches)) {
    echo "FAIL $pattern not found in auth.php\n";
    exit(1);
  }
  eval($matches[0]);
}

$failures = 0;
$passes = 0;

function check($name, $got, $expected) {
  global $failures, $passes;
  if ($got === $expected) {
    $passes++;
    echo "ok   $name\n";
  } else {
    $failures++;
    echo "FAIL $name: expected ".var_export($expected, true).', got '.var_export($got, true)."\n";
  }
}

// The seeded hash in db/zm_create.sql.in must be the documented default, or
// none of this protects anything.
$create_src = file_get_contents(__DIR__.'/../../db/zm_create.sql.in');
preg_match("/INSERT INTO `Users`.*?VALUES \(\s*'admin',\s*'([^']+)'/s", $create_src, $m);
check('zm_create.sql seeds admin with the default password',
  isset($m[1]) && password_verify(ZM_DEFAULT_PASSWORD, $m[1]), true);

echo "isDefaultPassword\n";
check('the default password', isDefaultPassword('admin'), true);
check('another password', isDefaultPassword('s3cret'), false);
check('case differs', isDefaultPassword('Admin'), false);
check('trailing space', isDefaultPassword('admin '), false);
check('empty', isDefaultPassword(''), false);
check('null (parameter not sent)', isDefaultPassword(null), false);
check('array (?password[]=admin)', isDefaultPassword(array('admin')), false);

echo "newPasswordProblem\n";
check('a new password that matches its confirmation', newPasswordProblem('n3w-pass', 'n3w-pass'), null);
check('no new password', newPasswordProblem(null, null), 'NewPasswordRequired');
check('empty new password', newPasswordProblem('', ''), 'NewPasswordRequired');
check('confirmation differs', newPasswordProblem('n3w-pass', 'n3w-pas'), 'PasswordsDifferent');
check('no confirmation', newPasswordProblem('n3w-pass', null), 'PasswordsDifferent');
check('the default again', newPasswordProblem('admin', 'admin'), 'NewPasswordIsDefault');

echo "isDefaultPasswordChangePost (lets the change form skip reCAPTCHA)\n";
$_SESSION = array();
$_REQUEST = array();
check('no form shown, nothing posted', isDefaultPasswordChangePost(), false);
$_SESSION['passwordChangeNonce'] = 'abc123';
check('form shown, plain login posted', isDefaultPasswordChangePost(), false);
$_REQUEST['password_change_nonce'] = 'abc123';
check('form shown, its nonce posted', isDefaultPasswordChangePost(), true);
$_REQUEST['password_change_nonce'] = 'abc124';
check('form shown, another nonce posted', isDefaultPasswordChangePost(), false);
$_REQUEST['password_change_nonce'] = array('abc123');
check('nonce posted as an array', isDefaultPasswordChangePost(), false);
unset($_SESSION['passwordChangeNonce']);
$_REQUEST['password_change_nonce'] = 'abc123';
check('nonce posted, none in the session', isDefaultPasswordChangePost(), false);

echo "replaceDefaultPassword\n";
$queries = array();
function dbQuery($sql, $params = null) { global $queries; $queries[] = array($sql, $params); return true; }

// What the login page posts, by an account whose password is admin.
function answer($request, $nonce = null) {
  global $queries, $defaultPasswordChange;
  $queries = array();
  $defaultPasswordChange = null;
  $_REQUEST = $request;
  $_SESSION = ($nonce === null) ? array() : array('passwordChangeNonce' => $nonce);
  $account = array('Id' => 7, 'Username' => 'admin', 'Password' => 'old hash', 'TokenMinExpiry' => 0);
  return array(replaceDefaultPassword($account), $account);
}
$new = array('new_password' => 'n3w-pass', 'new_password_confirm' => 'n3w-pass', 'password_change_nonce' => 'abc123');

list($done, $account) = answer(array());
check('the first login is stopped', $done, false);
check('and nothing is changed', $queries, array());
check('the form gets the nonce that the session keeps',
  (strlen($_SESSION['passwordChangeNonce']) === 32) && ($defaultPasswordChange['nonce'] === $_SESSION['passwordChangeNonce']), true);
check('and no complaint yet', $defaultPasswordChange['problem'], null);

list($done, $account) = answer($new, 'abc123');
check('a new password with the nonce is taken', $done, true);
check('one row is changed', count($queries), 1);
check('that of the account', end($queries[0][1]), 7);
check('to a hash of the new password', password_verify('n3w-pass', $queries[0][1][0]), true);
check('which the login goes on with', $account['Password'], $queries[0][1][0]);
check('and tokens from before it end', abs($account['TokenMinExpiry'] - time()) < 5 && $queries[0][1][1] === $account['TokenMinExpiry'], true);
check('the nonce is used up', isset($_SESSION['passwordChangeNonce']), false);

foreach (array(
  'without a nonce, as from another site' => array(array('password_change_nonce' => null), 'abc123', null),
  'with another nonce' => array(array('password_change_nonce' => 'abc124'), 'abc123', null),
  'when the session has no nonce' => array(array(), null, null),
  'when it is admin again' => array(array('new_password' => 'admin', 'new_password_confirm' => 'admin'), 'abc123', 'NewPasswordIsDefault'),
  'when the two differ' => array(array('new_password_confirm' => 'n3w-pas'), 'abc123', 'PasswordsDifferent'),
) as $when => $case) {
  list($done, $account) = answer(array_merge($new, $case[0]), $case[1]);
  check("not taken $when", array($done, $queries, $account['Password']), array(false, array(), 'old hash'));
  check('  and the form says why', $defaultPasswordChange['problem'], $case[2]);
}

echo "the login page\n";
$web = __DIR__.'/../../web';
define('ZM_AUTH_TYPE', 'builtin');
define('ZM_OPT_USE_AUTH', 1);
define('ZM_WEB_TITLE', 'ZoneMinder');
function zm_session_start() {}
function xhtmlHeaders($f, $t) {}
function xhtmlFooter() {}
function getNavBarHTML() { return ''; }
function translate($s) { return $s; }
function validHtmlStr($s) { return htmlspecialchars($s); }
function validStr($s) { return $s; }

function login_page($web, $defaultPasswordChange) {
  $_SESSION = array('loginFailed' => true);
  $_REQUEST = array('username' => 'admin', 'password' => 'x');
  $_GET = array();
  $action = 'login';
  $user = null;
  $cspNonce = '';
  ob_start();
  @include $web.'/includes/actions/login.php';
  include $web.'/skins/classic/views/login.php';
  return ob_get_clean();
}
$page = login_page($web, array('username' => 'a"b', 'nonce' => 'abc123', 'problem' => null));
check('asks for a new password', strpos($page, 'name="new_password"') !== false && strpos($page, 'name="new_password_confirm"') !== false, true);
check('says why', strpos($page, 'DefaultPasswordChange') !== false, true);
check('sends the nonce back', strpos($page, 'name="password_change_nonce" value="abc123"') !== false, true);
check('escapes the username', strpos($page, 'value="a&quot;b"') !== false, true);
check('does not call it a failed login', isset($_SESSION['loginFailed']), false);
$page = login_page($web, array('username' => 'admin', 'nonce' => 'abc123', 'problem' => 'PasswordsDifferent'));
check('says what was wrong with the new one', strpos($page, 'PasswordsDifferent') !== false, true);
$page = login_page($web, null);
check('a wrong password gets the usual form', strpos($page, 'Invalid username or password') !== false && strpos($page, 'new_password') === false, true);
check('and counts as a failed login', !empty($_SESSION['loginFailed']), true);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
}
