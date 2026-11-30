<?php
// The timeline appends the request filter's SQL to its WHERE. A restriction to
// the monitors the user may view placed in that WHERE can be stepped around by
// the filter's own terms: an "or" term, or a closing bracket followed by "or (".
// So the restriction goes in the Monitors join condition of all three queries
// (range, events, event ids), where no WHERE term reaches it. The export
// view builds its events query the same way and gets the same check.
//
// Run: php tests/php/test_timeline_monitor_limit_join.php [root]
namespace ZM {
  function Debug($s) {}
  function Warning($s) {}
  function Error($s) {}
  function Info($s) {}
}

namespace {
$root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';
$failures = 0;
function check($name, $ok, $detail = '') {
  global $failures;
  if ($ok) {
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name".($detail !== '' ? " ($detail)" : '')."\n";
  }
}

$src = file_get_contents($root.'/web/skins/classic/views/timeline.php');
check('timeline.php read', $src !== false);

// Each query's Monitors join carries the restriction.
foreach (array('rangeSql', 'eventsSql', 'eventIdsSql') as $var) {
  $ok = preg_match('/\$'.$var.'\s*=\s*\'(.*?)\';/s', $src, $m) === 1;
  check("$var found", $ok);
  check("$var restricts monitors in its join condition",
    $ok && strpos($m[1], "INNER JOIN Monitors AS M ON (E.MonitorId = M.Id'.\$monJoinSql.')") !== false,
    $ok ? preg_replace('/\s+/', ' ', $m[1]) : '');
}
// The export view builds its events query the same way.
foreach (array(
  'export.php' => "INNER JOIN Events AS E on (M.Id = E.MonitorId'.\$monJoinSql.')",
) as $view => $join) {
  $vsrc = file_get_contents($root.'/web/skins/classic/views/'.$view);
  check("$view restricts monitors in its join condition", $vsrc !== false && strpos($vsrc, stripslashes($join)) !== false);
  check("$view appends no monitor restriction to the WHERE", $vsrc !== false
    && preg_match('/eventsSql\s*\.=\s*\'\s*AND\s+E\.MonitorId\s+IN\s*\(\'\s*\.\s*\(count\(\$viewableMonitorIds/', $vsrc) === 0
    && preg_match('/eventsWhere\[\]\s*=\s*\'M\.Id IN/', $vsrc) === 0);
}

// ... and nothing appends a monitor restriction to the WHERE, where the filter can undo it.
check('no monitor restriction appended to a WHERE',
  preg_match('/Sql\s*\.=\s*\$mon\w*Sql/', $src) === 0
  && preg_match('/Sql\s*\.=\s*\'\s*AND\s+E\.MonitorId\s+IN/i', $src) === 0);

// Behaviour, where pdo_sqlite is available: the filter SQL the Filter class
// builds for the escape shapes, appended as the timeline appends it.
if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
  echo "skip - behaviour checks need pdo_sqlite\n";
} else {
  $stubdir = sys_get_temp_dir().'/zm_timeline_monitor_limit_'.getmypid();
  @mkdir($stubdir, 0700, true);
  foreach (array('database.php', 'Monitor.php') as $stub) file_put_contents($stubdir.'/'.$stub, "<?php\n");
  set_include_path($stubdir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());
  if (!function_exists('dbEscape')) { function dbEscape($s) { return "'".addslashes($s)."'"; } }
  if (!function_exists('translate')) { function translate($s) { return $s; } }
  if (!function_exists('jsonEncode')) { function jsonEncode($v) { return json_encode($v); } }
  if (!function_exists('jsonDecode')) { function jsonDecode($v) { return json_decode($v, true); } }
  require_once $root.'/web/includes/Filter.php';

  $db = new PDO('sqlite::memory:');
  // An unbalanced bracket makes the query invalid, which also lists nothing.
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
  $db->exec('CREATE TABLE Monitors (Id INTEGER)');
  $db->exec('CREATE TABLE Events (Id INTEGER, MonitorId INTEGER, StartDateTime TEXT)');
  $db->exec("INSERT INTO Monitors VALUES (1), (3)");
  $db->exec("INSERT INTO Events VALUES (10, 1, '2026-01-01 00:00:00'), (30, 3, '2026-01-01 00:00:00')");
  // The user may view monitor 1 only; the join condition as timeline.php builds it.
  $monJoinSql = ' AND M.Id IN (1)';

  $shapes = array(
    'or term' => array(
      array('attr'=>'Id', 'op'=>'<', 'val'=>'0'),
      array('cnj'=>'or', 'attr'=>'MonitorId', 'op'=>'=', 'val'=>'3')),
    'closing bracket then or (' => array(
      array('attr'=>'Id', 'op'=>'<', 'val'=>'0', 'cbr'=>'1'),
      array('cnj'=>'or', 'obr'=>'1', 'attr'=>'MonitorId', 'op'=>'=', 'val'=>'3')),
  );
  foreach ($shapes as $name => $terms) {
    $filter = ZM\Filter::parse(array('Query'=>array('terms'=>$terms)));
    $filter->remove_invalid_terms();
    $filterSql = $filter->sql();
    $sql = 'SELECT E.Id FROM Events AS E INNER JOIN Monitors AS M ON (E.MonitorId = M.Id'.$monJoinSql.')'
      .' WHERE E.StartDateTime IS NOT NULL AND '.$filterSql;
    $st = $db->query($sql);
    $ids = $st ? array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) : array();
    check("$name: no event of a monitor the user cannot view", !in_array(30, $ids, true),
      preg_replace('/\s+/', ' ', $filterSql).' -> '.json_encode($ids));
  }
  $st = $db->query('SELECT E.Id FROM Events AS E INNER JOIN Monitors AS M ON (E.MonitorId = M.Id'.$monJoinSql.')'
    ." WHERE E.StartDateTime IS NOT NULL");
  check('the viewable monitor\'s event is still listed', $st && $st->fetchAll(PDO::FETCH_COLUMN) == array(10));

  foreach (glob($stubdir.'/*') as $f) @unlink($f);
  @rmdir($stubdir);
}

echo "\n".($failures ? "$failures FAILED" : 'all passed')."\n";
exit($failures ? 1 : 0);
}
