<?php
// The export view picks the events from eid or eids in the request and binds them to its
// query. eids[][]=5 made urlencode() throw a TypeError when the selection link for the column
// headers was built, a fatal error. eid[]=5 was bound as an array, an "Array to string
// conversion" warning, and matched "Array", so the view listed no event. A selection that is
// given but holds no usable id (eid[]=5, eid=0, eid=x, eids[][]=9, eids=[]) selects no event:
// the view must not fall back to the filter or to every event, which is one click from an
// export, and the links of its column headers must not either. An id is a string of digits, so
// 0 is one and matches no event. Only a missing or empty eid and eids lists what the view
// listed before: the filter, or every event for a plain ?view=export.
//
// The SQL block is cut out of export.php and run with stubs.
// Run as: php tests/php/test_export_eid_array.php [root]   (root defaults to the repo)

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$functions = file_get_contents($root.'/web/includes/functions.php');
foreach (array('currentSortField', 'sortHeader', 'sortTag', 'parseSort', 'validInt', 'validCardinal', 'validHtmlStr') as $name) {
  if (!preg_match('/^function '.$name.'\(.*?^}\n/ms', $functions, $m)) {
    echo "FAIL - could not find $name in functions.php\n";
    exit(1);
  }
  eval($m[0]);
}
define('ZM_WEB_EVENT_SORT_FIELD', 'StartDateTime');
define('ZM_WEB_EVENT_SORT_ORDER', 'desc');
eval('namespace ZM { function Warning($m) {}
  class Filter {
    public static function parse($f) { return new Filter(); }
    public function querystring() { return "&amp;filter%5BQuery%5D%5Bterms%5D%5B0%5D%5Battr%5D=Id"; }
    public function sql() { return "E.Id > 100"; }
  } }');

class StubUser {
  public $viewable = array();
  public $unviewable = array();
  public function viewableMonitorIds() { return $this->viewable; }
  public function unviewableMonitorIds() { return $this->unviewable; }
}

$source = file_get_contents($root.'/web/skins/classic/views/export.php');
$start = strpos($source, '$monJoinSql = ');
$end = strpos($source, '$results = dbQuery(');
if ($start === false or $end === false) {
  echo "FAIL - could not find the events SQL block in export.php\n";
  exit(1);
}
$block = substr($source, $start, $end - $start);

set_error_handler(function($no, $str) { throw new ErrorException($str); });

// Runs the block for a request; returns the SQL, bound values and selection query, or the error.
function run($block, $request, $viewable = null) {
  global $view, $sortQuery, $sortColumn, $sortOrder, $limitQuery, $user;
  $view = 'export';
  $user = new StubUser();
  // null: the user may view every monitor; a list: only those, the others are unviewable
  if ($viewable !== null) {
    $user->viewable = $viewable;
    $user->unviewable = array(98, 99);
  }
  $_REQUEST = $request;
  try {
    eval($block);
    return array('error' => null, 'sql' => $eventsSql, 'values' => $eventsValues, 'selection' => $selectionQuery);
  } catch (Throwable $e) {
    return array('error' => get_class($e).': '.$e->getMessage(), 'sql' => '', 'values' => null, 'selection' => null);
  }
}

// What the view makes of a request: the WHERE part, the bound values and whether it failed.
function summary($r) {
  $sql = $r['sql'];
  $where = strpos($sql, 'WHERE ') === false ? '' : trim(substr($sql, strpos($sql, 'WHERE ') + 6, strpos($sql, ' ORDER BY') - strpos($sql, 'WHERE ') - 6));
  return array($r['error'], $where, $r['values']);
}

// The query string of the first column header link, as the next request would carry it.
function nextRequest($r) {
  global $view;
  $view = 'export';
  $link = html_entity_decode(sortHeader('Id', '&amp;', $r['selection']));
  parse_str(substr($link, strpos($link, '?') + 1), $params);
  return $params;
}

$nothing = array(null, '0', array());
// Every event, without events of deleted monitors
$all = array(null, 'M.Deleted = false', array());

// Whether a summary() selects no event: a false WHERE, or only ids that are 0.
function selectsNothing($s) {
  if ($s[0] !== null) return false;
  if ($s[1] === '0') return true;
  return count($s[2]) > 0 and count(array_filter($s[2], function($v) { return !is_scalar($v) or !preg_match('/^0+$/', (string)$v); })) == 0;
}

$r = run($block, array('view' => 'export', 'eid' => '5'));
check('eid: one event', array($r['error'], strpos($r['sql'], 'E.Id=?') !== false, $r['values']), array(null, true, array('5')));

$r = run($block, array('view' => 'export', 'eids' => array('5', '9')));
check('eids: selected events', array($r['error'], strpos($r['sql'], 'E.Id IN (?,?)') !== false, $r['values']), array(null, true, array('5', '9')));
check('eids: selection kept for the sort links', $r['selection'], 'eids%5B%5D=5&amp;eids%5B%5D=9');
$next = nextRequest($r);
check('eids: the sort link selects the same events', summary(run($block, $next)), array(null, 'E.Id IN (?,?)', array('5', '9')));

