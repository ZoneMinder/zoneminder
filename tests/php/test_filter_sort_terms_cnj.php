<?php
// Filter::sort_terms() moves terms around. A term that was first has no cnj,
// so when it ends up after another term and is not in the sort list it must
// get one, or Filter::tree() (used by the timeline links) cannot build the
// expression.
//
// Moving a term past an "or" or a bracket changes which events match, so a
// filter that has one is left in the order it came in.
//
// Run as: php tests/php/test_filter_sort_terms_cnj.php

namespace ZM;

$failures = 0;
$errors = array();

function check($name, $ok) {
  global $failures;
  if (!$ok) $failures++;
  echo ($ok ? 'ok - ' : 'FAIL - ').$name."\n";
}

$stubdir = sys_get_temp_dir().'/zm_filter_sort_terms_stubs_'.getmypid();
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
function Error($s)   { global $errors; $errors[] = $s; }
function Debug($s)   { }
function Info($s)    { }
function translate($s) { return $s; }
function jsonEncode($v) { return json_encode($v); }
function jsonDecode($v) { return json_decode($v, true); }

require_once __DIR__.'/../../web/includes/Filter.php';

$sort = array('Group','Monitor','StartDateTime','EndDateTime','Notes','Tags','Archived');

function make($terms) {
  $f = new Filter();
  $f->Query(array('terms'=>$terms));
  return $f;
}

// The first term is not in the sort list and has no cnj
$f = make(array(
  array('attr'=>'Length', 'op'=>'>=', 'val'=>'10'),
  array('cnj'=>'and', 'attr'=>'StartDateTime', 'op'=>'>=', 'val'=>'2026-08-09 00:00:00'),
));
$f->sort_terms($sort);
$terms = $f->terms();
check('listed term comes first', $terms[0]['attr'] == 'StartDateTime');
check('the moved term got a cnj', $terms[1]['attr'] == 'Length' && $terms[1]['cnj'] == 'and');
$errors = array();
$tree = $f->tree();
check('tree() builds one expression', !$errors && $tree && $tree['data']['type'] == 'cnj');

// An or filter keeps its order, cnjs and meaning (the Execute button can build one)
$f = make(array(
  array('attr'=>'Length', 'op'=>'>=', 'val'=>'10'),
  array('cnj'=>'or', 'attr'=>'Monitor', 'op'=>'=', 'val'=>'1'),
));
$sql_before = $f->sql();
$f->sort_terms($sort);
$terms = $f->terms();
check('or filter: order is kept', $terms[0]['attr'] == 'Length' && $terms[1]['attr'] == 'Monitor');
check('or filter: the or is kept', $terms[1]['cnj'] == 'or' && empty($terms[0]['cnj']));
check('or filter: same sql', $f->sql() === $sql_before);
$errors = array();
$f->tree();
check('or filter: tree() builds one expression', !$errors);

// An or after a listed first term is kept too
$f = make(array(
  array('attr'=>'StartDateTime', 'op'=>'>=', 'val'=>'2026-08-09 00:00:00'),
  array('cnj'=>'or', 'attr'=>'Length', 'op'=>'>=', 'val'=>'10'),
));
$f->sort_terms($sort);
$terms = $f->terms();
check('an existing or is kept', $terms[1]['attr'] == 'Length' && $terms[1]['cnj'] == 'or');

// A bracketed filter keeps its order, cnjs, brackets and meaning
$f = make(array(
  array('attr'=>'Length', 'op'=>'>=', 'val'=>'10'),
  array('cnj'=>'and', 'obr'=>'1', 'attr'=>'Monitor', 'op'=>'=', 'val'=>'1'),
  array('cnj'=>'or', 'attr'=>'Name', 'op'=>'=', 'val'=>'x', 'cbr'=>'1'),
));
$before = $f->terms();
$sql_before = $f->sql();
$f->sort_terms($sort);
check('bracketed filter: terms are unchanged', $f->terms() === $before);
check('bracketed filter: same sql', $f->sql() === $sql_before);
$errors = array();
$f->tree();
check('bracketed filter: tree() builds one expression', !$errors);

// One bracket pair around a single term is enough
$f = make(array(
  array('obr'=>1, 'attr'=>'Length', 'op'=>'>=', 'val'=>'10', 'cbr'=>1),
  array('cnj'=>'and', 'attr'=>'Monitor', 'op'=>'=', 'val'=>'1'),
));
$before = $f->terms();
$f->sort_terms($sort);
check('a bracket on the first term keeps the order', $f->terms() === $before);

// Only the exact cnj and counts as and
$f = make(array(
  array('attr'=>'Length', 'op'=>'>=', 'val'=>'10'),
  array('cnj'=>'OR', 'attr'=>'Monitor', 'op'=>'=', 'val'=>'1'),
));
$before = $f->terms();
$f->sort_terms($sort);
check('a cnj other than and keeps the order', $f->terms() === $before);

// The cnj of the first term is not used, so an or there does not count
$f = make(array(
  array('cnj'=>'or', 'attr'=>'Length', 'op'=>'>=', 'val'=>'10'),
  array('cnj'=>'and', 'attr'=>'Monitor', 'op'=>'=', 'val'=>'1'),
  array('cnj'=>'and', 'attr'=>'Archived', 'op'=>'=', 'val'=>'0'),
));
$f->sort_terms($sort);
$terms = $f->terms();
check('and filter with a stale first cnj is sorted', $terms[0]['attr'] == 'Monitor' && $terms[1]['attr'] == 'Archived' && $terms[2]['attr'] == 'Length');
check('the term that was first joins with and', $terms[2]['cnj'] == 'and');

// The filter holds the same terms() list whether or not anything moved
$f = make(array(array('attr'=>'Length', 'val'=>'1', 'cnj'=>array('or')), array('cnj'=>'or', 'attr'=>'Monitor', 'val'=>'1')));
check('kept filter: sort_terms returns nothing', $f->sort_terms($sort) === null);
check('kept filter: stored terms are the terms() list', $f->Query()['terms'] === $f->terms());
$f = make(array(array('attr'=>'Length', 'val'=>'1', 'cnj'=>array('or')), array('cnj'=>'and', 'attr'=>'Monitor', 'val'=>'1')));
check('sorted filter: sort_terms returns nothing', $f->sort_terms($sort) === null);
check('sorted filter: stored terms are the terms() list', $f->Query()['terms'] === $f->terms());

// A listed term with no cnj still gets and; an empty cnj counts as none
$f = make(array(
  array('attr'=>'Archived', 'op'=>'=', 'val'=>'0'),
  array('cnj'=>'', 'attr'=>'Monitor', 'op'=>'=', 'val'=>'1'),
));
$f->sort_terms($sort);
$terms = $f->terms();
check('sorted order', $terms[0]['attr'] == 'Monitor' && $terms[1]['attr'] == 'Archived');
check('listed terms have a cnj', $terms[1]['cnj'] == 'and');

// One term alone and no terms are left as they are
$f = make(array(array('attr'=>'Length', 'op'=>'>=', 'val'=>'10')));
$f->sort_terms($sort);
check('a single term gets no cnj', !isset($f->terms()[0]['cnj']));
$f = make(array());
$f->sort_terms($sort);
check('no terms stay empty', count($f->terms()) == 0);

@unlink($stubdir.'/database.php');
@unlink($stubdir.'/Monitor.php');
@rmdir($stubdir);
echo $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
