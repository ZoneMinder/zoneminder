<?php
// A monitor save checks that the user may edit mid (or each of mids[]), then
// saves the posted newMonitor fields. With newMonitor[Id] among them the row that
// was written was the one named there, so a user allowed to edit monitor 1 could
// overwrite monitor 2.
//
// Without mid the save creates a monitor, with newMonitor[Id] as its Id if one is
// posted. The Id of a live monitor overwrote that one, with only Create permission.
// refs GHSA-3hqq-jpvj-5m86
//
// Runs the real web/includes/actions/monitor.php and monitors.php with the real
// web/includes/Object.php under a small Monitor, up to the UPDATE.
//
// Run as: php tests/php/test_monitor_save_posted_id.php

namespace ZM {
  class Written extends \Exception {}
  function Warning($s) {}
  function Debug($s) {}
  function Error($s) {}
  function Info($s) {}
}

namespace {
  $root = __DIR__.'/../..';

  function canEdit($area, $mid = null) { return !$mid or $mid == 1 or $mid == 3; }
  function canCreate($area) { return true; }
  function validInt($v) { return is_scalar($v) ? preg_replace('/[^\-\d]/', '', $v) : ''; }
  function validCardinal($v) { return is_scalar($v) ? preg_replace('/\D/', '', $v) : ''; }
  function validHtmlStr($v) { return htmlspecialchars((string)$v); }
  function translate($s) { return $s; }
  function dbError($sql) { return ''; }
  function dbFetchOne($sql, $col = null, $params = array()) {
    $monitors = array(
      1 => array('Id' => 1, 'Name' => 'Mine', 'Deleted' => 0),
      2 => array('Id' => 2, 'Name' => 'Theirs', 'Deleted' => 0),
      3 => array('Id' => 3, 'Name' => 'Gone', 'Deleted' => 1),
    );
    $id = isset($params[0]) ? (int)$params[0] : 0;
    return isset($monitors[$id]) ? $monitors[$id] : null;
  }
  // The Id the UPDATE is for, its last value.
  function dbQuery($sql, $params = array()) {
    if (preg_match('/^UPDATE .Monitors. /', $sql)) {
      global $written;
      // Column => value, in the order the statement sets them
      preg_match_all('/`?(\w+)`?\s*=\s*\?/', $sql, $columns);
      $written = array_combine($columns[1], $params);
      throw new ZM\Written((string)end($params));
    }
    return true;
  }
  if (!defined('ZM_OPT_X10')) define('ZM_OPT_X10', false);

  // Object.php and the action require these by a relative path.
  $stubs = sys_get_temp_dir().'/zm_monitor_save_posted_id_'.getmypid();
  mkdir($stubs.'/includes', 0700, true);
  $files = array('database.php', 'includes/Monitor.php', 'includes/Zone.php');
  foreach ($files as $f) file_put_contents("$stubs/$f", "<?php\n");
  chdir($stubs);
  set_include_path($stubs.PATH_SEPARATOR.get_include_path());

  require_once $root.'/web/includes/Object.php';
  eval('namespace ZM;
    #[\AllowDynamicProperties]
    class Monitor extends ZM_Object {
      protected static $table = "Monitors";
      protected $defaults = array("Id" => null, "Name" => "", "Deleted" => 0, "Type" => "WebSite", "Function" => "None", "Capturing" => "None");
      public static function find_one($p = array(), $o = array()) { return null; }
      public function commandFieldChangesNotAllowed($new) { return array(); }
      public function Storage() { return $this; }
      public function Path() { return "/nonexistent"; }
      public function zmcControl($mode = false) {}
    }
    class Manufacturer { public static function find_one($p) { return null; } }
    class Model { public static function find_one($p) { return null; } }');

  class SaveUser implements ArrayAccess {
    public function unviewableMonitorIds() { return array(); }
    public function offsetExists($k): bool { return true; }
    #[\ReturnTypeWillChange]
    public function offsetGet($k) { return ''; }
    public function offsetSet($k, $v): void {}
    public function offsetUnset($k): void {}
  }

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) {
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
    }
  }

  // The Id of the monitor that was written, or null.
  function save($file, $request) {
    global $root, $error_message;
    $user = $GLOBALS['user'] = new SaveUser();
    $error_message = '';
    $action = 'save';
    $_REQUEST = $request;
    $_REQUEST['newMonitor'] += array('Name' => 'New name', 'ServerId' => '', 'ManufacturerId' => '', 'Manufacturer' => '',
      'ModelId' => '', 'Model' => '');
    try {
      include "$root/web/includes/actions/$file.php";
    } catch (ZM\Written $e) {
      return $e->getMessage();
    }
    return null;
  }

  check('an edit writes the monitor in mid', save('monitor', array('mid' => '1', 'newMonitor' => array())), '1');
  check('an edit is not moved by newMonitor[Id]',
    save('monitor', array('mid' => '1', 'newMonitor' => array('Id' => '2'))), '1');
  check('nor by another spelling of it',
    save('monitor', array('mid' => '1', 'newMonitor' => array('id' => '2', 'ID' => '2'))), '1');

  check('a bulk edit writes the monitor in mids[]', save('monitors', array('mids' => array('1'), 'newMonitor' => array())), '1');
  check('a bulk edit is not moved by newMonitor[Id]',
    save('monitors', array('mids' => array('1'), 'newMonitor' => array('Id' => '2'))), '1');
  check('nor by another spelling of it',
    save('monitors', array('mids' => array('1'), 'newMonitor' => array('id' => '2', 'ID' => '2'))), '1');

  check('a new monitor with the Id of a live one does not overwrite it',
    save('monitor', array('newMonitor' => array('Id' => '2'))), null);
  check('and the page says so', strpos($error_message, 'A monitor with Id 2 already exists') !== false, true);
  check('a new monitor can still take the Id of a deleted one',
    save('monitor', array('newMonitor' => array('Id' => '3'))), '3');

  check('and is then no longer deleted', !empty($written['Deleted']), false);

  $written = array();
  check('an edit of a deleted monitor is saved', save('monitor', array('mid' => '3', 'newMonitor' => array())), '3');
  check('but does not bring it back', !isset($written['Deleted']) or $written['Deleted'] == 1, true);
  $written = array();
  save('monitor', array('mid' => '3', 'newMonitor' => array('Deleted' => '0')));
  check('the undelete checkbox does', isset($written['Deleted']) ? (int)$written['Deleted'] : null, 0);

  chdir('/');
  foreach ($files as $f) unlink("$stubs/$f");
  rmdir($stubs.'/includes');
  rmdir($stubs);
  exit($failures ? 1 : 0);
}
