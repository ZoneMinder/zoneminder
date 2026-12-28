<?php
// The zone action checks that the user may edit monitor mid and that zid is a
// zone of it, then saves the form's newZone[] fields. newZone[MonitorId] or
// newZone[Id] in the form must not reach the UPDATE or INSERT: they would move
// the zone to a monitor the user cannot edit, or renumber it. The other fields
// still save.
//
// Runs the real web/includes/actions/zone.php and web/includes/functions.php's
// getFormChanges() against a stubbed Monitor and database. The action pulls its
// classes in with relative require_once calls, so the script chdirs into a
// directory of empty stub files first.
//
//   php tests/php/test_zone_save_key_columns.php [repo root]

namespace ZM {
  function Warning($s) {}
  function Error($s) {}
  function AuditAction($action, $type, $id, $details) {
    Rec::$audits[] = array($action, $type, $id);
  }

  class Rec {
    public static $queries = array();
    public static $audits = array();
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
  $dir = sys_get_temp_dir().'/zm_test_zone_key_columns_'.getmypid();
  mkdir($dir.'/includes', 0755, true);
  foreach (array('Zone', 'ZonePreset') as $f) {
    file_put_contents("$dir/includes/$f.php", "<?php\n");
  }
  chdir($dir);
  set_include_path(get_include_path().PATH_SEPARATOR.$dir);

  // getFormChanges() from the real functions.php, which cannot be included whole.
  $src = file_get_contents(__DIR__.'/../../web/includes/functions.php');
  // Only newer branches have this helper.
  if (preg_match('/^function scalar_values_differ\(.*?^}$/ms', $src, $svd)) eval($svd[0]);
  if (!preg_match('/^function getFormChanges\(.*?^}$/ms', $src, $m)) {
    echo "FAIL getFormChanges not found in functions.php\n";
    exit(1);
  }
  eval($m[0]);
  function dbEscape($s) { return "'".addslashes($s)."'"; }

  function canEdit($p, $id = null) { return true; }
  function validInt($v) { return (int)$v; }
  // Zone 5 of monitor 8 exists; anything else is not a zone of it.
  function dbFetchOne($sql, $col = null, $args = array()) {
    if ($args == array(8, 5)) return array('Id' => 5, 'Name' => 'Old', 'Type' => 'Active');
    return false;
  }
  function dbQuery($sql, $args = array()) {
    ZM\Rec::$queries[] = array($sql, $args);
    return true;
  }
  function coordsToPoints($c) { return array(); }
  function pointsToCoords($p) { return ''; }
  function getPolyArea($p) { return 10000; }
  function localRedirectUrl($referer, $default) { return $default; }
  function daemonCheck() { return false; }
  function translate($s) { return $s; }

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

  function saveZone($zid, $newZone) {
    global $action, $error_message, $redirect;
    ZM\Rec::$queries = array();
    ZM\Rec::$audits = array();
    $_REQUEST = array(
      'mid' => '8',
      'action' => 'zone',
      'zid' => (string)$zid,
      'newZone' => $newZone + array('Units' => 'Pixels'),
    );
    $action = 'zone';
    $error_message = '';
    $redirect = null;
    ob_start();
    include __DIR__.'/../../web/includes/actions/zone.php';
    ob_end_clean();
    return $error_message;
  }

  function sqlOf($i = 0) {
    return isset(ZM\Rec::$queries[$i]) ? ZM\Rec::$queries[$i][0] : '';
  }

  // Editing zone 5 of monitor 8 with another monitor's id in the form.
  saveZone(5, array('Name' => 'New', 'Type' => 'Active', 'MonitorId' => '3', 'Id' => '77'));
  check('an existing zone is updated', count(ZM\Rec::$queries), 1);
  check('the update does not set MonitorId', strpos(sqlOf(), 'MonitorId`') === false, true);
  check('the update does not set Id', strpos(sqlOf(), '`Id`') === false, true);
  check('the update is still of zone 5 of monitor 8', ZM\Rec::$queries[0][1], array(8, 5));
  check('the update still saves the other fields', strpos(sqlOf(), "`Name` = 'New'") !== false, true);

  // Column names are not case sensitive in SQL, so nor may the check be. A field
  // that is no zone setting is left out as well.
  foreach (array('monitorid', 'MONITORID', 'id', 'ID', 'NoSuchColumn') as $key) {
    saveZone(5, array('Name' => 'New', 'Type' => 'Active', $key => '3'));
    check("the update does not set $key", stripos(sqlOf(), "$key`") === false, true);
    check("the update without $key still saves Name", strpos(sqlOf(), "`Name` = 'New'") !== false, true);
    saveZone(0, array('Name' => 'New', 'Type' => 'Active', $key => '3'));
    check("the insert does not set $key", stripos(sqlOf(), "`$key`") === false, true);
  }

  // Every setting of a zone still saves.
  $settings = array('Units', 'NumCoords', 'Area', 'AlarmRGB', 'CheckMethod', 'MinPixelThreshold',
    'MaxPixelThreshold', 'MinAlarmPixels', 'MaxAlarmPixels', 'FilterX', 'FilterY', 'MinFilterPixels',
    'MaxFilterPixels', 'MinBlobPixels', 'MaxBlobPixels', 'MinBlobs', 'MaxBlobs', 'OverloadFrames', 'ExtendAlarmFrames');
  saveZone(5, array('Name' => 'New', 'Type' => 'Active') + array_fill_keys($settings, '7'));
  foreach ($settings as $field) {
    check("the update saves $field", preg_match('/[` ]'.$field.'`? = /', sqlOf()), 1);
  }

  // A new zone with another monitor's id in the form.
  saveZone(0, array('Name' => 'New', 'Type' => 'Active', 'MonitorId' => '3', 'Id' => '77'));
  check('a new zone is inserted', count(ZM\Rec::$queries), 1);
  check('the insert sets MonitorId once, from mid',
    substr_count(sqlOf(), 'MonitorId') === 1 && ZM\Rec::$queries[0][1] === array(8), true);
  check('the insert does not set Id', strpos(sqlOf(), '`Id`') === false, true);

  system('rm -rf '.escapeshellarg($dir));

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
