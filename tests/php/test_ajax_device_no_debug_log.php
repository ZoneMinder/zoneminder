<?php
// Editing an existing X10 device through web/ajax/device.php used to log the
// whole request: the did, and print_r() of newDevice including its KeyString,
// at Warning level on the normal save path (no error involved). The Logs table
// is readable by System=View users and log files get pasted into support
// threads, so a save must not write the device row there.
//
// Run as: php tests/php/test_ajax_device_no_debug_log.php [root]

class Done extends Exception {}
function canEdit($a) { return true; }
function ajaxError($m) { $GLOBALS['out'] = 'error: '.$m; throw new Done(); }
function ajaxResponse($r = array()) { $GLOBALS['out'] = 'ok'; throw new Done(); }
function dbLastError() { return 'db down'; }
function validStr($v) { return is_scalar($v) ? (string)$v : ''; }
function validHtmlStr($v) { return htmlspecialchars((string)$v); }
function dbFetchOne($sql, $col = null, $args = array()) { return (int)$args[0] === 5 ? array('Id' => 5) : false; }
function dbQuery($sql, $values = array()) {
  $GLOBALS['queries'][] = trim($sql);
  return $GLOBALS['dbResult'];
}
function setDeviceStatusX10($key, $command) {}
eval('namespace ZM; function Warning($m) { $GLOBALS["warnings"][] = $m; } function Error($m) {}');

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) {
    echo "ok - $n\n";
  } else {
    $failures++;
    echo "FAIL - $n (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

function save($request, $dbResult) {
  global $root;
  $GLOBALS['out'] = 'nothing';
  $GLOBALS['queries'] = array();
  $GLOBALS['warnings'] = array();
  $GLOBALS['dbResult'] = $dbResult;
  $_REQUEST = $request;
  try {
    include $root.'/web/ajax/device.php';
  } catch (Done $e) {
  }
  return $GLOBALS['warnings'];
}

$secret = 'KeyString-Secret-42';
$update = array(
  'action' => 'device',
  'did' => '5',
  'newDevice' => array('Name' => 'Lamp', 'KeyString' => $secret),
);

$warnings = save($update, 1);
check('an update that works answers ok', $GLOBALS['out'], 'ok');
check('an update that works logs no request data', $warnings, array());

$joined = implode(" | ", $warnings);
check('the device KeyString is not in the log', strpos($joined, $secret), false);
check('the did is not logged', stripos($joined, 'did value is'), false);

// A failure is an error worth reporting, but still must not dump the row.
$warnings = save($update, null);
check('a failed update answers an error', substr($GLOBALS['out'], 0, 28), 'error: Failed to save device');
$joined = implode(" | ", $warnings);
check('a failed update does not log the KeyString', strpos($joined, $secret), false);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
