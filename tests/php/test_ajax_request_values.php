<?php
// web/ajax/console.php read $_REQUEST['action'] without a check, web/ajax/device.php
// passed $_REQUEST['key'] to setDeviceStatusX10() unchecked, and web/ajax/stream.php
// packed x, y and scale without checking they were numeric. Each is exercised here.
//
// Run as: php tests/php/test_ajax_request_values.php [repo_root]

namespace ZM {
  function Warning($m) {}
  function Debug($m) {}
}

namespace {
  class StopRequest extends Exception {}

  $root = $argv[1] ?? __DIR__.'/../..';

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) {
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name\n  got:  ".var_export($got, true)."\n  want: ".var_export($want, true)."\n";
    }
  }

  // Warnings must not be raised: turn them into failures.
  $php_warnings = array();
  set_error_handler(function($no, $str) use (&$php_warnings) {
    $php_warnings[] = $str;
    return true;
  });

  class TestUser {
    function Username() { return 'test'; }
  }
  $user = new TestUser();

  function canEdit($area) { return true; }
  function validStr($v) { return is_null($v) ? '' : strip_tags($v); }
  function validHtmlStr($v) { return htmlspecialchars($v); }
  function setDeviceStatusX10($key, $status) {
    $GLOBALS['x10_calls']++;
    return $GLOBALS['x10_status'];
  }
  function dbQuery($sql, $params = array()) {}
  function ajaxResponse($data = array()) { throw new StopRequest('ok'); }
  function ajaxError($m, $status = 0, $reason = '') { throw new StopRequest($m); }

  // ---- web/ajax/console.php: no action must reach the final ajaxError ----

  $php_warnings = array();
  $_REQUEST = array();
  $msg = null;
  try {
    include $root.'/web/ajax/console.php';
  } catch (StopRequest $e) {
    $msg = $e->getMessage();
  }
  check('console.php with no action reaches the final ajaxError',
    !is_null($msg) && strpos($msg, 'Unrecognised action') === 0, true);
  check('console.php with no action raises no PHP warning', count($php_warnings), 0);

  // ---- web/ajax/device.php: command without a key ----

  $GLOBALS['x10_status'] = 'on';
  $GLOBALS['x10_calls'] = 0;
  $_REQUEST = array('action' => 'device', 'command' => 'On');
  $msg = null;
  try {
    include $root.'/web/ajax/device.php';
  } catch (StopRequest $e) {
    $msg = $e->getMessage();
  }
  check("device.php with command and no key gives 'No device key supplied'", $msg, 'No device key supplied');
  check('device.php with no key never calls setDeviceStatusX10', $GLOBALS['x10_calls'], 0);

  // ---- web/ajax/device.php: command with a key still works ----

  $GLOBALS['x10_calls'] = 0;
  $_REQUEST = array('action' => 'device', 'command' => 'On', 'key' => 'A1');
  $msg = null;
  try {
    include $root.'/web/ajax/device.php';
  } catch (StopRequest $e) {
    $msg = $e->getMessage();
  }
  check("device.php with key 'A1' calls setDeviceStatusX10", $GLOBALS['x10_calls'], 1);
  check("device.php with key 'A1' reaches ajaxResponse", $msg, 'ok');

  // ---- web/ajax/stream.php: CMD_ZOOMIN validation ----

  $source = file_get_contents($root.'/web/ajax/stream.php');
  $start = strpos($source, "switch (\$_REQUEST['command']) {");
  $end = strpos($source, '$remSockFile =');
  $switch = substr($source, $start, $end - $start);

  define('HTTP_STATUS_OK', 200);
  define('STREAM_ERR_INVALID', 'invalid');
  define('MSG_CMD', 1);
  define('CMD_VARPLAY', 15);
  define('CMD_ZOOMIN', 8);
  define('CMD_PAN', 10);
  define('CMD_SCALE', 11);
  define('CMD_SEEK', 14);
  define('CMD_MAXFPS', 18);
  define('CMD_SET_EVENT', 22);
  define('ZM_OPT_USE_AUTH', 0);

  function runSwitch($switch, $request) {
    $_REQUEST = $request;
    try {
      eval($switch);
      return bin2hex($msg);
    } catch (StopRequest $e) {
      return $e->getMessage();
    } catch (Throwable $e) {
      return get_class($e);
    }
  }

  check('CMD_ZOOMIN with no x gives the invalid error',
    runSwitch($switch, array('command' => '8')), 'Invalid x or y for ZOOMIN');

  $header = bin2hex(pack('lc', 1, 8));
  check('CMD_ZOOMIN with numeric x and y is sent',
    runSwitch($switch, array('command' => '8', 'x' => '1', 'y' => '2')), $header.'00010002');

  echo "\n".($failures ? "FAILURES: $failures\n" : "All passed\n");
  exit($failures ? 1 : 0);
}
