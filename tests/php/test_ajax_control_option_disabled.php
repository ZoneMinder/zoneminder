<?php
// With ZM_OPT_CONTROL off the Watch and Montage PTZ panels are hidden, but a
// direct ?view=request&request=control request still built a command and sent
// it to zmcontrol. The AJAX entry point has to refuse control requests when
// control support is disabled.
//
// Run as: php tests/php/test_ajax_control_option_disabled.php [repo root]

namespace ZM {
  function Warning($m) {}
  class Monitor {
    function __construct($id) {}
    function sendControlCommand($command) {
      $GLOBALS['control_sent'] = true;
      return true;
    }
    function sendControlCommandWithResponse($command) {
      $GLOBALS['control_sent'] = true;
      return null;
    }
  }
}

namespace {
  class StopRequest extends Exception {}

  $root = $argv[1] ?? dirname(__DIR__, 2);

  define('ZM_OPT_CONTROL', false);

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

  function canView($area, $id = null) { return true; }
  function validCardinal($v) { return $v; }
  function remoteControlUrl($monitor, $request) { return false; }
  function buildControlCommand($monitor) { return '--command=moveRelUp'; }
  function ajaxError($message) {
    $GLOBALS['ajax_error_message'] = $message;
    throw new StopRequest($message);
  }
  function ajaxResponse($data = array()) { throw new StopRequest('ok'); }

  // ajax/control.php requires these by include_path; give it empty ones.
  $stub = sys_get_temp_dir().'/zm_ajax_control_opt_'.getmypid();
  @mkdir($stub.'/includes', 0700, true);
  file_put_contents($stub.'/includes/control_functions.php', "<?php\n");
  file_put_contents($stub.'/includes/Monitor.php', "<?php\n");
  set_include_path($stub.PATH_SEPARATOR.get_include_path());

  $GLOBALS['control_sent'] = false;
  $GLOBALS['ajax_error_message'] = null;
  $_REQUEST = array('id' => '1', 'control' => 'moveRelUp');

  try {
    include $root.'/web/ajax/control.php';
  } catch (StopRequest $e) {
  }

  check('a control request is refused with control off', is_string($GLOBALS['ajax_error_message']) && $GLOBALS['ajax_error_message'] !== '', true);
  check('a refused control request sends no command', $GLOBALS['control_sent'], false);

  @unlink($stub.'/includes/control_functions.php');
  @unlink($stub.'/includes/Monitor.php');
  @rmdir($stub.'/includes');
  @rmdir($stub);

  echo "\n".($failures ? "FAILURES: $failures\n" : "All passed\n");
  exit($failures ? 1 : 0);
}
