<?php
// The zone save read each threshold with floatval() and the frame counts with
// intval(); both give 1 for a list, so zone[MinAlarmPixels][]=x saved the zone
// with a threshold of 1 instead of refusing the request. Saving a preset with a
// list for its name threw a TypeError, and with a list for a threshold stored
// 0.00. A list is refused and nothing is saved; text, an empty string, "0" and a
// field that was not sent behave as before.
//
// Runs the real web/includes/actions/zone.php from a repo root given as argv[1]
// (default __DIR__.'/../..') against a stubbed Monitor and database, so it can be
// pointed at a copy of the original file. The action pulls its classes in with
// relative require_once calls, so the script chdirs into a directory of empty
// stub files first.
//
//   php tests/php/test_zone_save_nested_values.php [repo root]

namespace ZM {
  function Warning($s) {}
  function Error($s) {}
  function AuditAction() {}

  class Rec {
    public static $queries = array();
    public static $saved = null;
  }

  class Monitor {
    private $id;
    public function __construct($id = null) { $this->id = $id; }
    public function Id() { return $this->id; }
    public function Deleted() { return false; }
    public function Type() { return 'Ffmpeg'; }
    public function ViewWidth() { return 640; }
    public function ViewHeight() { return 480; }
    public function Controllable() { return false; }
    public function zmcControl($m) {}
    public function sendControlCommand($m) {}
  }

  class ZonePreset {
    public static function getConfigurableFields() { return array('MinAlarmPixels', 'OverloadFrames'); }
    public static function isBuiltInName($n) { return false; }
    public static function find_one($p) { return null; }
    public function save($d) { Rec::$saved = $d; return true; }
    public function Id() { return 8; }
    public function toArray() { return array(); }
  }
}

namespace {
  $root = $argv[1] ?? __DIR__.'/../..';

  $dir = sys_get_temp_dir().'/zm_test_zone_nested_'.getmypid();
  mkdir($dir.'/includes', 0755, true);
  foreach (array('Zone', 'ZonePreset') as $f) {
    file_put_contents("$dir/includes/$f.php", "<?php\n");
  }
  chdir($dir);
  set_include_path(get_include_path().PATH_SEPARATOR.$dir);

  class AjaxStop extends Exception {}

  // The monitors the user may edit; any other mid is refused by the action's first check.
  $editable = array('8');
  function canEdit($p, $id = null) { global $editable; return in_array((string)$id, $editable, true); }
  function validInt($v) { return is_scalar($v) ? (int)$v : ''; }
  // Zone 5 is a zone of monitor 8; any other zid is not.
  function dbFetchOne($sql, $col = null, $args = array()) {
    return $args == array(8, 5) ? array('Id' => 5, 'Name' => 'Old', 'Type' => 'Active') : false;
  }
  function dbQuery($sql, $args = array()) { ZM\Rec::$queries[] = array($sql, $args); return true; }
  function coordsToPoints($c) {
    $points = array();
    foreach (preg_split('/\s+/', trim($c)) as $pair) {
      if (preg_match('/^(\d+(?:\.\d+)?),(\d+(?:\.\d+)?)$/', $pair, $m)) $points[] = array('x' => $m[1], 'y' => $m[2]);
    }
    return $points;
  }
  function pointsToCoords($p) { return implode(' ', array_map(function($q) { return $q['x'].','.$q['y']; }, $p)); }
  function getPolyArea($p) { return 10000; }
  function isSelfIntersecting($p) { return false; }
  function localRedirectUrl($referer, $default) { return $default; }
  function daemonCheck() { return false; }
  function translate($s) { return $s; }
  function ajaxError($m) { throw new AjaxStop('error:'.$m); }
  function ajaxResponse($d) { throw new AjaxStop('response'); }
  // As the real getFormChanges(): integer fields go through intval(), the rest through trim().
  function getFormChanges($old, $new, $types = false, $columns = false) {
    $c = array();
    foreach ($new as $k => $v) {
      if ($columns and !isset($columns[$k])) continue;
      if (isset($types[$k]) and $types[$k] == 'integer') {
        $c[$k] = "$k = ".intval($v);
      } else if (!array_key_exists($k, $old) or (string)$old[$k] !== (string)$v) {
        $c[$k] = "`$k` = '".trim($v)."'";
      }
    }
    return $c;
  }

  $passes = 0;
  $failures = 0;
  function check($name, $actual, $expected) {
    global $passes, $failures;
    if ($actual === $expected) {
      $passes++;
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name: expected ".var_export($expected, true).', got '.var_export($actual, true)."\n";
    }
  }

  // Returns array(outcome, the INSERT's SET list or null).
  function saveZone($newZone, $zid = '0', $mid = '8') {
    global $action, $error_message, $redirect, $root;
    ZM\Rec::$queries = array();
    $_REQUEST = array('mid' => $mid, 'action' => 'zone', 'zid' => $zid, 'newZone' => $newZone);
    $action = 'zone';
    $error_message = '';
    $redirect = null;
    $outcome = 'saved';
    ob_start();
    try {
      include $root.'/web/includes/actions/zone.php';
    } catch (Throwable $e) {
      $outcome = 'threw '.get_class($e);
    }
    ob_end_clean();
    $insert = null;
    foreach (ZM\Rec::$queries as $q) {
      if (stripos(ltrim($q[0]), 'INSERT INTO Zones') === 0 or stripos(ltrim($q[0]), 'UPDATE Zones') === 0) $insert = $q[0];
    }
    if ($outcome == 'saved' and $insert === null) $outcome = $error_message === '' ? 'nothing' : 'refused';
    return array($outcome, $insert);
  }

