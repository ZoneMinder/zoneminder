<?php
// Users.Password is varchar(64) and holds a bcrypt hash of 60 characters, but AppModel::beforeValidate()
// compared the password as sent with that length, so the API refused "Password must be at most 64
// characters" for a longer password that the web interface accepts, on add and on edit. User::beforeValidate()
// now leaves a text password out of that check. Other fields, and a Password that is not text, are checked
// as before.
// The Cake model is stubbed, so this runs from a source checkout:
//   php tests/php/test_api_user_password_length.php [repo-root]

class App { public static function uses($class, $package) {} }
class Model {
  public $alias = 'User';
  public $primaryKey = 'Id';
  public $data = array();
  public $invalid = array();
  public function schema() {
    return array(
      'Id' => array('type' => 'integer', 'null' => false),
      'Username' => array('type' => 'string', 'length' => 64, 'null' => false),
      'Password' => array('type' => 'string', 'length' => 64, 'null' => false),
      'Name' => array('type' => 'string', 'length' => 64, 'null' => false),
    );
  }
  public function invalidate($field, $message) { $this->invalid[$field] = $message; }
}
function passwordProblem($p) { return null; }
function passwordProblemText($p) { return ''; }

$root = $argv[1] ?? realpath(__DIR__.'/../..');
require_once "$root/web/api/app/Model/AppModel.php";
require_once "$root/web/api/app/Model/User.php";

$passes = 0;
$failures = 0;
function check($name, $got, $expected) {
  global $passes, $failures;
  if ($got === $expected) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".var_export($got, true)." expected ".var_export($expected, true).")\n"; }
}

function run($data) {
  $u = new User();
  $u->data = array('User' => $data);
  $u->beforeValidate();
  return array(array_keys($u->invalid), $u->data['User']);
}

$long = str_repeat('p', 100);
check('a password of 100 characters is accepted', run(array('Password' => $long)), array(array(), array('Password' => $long)));
check('a password of 65 characters is accepted', run(array('Password' => str_repeat('p', 65)))[0], array());
check('a password of 64 characters is accepted', run(array('Password' => str_repeat('p', 64)))[0], array());
check('a multibyte password of 70 characters is accepted', run(array('Password' => str_repeat("\xc3\xa9", 70)))[0], array());
check('the other fields are still checked next to a password', run(array('Username' => str_repeat('u', 65), 'Password' => $long))[0], array('Username'));
check('the data keeps its keys and values', run(array('Username' => 'bob', 'Password' => $long, 'Name' => 'Bob'))[1], array('Username' => 'bob', 'Password' => $long, 'Name' => 'Bob'));
check('a list for the password is still refused', run(array('Password' => array('a', 'b')))[0], array('Password'));
check('null for the password is still refused', run(array('Password' => null))[0], array('Password'));
check('an empty password is left to the other rules', run(array('Password' => ''))[0], array());
check('a request with no password is checked as before', run(array('Username' => str_repeat('u', 65)))[0], array('Username'));
check('an empty body is accepted', run(array())[0], array());

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
