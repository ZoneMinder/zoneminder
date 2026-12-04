<?php
// Filter::Events() added the filter's own ASC/DESC after the last sort part
// even when that part already named one. A saved filter with sort_field
// "Id DESC" is valid (isValidSortExpression accepts it, ajax/events.php and the
// filterdebug modal keep the direction), but Events(), used by the report view,
// ran "ORDER BY E.Id DESC ASC", which the database rejects, so the report
// showed no events.
//
// Run as: php tests/php/test_filter_events_sort_direction.php

namespace ZM;

$failures = 0;
function check($name, $ok) {
  global $failures;
  if (!$ok) $failures++;
  echo ($ok ? 'ok - ' : 'FAIL - ').$name."\n";
}

$stubdir = sys_get_temp_dir().'/zm_filter_events_sort_direction_stubs_'.getmypid();
@mkdir($stubdir, 0700, true);
foreach (array('database.php', 'Monitor.php') as $stub) {
  file_put_contents($stubdir.'/'.$stub, "<?php\n");
}
set_include_path($stubdir.PATH_SEPARATOR.__DIR__.'/../../web/includes'.PATH_SEPARATOR.get_include_path());

if (!defined('STRF_FMT_DATETIME_DB')) define('STRF_FMT_DATETIME_DB', 'Y-m-d H:i:s');
define('ZM_WEB_EVENT_SORT_FIELD', 'StartDateTime');
define('ZM_WEB_EVENT_SORT_ORDER', 'asc');
function dbEscape($s) { return "'".addslashes($s)."'"; }
function Warning($s) { }
function Error($s)   { }
function Debug($s)   { }
function Info($s)    { }
function translate($s) { return $s; }
function jsonEncode($v) { return json_encode($v); }
function jsonDecode($v) { return json_decode($v, true); }
$last_sql = null;
function dbQuery($sql) { global $last_sql; $last_sql = $sql; return false; }

require_once __DIR__.'/../../web/includes/Filter.php';

function order_by($sort_field, $sort_asc) {
  global $last_sql;
  $last_sql = null;
  $f = new Filter();
  $f->Query(array('terms'=>array(), 'sort_field'=>$sort_field, 'sort_asc'=>$sort_asc));
  $f->Events();
  if ($last_sql === null) return null;
  return preg_match('/ORDER BY\s+(.*?)\s*$/s', $last_sql, $m) ? $m[1] : '';
}

// A last part that names its direction keeps it, and nothing follows it.
check('Id DESC, sort_asc 1', order_by('Id DESC', 1) === 'E.Id DESC');
check('Id DESC, sort_asc 0', order_by('Id DESC', 0) === 'E.Id DESC');
check('StartDateTime ASC, sort_asc 0', order_by('StartDateTime ASC', 0) === 'E.StartDateTime ASC');
check('lower case direction', order_by('Name desc', 1) === 'E.Name desc');
check('IS NOT NULL then direction', order_by('EndDateTime IS NOT NULL DESC', 1) === 'E.EndDateTime IS NOT NULL DESC');
check('mapped column keeps its direction', order_by('MonitorName DESC', 1) === 'M.Name DESC');
check('only the last part names a direction', order_by('Id, Name DESC', 1) === 'E.Id, E.Name DESC');
check('every part names a direction', order_by('Id DESC, Name ASC', 0) === 'E.Id DESC, E.Name ASC');

// Without a direction on the last part the filter's own direction is used.
check('plain column, ascending', order_by('StartDateTime', 1) === 'E.StartDateTime ASC');
check('plain column, descending', order_by('Notes', 0) === 'E.Notes DESC');
check('earlier part names a direction', order_by('StartDateTime DESC, Id', 1) === 'E.StartDateTime DESC, E.Id ASC');
check('IS NOT NULL idiom', order_by('EndDateTime IS NOT NULL, EndDateTime', 0) === 'E.EndDateTime IS NOT NULL, E.EndDateTime DESC');
check('Tags subquery gets the direction', preg_match('/\)\s+ASC$/', (string)order_by('Tags', 1)) === 1);
check('Tags DESC subquery keeps it', preg_match('/\)\s+DESC$/', (string)order_by('Tags DESC', 1)) === 1 && substr_count((string)order_by('Tags DESC', 1), 'DESC') === 1);

exit($failures ? 1 : 0);
