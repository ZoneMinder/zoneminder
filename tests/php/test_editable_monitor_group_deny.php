<?php
// editableMonitor() only looked for an Edit grant. A None deny that came from a
// group, the user's or the role's, was skipped and the global Monitors
// permission decided. A user denied a monitor that way could still edit it and
// force alarms on it, while visibleMonitor() hid it from them.
// refs GHSA-q8wq-q7wc-xc6q
//
// This includes the real web/includes/auth.php and uses the real ZM\User and
// ZM\User_Role. Only the permission rows are stand-ins, because the real ones
// read group membership from the database.
//
// Run as: php tests/php/test_editable_monitor_group_deny.php [web root]

namespace ZM {
  function Warning($s) {}
  function Error($s) {}
  function Debug($s) {}
  function Info($s) {}

  // A Monitors_Permissions or Role_Monitors_Permissions row.
  class Monitor_Permission {
    public static $rows = array();
    private $mid;
    private $permission;
    public function __construct($mid, $permission) { $this->mid = $mid; $this->permission = $permission; }
    public static function find($parameters = array()) { return static::$rows; }
    public function MonitorId() { return $this->mid; }
    public function Permission() { return $this->permission; }
  }
  class Role_Monitor_Permission extends Monitor_Permission {
    public static $rows = array();
  }

  // A Groups_Permissions or Role_Groups_Permissions row, with the ids of the
  // monitors in its group.
  class Group_Permission {
    public static $rows = array();
    private static $next_group_id = 1;
    private $group_id;
    private $mids;
    private $permission;
    public function __construct($mids, $permission) {
      $this->group_id = self::$next_group_id++;
      $this->mids = $mids;
      $this->permission = $permission;
    }
    public static function find($parameters = array()) { return static::$rows; }
    public function GroupId() { return $this->group_id; }
    public function Permission() { return $this->permission; }
    public function MonitorPermission($mid) { return in_array($mid, $this->mids) ? $this->permission : 'Inherit'; }
    public function Group() { return new class { public function Name() { return 'group'; } }; }
  }
  class Role_Group_Permission extends Group_Permission {
    public static $rows = array();
  }
}

namespace {
  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web';

  // auth.php and the classes it loads require these by bare name. The stand-ins
  // are above, and nothing under test needs a session or the database.
  $stubdir = sys_get_temp_dir().'/zm_editable_monitor_stubs_'.getmypid();
  @mkdir($stubdir, 0700, true);
  foreach (array('session.php', 'database.php', 'Network.php', 'Group.php', 'Group_Permission.php',
                 'Monitor_Permission.php', 'Role_Group_Permission.php', 'Role_Monitor_Permission.php',
                 'User_Preference.php') as $stub) {
    file_put_contents($stubdir.'/'.$stub, "<?php\n");
  }
  // User_Role.php requires some of them on first use, so they stay until the end.
  register_shutdown_function(function() use ($stubdir) {
    array_map('unlink', glob($stubdir.'/*'));
    @rmdir($stubdir);
  });
  set_include_path($stubdir.PATH_SEPARATOR.$root.'/includes'.PATH_SEPARATOR.get_include_path());

  // Same as the one in functions.php.
  function array_to_hash_by_key($key, $array) {
    $results = array();
    foreach ($array as $a) $results[$a->$key()] = $a;
    return $results;
  }

  // Off, so that including auth.php does not try to log anyone in.
  define('ZM_OPT_USE_AUTH', false);
  require_once $root.'/includes/auth.php';

  $failures = 0;
  $passes = 0;
  function check($name, $got, $want) {
    global $failures, $passes;
    if ($got === $want) {
      $passes++;
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
    }
  }

  // Log in a fresh user with these permission rows. $role is null or
  // array(role Monitors, role monitor rows, role group rows).
  function login($monitors, $monitor_rows = array(), $group_rows = array(), $role = null) {
    global $user, $monitor_permissions, $group_permissions, $role_monitor_permissions, $role_group_permissions;
    $monitor_permissions = $group_permissions = $role_monitor_permissions = $role_group_permissions = null;
    ZM\Monitor_Permission::$rows = $monitor_rows;
    ZM\Group_Permission::$rows = $group_rows;
    ZM\Role_Monitor_Permission::$rows = $role ? $role[1] : array();
    ZM\Role_Group_Permission::$rows = $role ? $role[2] : array();
    $user = new ZM\User(array('Id' => 5, 'Username' => 'u5', 'Monitors' => $monitors));
    if ($role) $user->Role(new ZM\User_Role(array('Id' => 3, 'Name' => 'r3', 'Monitors' => $role[0])));
  }

