<?php
// The Zones view loaded the monitor named by mid or mids[] without checking that
// the user may view it, so a user denied a monitor could list its zones. It now
// leaves such a monitor out, and shows the error view when none is left.
//
// On this branch Monitor::canView() uses the user's MonitorIds only to allow a
// monitor, never to refuse one, so the view asks visibleMonitor() as well. The
// "real" cases run the view with Monitor::canView() from includes/Monitor.php
// and visibleMonitor() from includes/auth.php, not with stand-ins.
// A rendered case reports the ids left in $monitors.
// refs GHSA-q3p6-4jqx-r5x2
//
// Run as: php tests/php/test_zones_view_monitor_acl.php [root]

namespace ZM {
  // Stands in for includes/Object.php. The real Monitor class extends it.
  class ZM_Object {
    public static $monitorClass = 'ZM\FakeMon';
    public $Id;
    public function __construct($id = null) { $this->Id = $id; }
    public function Id() { return $this->Id; }
    public static function Objects_Indexed_By_Id($class, $params = null) {
      $out = array();
      foreach ($params['Id'] as $id) {
        if ($id == 5 or $id == 6) $out[(int)$id] = new self::$monitorClass((int)$id);
      }
      return $out;
    }
  }
  class FakeMon extends ZM_Object {
    public function canView() { return $this->Id == 5; }
  }
}

namespace {
  $root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';

  class ReachedRender extends Exception {}
  function validInt($v) { return is_scalar($v) ? preg_replace('/[^\-\d]/', '', $v) : ''; }
  function validCardinal($v) { return is_scalar($v) ? preg_replace('/\D/', '', $v) : ''; }
  function translate($s) { return $s; }
  function xhtmlHeaders() { throw new ReachedRender(); }
  // Monitors 5 and 6 exist. MySQL answers a query it can't parse with no rows.
  function dbFetchAll($sql, $col = false) {
    if (!preg_match('/^SELECT Id FROM Monitors(?: WHERE Id IN \(([\d,]+)\))?$/', $sql, $m)) return array();
    return isset($m[1]) ? explode(',', $m[1]) : array('5', '6');
  }

  $all = array('Username' => 'u', 'Monitors' => 'View', 'MonitorIds' => '');
  $only5 = array('Username' => 'u', 'Monitors' => 'View', 'MonitorIds' => '5');
  $none = array('Username' => 'u', 'Monitors' => 'None', 'MonitorIds' => '');
  $none5 = array('Username' => 'u', 'Monitors' => 'None', 'MonitorIds' => '5');

  // name => request, user, monitor class, expected result
  $cases = array(
    'mid5' => array(array('mid' => '5'), $all, 'fake', 'render 5'),
    'mid6' => array(array('mid' => '6'), $all, 'fake', 'error'),
    'mids56' => array(array('mids' => array('5', '6')), $all, 'fake', 'render 5'),
    'mids6' => array(array('mids' => array('6')), $all, 'fake', 'error'),
    'real_only5_mid6' => array(array('mid' => '6'), $only5, 'real', 'error'),
    'real_only5_mids6' => array(array('mids' => array('6')), $only5, 'real', 'error'),
    'real_only5_mid5' => array(array('mid' => '5'), $only5, 'real', 'render 5'),
    'real_only5_mids56' => array(array('mids' => array('5', '6')), $only5, 'real', 'render 5'),
    'real_all_mid6' => array(array('mid' => '6'), $all, 'real', 'render 6'),
    'real_none_mid5' => array(array('mid' => '5'), $none, 'real', 'error'),
    'real_none5_mid5' => array(array('mid' => '5'), $none5, 'real', 'render 5'),
    'real_none5_mid6' => array(array('mid' => '6'), $none5, 'real', 'error'),
    // No monitor named: every monitor the user may view.
    'real_only5_nomid' => array(array(), $only5, 'real', 'render 5'),
    'real_all_nomid' => array(array(), $all, 'real', 'render 5,6'),
  );

  if (isset($argv[2])) {
    $case = $cases[$argv[2]];

    // The files Monitor.php and auth.php pull in are not needed for the two
    // functions under test. Empty files earlier in the include path replace them.
    $webroot = $root.'/web';
    $stubs = array('database.php', 'Server.php', 'Object.php', 'Control.php', 'Storage.php', 'Group.php', 'session.php');
    $stubdir = sys_get_temp_dir().'/zm_zones_acl_stubs_'.getmypid();
    @mkdir($stubdir, 0700, true);
    foreach ($stubs as $stub) file_put_contents($stubdir.'/'.$stub, "<?php\n");
    set_include_path($stubdir.PATH_SEPARATOR.$webroot.'/includes'.PATH_SEPARATOR.get_include_path());
    register_shutdown_function(function() use ($stubdir, $stubs) {
      foreach ($stubs as $stub) @unlink($stubdir.'/'.$stub);
      @rmdir($stubdir);
    });

    // With auth off, auth.php sets $user from $defaultUser as it loads.
    define('ZM_OPT_USE_AUTH', false);
    $defaultUser = null;
    require_once $webroot.'/includes/auth.php';
    if ($case[2] == 'real') {
      require_once $webroot.'/includes/Monitor.php';
      ZM\ZM_Object::$monitorClass = 'ZM\Monitor';
    }

    $_REQUEST = $case[0];
    $user = $case[1];
    $view = 'zones';
    try {
      include $webroot.'/skins/classic/views/zones.php';
      echo $view;
    } catch (ReachedRender $e) {
      echo 'render '.implode(',', array_keys($monitors));
    }
    exit(0);
  }

  $failures = 0;
  foreach ($cases as $name => $case) {
    $got = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($root).' '.escapeshellarg($name).' 2>&1');
    $got = trim((string)$got);
    if ($got === $case[3]) {
      echo "ok - $name gives {$case[3]}\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).", want {$case[3]})\n";
    }
  }
  exit($failures ? 1 : 0);
}
