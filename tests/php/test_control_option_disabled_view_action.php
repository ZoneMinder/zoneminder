<?php
// With ZM_OPT_CONTROL off, the ajax control request and the API refuse control
// (#8790), but the control page (?view=control) still rendered its PTZ controls,
// and its form action (action=control) still built a command and sent it to
// zmcontrol. Both must refuse while control is disabled.
//
// Run as: php tests/php/test_control_option_disabled_view_action.php [repo root]

namespace ZM {
  function Warning($s) {}
  class Monitor {
    static $sent = array();
    function __construct($id) {}
    function sendControlCommand($c) { self::$sent[] = $c; return true; }
  }
}

namespace {
  define('ZM_OPT_CONTROL', false);
  $root = $argv[1] ?? dirname(__DIR__, 2);

  function canView($a, $id = null) { return true; }
  function validInt($v) { return (int)$v; }
  function buildControlCommand($m) { return '--command=presetSet'; }
  function localRedirectUrl($referer, $default) { return $default; }

  // Both files require these by include_path; give them empty ones.
  $stub = sys_get_temp_dir().'/zm_ctl_optoff_'.getmypid();
  @mkdir($stub.'/includes', 0700, true);
  file_put_contents($stub.'/includes/control_functions.php', "<?php\n");
  file_put_contents($stub.'/includes/Monitor.php', "<?php\n");
  set_include_path($stub.PATH_SEPARATOR.get_include_path());

  $failures = 0;
  function check($n, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $n\n";
    else { $failures++; echo "FAIL - $n (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  // The action: a preset save posted to action=control
  $action = 'control';
  $error_message = '';
  $redirect = null;
  $_REQUEST = array('mid' => '1', 'control' => 'presetSet');
  include $root.'/web/includes/actions/control.php';
  check('the control action sends no command with control off', ZM\Monitor::$sent, array());
  check('and does not redirect as if it worked', $redirect, null);

  // The view: it must switch to the error view before building the page
  $view = 'control';
  $_REQUEST = array('view' => 'control', 'mid' => '1');
  set_error_handler(function($no, $str) { throw new ErrorException($str); });
  try {
    (function() use ($root) {
      global $view;
      include $root.'/web/skins/classic/views/control.php';
    })();
  } catch (Throwable $e) {
    // On master the view goes on to query the monitors, which is not stubbed here
  }
  restore_error_handler();
  check('the control view shows the error page with control off', $view, 'error');

  @unlink($stub.'/includes/control_functions.php');
  @unlink($stub.'/includes/Monitor.php');
  @rmdir($stub.'/includes');
  @rmdir($stub);
  exit($failures ? 1 : 0);
}
