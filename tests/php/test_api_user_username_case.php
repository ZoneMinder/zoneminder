<?php
// Login matches usernames without regard to case when ZM_CASE_INSENSITIVE_USERNAMES is on, but the
// API's isUnique rule compared the column exactly (and the column can be case sensitive), so the
// REST API accepted "Admin" while "admin" existed. User::uniqueUsername() now uses the same case
// insensitive comparison when the option is on, and the column comparison when it is off.
// The Cake model is stubbed over an in-memory Users table, so this runs from a source checkout:
//   php tests/php/test_api_user_username_case.php [repo root]

class App { public static function uses($class, $package) {} }
class AppModel {
  public $alias = 'User';
  public $id = false;
  public $validate = array();
  public static $users = array();

  // Cake's isUnique, over the column's default comparison.
  public function isUnique($check, $or = true) {
    $value = reset($check);
    foreach (self::$users as $id => $name) {
      if ($id != $this->id and $name === $value) return false;
    }
    return true;
  }

  public function query($sql, $params = array()) {
    $rows = array();
    foreach (self::$users as $id => $name) {
      if ($id != $params[1] and mb_strtolower($name) === mb_strtolower($params[0])) {
        $rows[] = array('User' => array('Id' => $id));
      }
    }
    return $rows;
  }
}
function passwordProblem($p) { return null; }
function passwordProblemText($p) { return ''; }

define('ZM_CASE_INSENSITIVE_USERNAMES', true);

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
require_once $root.'/web/api/app/Model/User.php';

$passes = 0;
$failures = 0;
function check($name, $got, $expected) {
  global $passes, $failures;
  if ($got === $expected) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".var_export($got, true)." expected ".var_export($expected, true).")\n"; }
}

// Whether the Username rules accept $name for the user $id (false for a new user), as Cake's
// validation runs them.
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

check('a new user with an unused name is accepted', accepted('carol', false), true);
check('a new user with an existing name is refused', accepted('admin', false), false);
check('a new user differing only in case is refused', accepted('Admin', false), false);
check('a new user differing only in case from a mixed case name is refused', accepted('ALICE', false), false);
check('renaming a user to another name differing in case is refused', accepted('Admin', 2), false);
check('changing only the case of the user own name is accepted', accepted('ADMIN', 1), true);
check('keeping the user own name is accepted', accepted('admin', 1), true);
check('a blank name is still refused', accepted('  ', false), false);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