  $base = array('Name' => 'Door', 'Type' => 'Active', 'Coords' => '10,10 50,10 50,50');

  echo "zone values\n";
  list($o, $sql) = saveZone($base + array('MinAlarmPixels' => '5', 'MaxAlarmPixels' => '', 'MinBlobPixels' => '0', 'OverloadFrames' => '3'));
  check('text, empty and "0" are saved', $o, 'saved');
  check('threshold 5 is kept', strpos($sql, "`MinAlarmPixels` = '5'") !== false, true);
  check('"0" is kept', strpos($sql, "`MinBlobPixels` = '0'") !== false, true);
  check('frames 3 is kept', strpos($sql, 'OverloadFrames = 3') !== false, true);
  list($o, $sql) = saveZone($base);
  check('a zone with no thresholds sent is saved', $o, 'saved');
  list($o, $sql) = saveZone($base + array('Points' => array(array('x' => 1, 'y' => 2))));
  check('a Points list is still dropped and the zone saved', array($o, strpos($sql, 'Points') === false), array('saved', true));

  echo "a list is refused\n";
  foreach (array('MinAlarmPixels', 'MaxAlarmPixels', 'MinFilterPixels', 'MinBlobPixels', 'OverloadFrames', 'ExtendAlarmFrames', 'Name') as $field) {
    check("a list for $field saves nothing", saveZone(array_merge($base, array($field => array('7')))), array('refused', null));
  }
  check('a nested list saves nothing', saveZone($base + array('MinAlarmPixels' => array(array('7')))), array('refused', null));
  check('a newZone that is not an array saves nothing', saveZone('x'), array('refused', null));

  function savePreset($name, $newZone, $mid = '8') {
    global $action, $root, $error_message;
    ZM\Rec::$saved = null;
    $_REQUEST = array('mid' => $mid, 'action' => 'save_preset', 'presetName' => $name, 'newZone' => $newZone);
    $action = 'save_preset';
    $error_message = '';
    $outcome = 'fell through';
    try {
      include $root.'/web/includes/actions/zone.php';
    } catch (AjaxStop $e) {
      $outcome = $e->getMessage();
    } catch (Throwable $e) {
      $outcome = 'threw '.get_class($e);
    }
    return array($outcome, ZM\Rec::$saved === null ? null : array(ZM\Rec::$saved['Name'], ZM\Rec::$saved['MinAlarmPixels']));
  }

  echo "presets\n";
  check('a preset with text is saved', savePreset('mine', array('MinAlarmPixels' => '0,5')), array('response', array('mine', '0.50')));
  check('a preset threshold of "0" is saved', savePreset('mine', array('MinAlarmPixels' => '0')), array('response', array('mine', '0.00')));
  check('a list for a preset threshold is refused', savePreset('mine', array('MinAlarmPixels' => array('7'))),
    array('error:A preset field holds a list instead of a single value', null));
  check('a list for the preset name is refused', savePreset(array('x'), array('MinAlarmPixels' => '5')),
    array('error:ZoneInvalidPresetName', null));
  check('an empty preset name is refused', savePreset('', array('MinAlarmPixels' => '5')),
    array('error:ZoneInvalidPresetName', null));

  // The permission checks of the action come first and are not changed by the list check: a user who
  // may not edit the monitor, a zid that is not a zone of it, and the form's MonitorId and Id.
  echo "permission checks\n";
  $withList = $base + array('MinAlarmPixels' => array('7'));
  check('a user who may not edit the monitor: a list changes nothing, says nothing',
    array(saveZone($withList, '0', '9'), $error_message, count(ZM\Rec::$queries)), array(array('nothing', null), '', 0));
  check('a user who may not edit the monitor: a good save changes nothing, says nothing',
    array(saveZone($base, '0', '9'), $error_message, count(ZM\Rec::$queries)), array(array('nothing', null), '', 0));
  check('a user who may not edit the monitor: a preset with a list is not refused, nothing saved',
    savePreset('mine', array('MinAlarmPixels' => array('7')), '9'), array('fell through', null));
  check('a zid that is not a zone of the monitor is "Zone not found", not a list message, with a list',
    array(saveZone($withList, '6'), $error_message, count(ZM\Rec::$queries)), array(array('refused', null), 'Zone not found.<br/>', 0));
  check('a zid that is not a zone of the monitor, with a good form, says the same',
    array(saveZone($base, '6'), $error_message), array(array('refused', null), 'Zone not found.<br/>'));
  $r = saveZone($base + array('MonitorId' => '3', 'Id' => '77'), '5');
  check('an update of zone 5 drops the form\'s MonitorId and Id and saves the rest',
    array($r[0], strpos($r[1], 'MonitorId`') === false, strpos($r[1], '`Id`') === false, strpos($r[1], "`Name` = 'Door'") !== false, ZM\Rec::$queries[0][1]),
    array('saved', true, true, true, array(8, 5)));
  $r = saveZone($base + array('MonitorId' => '3', 'Id' => '77'));
  check('an insert drops the form\'s MonitorId and Id, MonitorId comes from mid only',
    array($r[0], substr_count($r[1], 'MonitorId'), strpos($r[1], '`Id`') === false, ZM\Rec::$queries[0][1]), array('saved', 1, true, array(8)));
  check('a list for MonitorId is refused, nothing saved', saveZone($base + array('MonitorId' => array('3')), '5'), array('refused', null));

  system('rm -rf '.escapeshellarg($dir));

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