// Bad selections match nothing, and so do the links made from them.
$filterReq = array('Query' => array('terms' => array()));
$bad = array(
  'eid array' => array('eid' => array('5')),
  'eid array of arrays' => array('eid' => array(array('5'))),
  'eid "0"' => array('eid' => '0'),
  'eid int 0' => array('eid' => 0),
  'eid "00"' => array('eid' => '00'),
  'eid a space' => array('eid' => ' '),
  'eid "x"' => array('eid' => 'x'),
  'eid "-1"' => array('eid' => '-1'),
  'eid "5abc"' => array('eid' => '5abc'),
  'eid " 5"' => array('eid' => ' 5'),
  'eid "1.5"' => array('eid' => '1.5'),
  'eid "0" beside a filter' => array('eid' => '0', 'filter' => $filterReq),
  'eid "x" beside a filter' => array('eid' => 'x', 'filter' => $filterReq),
  'eid "0" beside empty eids' => array('eid' => '0', 'eids' => ''),
  'eid "0" beside nested eids' => array('eid' => '0', 'eids' => array(array('9'))),
  'eids of only nested elements' => array('eids' => array(array('9'))),
  'eids of two nested elements' => array('eids' => array(array('9'), array('7'))),
  'eids empty list' => array('eids' => array()),
  'eids a string' => array('eids' => '5'),
  'eids "0" as a string' => array('eids' => '0'),
  'eids int 0' => array('eids' => 0),
  'eids ["x"]' => array('eids' => array('x')),
  'eids ["-1"]' => array('eids' => array('-1')),
  'eids [" "]' => array('eids' => array(' ')),
  'eids [""]' => array('eids' => array('')),
  'eids ["", "x"]' => array('eids' => array('', 'x')),
  'eid array beside good eids' => array('eid' => array('5'), 'eids' => array('7')),
  'eid array beside a filter' => array('eid' => array('5'), 'filter' => $filterReq),
  'eids nested beside a filter' => array('eids' => array(array('9')), 'filter' => $filterReq),
  'eids ["x"] beside a filter' => array('eids' => array('x'), 'filter' => $filterReq),
  'eid empty beside nested eids' => array('eid' => '', 'eids' => array(array('9'))),
  'eid null beside nested eids' => array('eid' => null, 'eids' => array(array('9'))),
);
foreach ($bad as $name => $request) {
  $r = run($block, array('view' => 'export') + $request);
  check("$name: no event", selectsNothing(summary($r)), true);
  check("$name: no filter and no every-event query", strpos($r['sql'], 'E.Id > 100') === false and summary($r)[1] !== 'M.Deleted = false', true);
  $next = nextRequest($r);
  check("$name: the sort link selects no event", selectsNothing(summary(run($block, $next))), true);
  // the link must not be a request that falls through
  check("$name: the sort link names a selection", isset($next['eid']) and $next['eid'] !== '' or !empty($next['eids']), true);
}

// The events list sends eids[]= when nothing is selected: no event, and no event from its sort links.
$r = run($block, array('view' => 'export', 'eids' => array('')));
check('eids[]= : no event', summary($r), $nothing);
check('eids[]= : the sort link keeps it', $r['selection'], 'eids%5B%5D=');

// A bad eid leaves a link that is a plain id 0, and a good one keeps its id.
$r = run($block, array('view' => 'export', 'eid' => 'x'));
check('eid x: the sort link carries eid 0', nextRequest($r)['eid'], '0');
$r = run($block, array('view' => 'export', 'eid' => '-1'));
check('eid -1: the sort link does not become event 1', nextRequest($r)['eid'], '0');
$r = run($block, array('view' => 'export', 'eid' => '0'));
check('eid 0: bound as an id', array($r['error'], $r['sql'] !== '' and strpos($r['sql'], 'E.Id=?') !== false, $r['values'], nextRequest($r)['eid']), array(null, true, array('0'), '0'));
$r = run($block, array('view' => 'export', 'eid' => '00'));
check('eid 00: bound as an id', array($r['error'], $r['values'], nextRequest($r)['eid']), array(null, array('00'), '00'));
$r = run($block, array('view' => 'export', 'eid' => '7'));
check('eid 7: the sort link keeps it', nextRequest($r)['eid'], '7');

// Ids that are not digits are left out of a list; an id of 0 is one.
$r = run($block, array('view' => 'export', 'eids' => array('x', '5', '-1', '9')));
check('eids with bad ids among good: the good are kept', array($r['error'], $r['values'], $r['selection']), array(null, array('5', '9'), 'eids%5B%5D=5&amp;eids%5B%5D=9'));
$r = run($block, array('view' => 'export', 'eids' => array('0', '5')));
check('eids of "0" and "5": both are ids', array($r['error'], $r['values']), array(null, array('0', '5')));
$r = run($block, array('view' => 'export', 'eids' => array('0')));
check('eids of "0": an id that matches no event', array($r['error'], strpos($r['sql'], 'E.Id IN (?)') !== false, $r['values']), array(null, true, array('0')));
$r = run($block, array('view' => 'export', 'eids' => array(5, 9)));
check('eids of integers: ids', array($r['error'], $r['values']), array(null, array('5', '9')));

