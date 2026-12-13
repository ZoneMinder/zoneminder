<?php
// The Reports list is paged on the server. Sorting by a column that many reports share
// (Interval, StartDateTime, or the same Name) gave MariaDB no order for the tied rows, so
// the same report could be on two pages and another on none. A tied row now falls back to Id.
// Run: php tests/php/test_ajax_reports_sort_tiebreak.php   (from the repo root)

// ajax/reports.php declares functions, so each request runs in its own process.
if (isset($argv[1]) and $argv[1] === 'child') {
  $stub = $argv[2];
  set_include_path($stub.PATH_SEPARATOR.get_include_path());
  $queries = array();
  function dbQuery($sql, $params = null) { global $queries; $queries[] = $sql; return true; }
  function dbFetchNext($q) { return false; }
  function dbFetchOne($sql, $col = null, $params = null) { return 0; }
  function canView($a) { return true; }
  function canEdit($a) { return true; }
  function validHtmlStr($s) { return $s; }
  function ajaxError($m) { echo "ajaxError: $m\n"; }
  function ajaxResponse($d) {}
  class FakeFmt { function format($t) { return 'x'; } }
  $dateTimeFormatter = new FakeFmt();
  $user = null;
  $_REQUEST = array('task'=>'query', 'sort'=>$argv[3], 'order'=>$argv[4], 'limit'=>'10', 'offset'=>'10');
  include __DIR__.'/../../web/ajax/reports.php';
  echo trim(preg_replace('/\s+/', ' ', $queries[0]));
  exit(0);
}

$stub = sys_get_temp_dir().'/zm_reports_tie_stub_'.getmypid();
mkdir($stub.'/includes', 0777, true);
file_put_contents($stub.'/includes/Filter.php', '<?php');
file_put_contents($stub.'/includes/Report.php', '<?php namespace ZM; function Debug($m){} function Error($m){} function Warning($m){} class Report { function __construct($r=null){} function Id(){return 1;} function remove_from_cache(){} }');

$fail = array();
$cases = array(
  array('Interval', 'asc', 'ORDER BY `Interval` ASC, Id'),
  array('Name', 'desc', 'ORDER BY `Name` DESC, Id'),
  array('StartDateTime', 'asc', 'ORDER BY `StartDateTime` ASC, Id'),
  array('EndDateTime', 'asc', 'ORDER BY EndDateTime IS NULL ASC, EndDateTime ASC, Id'),
  array('EndDateTime', 'desc', 'ORDER BY EndDateTime IS NOT NULL ASC, EndDateTime DESC, Id'),
  array('Id', 'desc', 'ORDER BY `Id` DESC'),
  array('', 'asc', null),
);
foreach ($cases as $case) {
  list($sort, $order, $want) = $case;
  $sql = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' child '.escapeshellarg($stub).' '.escapeshellarg($sort).' '.escapeshellarg($order).' 2>&1');
  $got = (($pos = strpos($sql, 'ORDER BY')) === false) ? null : trim(substr($sql, $pos, strpos($sql, ' LIMIT') - $pos));
  if ($got !== $want) $fail[] = "sort '$sort' $order: got ".var_export($got, true).', want '.var_export($want, true).' in '.$sql;
}

system('rm -rf '.escapeshellarg($stub));
if ($fail) { echo "FAIL\n".implode("\n", $fail)."\n"; exit(1); }
echo "PASS\n";
