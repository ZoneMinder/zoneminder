<?php
// ajax/events.php limits a user who cannot view every monitor to the monitors
// they can view by adding a MonitorId term to the request's filter. The filter
// comes from the request and may use OR, so "Name = a OR Name = b" with the
// limit added as "AND MonitorId IN (...)" read as "a OR (b AND limit)" and
// matched every event named a, on any monitor.
//
// The test builds the real filter from the request and checks that no branch
// of a top-level OR in the SQL lacks the monitor limit.
//
// Run as: php tests/php/test_events_viewable_or.php   (from the repo root)

namespace ZM {
  function Debug($m) {}
  function Warning($m) {}
  function Error($m) {}
  function Info($m) {}
  class Event {
    public function __construct($r = null) {}
  }
  class Storage {
    public static function find() { return array(); }
  }
}

namespace {
  class Done extends \Exception {}

  $webroot = (isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..').'/web';
  $stubdir = sys_get_temp_dir().'/zm_events_or_stubs_'.getmypid();
  @mkdir($stubdir, 0700, true);
  foreach (array('database.php', 'Monitor.php', 'mf.php') as $stub) file_put_contents($stubdir.'/'.$stub, "<?php\n");
  set_include_path($stubdir.PATH_SEPARATOR.$webroot.'/includes'.PATH_SEPARATOR.$webroot.PATH_SEPARATOR.get_include_path());
  register_shutdown_function(function() use ($stubdir) {
    foreach (array('database.php', 'Monitor.php', 'mf.php') as $f) @unlink($stubdir.'/'.$f);
    @rmdir($stubdir);
  });

  define('ZM_WEB_LIST_THUMB_WIDTH', 100);
  define('ZM_WEB_VIDEO_MAXFPS', 30);
  define('ZM_WEB_EVENT_SORT_ORDER', 'asc');
  define('ZM_WEB_EVENT_SORT_FIELD', 'StartDateTime');
  class TestUser {
    public function Username() { return 'tester'; }
    public function unviewableMonitorIds() { return array(3); }
    public function viewableMonitorIds() { return $GLOBALS['viewable']; }
  }
  class Fmt { public function format($t) { return ''; } }
  $user = new TestUser();
  $dateTimeFormatter = new Fmt();

  function canView($a, $m = false) { return true; }
  function canEdit($a, $m = false) { return true; }
  function getSkinFile($f) { return $GLOBALS['stubdir'].'/mf.php'; }
  function getFilteredMonitorIds() { return null; }
  function validHtmlStr($s) { return htmlspecialchars((string)$s); }
  function validInt($v) { return (int)$v; }
  function validCardinal($v) { return is_scalar($v) ? preg_replace('/\D/', '', $v) : ''; }
  function translate($s) { return $s; }
  function jsonEncode($v) { return json_encode($v); }
  function jsonDecode($s) { return json_decode($s, true); }
  function human_filesize($n) { return $n.'B'; }
  function ajaxError($m) { throw new Done(); }
  function ajaxResponse($d) { throw new Done(); }
  $queries = array();
  function dbFetchOne($sql, $col = false, $params = null) { $GLOBALS['queries'][] = $sql; return 0; }
  function dbFetchAll($sql, $col = false, $params = null) { $GLOBALS['queries'][] = $sql; return array(); }
  function dbQuery($sql, $params = array()) { $GLOBALS['queries'][] = $sql; return true; }
  function dbEscape($s) { return addslashes($s); }
  function dbFetchNext($q) { return false; }
  function dbError($sql) { return ''; }

  // The scenario named in $ZM_SCEN picks the request's terms and the viewable monitors; the
  // events view declares functions, so each scenario runs in a child process.
  $scenarios = array(
    'default' => array(array(1, 2), array(
      array('attr' => 'Name', 'op' => '=', 'val' => 'a'),
      array('cnj' => 'or', 'attr' => 'Name', 'op' => '=', 'val' => 'b'))),
    'no_viewable' => array(array(), array(array('attr' => 'Name', 'op' => '=', 'val' => 'a'))),
    'early_close' => array(array(1, 2), array(
      array('attr' => 'Name', 'op' => '=', 'val' => 'a', 'cbr' => 1),
      array('cnj' => 'or', 'attr' => 'Name', 'op' => '=', 'val' => 'b', 'obr' => 1))),
    'negative' => array(array(1, 2), array(
      array('attr' => 'Name', 'op' => '=', 'val' => 'a', 'obr' => -1),
      array('cnj' => 'or', 'attr' => 'Name', 'op' => '=', 'val' => 'b', 'cbr' => -1))),
    'unclosed' => array(array(1, 2), array(array('attr' => 'Name', 'op' => '=', 'val' => 'a', 'obr' => 1))),
    // Balanced over all terms, but the brackets sit on terms that are not valid (a
    // StartDateTime with no value). Filter::sql() used to drop such a term with its
    // brackets, leaving "a) or (b and limit" inside the query's own brackets.
    'invalid_brackets' => array(array(1, 2), array(
      array('attr' => 'StartDateTime', 'op' => '>=', 'val' => '', 'obr' => 1),
      array('cnj' => 'and', 'attr' => 'Name', 'op' => '=', 'val' => 'a', 'cbr' => 1),
      array('cnj' => 'or', 'attr' => 'Name', 'op' => '=', 'val' => 'b', 'obr' => 1),
      array('cnj' => 'and', 'attr' => 'StartDateTime', 'op' => '>=', 'val' => '', 'cbr' => 1))),
    'balanced' => array(array(1, 2), array(
      array('attr' => 'Name', 'op' => '=', 'val' => 'a', 'obr' => 1),
      array('cnj' => 'and', 'attr' => 'Name', 'op' => '=', 'val' => 'b', 'cbr' => 1))),
  );
  $scenario = getenv('ZM_SCEN') ?: 'default';
  $viewable = $scenarios[$scenario][0];
  $_REQUEST = array('task' => 'query', 'sort' => 'StartDateTime', 'order' => 'asc',
    'filter' => array('Query' => array('terms' => $scenarios[$scenario][1])));
  try {
    include $webroot.'/ajax/events.php';
  } catch (Done $e) {
  }

  // Split the WHERE clause at top-level " or ", and report each branch that
  // does not hold the monitor limit.
  function unlimited_branches($sql) {
    // The filter's SQL sits in the brackets after WHERE.
    if (!preg_match('/WHERE \((.*)\)\s*GROUP BY/s', $sql, $f)) return array('no WHERE clause');
    $where = preg_replace('/\s+/', ' ', $f[1]);
    $branches = array(''); $depth = 0; $i = 0; $n = strlen($where);
    while ($i < $n) {
      $c = $where[$i];
      if ($c == '(') $depth++;
      if ($c == ')') $depth--;
      // A bracket that closes the query's own bracket puts what follows outside it.
      if ($depth < 0) return array('the filter closes the WHERE bracket early');
      if ($depth == 0 and strncasecmp(substr($where, $i), ' or ', 4) == 0) {
        $branches[] = ''; $i += 4; continue;
      }
      $branches[count($branches)-1] .= $c;
      $i++;
    }
    return array_values(array_filter($branches, function($b) { return stripos($b, 'MonitorId IN') === false; }));
  }

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) { echo "ok - $name\n"; return; }
    $failures++;
    echo "FAIL - $name (got ".json_encode($got).", want ".json_encode($want).")\n";
  }

  // The events query is the one the rows come from.
  $count_sql = '';
  foreach ($queries as $q) if (stripos($q, 'FROM `Events` AS E') !== false) { $count_sql = $q; break; }
  if (getenv('ZM_SCEN')) { echo 'SQL '.preg_replace('/\s+/', ' ', $count_sql)."\n"; exit(0); }
  check('the events query was run', $count_sql !== '', true);
  check('every OR branch of the filter holds the monitor limit', unlimited_branches($count_sql), array());
  function scenario_sql($name) {
    global $argv;
    $cmd = 'ZM_SCEN='.$name.' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).(isset($argv[1]) ? ' '.escapeshellarg($argv[1]) : '').' 2>/dev/null';
    return preg_match('/^SQL (.*)$/m', (string)shell_exec($cmd), $m) ? $m[1] : '';
  }
  $sql = scenario_sql('no_viewable');
  check('a user who can view no monitor gets a term that matches nothing', strpos($sql, 'MonitorId IN (0)') !== false, true);
  foreach (array('early_close', 'negative', 'unclosed') as $name) {
    $sql = scenario_sql($name);
    check("$name: unbalanced brackets drop the request's terms", $sql !== '' and strpos($sql, 'E.Name') === false, true);
    check("$name: the monitor limit still applies", strpos($sql, 'MonitorId IN (1,2)') !== false, true);
  }
  $sql = scenario_sql('invalid_brackets');
  check('brackets on invalid terms: the request terms are kept', substr_count($sql, 'E.Name'), 2);
  check('brackets on invalid terms: every OR branch holds the monitor limit', $sql !== '' ? unlimited_branches($sql) : array('no SQL'), array());
  $sql = scenario_sql('balanced');
  check('balanced brackets keep the request terms', substr_count($sql, 'E.Name'), 2);
  check('balanced brackets keep the monitor limit', strpos($sql, 'MonitorId IN (1,2)') !== false, true);
  exit($failures ? 1 : 0);
}
