<?php
// Saving a monitor writes its X10 settings from the form's newX10Monitor[]
// fields. Only the three fields the form has may reach the query: MonitorId, in
// any case, would move the row to a monitor the user cannot edit.
// refs GHSA-37cx-7qh8-f4g4
//
// Takes the X10 part of web/includes/actions/monitor.php and getFormChanges()
// from web/includes/functions.php into a file of their own, with the database
// stubbed.
//
// Run as: php tests/php/test_x10_save_key_columns.php

namespace ZM { function Warning($s) {} function Error($s) {} }

namespace {
$root = __DIR__.'/../..';
$functions = file_get_contents("$root/web/includes/functions.php");
$part = "<?php\n";
foreach (array('scalar_values_differ', 'getFormChanges') as $f) {
  if (preg_match('/^function '.$f.'\(.*?^}$/ms', $functions, $m)) $part .= $m[0]."\n";
}
if (!preg_match('/^  if \( ZM_OPT_X10 \) \{.*?^  \} # end if ZM_OPT_X10$/ms', file_get_contents("$root/web/includes/actions/monitor.php"), $m)) {
  echo "FAIL - the X10 part of monitor.php was not found\n";
  exit(1);
}
$part .= 'function saveX10($mid, $x10Monitor, $user) { $restart = false; $error_message = ""; '.$m[0]."\n}\n";
$file = tempnam(sys_get_temp_dir(), 'zm_x10_');
file_put_contents($file, $part);
define('ZM_OPT_X10', 1);
function dbEscape($s) { return "'".addslashes($s)."'"; }
function dbLastError() { return ''; }
function dbQuery($sql, $args = array()) { $GLOBALS['sql'] = $sql; return true; }
class NoLimits extends ArrayObject { public function unviewableMonitorIds() { return array(); } }
include $file;
unlink($file);

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n (got ".var_export($got, true).")\n"; }
}
function save($stored, $posted) {
  $GLOBALS['sql'] = '';
  $_REQUEST = array('newX10Monitor' => $posted);
  saveX10(8, $stored, new NoLimits(array('MonitorIds' => '')));
  return $GLOBALS['sql'];
}
$stored = array('MonitorId' => 8, 'Activation' => 'a', 'AlarmInput' => 'b', 'AlarmOutput' => 'c');
check('the form fields are saved', save($stored, array('Activation' => 'x', 'AlarmInput' => 'y', 'AlarmOutput' => 'z')),
  "UPDATE TriggersX10 SET `Activation` = 'x', `AlarmInput` = 'y', `AlarmOutput` = 'z' WHERE MonitorId=?");
foreach (array('MonitorId', 'monitorid', 'MONITORID') as $key) {
  check("$key is not updated", save($stored, array('Activation' => 'x', $key => '3')),
    "UPDATE TriggersX10 SET `Activation` = 'x' WHERE MonitorId=?");
  check("$key alone saves nothing", save($stored, array($key => '3')), '');
  check("$key is not inserted", save(array(), array('Activation' => 'x', $key => '3')),
    "INSERT INTO TriggersX10 SET MonitorId = ?, `Activation` = 'x'");
}
exit($failures ? 1 : 0);
}
