<?php
// A password of "0" was dropped by web/includes/actions/user.php: !empty('0') is false, so adding
// a user with it failed with "Enter a new password" and editing to it was silently ignored.
// Runs the real action file with stubbed web helpers; save() records what would be written.
//
// Run: php tests/php/test_user_action_password_zero.php [web root]

namespace ZM {
  function Warning($s) {}
  function Error($s) {}
  function Debug($s) {}
  function AuditAction(...$a) {}
  class User {
    public static $saved = null;
    private $id;
    public function __construct($id = 0) { $this->id = (int)$id; }
    public function Id() { return $this->id ?: null; }
    public function changes($new) { return $new; }
    public function save($changes) { self::$saved = $changes; return false; }
    public function get_last_error() { return 'stop'; }
    public static function find_one($f) { return null; }
  }
}

namespace {
  $root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../../web';
  $stubdir = sys_get_temp_dir().'/zm_user_pw_'.getmypid();
  @mkdir($stubdir.'/includes', 0700, true);
  file_put_contents($stubdir.'/includes/User.php', "<?php\n");
  set_include_path($stubdir.PATH_SEPARATOR.get_include_path());
  register_shutdown_function(function () use ($stubdir) { @unlink($stubdir.'/includes/User.php'); @rmdir($stubdir.'/includes'); @rmdir($stubdir); });

  define('ZM_USER_SELF_EDIT', 1);
  class StubUser { function Id() { return 7; } }
  $user = new StubUser();
  function canEdit($area) { return $GLOBALS['system']; }
  function validInt($v) { return (int)$v; }
  function passwordProblem($p) { return null; }
  function passwordProblemText($p) { return $p; }

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  function run_save($system, $uid, $fields) {
    global $root, $error_message, $user;
    $GLOBALS['system'] = $system;
    \ZM\User::$saved = null;
    $error_message = '';
    $_REQUEST = array('uid' => $uid, 'user' => $fields);
    $action = 'Save';
    include $root.'/includes/actions/user.php';
    return array(\ZM\User::$saved, $error_message);
  }

  // An administrator adds a user whose password is "0"
  list($saved, $error) = run_save(true, 0, array('Username' => 'cam', 'Password' => '0'));
  check('adding a user with password 0 is not refused', strpos($error, 'NewPasswordRequired'), false);
  check('the password is hashed, not dropped', isset($saved['Password']) && password_verify('0', $saved['Password']), true);

  // and an empty one still is
  list($saved, $error) = run_save(true, 0, array('Username' => 'cam', 'Password' => ''));
  check('an empty password for a new user is still refused', strpos($error, 'NewPasswordRequired') !== false, true);

  // An administrator edits an existing user to password "0"
  list($saved, $error) = run_save(true, 5, array('Username' => 'cam', 'Password' => '0'));
  check('editing a user to password 0 changes it', isset($saved['Password']) && password_verify('0', $saved['Password']), true);

  // A user changes their own password to "0"
  list($saved, $error) = run_save(false, 7, array('Password' => '0'));
  check('self edit to password 0 changes it', isset($saved['Password']) && password_verify('0', $saved['Password']), true);
  list($saved, $error) = run_save(false, 7, array('Password' => ''));
  check('self edit with an empty password changes nothing', $saved, null);

  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
