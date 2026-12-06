<?php
// includes/actions/settings.php saved a remote camera's brightness, contrast,
// hue and colour by running the local zmu against a monitor assigned to another
// server. Only the recording server has the camera, so that failed (or changed
// the wrong thing) and the local zmu error was stored as if it were a reading.
// The action now leaves the settings to that server, as the daemon API does.
//
// Includes the real settings action with the web helpers stubbed, and records
// the zmu command and the SQL it would run.
//
// Run as: php tests/php/test_settings_action_other_server.php [settings.php]
// The optional argument points at the action to load (used to show this test
// fails against the original).

namespace ZM {
  function Warning($s) { $GLOBALS['warnings'][] = $s; }
}

namespace {
  $stubdir = sys_get_temp_dir().'/zm_settings_other_server_stubs_'.getmypid();
  @mkdir($stubdir.'/includes', 0700, true);
  file_put_contents($stubdir.'/includes/Monitor.php', <<<'STUB'
<?php
namespace ZM {
class Monitor {
  public function __construct($id = null) {}
  public function ServerId() { return $GLOBALS['monitor_server_id']; }
}
}
STUB
);
  set_include_path($stubdir.PATH_SEPARATOR.get_include_path());

  define('ZM_SERVER_ID', 1);

  function canView($area, $mid = false) { return true; }
  function canEdit($area, $mid = false) { return true; }
  function validInt($v) { return (int)$v; }
  function getZmuCommand($args) {
    $GLOBALS['zmu_args'] = $args;
    return 'printf %s '.escapeshellarg('11 22 33 44');
  }
  function dbQuery($sql, $params = array()) { $GLOBALS['queries'][] = array(trim($sql), $params); return true; }

  $file = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web/includes/actions/settings.php';

  $failures = 0;
  $passes = 0;
  function check($name, $got, $want) {
    global $failures, $passes;
    if ($got === $want) {
      $passes++;
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).', want '.var_export($want, true).")\n";
    }
  }
  function check_contains($name, $haystack, $needle) {
    global $failures, $passes;
    if (is_string($haystack) and strpos($haystack, $needle) !== false) {
      $passes++;
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($haystack, true).', want a string containing '.var_export($needle, true).")\n";
    }
  }

  function run_action($server_id) {
    global $file;
    $GLOBALS['monitor_server_id'] = $server_id;
    $GLOBALS['zmu_args'] = null;
    $GLOBALS['queries'] = array();
    $GLOBALS['warnings'] = array();
    $GLOBALS['redirect'] = null;
    $_REQUEST = array('mid' => '1', 'newBrightness' => '11', 'newContrast' => '22',
                      'newHue' => '33', 'newColour' => '44');
    $action = 'settings';
    include $file;
  }

  run_action(1);
  check('local monitor runs zmu', is_string($GLOBALS['zmu_args']), true);
  check('local monitor stores what zmu reported', count($GLOBALS['queries']), 1);
  check('local monitor redirects to watch', $GLOBALS['redirect'], '?view=watch&mid=1');
  check('local monitor logs no warning', $GLOBALS['warnings'], array());

  run_action(2);
  check('other server monitor does not run zmu', $GLOBALS['zmu_args'], null);
  check('other server monitor stores nothing', $GLOBALS['queries'], array());
  check('other server monitor redirects to watch', $GLOBALS['redirect'], '?view=watch&mid=1');
  check('other server monitor logs a warning', count($GLOBALS['warnings']), 1);
  check_contains('the warning names the recording server', $GLOBALS['warnings'][0] ?? null, 'server 2');

  @unlink($stubdir.'/includes/Monitor.php');
  @rmdir($stubdir.'/includes');
  @rmdir($stubdir);

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
