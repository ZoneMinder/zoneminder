<?php
// User::Group_Permission($group_id) created the missing permission row with the
// user's own id as GroupId, so for user 5 asking about group 9 the new row was for
// group 5 and anything saved or checked through it applied to the wrong group.
// Run: php tests/php/test_user_group_permission_group_id.php <repo root>
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$failures = 0;
function check($label, $ok, $detail = '') {
  global $failures;
  if (!$ok) $failures++;
  printf("[%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $label, ($ok || $detail === '') ? '' : "\n        $detail");
}

$stub_dir = sys_get_temp_dir().'/zm_user_group_permission_'.getmypid();
@mkdir($stub_dir);
file_put_contents($stub_dir.'/database.php', <<<'STUB'
<?php
namespace {
function dbFetchOne($sql, $col = null, $params = null) { return null; }
function dbFetchAll($sql, $col = null, $params = null) { return array(); }
}
namespace ZM {
  function Debug($m) {} function Warning($m) {} function Error($m) {} function Info($m) {}
  // Copied from web/includes/functions.php; User::Group_Permissions() calls it.
  function array_to_hash_by_key($key, $array) {
    $results = array();
    foreach ($array as $a) {
      if (is_array($a)) {
        $results[$a[$key]] = $a;
      } else {
        $results[$a->$key()] = $a;
      }
    }
    return $results;
  }
}
STUB
);
file_put_contents($stub_dir.'/Group_Permission.php', <<<'STUB'
<?php
namespace ZM;
class Group_Permission {
  public $GroupId;
  public $UserId;
  static function find($parameters = array()) { return array(); }
  function GroupId($new = null) { if ($new !== null) $this->GroupId = $new; return $this->GroupId; }
  function UserId($new = null) { if ($new !== null) $this->UserId = $new; return $this->UserId; }
}
STUB
);
foreach (array('Monitor_Permission', 'User_Preference') as $f)
  file_put_contents($stub_dir.'/'.$f.'.php', "<?php\n");
set_include_path($stub_dir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());
require_once($root.'/web/includes/User.php');

$u = new ZM\User(array('Id' => 5, 'Username' => 'bob'));
$p = $u->Group_Permission(9);
check('the created row is for the requested group', $p->GroupId() === 9, 'GroupId: '.var_export($p->GroupId(), true));
check('the created row keeps the user id', $p->UserId() === 5, 'UserId: '.var_export($p->UserId(), true));
$other = $u->Group_Permission(3);
check('another group gets a row for itself', $other->GroupId() === 3, 'GroupId: '.var_export($other->GroupId(), true));

array_map('unlink', glob($stub_dir.'/*'));
rmdir($stub_dir);

echo $failures ? "\n$failures failure(s)\n" : "\nall passed\n";
exit($failures ? 1 : 0);
