<?php
// A zone whose edges cross was accepted by the server: the action only checked
// that Coords made a polygon of at least 3 points. A request that does not run
// the page's script could therefore store geometry the editor cannot fix. The
// action now refuses it and says why, and still saves a valid polygon that has
// vertical edges.
//
// Runs the real web/includes/actions/zone.php against a stubbed Monitor and
// database, with the real intersection helpers from functions.php.
//
//   php tests/php/test_zone_save_self_intersecting.php

namespace ZM {
  function Warning($s) {}
  function Error($s) {}
  function AuditAction() {}

  class Rec {
    public static $queries = array();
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
}

namespace {
  $source = file_get_contents(__DIR__.'/../../web/includes/functions.php');
  foreach (array('linesIntersect', 'isSelfIntersecting') as $name) {
    if (!preg_match('/^(?:\/\/[^\n]*\n)*function '.$name.'\(.*?^}\n/ms', $source, $m)) {
      echo "not ok - $name not found in functions.php\n";
      exit(1);
    }
    eval($m[0]);
  }
  $debug = false;

  // The action's class imports are relative require_once calls.
  $dir = __DIR__.'/.tmp_zone_self_intersect_'.getmypid();
  mkdir($dir.'/includes', 0755, true);
  foreach (array('Zone', 'ZonePreset') as $f) {
    file_put_contents("$dir/includes/$f.php", "<?php\n");
  }
  $actionFile = __DIR__.'/../../web/includes/actions/zone.php';
  chdir($dir);
  set_include_path(get_include_path().PATH_SEPARATOR.$dir);

  function canEdit($p, $id = null) { return true; }
  function validInt($v) { return (int)$v; }
  function dbFetchOne($sql, $col = null, $args = array()) { return null; }
  function dbQuery($sql, $args = array()) {
    ZM\Rec::$queries[] = array($sql, $args);
    return true;
  }
  // As the real helpers: "x,y x,y ..." to points and back.
  function coordsToPoints($c) {
    $points = array();
    foreach (preg_split('/\s+/', trim($c)) as $pair) {
      if (preg_match('/^(\d+(?:\.\d+)?),(\d+(?:\.\d+)?)$/', $pair, $m)) $points[] = array('x' => $m[1], 'y' => $m[2]);
    }
    return $points;
  }
  function pointsToCoords($p) { return implode(' ', array_map(function($q) { return $q['x'].','.$q['y']; }, $p)); }
  function getPolyArea($p) { return 10000; }
  function localRedirectUrl($referer, $default) { return $default; }
  function daemonCheck() { return false; }
  function translate($s) { return $s; }
  function getFormChanges($old, $new, $types = false) {
    $c = array();
    foreach ($new as $k => $v) {
      if (!array_key_exists($k, $old) or (string)$old[$k] !== (string)$v) $c[$k] = "`$k` = '$v'";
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

  function insertedZones($queries) {
    $found = array();
    foreach ($queries as $q) {
      if (stripos(ltrim($q[0]), 'INSERT INTO Zones') === 0) $found[] = $q;
    }
    return $found;
  }

  function saveZone($newZone) {
    global $action, $error_message, $redirect, $actionFile;
    ZM\Rec::$queries = array();
    $_REQUEST = array(
      'mid' => '8',
      'action' => 'zone',
      'zid' => '0',
      'newZone' => $newZone,
    );
    $action = 'zone';
    $error_message = '';
    $redirect = null;
    ob_start();
    include $actionFile;
    ob_end_clean();
    return $error_message;
  }

  $zone = array('Name' => 'Test zone', 'Type' => 'Active', 'MinAlarmPixels' => '5');

  // Edges: a vertical right side (5,20)-(10,20) is not involved, the crossing
  // is between (5,10)-(5,20) and (10,20)-(0,10), at (5,15).
  $error = saveZone($zone + array('Coords' => '5,10 5,20 10,20 0,10'));
  check('an intersecting polygon is not saved', insertedZones(ZM\Rec::$queries), array());
  check('it says why', strpos($error, 'SelfIntersecting') !== false, true);
  check('it stays on the zone editor', $GLOBALS['redirect'], null);

  // A simple polygon with vertical edges that the old server check rejected.
  $error = saveZone($zone + array('Coords' => '0,0 3,5 3,1 8,6 2,5'));
  check('a valid polygon with vertical edges is saved', count(insertedZones(ZM\Rec::$queries)), 1);
  check('with no error', $error, '');

  chdir(__DIR__);
  foreach (array('Zone', 'ZonePreset') as $f) unlink("$dir/includes/$f.php");
  rmdir($dir.'/includes');
  rmdir($dir);

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
