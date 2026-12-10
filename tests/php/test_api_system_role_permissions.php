<?php
// API controllers tested the user's own System (and Monitors) field, so a user whose own field
// was None but whose role granted Edit or View got 401 although the web UI, which uses the
// role-aware canView()/canEdit(), let them in. #8903 fixed zones, groups and snapshots.
//
// The permission expressions are taken out of every controller source and run against the real
// ZM\User, once for a user the role grants System Edit, once for a role granting System View,
// and once for a user with nothing.
//
// Run as: php tests/php/test_api_system_role_permissions.php [root]

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$root = realpath(isset($argv[1]) ? $argv[1] : __DIR__.'/../..');
$stubdir = sys_get_temp_dir().'/zm_api_system_role_'.getmypid();
@mkdir($stubdir, 0700, true);
foreach (array('database.php', 'Group.php', 'Group_Permission.php', 'Monitor_Permission.php', 'User_Preference.php') as $stub) {
  file_put_contents($stubdir.'/'.$stub, "<?php\n");
}
register_shutdown_function(function () use ($stubdir) { foreach (glob($stubdir.'/*') as $f) unlink($f); @rmdir($stubdir); });
set_include_path($stubdir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());
function Warning($s) {}
function Error($s) {}
function Debug($s) {}
function Info($s) {}
require_once $root.'/web/includes/User.php';
require_once $root.'/web/includes/User_Role.php';
define('ZM_LOG_INJECT', false);
define('ZM_USER_SELF_EDIT', false);

function make_user($own, $roleLevels) {
  $u = new ZM\User(array_merge(array('Id' => 5, 'Username' => 'u', 'System' => 'None', 'Monitors' => 'None'), $own));
  if ($roleLevels !== null) $u->Role(new ZM\User_Role(array_merge(array('Id' => 9, 'Name' => 'r'), $roleLevels)));
  return $u;
}
$users = array(
  'role edits System' => array(make_user(array(), array('System' => 'Edit')), 'edit'),
  'role views System' => array(make_user(array(), array('System' => 'View')), 'view'),
  'nothing' => array(make_user(array(), null), 'none'),
);

// 1. No controller reads the user's own System field to decide access.
$raw = array();
foreach (glob($root.'/web/api/app/Controller/*.php') as $file) {
  if (preg_match('/\$user->System\(\)\s*(==|!=|===|!==)/', file_get_contents($file))) $raw[] = basename($file);
}
check('no API controller tests the own System field', $raw, array());

// 2. Each permission expression gives the role-aware answer.
$count = 0;
foreach (glob($root.'/web/api/app/Controller/*.php') as $file) {
  foreach (preg_split('/\R/', file_get_contents($file)) as $line) {
    if (!preg_match('/^\s*\$(canView|canEdit|canAdd|canDelete|allowed)\s*=\s*(.+);\s*$/', $line, $m)) continue;
    if (strpos($m[2], "'System'") === false) continue;
    $count++;
    foreach ($users as $label => $pair) {
      list($user, $level) = $pair;
      $id = 99;
      $permission = 'Edit';
      $value = eval('return (bool)('.$m[2].');');
      $want = ($m[1] === 'canView') ? ($level !== 'none') : ($level === 'edit');
      check(basename($file).': '.$m[1].' for '.$label, $value, $want);
    }
  }
}
check('found permission expressions to run', $count > 10, true);

// 3. The monitor add check also accepts a role that grants Monitors Create.
$monitors = file_get_contents($root.'/web/api/app/Controller/MonitorsController.php');
check('adding a monitor accepts a Monitors Create role', strpos($monitors, "canCreate('Monitors')") !== false, true);
$creator = make_user(array(), array('Monitors' => 'Create'));
check('the real user answers canCreate from the role', $creator->canCreate('Monitors'), true);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
