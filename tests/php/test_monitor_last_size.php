<?php
// Monitors.Width and Height hold what the user typed, and 0 means automatic. zmc then
// writes the size it captures at to LastWidth and LastHeight, and the web lays the
// picture out by that. Object::save() writes every column of the object it holds, so a
// page or a bulk edit that was loaded earlier must leave those two out. refs #14
//
// Run as: php tests/php/test_monitor_last_size.php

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
$stub_dir = sys_get_temp_dir().'/zm_monitor_last_size_'.getmypid();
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

function monitor($width, $height, $last_width, $last_height, $more = array()) {
  return new ZM\Monitor($more + array('Id'=>5, 'Name'=>'Test', 'Type'=>'Ffmpeg', 'Orientation'=>'ROTATE_0',
    'Width'=>$width, 'Height'=>$height, 'LastWidth'=>$last_width, 'LastHeight'=>$last_height));
}
function sizes($m) {
  return array($m->CaptureWidth().'x'.$m->CaptureHeight(), $m->ViewWidth().'x'.$m->ViewHeight());
}

check('a typed size is used', sizes(monitor(640, 480, 0, 0)), array('640x480', '640x480'));
check('whatever the camera sends', sizes(monitor(640, 480, 1920, 1080)), array('640x480', '640x480'));
check('without one it is the last size seen', sizes(monitor(0, 0, 1920, 1080)), array('1920x1080', '1920x1080'));
check('also when only half a size was typed', sizes(monitor(640, 0, 1920, 1080)), array('1920x1080', '1920x1080'));
$rotated = array('Orientation'=>'ROTATE_90');
check('the view is rotated', sizes(monitor(640, 480, 0, 0, $rotated)), array('640x480', '480x640'));
check('from the last size too', sizes(monitor(0, 0, 1920, 1080, $rotated)), array('1920x1080', '1080x1920'));
check('a camera that was never seen has no size', sizes(monitor(0, 0, 0, 0)), array('0x0', '0x0'));
check('nor has a monitor with nothing filled in', sizes(new ZM\Monitor()), array('0x0', '0x0'));
$auto = monitor(0, 0, 1920, 1080);
check('the setting itself still reads 0', array($auto->Width(), $auto->Height()), array(0, 0));

// The columns written by saving a monitor with these changes
function written($monitor, $changes) {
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
  return array();
}
function last($written) {
  return array_key_exists('LastWidth', $written) || array_key_exists('LastHeight', $written);
}

$saved = written(monitor(0, 0, 1920, 1080), array('Name'=>'Renamed'));
check('a change is saved', $saved['Name'] ?? null, 'Renamed');
check('without the last size', last($saved), false);
check('and Width stays automatic', $saved['Width'] ?? null, 0);
$saved = written(monitor(0, 0, 1920, 1080), array('Width'=>640, 'Height'=>480, 'LastWidth'=>1, 'LastHeight'=>1));
check('a typed size is saved', array($saved['Width'] ?? null, $saved['Height'] ?? null), array(640, 480));
check('a last size sent along with it is not', last($saved), false);
$saved = written(new ZM\Monitor(), array('Name'=>'New', 'Type'=>'Ffmpeg', 'Width'=>0, 'Height'=>0));
check('a new monitor is inserted as automatic', $saved['Width'] ?? null, 0);
check('and leaves the last size to zmc', last($saved), false);

foreach ($models as $c) unlink("$stub_dir/$c.php");
unlink($stub_dir.'/database.php');
rmdir($stub_dir);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