// A good id beside a nested element is kept.
$r = run($block, array('view' => 'export', 'eids' => array('5', array('9'))));
check('eids with a nested element: the id is kept', array($r['error'], strpos($r['sql'], 'E.Id IN (?)') !== false, $r['values'], $r['selection']), array(null, true, array('5'), 'eids%5B%5D=5'));
$r = run($block, array('view' => 'export', 'eids' => array(array('9'), '5')));
check('eids with a nested element first: the id is kept', array($r['error'], $r['values'], $r['selection']), array(null, array('5'), 'eids%5B%5D=5'));
$r = run($block, array('view' => 'export', 'eid' => '5', 'eids' => array(array('9'))));
check('a good eid beside nested eids still wins', array($r['error'], $r['values']), array(null, array('5')));
$r = run($block, array('view' => 'export', 'eid' => '5', 'eids' => array('7', '8')));
check('a good eid beside good eids still wins', array($r['error'], $r['values']), array(null, array('5')));

// Nothing given lists what it listed before: the filter, or every event.
check('no eid, eids or filter: every event', summary(run($block, array('view' => 'export'))), $all);
check('eid empty string: as missing', summary(run($block, array('view' => 'export', 'eid' => ''))), $all);
check('eid null: as missing', summary(run($block, array('view' => 'export', 'eid' => null))), $all);
check('eids null: as missing', summary(run($block, array('view' => 'export', 'eids' => null))), $all);
check('eids empty string: as missing', summary(run($block, array('view' => 'export', 'eids' => ''))), $all);
check('eid and eids empty: as missing', summary(run($block, array('view' => 'export', 'eid' => '', 'eids' => ''))), $all);
$r = run($block, array('view' => 'export', 'filter' => array('Query' => array('terms' => array()))));
check('a filter alone: the filter selects', array($r['error'], summary($r)[1], $r['values']), array(null, 'M.Deleted = false AND (E.Id > 100)', array()));
$r = run($block, array('view' => 'export', 'eid' => '', 'eids' => '', 'filter' => array('Query' => array('terms' => array()))));
check('empty eid and eids beside a filter: the filter selects', summary($r)[1], 'M.Deleted = false AND (E.Id > 100)');

// A user limited to some monitors, and one who can view none: the limit stays in the join condition
// whatever the selection is. The WHERE holds only the selection, joined by AND, so it cannot widen
// the limit, and the bound values are those of the selection alone, in order.
function joinAndWhere($r) {
  $sql = $r['sql'];
  $w = strpos($sql, ' WHERE ');
  return array(substr($sql, 0, $w), trim(substr($sql, $w + 7, strpos($sql, ' ORDER BY') - $w - 7)));
}
$joinFor = function($ids) { return 'SELECT E.*,M.Name AS MonitorName FROM Monitors AS M INNER JOIN Events AS E on (M.Id = E.MonitorId AND M.Id IN ('.$ids.'))'; };
$cases = array(
  'eid 5' => array(array('eid' => '5'), 'E.Id=?', array('5')),
  'eids 5 and 9' => array(array('eids' => array('5', '9')), 'E.Id IN (?,?)', array('5', '9')),
  'eid 0' => array(array('eid' => '0'), 'E.Id=?', array('0')),
  'eid x' => array(array('eid' => 'x'), '0', array()),
  'eid list' => array(array('eid' => array('5')), '0', array()),
  'eids nested' => array(array('eids' => array(array('9'))), '0', array()),
  'eids empty list' => array(array('eids' => array()), '0', array()),
  'eids[]=' => array(array('eids' => array('')), '0', array()),
  'nothing given' => array(array(), 'M.Deleted = false', array()),
  'a filter' => array(array('filter' => $filterReq), 'M.Deleted = false AND (E.Id > 100)', array()),
);
foreach (array('limited user' => array(array(3, 4), '3,4'), 'user who views none' => array(array(), '0')) as $who => $u) {
  foreach ($cases as $name => $c) {
    $r = run($block, array('view' => 'export') + $c[0], $u[0]);
    check("$who, $name: the limit is in the join, the selection alone in the WHERE", array($r['error'], joinAndWhere($r), $r['values']), array(null, array($joinFor($u[1]), $c[1]), $c[2]));
    check("$who, $name: no OR in the WHERE", stripos(joinAndWhere($r)[1], ' or ') === false, true);
    $r2 = run($block, nextRequest($r), $u[0]);
    check("$who, $name: the sort link keeps the limit", joinAndWhere($r2)[0], $joinFor($u[1]));
    if ($c[1] === '0') check("$who, $name: the sort link selects no event", selectsNothing(array($r2['error'], joinAndWhere($r2)[1], $r2['values'])), true);
  }
}

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
