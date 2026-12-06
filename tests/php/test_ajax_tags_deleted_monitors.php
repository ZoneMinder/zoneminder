<?php
// gettags counts a tag's events with the rows the Events list shows, which
// leaves out events on soft-deleted monitors. The tag itself stays listed, and
// stays offered by getavailabletags, so it can still be managed.
//
// Run as: php tests/php/test_ajax_tags_deleted_monitors.php [repo root]

class Done extends Exception {}
$GLOBALS['tags'] = array(
  array('Id'=>1, 'Name'=>'car', 'CreateDate'=>null, 'LastAssignedDate'=>null),
  array('Id'=>2, 'Name'=>'unused', 'CreateDate'=>null, 'LastAssignedDate'=>null),
  array('Id'=>3, 'Name'=>'deletedonly', 'CreateDate'=>null, 'LastAssignedDate'=>null),
  array('Id'=>4, 'Name'=>'mixed', 'CreateDate'=>null, 'LastAssignedDate'=>null),
);
// TagId, MonitorId, Events, MonitorDeleted
$GLOBALS['usage'] = array(
  array('TagId'=>1, 'MonitorId'=>1, 'MonitorDeleted'=>0, 'Events'=>3),
  array('TagId'=>1, 'MonitorId'=>2, 'MonitorDeleted'=>0, 'Events'=>4),
  array('TagId'=>3, 'MonitorId'=>1, 'MonitorDeleted'=>1, 'Events'=>5),
  array('TagId'=>4, 'MonitorId'=>1, 'MonitorDeleted'=>1, 'Events'=>2),
  array('TagId'=>4, 'MonitorId'=>3, 'MonitorDeleted'=>0, 'Events'=>6),
);
function canView($a) { return true; }
function visibleMonitor($m) { return $m != 2; }
function ajaxError($m) { $GLOBALS['out'] = array('error'=>$m); throw new Done(); }
function ajaxResponse($r=false) { $GLOBALS['out'] = array('ok'=>$r); throw new Done(); }
function dbFetchAll($sql, $col=null, $params=array()) {
  if (strpos($sql, 'FROM Events_Tags AS ET INNER JOIN Events') !== false) return $GLOBALS['usage'];
  if (strpos($sql, 'FROM Tags') !== false) return $GLOBALS['tags'];
  return array();
}
function dbFetchOne($sql, $col=null, $params=array()) { return false; }
$user = new class { function Id() { return 0; } };

$root = realpath(isset($argv[1]) ? $argv[1] : __DIR__.'/../..');
$tmp = sys_get_temp_dir().'/zm_tags_deleted_'.getmypid();
@mkdir($tmp);
file_put_contents($tmp.'/database.php', '');
set_include_path($tmp.PATH_SEPARATOR.$root.'/web');

function run($request) {
  global $user;
  $GLOBALS['out'] = null;
  $_REQUEST = $request;
  try {
    include $GLOBALS['root'].'/web/ajax/tags.php';
  } catch (Done $e) {
  }
  return $GLOBALS['out'];
}

$GLOBALS['root'] = $root;
$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$out = run(array('action'=>'gettags'));
$rows = isset($out['ok']['response']) ? $out['ok']['response'] : array();
check('gettags lists every tag and does not count events of a deleted monitor',
  array_column($rows, 'Events', 'Name'), array('car'=>3, 'unused'=>0, 'deletedonly'=>0, 'mixed'=>6));

$out = run(array('action'=>'getavailabletags'));
$rows = isset($out['ok']['response']) ? $out['ok']['response'] : array();
check('getavailabletags still offers a tag used only on a deleted monitor',
  array_column($rows, 'Name'), array('car', 'unused', 'deletedonly', 'mixed'));

unlink($tmp.'/database.php');
rmdir($tmp);
exit($failures ? 1 : 0);