  // Monitor 2 is the one the rows are about. Monitor 1 has no rows, so only the
  // global permission decides for it.
  function expect($name, $visible, $editable) {
    check("$name: visibleMonitor(2)", visibleMonitor(2), $visible);
    check("$name: editableMonitor(2)", editableMonitor(2), $editable);
    check("$name: editableMonitor('2')", editableMonitor('2'), $editable);
    check("$name: canEdit('Monitors', 2)", canEdit('Monitors', 2), $editable);
  }
  function mp($permission) { return array(new ZM\Monitor_Permission(2, $permission)); }
  function gp($permission) { return array(new ZM\Group_Permission(array(2), $permission)); }
  function rmp($permission) { return array(new ZM\Role_Monitor_Permission(2, $permission)); }
  function rgp($permission) { return array(new ZM\Role_Group_Permission(array(2), $permission)); }

  // ---- a user with global Monitors=Edit ---------------------------------------

  login('Edit');
  expect('no restrictions', true, true);

  login('Edit', mp('None'));
  expect('direct None', false, false);
  check('direct None: another monitor is still editable', editableMonitor(1), true);

  login('Edit', mp('View'));
  expect('direct View', true, false);

  login('Edit', mp('Edit'));
  expect('direct Edit', true, true);

  login('Edit', array(), gp('None'));
  expect('group None', false, false);
  check('group None: another monitor is still editable', editableMonitor(1), true);

  // Group View does not lower a global Edit. That was so before this change and
  // is so on master. The check is here to show the change leaves it alone.
  login('Edit', array(), gp('View'));
  expect('group View', true, true);

  login('Edit', array(), gp('Edit'));
  expect('group Edit', true, true);

  // visibleMonitor() lets a None on any group win over the other groups.
  login('Edit', array(), array_merge(gp('Edit'), gp('None')));
  expect('one group Edit, another None', false, false);

  // A direct row on the monitor is more specific than a group.
  login('Edit', mp('Edit'), gp('None'));
  expect('direct Edit, group None', true, true);

  // ---- a user with global Monitors=View or None, raised by a grant ------------

  login('View');
  expect('global View, no restrictions', true, false);

  login('View', array(), gp('Edit'));
  expect('global View, group Edit', true, true);

  login('None', mp('Edit'));
  expect('global None, direct Edit', true, true);

  login('None', array(), gp('Edit'));
  expect('global None, group Edit', true, true);

  // ---- roles -------------------------------------------------------------------

  login('Edit', array(), array(), array('None', rmp('None'), array()));
  expect('role monitor None', false, false);

  login('Edit', array(), array(), array('None', rmp('View'), array()));
  expect('role monitor View', true, false);

  login('Edit', array(), array(), array('None', array(), rgp('None')));
  expect('role group None', false, false);

  // As for the user's own group View above.
  login('Edit', array(), array(), array('None', array(), rgp('View')));
  expect('role group View', true, true);

  login('None', array(), array(), array('Edit', array(), array()));
  expect('global None, role Monitors=Edit', true, true);
  check('global None, role Monitors=Edit: another monitor is editable', editableMonitor(1), true);

  login('None', array(), array(), array('Edit', array(), rgp('None')));
  expect('global None, role Monitors=Edit, role group None', false, false);

  login('None', array(), array(), array('None', rmp('Edit'), array()));
  expect('global None, role monitor Edit', true, true);

  login('None', array(), array(), array('None', array(), rgp('Edit')));
  expect('global None, role group Edit', true, true);

  // ---- a monitor that has no id yet -------------------------------------------

  login('Edit', array(), gp('None'));
  check('new monitor (id 0) follows the global permission', editableMonitor(0), true);

  $user = null;
  check('nobody logged in', editableMonitor(2), false);

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
