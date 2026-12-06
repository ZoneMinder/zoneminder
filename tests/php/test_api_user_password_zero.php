<?php
// User::beforeSave() decided "a password was supplied" with empty(), which is
// true for the string "0". passwordProblem() accepts "0" when
// ZM_PASSWORD_MIN_LENGTH is 0 (Options > Auth allows 0), so an API add with
// Password "0" stored the literal "0" instead of a bcrypt hash and did not
// advance TokenMinExpiry. The web add path was fixed in
// includes/actions/user.php; this is the API model's copy of the test.
//
// Run: php tests/php/test_api_user_password_zero.php [repo-root]

class App { public static function uses($class, $package) {} }
class AppModel {}
function passwordProblem($p) { return null; }
function passwordProblemText($p) { return ''; }

$root = $argv[1] ?? realpath(__DIR__.'/../..');
require_once "$root/web/api/app/Model/User.php";

$passes = 0;
$failures = 0;
function check($name, $got, $expected) {
  global $passes, $failures;
  if ($got === $expected) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".var_export($got, true)." expected ".var_export($expected, true).")\n"; }
}

function save_with($data) {
  $u = new User();
  $u->data = array('User' => $data);
  $u->beforeSave();
  return $u->data['User'];
}

$before = time();
$saved = save_with(array('Password' => '0'));
check('a "0" password is stored as a bcrypt hash', preg_match('/^\$2[ayb]\$/', $saved['Password']), 1);
check('the stored hash verifies the password "0"', password_verify('0', $saved['Password']), true);
check('a "0" password change advances TokenMinExpiry',
  isset($saved['TokenMinExpiry']) && ($saved['TokenMinExpiry'] >= $before), true);

$saved = save_with(array('Password' => ''));
check('an empty password is left unchanged', $saved['Password'], '');
check('an empty password does not advance TokenMinExpiry', array_key_exists('TokenMinExpiry', $saved), false);

$saved = save_with(array('Username' => 'cam'));
check('a missing password stays missing', array_key_exists('Password', $saved), false);
check('a missing password does not advance TokenMinExpiry', array_key_exists('TokenMinExpiry', $saved), false);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
