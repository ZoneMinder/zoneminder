<?php
// Object::save() writes every column of the object it holds. On Auto, zmc changes
// Monitors.Width and Height while a page or a bulk edit holds a loaded monitor, so
// the save put the old size back. refs #14
//
// Run as: php tests/php/test_monitor_auto_size_save.php

error_reporting(E_ALL & ~E_DEPRECATED);
$root = __DIR__.'/../..';
$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) { echo "ok - $name\n"; return; }
  $failures++;
  echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
}

// Stubs for the database and the related models, as in test_monitor_model.php.
$stub_dir = sys_get_temp_dir().'/zm_monitor_auto_size_'.getmypid();
@mkdir($stub_dir);
file_put_contents($stub_dir.'/database.php', <<<'STUB'
<?php
namespace {
$GLOBALS['queries'] = array();
function dbQuery($sql, $params = null) { $GLOBALS['queries'][] = array($sql, $params); return true; }
function dbLastError() { return ''; }
function dbError($sql) { return ''; }
function dbInsertId() { return 1; }
function dbFetchAll($sql, $col = null, $params = null) { return array(); }
function dbFetchOne($sql, $col = null, $params = null) { return null; }
function extract_auth_values_from_url($url) { return array(); }
}
namespace ZM { function Debug($m) {} function Warning($m) {} function Error($m) {} function Info($m) {} }
STUB
);
$models = array('Control', 'Group', 'Manufacturer', 'Model', 'Zone', 'Server', 'Storage');
foreach ($models as $c) {
  file_put_contents("$stub_dir/$c.php", "<?php namespace ZM; class $c extends ZM_Object { protected static \$table='{$c}s'; protected \$defaults=array('Id'=>null,'Name'=>''); public static function find_one(\$p=array(),\$o=array()) { return null; } public static function find(\$p=array(),\$o=array()) { return array(); } }");
}
set_include_path($stub_dir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());
require_once($root.'/web/includes/Object.php');
require_once($root.'/web/includes/Monitor.php');

// column => value written by saving a monitor with these changes
function written($row, $changes) {
  $monitor = new ZM\Monitor($row + array('Name'=>'Test', 'Width'=>640, 'Height'=>480));
  $GLOBALS['queries'] = array();
  $monitor->save($changes);
  foreach ($GLOBALS['queries'] as $query) {
    if (!preg_match('/^(UPDATE|INSERT INTO) `Monitors`/', $query[0])) continue;
    $fields = ($query[0][0] == 'U') ? preg_replace('/ WHERE .*/s', '', $query[0]) : preg_replace('/ VALUES.*/s', '', $query[0]);
    preg_match_all('/`(\w+)`/', $fields, $names);
    array_shift($names[1]); // the table
    $values = array_values($query[1]);
    $all = array();
    foreach ($names[1] as $i => $name) $all[$name] = $values[$i] ?? null;
    return $all;
  }
  return null;
}
function size($written) {
  return $written === null ? 'nothing saved' : array($written['Width'] ?? null, $written['Height'] ?? null);
}

$auto = array('Id'=>5, 'Type'=>'Ffmpeg', 'AutoResolution'=>1);
$manual = array('AutoResolution'=>0) + $auto;

$saved = written($auto, array('Name'=>'Renamed'));
check('a change to an Auto monitor is saved', $saved['Name'] ?? null, 'Renamed');
check('without its size', size($saved), array(null, null));
check('nor a size sent along with it', size(written($auto, array('Width'=>1280, 'Height'=>720))), array(null, null));
check('a manual size is saved', size(written($manual, array('Width'=>1280, 'Height'=>720))), array(1280, 720));
check('turning Auto off saves the size', size(written($auto, array('AutoResolution'=>0, 'Width'=>1280, 'Height'=>720))), array(1280, 720));
check('another source type keeps a manual size whatever the flag says',
  size(written(array('Type'=>'Local') + $auto, array('Width'=>1280, 'Height'=>720))), array(1280, 720));

$new = $auto;
unset($new['Id']);
check('a new Auto monitor is inserted with its size', size(written($new, array('Name'=>'New'))), array(640, 480));

foreach ($models as $c) unlink("$stub_dir/$c.php");
unlink($stub_dir.'/database.php');
rmdir($stub_dir);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
