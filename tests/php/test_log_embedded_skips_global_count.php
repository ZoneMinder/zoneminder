<?php
// The embedded log panel (the saved-filter editor's panel, scoped to its own
// component) never shows the global Available total, so its request must not
// count every row of Logs. The Log view still gets that count.
//   php tests/php/test_log_embedded_skips_global_count.php [repo root]

namespace ZM {
  class Logger { public static $codes = array(1 => 'DBG', 0 => 'INF'); }
  function Error($m) {}
  function Warning($m) {}
  function Debug($m) {}
}

namespace {
  $root = $argv[1] ?? __DIR__.'/../..';
  $source = file_get_contents($root.'/web/ajax/log.php');
  foreach (array('logColumns', 'logAltColumns', 'logRequestValue', 'logDateTimeTimestamp', 'logFilter', 'queryRequest') as $name) {
    if (!preg_match('/^function '.$name.'\(.*?^}\n/ms', $source, $m)) {
      echo "not ok - could not find $name in log.php\n";
      exit(1);
    }
    eval($m[0]);
  }

  $sqls = array();
  function dbFetchOne($sql, $col = null, $params = null) {
    $GLOBALS['sqls'][] = $sql;
    return strpos($sql, 'WHERE') === false ? 5000000 : 1000;
  }
  function dbFetchAll($sql, $col = null, $params = null) {
    $GLOBALS['sqls'][] = $sql;
    return array(array('Id' => 1, 'TimeKey' => 0, 'Component' => 'zmfilter_3', 'ServerId' => 0,
      'Pid' => 1, 'Code' => 'INF', 'Message' => 'm', 'File' => 'f', 'Line' => 1));
  }
  function zm_session_start() {}
  function canView($a, $b = null) { return false; }
  function canEdit($a, $b = null) { return false; }
  function logState() { return 'ok'; }
  class Fmt { function format($t) { return 'x'; } }
  $dateTimeFormatter = new Fmt();

  $passes = 0;
  $failures = 0;
  function check($ok, $what) {
    global $passes, $failures;
    if ($ok) { $passes++; echo "ok - $what\n"; } else { $failures++; echo "FAIL - $what\n"; }
  }
  // Statements that count the whole table: a count with no WHERE.
  function global_counts() {
    $n = 0;
    foreach ($GLOBALS['sqls'] as $s) if (stripos($s, 'count(*)') !== false && strpos($s, 'WHERE') === false) $n++;
    return $n;
  }
  function filtered_counts() {
    $n = 0;
    foreach ($GLOBALS['sqls'] as $s) if (stripos($s, 'count(*)') !== false && strpos($s, 'WHERE') !== false) $n++;
    return $n;
  }

  $scoped = array('task' => 'query', 'limit' => '10', 'offset' => '0', 'Component' => array('zmfilter_3'));

  $sqls = array();
  $_REQUEST = $scoped + array('embedded' => 1);
  $embedded = queryRequest();
  check(global_counts() == 0, 'embedded panel request does not count the whole Logs table');
  check(filtered_counts() == 1, 'embedded panel request still counts its filtered rows');
  check($embedded['total'] == 1000, 'embedded panel total is the filtered count');
  check($embedded['totalNotFiltered'] == 1000, 'embedded panel totalNotFiltered equals the filtered total');
  check(count($embedded['rows']) == 1, 'embedded panel still returns its rows');

  $sqls = array();
  $_REQUEST = $scoped;
  $view = queryRequest();
  check(global_counts() == 1, 'Log view request still counts the whole Logs table');
  check($view['totalNotFiltered'] == 5000000 && $view['total'] == 1000, 'Log view totals are unchanged');
  check(count($view['rows']) == 1 && $view['rows'] == $embedded['rows'], 'both requests return the same rows');

  $sqls = array();
  $_REQUEST = array('task' => 'query', 'embedded' => 1);
  $none = queryRequest();
  check($none['total'] == 5000000 && $none['totalNotFiltered'] == 5000000, 'embedded request with no filter keeps the plain totals');

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
