<?php
// ZM\Event::canView() lets a user with Events=None but Snapshots access view an
// event that is held in a snapshot. It looked the event up in Snapshot_Events, a
// table that doesn't exist (it is Snapshots_Events), and passed the event id as
// dbFetchOne()'s column argument, so the id was never bound. The lookup failed
// every time, and such a user could view no event at all.
//
// Run as: php tests/php/test_event_can_view_snapshots.php
//
// The real ZM\Event and ZM\ZM_Object are used, with their require-only
// dependencies stubbed. dbFetchOne() answers like the database: a row only for a
// query on Snapshots_Events with the event id bound.

namespace ZM;

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$stubdir = sys_get_temp_dir().'/zm_event_canview_snapshots_'.getmypid();
@mkdir($stubdir, 0700, true);
foreach (array('database.php', 'Storage.php', 'functions.php', 'Event_Tag.php', 'Tag.php') as $stub) {
  file_put_contents($stubdir.'/'.$stub, "<?php\n");
}
set_include_path($stubdir.PATH_SEPARATOR.__DIR__.'/../../web/includes'.PATH_SEPARATOR.get_include_path());

function Warning($s) {}
function Error($s) {}
function Debug($s) {}
function Info($s) {}

// Event 5 is in a snapshot; event 6 is not.
function dbFetchOne($sql, $col = null, $values = null) {
  if (!preg_match('/\bFROM `?Snapshots_Events`? WHERE `?EventId`?\s*=\s*\?/i', $sql)) return false;
  if (!is_array($values) or count($values) != 1) return false;
  return (int)$values[0] == 5 ? array('SnapshotId' => 1, 'EventId' => 5) : false;
}

class Monitor {
  public $Id = null;
  public static function find_one($params) {
    $m = new Monitor();
    $m->Id = $params['Id'];
    return $m;
  }
  public function canView($u = null) { return true; }
}

class TestUser {
  private $perms;
  public function __construct($perms) { $this->perms = $perms; }
  public function Events() { return $this->perms['Events']; }
  public function Snapshots() { return $this->perms['Snapshots']; }
  public function Monitors() { return $this->perms['Monitors']; }
  public function canView($area) { return $this->perms[$area] != 'None'; }
}

require_once __DIR__.'/../../web/includes/Event.php';

$snapshots_only = new TestUser(array('Events' => 'None', 'Snapshots' => 'View', 'Monitors' => 'View'));
$neither = new TestUser(array('Events' => 'None', 'Snapshots' => 'None', 'Monitors' => 'View'));

$in_snapshot = new Event(array('Id' => 5, 'MonitorId' => 1));
$not_in_snapshot = new Event(array('Id' => 6, 'MonitorId' => 1));

check('Snapshots access views an event in a snapshot', $in_snapshot->canView($snapshots_only), true);
check('Snapshots access does not view an event in no snapshot', $not_in_snapshot->canView($snapshots_only), false);
check('without Snapshots access an event in a snapshot stays hidden', $in_snapshot->canView($neither), false);

@array_map('unlink', glob($stubdir.'/*.php'));
@rmdir($stubdir);
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
