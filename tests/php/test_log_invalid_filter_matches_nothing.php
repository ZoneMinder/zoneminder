<?php
// A Log view filter value that was asked for but cannot be read (a date that
// does not parse, a level code nobody has, a list where a single value belongs)
// used to be dropped, so the view listed every row. A malformed MonitorId
// already matches no rows; the others must too, and Clear Logs must refuse.
// Values that are blank, absent or valid stay exactly as they were.
//
// Run as: php tests/php/test_log_invalid_filter_matches_nothing.php [repo_root]
// Each case includes web/ajax/log.php, which defines functions at file scope, so
// the driver re-runs itself per case.

$root = isset($argv[1]) ? $argv[1] : realpath(__DIR__.'/../..');

if ($argc < 3) {
  $cases = array(
    'bad-start', 'bad-end-with-level', 'normalised-start', 'normalised-end',
    'unknown-level', 'level-list-nested', 'serverid-array',
    'component-nested', 'delete-bad-start-with-component', 'delete-serverid-array',
    'filter-not-json', 'filter-json-scalar', 'delete-filter-not-json', 'filter-empty-object', 'filter-empty-string',
    'no-filter', 'blank-filter', 'valid-level', 'valid-dates', 'epoch-start', 'serverid-zero',
    'component-empty-list', 'component-mixed', 'delete-valid-component',
  );
  $failures = 0;
  foreach ($cases as $case) {
    $out = array();
    $rc = 0;
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($root).' '.escapeshellarg($case).' 2>&1', $out, $rc);
    echo implode("\n", $out)."\n";
    if ($rc !== 0) $failures++;
  }
  echo $failures ? "\n$failures case(s) FAILED\n" : "\nall cases passed\n";
  exit($failures ? 1 : 0);
}

$case = $argv[2];
$GLOBALS['sql'] = array();
$GLOBALS['dbQuery'] = array();
$GLOBALS['errors'] = array();

