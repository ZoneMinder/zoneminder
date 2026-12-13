<?php
// Login matches usernames without regard to case when ZM_CASE_INSENSITIVE_USERNAMES is on, but the
// user form's duplicate check compared Username exactly. "Admin" could therefore be added or
// renamed while "admin" existed, leaving two names login cannot tell apart. The Save action now
// uses the same case insensitive comparison when the option is on.
//
// Run: php tests/php/test_user_username_case_insensitive.php [root]
namespace ZM {
  $GLOBALS['users'] = array();
  $GLOBALS['saved_perms'] = array();
  function Warning($m) {}
  function Error($m) {}
  function AuditAction($a, $o, $id, $t) {}

  class StubPerm {
    public $p; public $gid;
    function __construct($p, $gid) { $this->p = $p; $this->gid = $gid; }
    function Permission() { return $this->p; }
    function save($v) { $GLOBALS['saved_perms'][] = array($this->gid, $v['Permission']); $this->p = $v['Permission']; return true; }
  }
  class Group {
    public $id;
    function __construct($id) { $this->id = $id; }
    static function find() { return $GLOBALS['groups']; }
    function Id() { return $this->id; }
    function Group_Permission($uid) { return new StubPerm('Inherit', $this->id); }
    function Permissions($n = null) {}
  }
  class Monitor {
    static function find($p = null) { return array(); }
  }
  class User {
    public $f;
    function __construct($id = 0) {
      $this->f = ($id and isset($GLOBALS['users'][$id])) ? $GLOBALS['users'][$id] : array('Id' => null, 'Username' => '', 'Password' => '');
    }
    static function find_one($p) {
      foreach ($GLOBALS['users'] as $u) {
        foreach ($p as $k => $v) { if ($u[$k] != $v) continue 2; }
        $o = new User(); $o->f = $u; return $o;
      }
    }
    // The production User::find_one_by_username_case_insensitive() does the same with SQL
    // LOWER(Username)=LOWER(?).
    static function find_one_by_username_case_insensitive($username) {
      foreach ($GLOBALS['users'] as $u) {
        if (strcasecmp($u['Username'], $username) == 0) {
          $o = new User(); $o->f = $u; return $o;
        }
      }
    }
    function Id() { return $this->f['Id']; }
    function Username() { return $this->f['Username']; }
    function Password() { return $this->f['Password']; }
    function changes($new) {
      $c = array();
      foreach ($new as $k => $v) {
        if ($k == 'Username') $v = preg_replace('/[^\w\.@ ]/', '', trim($v));
        if (($this->f[$k] ?? null) != $v) $c[$k] = $v;
      }
      return $c;
    }
    function save($c) { $GLOBALS['user_saves'][] = $c; $this->f = array_merge($this->f, $c); if (!$this->f['Id']) $this->f['Id'] = 99; $GLOBALS['users'][$this->f['Id']] = $this->f; return true; }
    function get_last_error() { return 'err'; }
    function Monitor_Permissions($n = null) {}
  }
}

namespace {
  $root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';
  $tmp = sys_get_temp_dir().'/zm_user_username_case_'.getmypid();
  @mkdir($tmp.'/includes', 0700, true);
  file_put_contents($tmp.'/includes/User.php', "<?php\n");
  set_include_path($tmp.PATH_SEPARATOR.get_include_path());

  define('ZM_CASE_INSENSITIVE_USERNAMES', true);
  define('ZM_USER_SELF_EDIT', 0);
  define('ZM_PATH_WEB', '/nonexistent');
  define('ZM_AUTH_HASH_IPS', 0);
  function canEdit($a) { return true; }
  function validInt($v) { return (int)$v; }
  function passwordProblem($p) { return null; }
  function passwordProblemText($p) { return $p; }
  $auth_calls = 0;
  function zm_session_start() {}
  function generateAuthHash($a, $b) { global $auth_calls; $auth_calls++; }

  set_error_handler(function($no, $str) { throw new ErrorException($str); });

  $passed = 0; $failed = 0;
  function check($label, $got, $want) {
    global $passed, $failed;
    if ($got === $want) { $passed++; echo "  ok $label\n"; }
    else { $failed++; echo "  FAIL $label\n       got:  ".var_export($got, true)."\n       want: ".var_export($want, true)."\n"; }
  }

  function run_save($request, $post = array(), $me = null) {
    global $action, $user, $error_message, $user_saves, $saved_perms, $auth_calls;
    $action = 'Save'; $error_message = ''; $user_saves = array(); $saved_perms = array(); $auth_calls = 0;
    $user = $me;
    $_REQUEST = $request; $_POST = $post;
    $notice = null;
    try { include $GLOBALS['root'].'/web/includes/actions/user.php'; }
    catch (ErrorException $e) { $notice = $e->getMessage(); }
    return $notice;
  }

  $groups = array();
  $users = array(1 => array('Id' => 1, 'Username' => 'admin', 'Password' => 'x', 'Enabled' => 1),
                 2 => array('Id' => 2, 'Username' => 'alice', 'Password' => 'x', 'Enabled' => 1),
                 3 => array('Id' => 3, 'Username' => 'bob', 'Password' => 'x', 'Enabled' => 1));
  $me = new ZM\User(3);

  // Adding a name that differs only by case from an existing one.
  $n = run_save(array('user' => array('Username' => 'Admin', 'Password' => 'Secret-pass-1')), array(), $me);
  check('new name differing only in case: no notice', $n, null);
  check('new name differing only in case: refused', $error_message, 'There already exists a user with this Username<br/>');
  check('new name differing only in case: nothing saved', $user_saves, array());

  // Renaming another user to a name that differs only by case from an existing one.
  $n = run_save(array('uid' => '3', 'user' => array('Username' => 'ALICE')), array(), $me);
  check('rename to a name differing only in case: no notice', $n, null);
  check('rename to a name differing only in case: refused', $error_message, 'There already exists a user with this Username<br/>');
  check('rename to a name differing only in case: nothing saved', $user_saves, array());

  // Changing the case of the user's own name is not a duplicate of itself.
  $n = run_save(array('uid' => '3', 'user' => array('Username' => 'BOB')), array(), $me);
  check('own name in another case: no notice', $n, null);
  check('own name in another case: saved', $user_saves[0]['Username'] ?? null, 'BOB');
  check('own name in another case: no error', $error_message, '');

  // A name whose case matches nothing is still created.
  $n = run_save(array('user' => array('Username' => 'Carol', 'Password' => 'Secret-pass-1')), array(), $me);
  check('new name with no case twin: saved', count($user_saves) > 0, true);
  check('new name with no case twin: no error', $error_message, '');

  echo "$passed passed, $failed failed\n";
  exit($failed ? 1 : 0);
}
