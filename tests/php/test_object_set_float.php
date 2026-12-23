<?php
// Zone thresholds are percentages of the zone area, so the default zone of a new
// monitor is saved with floats such as MinAlarmPixels 0.05. ZM_Object::set() had
// no case for a float: it kept the value but logged "Unknown type MinAlarmPixels
// => 0.05 of var double", three errors for every monitor added. refs #5864
// Run: php tests/php/test_object_set_float.php   (from the repo root)

$root = __DIR__.'/../..';
$failures = 0;
function check($label, $ok, $detail = '') {
  global $failures;
  if (!$ok) $failures++;
  printf("[%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $label, ($ok || $detail === '') ? '' : "\n        $detail");
}

// Object.php and Zone.php require these by include_path, so stubs in front of the
// real ones let the save path run without a database.
$stub_dir = sys_get_temp_dir().'/zm_obj_float_stub_'.getmypid();
@mkdir($stub_dir);
file_put_contents($stub_dir.'/Monitor.php', '<?php');
file_put_contents($stub_dir.'/database.php', <<<'STUB'
<?php
namespace {
$GLOBALS['errors'] = array();
$GLOBALS['saved'] = array();
function dbQuery($sql, $params = null) {
  preg_match('/\(([^)]*)\) VALUES/', $sql, $m);
  $GLOBALS['saved'] = array_combine(explode(', ', str_replace('`', '', $m[1])), $params);
  return true;
}
function dbInsertId() { return 1; }
}
namespace ZM {
function Debug($m) {}
function Warning($m) {}
function Info($m) {}
function Error($m) { $GLOBALS['errors'][] = $m; }
}
STUB
);
set_include_path($stub_dir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());
require_once($root.'/web/includes/Zone.php');
@unlink($stub_dir.'/Monitor.php');
@unlink($stub_dir.'/database.php');
@rmdir($stub_dir);

// The thresholds that actions/monitor.php and MonitorsController::add() save.
$zone = new ZM\Zone();
$ok = $zone->save(array('MonitorId'=>1, 'Name'=>'All',
  'MinAlarmPixels'=>0.05, 'MaxAlarmPixels'=>75,
  'MinFilterPixels'=>0.05, 'MaxFilterPixels'=>75,
  'MinBlobPixels'=>0.05));
check('the default zone saves', $ok === true);
check('and logs no error', $GLOBALS['errors'] === array(), implode("\n        ", $GLOBALS['errors']));
foreach (array('MinAlarmPixels', 'MinFilterPixels', 'MinBlobPixels') as $field) {
  check("$field reaches the database as 0.05", $GLOBALS['saved'][$field] === 0.05,
    'got: '.var_export($GLOBALS['saved'][$field], true));
}

// A type that no field can hold is still reported.
$GLOBALS['errors'] = array();
$zone->set(array('MinAlarmPixels'=>STDIN));
check('an unsupported type is still logged as an error',
  count($GLOBALS['errors']) === 1 and strpos($GLOBALS['errors'][0], 'Unknown type MinAlarmPixels') === 0,
  'got: '.var_export($GLOBALS['errors'], true));

print $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