function dbFetchOne($sql, $col = null, $params = null) {
  $GLOBALS['sql'][] = $sql;
  return 0;
}
function dbFetchAll($sql, $col = null, $params = null) {
  $GLOBALS['sql'][] = $sql;
  return array();
}
function dbQuery($sql, $params = null) {
  $GLOBALS['dbQuery'][] = $sql;
  return true;
}
function zm_session_start() {
}
function canView($area) {
  return true;
}
function canEdit($area) {
  return true;
}
function validHtmlStr($s) {
  return htmlspecialchars($s, ENT_QUOTES);
}
function logState() {
  return 'ok';
}
function ajaxError($message) {
  $GLOBALS['errors'][] = $message;
}
function ajaxResponse($data = array()) {
}
class FakeFormatter {
  public function format($t) {
    return (string)$t;
  }
}
$dateTimeFormatter = new FakeFormatter();
class FakeUser {
  public function viewableMonitorIds() {
    return array(1);
  }
  public function Username() {
    return 'tester';
  }
}
$user = new FakeUser();
eval('namespace ZM; class Logger { public static $codes = array(-3=>"PNC", -2=>"FAT", -1=>"ERR", 0=>"INF", 1=>"DBG"); }
  function Error($m) {} function Warning($m) {} function Debug($m) {}');
date_default_timezone_set('UTC');

$q = array('task' => 'query');
switch ($case) {
  case 'bad-start':
    $_REQUEST = $q + array('StartDateTime' => '2026-13-45');
    break;
  case 'bad-end-with-level':
    $_REQUEST = $q + array('level' => array('ERR'), 'EndDateTime' => 'not a date');
    break;
  case 'normalised-start':
    $_REQUEST = $q + array('StartDateTime' => '2026-02-30 00:00:00');
    break;
  case 'normalised-end':
    $_REQUEST = $q + array('EndDateTime' => '2026-02-30 00:00:00');
    break;
  case 'unknown-level':
    $_REQUEST = $q + array('level' => array('NOPE'));
    break;
  case 'level-list-nested':
    $_REQUEST = $q + array('level' => array(array('ERR')));
    break;
  case 'serverid-array':
    $_REQUEST = $q + array('ServerId' => array('1'));
    break;
  case 'component-nested':
    $_REQUEST = $q + array('Component' => array(array('zmc_m1')));
    break;
  case 'delete-bad-start-with-component':
    $_REQUEST = array('task' => 'delete', 'all' => 1, 'Component' => array('zmc_m1'), 'StartDateTime' => 'abc');
    break;
  case 'delete-serverid-array':
    $_REQUEST = array('task' => 'delete', 'all' => 1, 'ServerId' => array('1'));
    break;
  case 'filter-not-json':
    $_REQUEST = $q + array('filter' => '{"Message":"boom"');
    break;
  case 'filter-json-scalar':
    $_REQUEST = $q + array('filter' => '"boom"');
    break;
  case 'delete-filter-not-json':
    $_REQUEST = array('task' => 'delete', 'all' => 1, 'filter' => '{"Message":"boom"');
    break;
  case 'filter-empty-object':
    $_REQUEST = $q + array('filter' => '{}');
    break;
  case 'filter-empty-string':
    $_REQUEST = $q + array('filter' => '');
    break;
  case 'no-filter':
    $_REQUEST = $q;
    break;
  case 'blank-filter':
    $_REQUEST = $q + array('StartDateTime' => '', 'EndDateTime' => '', 'level' => array(), 'Component' => array(),
      'ServerId' => '', 'search' => '');
    break;
  case 'valid-level':
    $_REQUEST = $q + array('level' => array('ERR', 'NOPE'));
    break;
  case 'valid-dates':
    $_REQUEST = $q + array('StartDateTime' => '2026-01-01 00:00:00', 'EndDateTime' => '2026-01-02 00:00:00');
    break;
  case 'epoch-start':
    $_REQUEST = $q + array('StartDateTime' => '1970-01-01 00:00:00');
    break;
  case 'serverid-zero':
    $_REQUEST = $q + array('ServerId' => '0');
    break;
  case 'component-empty-list':
    $_REQUEST = $q + array('Component' => array(''));
    break;
  case 'component-mixed':
    $_REQUEST = $q + array('Component' => array('zmc_m1', array('x')));
    break;
  case 'delete-valid-component':
    $_REQUEST = array('task' => 'delete', 'all' => 1, 'Component' => array('zmc_m1'));
    break;
}

require("$root/web/ajax/log.php");

$failures = 0;
function ok($label, $cond) {
  global $failures;
  if (!$cond) $failures++;
  printf("%s - %s\n", $cond ? 'ok' : 'FAIL', $label);
}
// The listing's row query, the last statement the query task runs.
$listing = $GLOBALS['sql'] ? end($GLOBALS['sql']) : '';
$matchesNothing = strpos($listing, '1=0') !== false;
$hasWhere = strpos($listing, 'WHERE') !== false;

switch ($case) {
  case 'bad-start':
    ok('an unparseable start date lists no rows', $matchesNothing);
    break;
  case 'bad-end-with-level':
    ok('an unparseable end date lists no rows beside a valid level', $matchesNothing);
    ok('the level condition is still there', strpos($listing, 'Level IN') !== false);
    break;
  case 'normalised-start':
    ok('an impossible start day lists no rows', $matchesNothing);
    ok('and is not shifted into 2 March', strpos($listing, 'TimeKey >= ?') === false);
    break;
  case 'normalised-end':
    ok('an impossible end day lists no rows', $matchesNothing);
    ok('and is not shifted into 2 March', strpos($listing, 'TimeKey < ?') === false);
    break;
  case 'unknown-level':
    ok('a level nobody has lists no rows', $matchesNothing);
    break;
  case 'level-list-nested':
    ok('a list given as a level lists no rows', $matchesNothing);
    break;
  case 'serverid-array':
    ok('a list given as ServerId lists no rows', $matchesNothing);
    break;
  case 'component-nested':
    ok('a list given as a component lists no rows', $matchesNothing);
    break;
  case 'delete-bad-start-with-component':
    ok('clear all with an unreadable date deletes nothing', count($GLOBALS['dbQuery']) === 0);
    ok('and says why', count($GLOBALS['errors']) === 1);
    break;
  case 'delete-serverid-array':
    ok('clear all with a list as ServerId does not truncate', count($GLOBALS['dbQuery']) === 0);
    ok('and says why', count($GLOBALS['errors']) === 1);
    break;
  case 'filter-not-json':
    ok('a filter that is not JSON lists no rows', $matchesNothing);
    break;
  case 'filter-json-scalar':
    ok('a filter that is JSON but not a list of columns lists no rows', $matchesNothing);
    break;
  case 'delete-filter-not-json':
    ok('clear all with a filter that is not JSON does not truncate', count($GLOBALS['dbQuery']) === 0);
    ok('and says why', count($GLOBALS['errors']) === 1);
    break;
  case 'filter-empty-object':
    ok('an empty filter object is still no filter', !$hasWhere);
    break;
  case 'filter-empty-string':
    ok('an empty filter string is still no filter', !$hasWhere);
    break;
  case 'no-filter':
    ok('no filter lists everything', !$hasWhere);
    break;
  case 'blank-filter':
    ok('blank and empty values are no filter', !$hasWhere);
    break;
  case 'valid-level':
    ok('a recognised level beside an unknown one still filters', strpos($listing, 'Level IN (?)') !== false);
    ok('and does not match nothing', !$matchesNothing);
    break;
  case 'valid-dates':
    ok('a valid date range still filters', strpos($listing, 'TimeKey >= ? AND TimeKey < ?') !== false);
    ok('and does not match nothing', !$matchesNothing);
    break;
  case 'epoch-start':
    ok('a start of 1970-01-01 UTC is a date, not unreadable', !$matchesNothing);
    ok('and still filters', strpos($listing, 'TimeKey >= ?') !== false);
    break;
  case 'serverid-zero':
    ok('ServerId 0 is still no filter', !$hasWhere);
    break;
  case 'component-empty-list':
    ok('an empty component is no filter', !$hasWhere);
    break;
  case 'component-mixed':
    ok('a readable component beside a list still filters', strpos($listing, 'Component IN (?)') !== false);
    ok('and does not match nothing', !$matchesNothing);
    break;
  case 'delete-valid-component':
    ok('clear all with a valid component still deletes by it', count($GLOBALS['dbQuery']) === 1
      and strpos($GLOBALS['dbQuery'][0], 'Component IN (?)') !== false);
    break;
}
exit($failures ? 1 : 0);
