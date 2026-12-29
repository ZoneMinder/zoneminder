<?php
// Event::canView() returned true for every event of a monitor in the user's
// MonitorIds list before it looked at the Events and Snapshots permissions, so a
// user with Events=None and a monitor list could open those monitors' events.
// The list may only narrow what the permissions allow. An Event with no Id (a
// failed lookup) is nobody's to view or edit. refs GHSA-rmf7-q643-w8vm
//
// Runs the real ZM\Event and ZM\ZM_Object with their require-only files stubbed.
//
// Run as: php tests/php/test_event_can_view_permissions.php

namespace ZM;

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n (got ".var_export($got, true).")\n"; }
}

$stubdir = sys_get_temp_dir().'/zm_event_perms_stubs_'.getmypid();
mkdir($stubdir, 0700, true);
foreach (array('database.php', 'Storage.php', 'functions.php', 'Monitor.php') as $stub) {
  file_put_contents($stubdir.'/'.$stub, "<?php\n");
}
set_include_path($stubdir.PATH_SEPARATOR.__DIR__.'/../../web/includes'.PATH_SEPARATOR.get_include_path());

function Warning($s) {}
function Error($s) {}
function Debug($s) {}
function redactForLog($r) { return $r; }
// Event 2 is the only one in a snapshot; no event row is ever found by id.
function dbFetchOne($sql, $col = null, $values = null) {
  return (strpos($sql, 'Snapshot_Events') !== false and (array)$values == array(2)) ? array('EventId' => 2) : false;
}

require_once __DIR__.'/../../web/includes/Event.php';

function user($events, $snapshots, $monitorIds = '') {
  return array('Username' => 'u', 'Events' => $events, 'Snapshots' => $snapshots, 'MonitorIds' => $monitorIds);
}
$plain = new Event(array('Id' => 1, 'MonitorId' => 1));
$snapped = new Event(array('Id' => 2, 'MonitorId' => 1));

check('Events=View, no list', $plain->canView(user('View', 'None')), true);
check('Events=View, monitor listed', $plain->canView(user('View', 'None', '1,3')), true);
check('Events=View, monitor not listed', $plain->canView(user('View', 'None', '2,3')), false);
check('Events=None, no list', $plain->canView(user('None', 'None')), false);
check('Events=None, monitor listed', $plain->canView(user('None', 'None', '1,3')), false);
check('Snapshots=View, monitor listed, event not in a snapshot', $plain->canView(user('None', 'View', '1')), false);
check('Snapshots=View, monitor listed, event in a snapshot', $snapped->canView(user('None', 'View', '1')), true);
check('Snapshots=View, no list, event in a snapshot', $snapped->canView(user('None', 'View')), true);
check('Snapshots=View, monitor not listed, event in a snapshot', $snapped->canView(user('None', 'View', '3')), false);
check('Events=Edit can edit', $plain->canEdit(user('Edit', 'None', '1')), true);
check('Events=View cannot edit', $plain->canEdit(user('View', 'None', '1')), false);

foreach (array('new Event()' => new Event(), 'an id with no row' => new Event(999)) as $label => $empty) {
  check("$label: no canView", $empty->canView(user('View', 'None')), false);
  check("$label: no canEdit", $empty->canEdit(user('Edit', 'None')), false);
}

array_map('unlink', glob($stubdir.'/*'));
rmdir($stubdir);
exit($failures ? 1 : 0);
