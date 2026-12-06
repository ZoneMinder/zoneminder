<?php
// web/ajax/device.php action=device used to UPDATE a device whose did was deleted in
// another tab, match no row and still answer success. It must report that the device is
// gone and run no write, while an existing device is updated and a new one is inserted.
//
// Run as: php tests/php/test_ajax_device_save_missing_device.php [root]

namespace ZM {
  function Warning($m) {}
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

  function canEdit($area) { return true; }
  function validStr($v) { return is_scalar($v) ? (string)$v : ''; }
  function validHtmlStr($v) { return htmlspecialchars((string)$v); }
  // Device 4 exists; anything else does not.
  function dbFetchOne($sql, $col = null, $args = array()) {
    return (!empty($GLOBALS['device_exists']) and $args == array('4')) ? 4 : false;
  }
  function dbQuery($sql, $params = array()) {
    $GLOBALS['db_calls'][] = array(trim($sql), $params);
    return true;
  }
  function dbLastError() { return ''; }
  function setDeviceStatusX10($key, $status) {}
  function ajaxResponse($data = array()) { throw new StopRequest('ok'); }
  function ajaxError($m) { throw new StopRequest($m); }

  function runDevice($request, $device_exists) {
    global $root;
    $GLOBALS['db_calls'] = array();
    $GLOBALS['device_exists'] = $device_exists;
    $_REQUEST = $request;
    try {
      include $root.'/web/ajax/device.php';
    } catch (StopRequest $e) {
      return array($e->getMessage(), $GLOBALS['db_calls']);
    }
    return array(null, $GLOBALS['db_calls']);
  }

  $newDevice = array('Name' => 'Porch', 'KeyString' => 'A1');

  list($msg, $calls) = runDevice(array('action' => 'device', 'did' => '9',
    'newDevice' => $newDevice), false);
  check('a deleted device answers that it is gone', $msg, 'Device not found');
  check('a deleted device runs no write', $calls, array());

  list($msg, $calls) = runDevice(array('action' => 'device', 'did' => '4',
    'newDevice' => $newDevice), true);
  check('an existing device still answers ok', $msg, 'ok');
  check('an existing device runs one UPDATE', count($calls), 1);
  check('an existing device updates by id',
    $calls[0] ?? null,
    array('UPDATE Devices SET Name=?, KeyString=? WHERE Id=?',
      array('Porch', 'A1', '4')));

  list($msg, $calls) = runDevice(array('action' => 'device',
    'newDevice' => $newDevice), false);
  check('a new device still answers ok', $msg, 'ok');
  check('a new device runs one INSERT', count($calls), 1);
  check('a new device inserts Name and KeyString',
    $calls[0] ?? null,
    array('INSERT INTO Devices SET Name=?, KeyString=?', array('Porch', 'A1')));

  echo "\n".($failures ? "FAILURES: $failures\n" : "All passed\n");
  exit($failures ? 1 : 0);
}
