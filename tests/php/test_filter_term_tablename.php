<?php
// Security regression test: a filter term must not reach columns of the Monitors table.
//
// An attr that FilterTerm::sql_attr() doesn't know is used as <tablename>.<attr>, and the event
// queries join Monitors AS M. With M allowed as a tablename, a term on M.Path or M.Pass let a
// user with Events=View test a hidden monitor's camera credentials through the event counts.
// M is no longer accepted and falls back to E, like any other unknown tablename.
//
// Run as: php tests/php/test_filter_term_tablename.php

namespace ZM;

// Stubs for FilterTerm.php dependencies
if (!defined('STRF_FMT_DATETIME_DB')) define('STRF_FMT_DATETIME_DB', 'Y-m-d H:i:s');
function dbEscape($s) { return "'".addslashes($s)."'"; }
function Warning($s) { /* noop */ }
function Error($s)   { /* noop */ }
function Debug($s)   { /* noop */ }
function translate($s) { return $s; }
if (!class_exists('\ZM\Group')) {
  class Group {
    public function __construct($v=null) {}
    public function MonitorIds() { return array(); }
  }
}

require_once __DIR__.'/../../web/includes/FilterTerm.php';

$failures = 0;
$passes = 0;

function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

function term_sql($term) {
  return (new FilterTerm(null, $term, 0))->sql();
}

foreach (array('Path', 'Pass', 'User', 'ControlAddress') as $col) {
  $sql = term_sql(array('tablename'=>'M', 'attr'=>$col, 'op'=>'LIKE', 'val'=>'rtsp%'));
  check("M.$col is not reachable", strpos($sql, 'M.'.$col) === false, true);
  check("M.$col falls back to E", strpos($sql, 'E.'.$col) !== false, true);
}

// The monitor columns filters use keep working through their own attrs.
check('MonitorName still maps to M.Name',
  strpos(term_sql(array('attr'=>'MonitorName', 'op'=>'=', 'val'=>'front')), 'M.Name') !== false, true);
check('MonitorServerId still maps to M.ServerId',
  strpos(term_sql(array('attr'=>'MonitorServerId', 'op'=>'=', 'val'=>'1')), 'M.ServerId') !== false, true);

// Tablenames other callers set are unchanged.
check('Snapshots tablename kept',
  strpos(term_sql(array('tablename'=>'Snapshots', 'attr'=>'Description', 'op'=>'LIKE', 'val'=>'%x%')), 'Snapshots.Description') !== false, true);
check('E tablename kept',
  strpos(term_sql(array('tablename'=>'E', 'attr'=>'Notes', 'op'=>'LIKE', 'val'=>'%x%')), 'E.Notes') !== false, true);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
