<?php
// Saving a zone with a blank Name stored a row whose Name was '' (or spaces).
// A blank name is a blank entry in the zone list and the API refuses one on
// create (web/api/app/Model/Zone.php), so the web action must refuse it too and
// say why. A named zone still saves.
//
// Runs the real web/includes/actions/zone.php against stubbed Monitor and
// database layers. The action pulls its classes in with relative require_once
// calls, so the script chdirs into a directory of empty stub files first.
//
//   php tests/php/test_zone_save_blank_name.php [repo root]

namespace ZM {
  function Warning($s) {}
  function Error($s) {}
  function AuditAction() {}

  class Rec {
    public static $queries = array();
    public static $existing = null;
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
  // The action's class imports are relative require_once calls.
  $dir = sys_get_temp_dir().'/zm_test_zone_blank_name_'.getmypid();
  mkdir($dir.'/includes', 0755, true);
  foreach (array('Zone', 'ZonePreset') as $f) {
    file_put_contents("$dir/includes/$f.php", "<?php\n");
  }
  chdir($dir);
  set_include_path(get_include_path().PATH_SEPARATOR.$dir);

  function canEdit($p, $id = null) { return true; }
  function validInt($v) { return (int)$v; }
  function dbFetchOne($sql, $col = null, $args = array()) { return ZM\Rec::$existing; }
  function dbQuery($sql, $args = array()) {
    ZM\Rec::$queries[] = array($sql, $args);
    return true;
  }
  // As the real helpers: "x,y x,y ..." to points and back.
  function isSelfIntersecting($p) { return false; }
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

  function writes($queries) {
    $found = array();
    foreach ($queries as $q) {
      $sql = ltrim($q[0]);
      if (stripos($sql, 'INSERT INTO Zones') === 0 or stripos($sql, 'UPDATE Zones') === 0) $found[] = $q;
    }
    return $found;
  }

  function saveZone($mid, $zid, $newZone, $existing = null) {
    global $action, $error_message, $redirect;
    ZM\Rec::$queries = array();
    ZM\Rec::$existing = $existing;
    $_REQUEST = array(
      'mid' => (string)$mid,
      'action' => 'zone',
      'zid' => (string)$zid,
      'newZone' => $newZone,
    );
    $action = 'zone';
    $error_message = '';
    $redirect = null;
    ob_start();
    include __DIR__.'/../../web/includes/actions/zone.php';
    ob_end_clean();
    return $error_message;
  }

  $zone = array('Name' => 'Test zone', 'Type' => 'Active', 'MinAlarmPixels' => '5',
    'Coords' => '10,10 50,10 50,50');

  $error = saveZone(8, 0, array('Name' => '') + $zone);
  check('a new zone with an empty Name is not saved', writes(ZM\Rec::$queries), array());
  check('it says a Name is required', strpos($error, 'Name') !== false, true);

  $error = saveZone(8, 0, array('Name' => '   ') + $zone);
  check('a new zone with a whitespace Name is not saved', writes(ZM\Rec::$queries), array());
  check('it says a Name is required for whitespace too', strpos($error, 'Name') !== false, true);

  $error = saveZone(8, 0, $zone);
  check('a named new zone is still saved', count(writes(ZM\Rec::$queries)), 1);
  check('with no error', $error, '');
  check('as an insert', stripos(ltrim(ZM\Rec::$queries[0][0]), 'INSERT INTO Zones'), 0);

  $existing = array('Id' => 5, 'MonitorId' => 8, 'Name' => 'Keep me', 'Type' => 'Active');
  $error = saveZone(8, 5, array('Name' => '') + $zone, $existing);
  check('an edit that blanks the Name is not saved', writes(ZM\Rec::$queries), array());
  check('it says a Name is required on edit', strpos($error, 'Name') !== false, true);

  system('rm -rf '.escapeshellarg($dir));

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
