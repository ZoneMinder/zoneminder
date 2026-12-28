<?php
// With ZM_CASE_INSENSITIVE_USERNAMES off, the API's username uniqueness must stay exactly as it
// was: the column comparison, so a name differing only by case is still a different name.
//   php tests/php/test_api_user_username_case_off.php [repo root]

class App { public static function uses($class, $package) {} }
class AppModel {
  public $alias = 'User';
  public $id = false;
  public $validate = array();
  public static $users = array();

  public function isUnique($check, $or = true) {
    $value = reset($check);
    foreach (self::$users as $id => $name) {
      if ($id != $this->id and $name === $value) return false;
    }
    return true;
  }

  public function query($sql, $params = array()) {
    // The case insensitive branch must not be reached with the option off.
    return array(array('User' => array('Id' => 99)));
  }
}
function passwordProblem($p) { return null; }
function passwordProblemText($p) { return ''; }

define('ZM_CASE_INSENSITIVE_USERNAMES', false);

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
require_once $root.'/web/api/app/Model/User.php';

$passes = 0;
$failures = 0;
function check($name, $got, $expected) {
  global $passes, $failures;
  if ($got === $expected) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".var_export($got, true)." expected ".var_export($expected, true).")\n"; }
}

function accepted($name, $id) {
  $u = new User();
  $u->id = $id;
  foreach ($u->validate['Username'] as $rule) {
    $method = $rule['rule'][0];
    if ($method == 'notBlank') {
      $ok = trim($name) !== '';
    } else if ($method == 'maxLength') {
      $ok = mb_strlen($name) <= $rule['rule'][1];
    } else {
      $ok = $u->$method(array('Username' => $name));
    }
    if (!$ok) return false;
  }
  return true;
}

AppModel::$users = array(1 => 'admin', 2 => 'alice');

check('the exact existing name is still refused', accepted('admin', false), false);
check('a name differing only in case is still accepted', accepted('Admin', false), true);
check('renaming to a name differing only in case is still accepted', accepted('ALICE', 2), true);
check('keeping the own name is accepted', accepted('admin', 1), true);
check('a blank name is still refused', accepted('  ', false), false);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
