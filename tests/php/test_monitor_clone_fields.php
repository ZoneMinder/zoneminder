<?php
// Cloning a monitor is meant to copy the source configuration, but the clone
// form does not render every per-monitor field. Image settings are changed from
// Watch -> settings and Enabled from the console, so neither is posted and the
// insert fell back to the class defaults: the clone came out at Brightness,
// Contrast, Hue and Colour -1 and Enabled, even when the source differed.
//
// Runs the real web/includes/actions/monitor.php save action against stubbed
// Monitor, Zone and database layers.
// php tests/php/test_monitor_clone_fields.php

namespace ZM {
  function Warning($s) {}
  function Debug($s) {}
  function Error($s) {}
  function AuditAction() {}
  function redactForLog($a) { return $a; }

  class Rec {
    public static $inserted = array();
    public static $db = array();
  }

  class Storage {
    public function Path() { return sys_get_temp_dir().'/zm_test_clone_fields_storage'; }
    public function Name() { return 'Default'; }
  }

  class Monitor {
    private $f = array();
    public function __construct($id = null) {
      if ($id and isset(Rec::$db[$id])) $this->f = Rec::$db[$id];
    }
    public function __call($name, $args) {
      if (count($args)) $this->f[$name] = $args[0];
      return isset($this->f[$name]) ? $this->f[$name] : null;
    }
    public function Id($v = null) { return isset($this->f['Id']) ? $this->f['Id'] : null; }
    public function Storage() { return new Storage(); }
    public function zmcControl($m) {}
    public function zmtrackControl($m) {}
    public function sendControlCommand($m) {}
    public function commandFieldChangesNotAllowed($d) { return array(); }
    public function changes($new) { return $new; }
    public function insert($changes) {
      Rec::$inserted[] = $changes;
      $this->f = $changes + array('Id' => 99);
      return true;
    }
    public function get_last_error() { return ''; }
  }

  class Zone {
    public function save($d) { return true; }
    public function get_last_error() { return ''; }
  }
}

namespace {
  define('ZM_OPT_X10', false);
  define('ZM_OPT_CONTROL', false);

  function canEdit($p, $id = null) { return true; }
  function canCreate($p) { return true; }
  function validInt($v) { return preg_replace('/[^\-\d]/', '', $v); }
  function validCardinal($v) { return preg_replace('/\D/', '', $v); }
  function validDevicePath($v) { return $v; }
  function validHtmlStr($v) { return $v; }
  function dbFetchOne($sql, $col = null, $args = array()) {
    return (strpos($sql, 'MAX(Sequence)') !== false) ? 7 : null;
  }
  function dbFetchAll($sql, $col = null, $args = array()) { return array(); }
  function dbQuery($sql, $args = array()) { return true; }
  function dbLastError() { return ''; }
  function monitorFormUncheckedDefaults() { return array(); }

  // The action pulls its classes in with relative require_once calls.
  $dir = sys_get_temp_dir().'/zm_test_clone_fields_'.getmypid();
  mkdir($dir.'/includes', 0755, true);
  mkdir(sys_get_temp_dir().'/zm_test_clone_fields_storage', 0755, true);
  foreach (array('Monitor', 'Zone', 'Storage') as $f) {
    file_put_contents("$dir/includes/$f.php", "<?php\n");
  }
  chdir($dir);

  class FakeUser { public function unviewableMonitorIds() { return array(); } }

  function clone_save($request, $db) {
    global $error_message, $user, $action;
    \ZM\Rec::$inserted = array();
    \ZM\Rec::$db = $db;
    $_REQUEST = $request;
    $error_message = '';
    $user = new FakeUser();
    $action = 'save';
    ob_start();
    include __DIR__.'/../../web/includes/actions/monitor.php';
    ob_end_clean();
    return $error_message;
  }

  $source = array(
    'Id' => 3, 'Name' => 'Front', 'Type' => 'Ffmpeg', 'Deleted' => 0,
    'Brightness' => 40, 'Contrast' => 20, 'Hue' => 10, 'Colour' => 5, 'Enabled' => 0,
  );

  // The clone form posts the fields it renders; these five are left out.
  $form = array(
    'ManufacturerId' => '', 'Manufacturer' => '', 'ModelId' => '', 'Model' => '',
    'Name' => 'Clone of Front', 'Type' => 'Ffmpeg', 'Width' => '640', 'Height' => '480',
  );

  $err = clone_save(array('dupId' => '3', 'newMonitor' => $form), array(3 => $source));
  $inserted = \ZM\Rec::$inserted[0] ?? array();

  $want = array(
    'Brightness' => 40, 'Contrast' => 20, 'Hue' => 10, 'Colour' => 5, 'Enabled' => 0,
  );
  $ok = ($err === '');
  $notes = array();
  foreach ($want as $field => $value) {
    $got = $inserted[$field] ?? null;
    if ((string)$got !== (string)$value) {
      $ok = false;
      $notes[] = "$field=".var_export($got, true).' (want '.var_export($value, true).')';
    }
  }

  // A field the form does post still wins over the source value.
  $form['Brightness'] = 55;
  clone_save(array('dupId' => '3', 'newMonitor' => $form), array(3 => $source));
  $posted = \ZM\Rec::$inserted[0]['Brightness'] ?? null;
  if ((string)$posted !== '55') {
    $ok = false;
    $notes[] = 'posted Brightness was overwritten by the source ('.var_export($posted, true).')';
  }

  system('rm -rf '.escapeshellarg($dir).' '.escapeshellarg(sys_get_temp_dir().'/zm_test_clone_fields_storage'));

  echo $ok ? "ok - a clone keeps the source image settings and Enabled\n"
    : "FAIL - a clone lost the source fields: ".implode(', ', $notes)."\n";
  exit($ok ? 0 : 1);
}
