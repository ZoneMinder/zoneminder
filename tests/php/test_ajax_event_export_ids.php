<?php
// ajax/event.php export and download take the event ids from the request. They
// were handed to exportEvents() as they came, and new ZM\Event(<array>) takes an
// array as a loaded database row, so eids[0][Id]=5&eids[0][MonitorId]=1 made an
// event with whatever monitor, path and file names the request gave it. Only
// plain ids may reach exportEvents(). refs GHSA-6h8f-gx4m-qqw4 GHSA-9hf5-jpww-rvpp
//
// Run as: php tests/php/test_ajax_event_export_ids.php

class Done extends Exception {}
function canView($a) { return true; }
function canEdit($a) { return false; }
function ajaxError($m) { throw new Done("error: $m"); }
function ajaxResponse($r = array()) { throw new Done('ok'); }
function zm_session_start() {}
function validCardinal($v) { return is_scalar($v) ? preg_replace('/\D/', '', $v) : ''; }
function exportEvents($ids) { $GLOBALS['ids'] = $ids; return 'file.zip'; }

$stubdir = sys_get_temp_dir().'/zm_export_ids_stubs_'.getmypid();
mkdir($stubdir.'/skin/includes', 0700, true);
file_put_contents($stubdir.'/skin/includes/export_functions.php', "<?php\n");
define('ZM_SKIN_PATH', $stubdir.'/skin');
$_SESSION = array();

function run($action, $request) {
  $GLOBALS['ids'] = null;
  $_REQUEST = $request + array('action' => $action, 'exportFormat' => 'zip');
  try {
    include __DIR__.'/../../web/ajax/event.php';
  } catch (Done $e) {
  } catch (Throwable $e) {
    return 'threw: '.$e->getMessage();
  }
  return $GLOBALS['ids'];
}

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n (got ".json_encode($got).")\n"; }
}

$row = array('Id' => '5', 'MonitorId' => '1', 'DefaultVideo' => 'x');
foreach (array('export', 'download') as $action) {
  check("$action: eids[]=5&eids[]=7", run($action, array('eids' => array('5', '7'))), array('5', '7'));
  check("$action: eids=5", run($action, array('eids' => '5')), array('5'));
  check("$action: id=5", run($action, array('id' => '5')), array('5'));
  check("$action: a row in eids is dropped", run($action, array('eids' => array($row, '7'))), array('7'));
  check("$action: only a row in eids", run($action, array('eids' => array($row))), array());
  check("$action: a row in id is dropped", run($action, array('id' => $row)), array());
  check("$action: a path in eids keeps no path", run($action, array('eids' => array('../7'))), array('7'));
}

unlink($stubdir.'/skin/includes/export_functions.php');
rmdir($stubdir.'/skin/includes'); rmdir($stubdir.'/skin'); rmdir($stubdir);
exit($failures ? 1 : 0);
