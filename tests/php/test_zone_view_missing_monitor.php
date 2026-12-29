<?php
// views/zone.php with a mid that is not a monitor (a stale Zones link after its
// monitor was purged) passed the canEdit() check because the permission falls
// through to the user's global Monitors grant, then built an empty ZM\Monitor
// and rendered a new-zone editor for monitor 0: blank name, "0 / 0" aspect
// ratio and a stream for monitor 0. It shows the error view now, as it already
// does for a zid that is not a zone of the monitor.
//
// Run: php tests/php/test_zone_view_missing_monitor.php   (from the repo root)

namespace ZM {
  class Monitor {
    public static $known = array();
    private $id = null;
    public static $deletedIds = array(4, 8);
    public function __construct($id = 0) {
      $id = (int)$id;
      if (isset(self::$known[$id])) $this->id = $id;
    }
    public function Id() { return $this->id; }
    public function Deleted() { return in_array($this->id, self::$deletedIds); }
    public function ViewWidth() { return $this->id == 9 ? 0 : 640; }
    public function ViewHeight() { return $this->id == 9 ? 0 : 480; }
    public function Name() { return 'Cam'; }
  }
  class Event {
    public static function find($p = array(), $o = array()) { return array(); }
  }
}

namespace {
  $passed = 0;
  $failed = 0;
  function check($label, $got, $want) {
    global $passed, $failed;
    if ($got === $want) {
      $passed++;
      echo "  ok $label\n";
    } else {
      $failed++;
      echo "  FAIL $label\n";
      echo "       got:  ".var_export($got, true)."\n";
      echo "       want: ".var_export($want, true)."\n";
    }
  }

  function validInt($v) { return preg_replace('/[^0-9\-]/', '', $v); }
  function canEdit($a, $id = null) { return true; }
  function translate($s) { return $s; }
  function dbFetchAll($sql, $col = null, $params = array()) { return array(); }
  function dbFetchOne($sql, $col = null, $params = array()) { return false; }
  function getEnumValues($t, $c) { return array(); }

  // The view requires includes/Event.php and includes/ZonePreset.php; give it
  // stubs from a temporary include path rather than the real database layer.
  $stubDir = sys_get_temp_dir().'/zm-zone-missing-monitor-'.getmypid();
  @mkdir($stubDir.'/includes', 0700, true);
  file_put_contents($stubDir.'/includes/Event.php', "<?php\n");
  file_put_contents($stubDir.'/includes/ZonePreset.php', "<?php\nnamespace ZM;\nclass ZonePreset {\n  const BUILT_IN_PRESETS = array();\n  public static function find(\$a = array(), \$b = array()) { return array(); }\n}\n");
  set_include_path($stubDir.PATH_SEPARATOR.get_include_path());
  register_shutdown_function(function() use ($stubDir) {
    @unlink($stubDir.'/includes/Event.php');
    @unlink($stubDir.'/includes/ZonePreset.php');
    @rmdir($stubDir.'/includes');
    @rmdir($stubDir);
  });

  function xhtmlHeaders($file, $title) { $GLOBALS['headers'] = basename($file); }
  function getBodyTopHTML() {}
  function getNavBarHTML() { return ''; }
  function xhtmlFooter() {}

  function run_view($mid) {
    $_REQUEST = array('mid' => $mid, 'zid' => '0');
    $view = 'zone';
    try {
      require __DIR__.'/../../web/skins/classic/views/zone.php';
    } catch (Throwable $e) {
      // Past the guard the view needs the whole web layer; reaching it is the failure.
    }
    return $view;
  }

  ZM\Monitor::$known = array(7 => true, 8 => true);
  check('a mid that is not a monitor shows the error view', run_view('99'), 'error');
  check('an existing monitor does not show the error view', run_view('7'), 'zone');

  check('a deleted monitor shows the error view', run_view('8'), 'error');

  // A monitor on automatic resolution has no size until its camera has been seen
  // (issue #14). There is no picture to draw a zone on, and no zone script to run.
  ZM\Monitor::$known[9] = true;
  ob_start();
  $view = run_view('9');
  $html = ob_get_clean();
  check('a monitor with no size keeps the zone view', $view, 'zone');
  check('and says why there is no editor', strpos($html, 'ZoneNeedsResolution') !== false, true);
  check('and does not load the editor', array($GLOBALS['headers'] ?? '', strpos($html, '<form') !== false), array('error.php', false));

  echo "\n$passed passed, $failed failed\n";
  exit($failed ? 1 : 0);
}
