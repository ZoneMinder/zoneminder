<?php
// Security regression test: a zero padded monitor id does not step around a per-monitor deny.
//
// The permission maps are keyed by the integer MonitorId, so a request with id=01 found no deny
// entry for monitor 1 and fell through to the global Monitors permission. visibleMonitor() and
// editableMonitor() now read a digit string as the number and refuse anything else.
//
// auth.php can't be included without a database, so visibleMonitor() and editableMonitor() are
// taken from the source and run against stand-in users, groups and roles.
//
// Run as: php tests/php/test_monitor_permission_padded_id.php

namespace ZM {
  function Debug($s) { /* noop */ }

  class Monitor_Permission {
    public static $rows = array();
    private $MonitorId;
    private $Permission;
    public function __construct($mid, $perm) { $this->MonitorId = $mid; $this->Permission = $perm; }
    public function MonitorId() { return $this->MonitorId; }
    public function Permission() { return $this->Permission; }
    public static function find($where) { return self::$rows; }
  }

  // One group holding the given monitors, with this user's or role's permission on it.
  class Group_Permission {
    private $Permission;
    private $mids;
    public function __construct($perm, $mids) { $this->Permission = $perm; $this->mids = $mids; }
    public static function find($where) { global $user; return $user ? $user->groups : array(); }
    public function Permission() { return $this->Permission; }
    public function MonitorPermission($mid) { return in_array($mid, $this->mids) ? $this->Permission : 'Inherit'; }
    public function Group() { return new class { public function Name() { return 'G'; } }; }
  }

  class StubRole {
    public $monitors;
    public $groups;
    public function __construct($monitors, $groups) { $this->monitors = $monitors; $this->groups = $groups; }
    public function Monitors() { return $this->monitors; }
    public function Monitor_Permissions() { return array(); }
    public function Group_Permissions() { return $this->groups; }
  }

  class StubUser {
    public $monitors;
    public $groups;
    public $role;
    public function __construct($monitors, $groups, $role = null) {
      $this->monitors = $monitors; $this->groups = $groups; $this->role = $role;
    }
    public function Id() { return 7; }
    public function Monitors() { return $this->monitors; }
    public function Monitor_Permissions() { return array_to_hash_by_key('MonitorId', Monitor_Permission::$rows); }
    public function Group_Permissions() { return $this->groups; }
    public function Role() { return $this->role; }
  }
}

namespace {
  function array_to_hash_by_key($key, $array) {
    $results = array();
    foreach ($array as $a) $results[$a->$key()] = $a;
    return $results;
  }

  $source = file_get_contents(__DIR__.'/../../web/includes/auth.php');
  foreach (array('visibleMonitor', 'editableMonitor') as $fn) {
    if (!preg_match('/^function '.$fn.'\(.*?^}\n/ms', $source, $m)) {
      echo "FAIL - could not find $fn in auth.php\n";
      exit(1);
    }
    eval($m[0]);
  }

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

  // Each case starts with empty permission caches, as a new request does.
  function as_user($u, $monitor_rows = array()) {
    global $user, $monitor_permissions, $group_permissions, $role_monitor_permissions, $role_group_permissions;
    $user = $u;
    ZM\Monitor_Permission::$rows = $monitor_rows;
    $monitor_permissions = $group_permissions = $role_monitor_permissions = $role_group_permissions = null;
  }

  $denied = 1;

  as_user(new ZM\StubUser('Edit', array(), null), array(new ZM\Monitor_Permission($denied, 'None')));
  check('per-monitor None: not visible', visibleMonitor($denied), false);
  check('per-monitor None: "1" not visible', visibleMonitor('1'), false);
  check('per-monitor None: "01" not visible', visibleMonitor('01'), false);
  check('per-monitor None: "0001" not editable', editableMonitor('0001'), false);
  check('per-monitor None: other monitor visible', visibleMonitor('02'), true);

  as_user(new ZM\StubUser('Edit', array(new ZM\Group_Permission('None', array($denied)))));
  check('group None: "01" not visible', visibleMonitor('01'), false);
  check('group None: "01" not editable', editableMonitor('01'), false);

  as_user(new ZM\StubUser('Edit', array()));
  check('no scoping: "1" visible', visibleMonitor('1'), true);
  check('no scoping: "01" editable', editableMonitor('01'), true);
  check('no scoping: "1abc" refused', visibleMonitor('1abc'), false);
  check('no scoping: " 1" refused', editableMonitor(' 1'), false);

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
