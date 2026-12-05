<?php
// Deleting or destroying a monitor marks the row deleted and then rebuilds the
// crontab so its scheduled MonitorActions stop firing. cronRebuild() returns
// false when the crontab cannot be written, but Monitor::delete() ignored it
// and reported success, so the console audited a delete that left cron lines
// pointing at a monitor that no longer exists. destroy() dropped it too.
//
// The real Monitor.php is loaded with the database, related models and
// cronRebuild() stubbed, so the return value can be made to fail on demand.
//
// Run as: php tests/php/test_monitor_delete_cron_failure.php [originals-dir]
// The optional directory may hold copies of Monitor.php as they were before the
// fix, so the same test can be shown failing against the originals.

namespace ZM {
  class Rec {
    public static $cronResult = true;
    public static $cronCalls = 0;
    public static $errors = array();
  }
}

namespace {
  $root = __DIR__.'/../..';
  $orig = isset($argv[1]) ? rtrim($argv[1], '/') : null;
  $monitor_file = ($orig and file_exists($orig.'/Monitor.php')) ?
    $orig.'/Monitor.php' : $root.'/web/includes/Monitor.php';

  $failures = 0;
  $passes = 0;
  function check($label, $got, $want) {
    global $failures, $passes;
    if ($got === $want) {
      $passes++;
      echo "ok - $label\n";
    } else {
      $failures++;
      echo "FAIL - $label (got ".var_export($got, true).', want '.var_export($want, true).")\n";
    }
  }

  function row($overrides = array()) {
    return $overrides + array(
      'Id' => 5, 'Name' => 'Garage', 'Type' => 'WebSite',
      'Capturing' => 'Always', 'Analysing' => 'Always',
      'Controllable' => 0, 'TrackMotion' => 0, 'Deleted' => 0,
      'StorageId' => 0, 'ServerId' => 0,
    );
  }

  $stub_dir = sys_get_temp_dir().'/zm_monitor_delete_stubs_'.getmypid();
  @mkdir($stub_dir, 0700, true);

  file_put_contents($stub_dir.'/database.php', <<<'STUB'
<?php
namespace {
function dbFetchOne($sql, $col = null, $args = null) { return null; }
function dbFetchAll($sql, $col = null, $args = null) { return array(); }
function dbQuery($sql, $args = null) { return true; }
function dbInsertId() { return 1; }
function dbLastError() { return ''; }
function dbError($sql = '') { return ''; }
}
namespace ZM {
function Debug($m) {}
function Warning($m) {}
function Error($m) { \ZM\Rec::$errors[] = $m; }
function Info($m) {}
function AuditAction() {}
function scalar_values_differ($old, $new) {
  if (is_array($old) or is_array($new)) return $old != $new;
  if (is_bool($old)) $old = (int)$old;
  if (is_bool($new)) $new = (int)$new;
  return (string)($old === null ? '' : $old) !== (string)($new === null ? '' : $new);
}
}
STUB
  );

  file_put_contents($stub_dir.'/CronTab.php',
    "<?php\nfunction cronRebuild() { \\ZM\\Rec::\$cronCalls++; return \\ZM\\Rec::\$cronResult; }\n");

  foreach (array('Control', 'Group', 'Manufacturer', 'Model') as $c) {
    file_put_contents($stub_dir.'/'.$c.'.php',
      "<?php\nnamespace ZM;\nclass $c extends ZM_Object {\n".
      "  protected static \$table = '{$c}s';\n".
      "  protected \$defaults = array('Id'=>null, 'Name'=>'');\n".
      "  public static function find(\$p = array(), \$o = array()) { return array(); }\n".
      "  public static function find_one(\$p = array(), \$o = array()) { return null; }\n".
      "}\n");
  }
  file_put_contents($stub_dir.'/Server.php',
    "<?php\nnamespace ZM;\nclass Server extends ZM_Object {\n".
    "  protected static \$table = 'Servers';\n".
    "  protected \$defaults = array('Id'=>null, 'Name'=>'', 'Url'=>'');\n".
    "  public static function find_one(\$p = array(), \$o = array()) { return new Server(null); }\n".
    "  public function SendToApi(\$path) { return true; }\n".
    "}\n");
  file_put_contents($stub_dir.'/Storage.php',
    "<?php\nnamespace ZM;\nclass Storage extends ZM_Object {\n".
    "  protected static \$table = 'Storage';\n".
    "  protected \$defaults = array('Id'=>null, 'Name'=>'Default', 'Path'=>null);\n".
    "  public static function find(\$p = array(), \$o = array()) { return array(); }\n".
    "  public static function find_one(\$p = array(), \$o = array()) { return new Storage(null); }\n".
    "  public function Path(\$new = null) { return ZM_DIR_EVENTS; }\n".
    "}\n");
  file_put_contents($stub_dir.'/Zone.php',
    "<?php\nnamespace ZM;\nclass Zone extends ZM_Object {\n".
    "  protected static \$table = 'Zones';\n".
    "  protected \$defaults = array('Id'=>null, 'Name'=>'', 'MonitorId'=>null);\n".
    "  public function save(\$data = null) { return true; }\n".
    "  public function get_last_error() { return ''; }\n".
    "}\n");

  set_include_path($stub_dir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());

  define('ZM_OPT_X10', false);
  define('ZM_OPT_CONTROL', false);
  define('ZM_DIR_EVENTS', sys_get_temp_dir().'/zm_monitor_delete_events_'.getmypid());
  function deleteEvent($id) { return true; }
  function deletePath($path) { return true; }
  function daemonControl($command, $daemon = false, $args = false) { return true; }
  function daemonStatus($daemon, $args = array()) { return false; }

  require_once($monitor_file);

  function run($method, $cron_result) {
    ZM\Rec::$cronResult = $cron_result;
    ZM\Rec::$cronCalls = 0;
    ZM\Rec::$errors = array();
    $monitor = new ZM\Monitor(row());
    $result = $monitor->$method();
    return array($result, $monitor->get_last_error(), ZM\Rec::$cronCalls, ZM\Rec::$errors);
  }

  echo "delete with a writable crontab\n";
  list($result, $error, $calls) = run('delete', true);
  check('delete returns true', $result, true);
  check('delete rebuilds the crontab', $calls, 1);
  check('delete reports no error', $error, null);

  echo "\ndelete when the crontab cannot be written\n";
  list($result, $error, $calls, $errors) = run('delete', false);
  check('delete still reports the delete that happened', $result, true);
  check('delete still rebuilds the crontab once', $calls, 1);
  check('delete records why the crontab was not updated',
    strpos((string)$error, 'crontab') !== false, true);
  check('delete logs the crontab failure', count($errors) > 0, true);

  echo "\ndestroy when the crontab cannot be written\n";
  list($result, $error, $calls) = run('destroy', false);
  check('destroy reports failure instead of success', $result, false);
  check('destroy still rebuilds the crontab once', $calls, 1);
  check('destroy records why the crontab was not updated',
    strpos((string)$error, 'crontab') !== false, true);

  echo "\ndestroy with a writable crontab\n";
  list($result, $error) = run('destroy', true);
  check('destroy returns true', $result, true);
  check('destroy reports no error', $error, null);

  exec('rm -rf '.escapeshellarg($stub_dir));

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
