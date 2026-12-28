<?php
// A filter taken from the request (events, montage review and timeline views, the events ajax)
// can carry a list where a term field holds one value, such as filter[Query][terms][1][cnj][]=and.
// A list in cnj reached array_key_exists() as a key, a list in attr reached urlencode(), both a
// TypeError, a list in collate put "Array" into the SQL, and a list nested in val put "Array"
// into the compared value, each with an "Array to string conversion" warning on the way. Flat
// lists in val and every ordinary term are kept. A list in sort_field, sort_asc or skip_locked went
// into the filter's links as "sort_asc=Array". A val made only of lists, or a list in attr, is a
// term that matches nothing: it must not turn into an empty value or a dropped term, which would
// leave the filter with one condition fewer.
//
// Run as: php tests/php/test_filter_term_list_fields.php

namespace ZM;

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

$stubdir = sys_get_temp_dir().'/zm_filter_term_list_stubs_'.getmypid();
@mkdir($stubdir, 0700, true);
foreach (array('database.php', 'Monitor.php') as $stub) {
  file_put_contents($stubdir.'/'.$stub, "<?php\n");
}
set_include_path($stubdir.PATH_SEPARATOR.__DIR__.'/../../web/includes'.PATH_SEPARATOR.get_include_path());

define('ZM_WEB_EVENT_SORT_FIELD', 'StartDateTime');
define('ZM_WEB_EVENT_SORT_ORDER', 'asc');
if (!defined('STRF_FMT_DATETIME_DB')) define('STRF_FMT_DATETIME_DB', 'Y-m-d H:i:s');
function dbEscape($s) { return "'".addslashes($s)."'"; }
function Warning($s) {}
function Error($s) {}
function Debug($s) {}
function Info($s) {}
function translate($s) { return $s; }
function jsonEncode($v) { return json_encode($v); }
function jsonDecode($v) { return json_decode($v, true); }
class Group {
  public function __construct($v=null) {}
  public function MonitorIds() { return array(); }
}

require_once __DIR__.'/../../web/includes/Filter.php';

set_error_handler(function($no, $str) { throw new \ErrorException($str); });

// A block that raises counts as one failure, so the run still reaches the end on code that throws.
function section($name, $fn) {
  try {
    $fn();
  } catch (\Throwable $e) {
    check($name, get_class($e).': '.$e->getMessage(), 'no exception');
  }
}

function norm($s) { return trim(preg_replace('/\s+/', ' ', $s)); }

// What the filter makes of the terms: its SQL, its query string and its tree, or the failure.
function outcome($terms) {
  try {
    $f = new Filter();
    $f->Query(array('terms' => $terms));
    $f->querystring();
    $f->tree();
    return norm($f->sql());
  } catch (\Throwable $e) {
    return get_class($e).': '.$e->getMessage();
  }
}

$first = array('attr' => 'Id', 'op' => '=', 'val' => '5');
$second = array('cnj' => 'and', 'attr' => 'Id', 'op' => '=', 'val' => '7');

check('ordinary terms are unchanged', outcome(array($first, $second)), "E.Id = '5' and E.Id = '7'");
check('a list in cnj is ignored', outcome(array($first, array('cnj' => array('and')) + $second)), "E.Id = '5' and E.Id = '7'");
check('a list in attr matches nothing', outcome(array($first, array('attr' => array('Id')) + $second)), "E.Id = '5' and 1=0");
check('a list in op means =', outcome(array($first, array('op' => array('<')) + $second)), "E.Id = '5' and E.Id = '7'");
check('a list in obr and cbr is ignored', outcome(array(array('obr' => array(1), 'cbr' => array(1)) + $first)), "E.Id = '5'");
check('a list in tablename is ignored', outcome(array(array('tablename' => array('E')) + $first)), "E.Id = '5'");
check('a list in collate is ignored', outcome(array(array('collate' => array('utf8mb4_bin')) + $first)), "E.Id = '5'");
check('a flat list in val is kept', outcome(array(array('val' => array('5', '7'), 'op' => 'IN') + $first)), "E.Id IN ('5','7')");
check('an empty list in val is kept', outcome(array(array('val' => array()) + $first)), outcome(array(array('val' => '') + $first)));
check('an empty val adds no condition', outcome(array(array('val' => '') + $first)), '');
check('a missing val adds no condition', outcome(array(array('attr' => 'Id', 'op' => '=')) ), '');
check('a val of null adds no condition', outcome(array(array('val' => null) + $first)), '');
check('a val of [null] adds no condition', outcome(array(array('val' => array(null)) + $first)), '');
check('a val of "0" is a value', outcome(array(array('val' => '0') + $first)), "E.Id = '0'");
check('a val of 0 is a value', outcome(array(array('val' => 0) + $first)), "E.Id = '0'");
check('a val of [0] is a value', outcome(array(array('val' => array(0)) + $first)), "E.Id = '0'");
check('an empty val of a not-equal term adds no condition', outcome(array(array('val' => array(), 'op' => '!=') + $first)), '');

// A val made only of lists matches no event, whatever the operator is. Dropping it would match more.
foreach (array('=', '!=', 'IN', 'NOT IN', '=[]', '![]', 'LIKE', 'NOT LIKE', '=~', '!~', '<', '>=', 'IS', 'IS NOT') as $op) {
  check("a nested list in val matches nothing for op $op", outcome(array(array('val' => array(array('5')), 'op' => $op) + $first)), '1=0');
}
foreach (array('Id', 'Name', 'Notes', 'Cause', 'Tags', 'Group', 'Monitor', 'MonitorName', 'StorageId', 'AlarmFrames', 'CurrentWeekday', 'StartDateTime', 'DateTime', 'EndDate', 'StartTime', 'AlarmedZoneId', 'DiskSpace') as $attr) {
  check("a nested list in val matches nothing for attr $attr", outcome(array(array('val' => array(array('5')), 'attr' => $attr, 'op' => '!=') + $first)), '1=0');
}
check('a list of empty lists in val matches nothing', outcome(array(array('val' => array(array(), array())) + $first)), '1=0');
check('a nested list beside null in val matches nothing', outcome(array(array('val' => array(null, array('5'))) + $first)), '1=0');
check('a doubly nested list in val matches nothing', outcome(array(array('val' => array(array(array('5')))) + $first)), '1=0');
check('a nested list in val of a not-equal term matches nothing', outcome(array(array('val' => array(array('5')), 'op' => '!=') + $first)), '1=0');
check('a nested list beside a value in val is still a value', outcome(array(array('val' => array('5', array('7')), 'op' => 'IN') + $first)), "E.Id IN ('5')");

// Next to other terms, the term that matches nothing stays in its place, so the rest is neither widened nor reshuffled.
$nested = array('attr' => 'Id', 'op' => '=', 'val' => array(array('9')));
$third = array('attr' => 'Id', 'op' => '=', 'val' => '8');
check('and: the term that matches nothing makes the filter match nothing', outcome(array($first, array('cnj' => 'and') + $nested, $second)), "E.Id = '5' and 1=0 and E.Id = '7'");
check('or: the term that matches nothing leaves the other side as it was', outcome(array($first, array('cnj' => 'or') + $nested, $second)), "E.Id = '5' or 1=0 and E.Id = '7'");
check('or at the end', outcome(array($first, $second, array('cnj' => 'or') + $nested)), "E.Id = '5' and E.Id = '7' or 1=0");
check('the nested term first', outcome(array($nested, $second)), "1=0 and E.Id = '7'");
check('the nested term first with an or after it', outcome(array($nested, array('cnj' => 'or') + $second)), "1=0 or E.Id = '7'");
check('the nested term alone', outcome(array($nested)), '1=0');
check('a first term with cnj or and a nested val', outcome(array(array('cnj' => 'or') + $nested, $second)), "1=0 and E.Id = '7'");
check('brackets around the nested term stay balanced', outcome(array(array('obr' => 1) + $first, array('cnj' => 'or', 'cbr' => 1) + $nested, array('cnj' => 'and') + $second)),
  "( E.Id = '5' or 1=0 ) and E.Id = '7'");
check('brackets on the nested term stay balanced', outcome(array($first, array('cnj' => 'or', 'obr' => 1) + $nested, array('cbr' => 1, 'cnj' => 'and') + $second)),
  "E.Id = '5' or ( 1=0 and E.Id = '7' )");
check('a bracket opened and closed on the nested term', outcome(array($first, array('cnj' => 'or', 'obr' => 1, 'cbr' => 1) + $nested, array('cnj' => 'and') + $second)),
  "E.Id = '5' or ( 1=0 ) and E.Id = '7'");
check('two nested terms', outcome(array($nested, array('cnj' => 'or') + $nested)), "1=0 or 1=0");
check('an empty val next to a nested one is still dropped', outcome(array(array('val' => '') + $first, array('cnj' => 'or') + $nested)), "1=0");

$f = new Filter();
$f->Query(array('terms' => array($first, array('cnj' => array('and'), 'obr' => array(1)) + $second)));
check('terms() has no list left in a single-valued field', $f->terms(), array($first, array('attr' => 'Id', 'op' => '=', 'val' => '7')));

// The same for the sort and lock settings of the filter, which go into links as "sort_asc=Array".
$f = new Filter();
$f->Query(array('sort_field' => array('Id'), 'sort_asc' => array('1'), 'skip_locked' => array('1')));
try {
  check('a list in sort_field, sort_asc and skip_locked gives the defaults',
    array($f->sort_field(), $f->sort_asc(), $f->skip_locked(), norm($f->querystring())),
    array('StartDateTime', 1, false, '&amp;filter%5BQuery%5D%5Bsort_asc%5D=1&amp;filter%5BQuery%5D%5Bsort_field%5D=StartDateTime'));
} catch (\Throwable $e) {
  check('a list in sort_field, sort_asc and skip_locked gives the defaults', get_class($e).': '.$e->getMessage(), '');
}
$f = new Filter();
$f->Query(array('sort_field' => 'Id', 'sort_asc' => '0', 'skip_locked' => '1'));
check('scalar sort and lock settings are kept', array($f->sort_field(), $f->sort_asc(), $f->skip_locked()), array('Id', '0', '1'));

// The filter from the request may also come as Query_json, which is not read through Query().
$f = new Filter();
try {
  $f->set(array('Query_json' => array('x')));
  check('a list as Query_json is no query', array($f->Query_json(), $f->terms()), array('', array()));
} catch (\Throwable $e) {
  check('a list as Query_json is no query', get_class($e).': '.$e->getMessage(), '');
}
$f = new Filter();
$f->set(array('Query_json' => '{"terms":[{"attr":"Id","op":"IN","val":[["5"],"7"],"cnj":["and"]}]}'));
check('a nested list beside a value in the val of Query_json is dropped', outcome($f->terms()), "E.Id IN ('7')");
$f = new Filter();
$f->set(array('Query_json' => '{"terms":[{"attr":"Id","op":"!=","val":[["5"]]}]}'));
check('a nested-only val in Query_json matches nothing', outcome($f->terms()), '1=0');

// Every reader of the terms keeps the nested val as a term that matches nothing.
section('the stored query', function() use ($first, $second, $nested) {
  $f = new Filter();
  $f->Query(array('terms' => array($first, array('cnj' => 'and') + $nested)));
  check('terms() keeps a nested val as the no-match value', $f->terms()[1]['val'], FilterTerm::NO_MATCH_VAL);
  check('a nested val is a term that matches nothing', $f->has_no_match_term(), true);
  $g = new Filter();
  $g->Query(array('terms' => array($first, $second)));
  check('the terms of an ordinary filter are not flagged', $g->has_no_match_term(), false);
  check('the stored query holds the no-match value, not an empty one', json_decode($f->Query_json(), true)['terms'][1]['val'], FilterTerm::NO_MATCH_VAL);
  check('a filter with such a term is not saved', array($f->save(), $f->get_last_error()), array(false, 'A filter term has a value that cannot be read.'));
  $f2 = new Filter();
  $f2->Query_json($f->Query_json());
  check('a saved query read back still matches nothing', norm($f2->sql()), "E.Id = '5' and 1=0");
  $f2->terms($f2->terms());
  check('terms() given its own terms keeps the term', norm($f2->sql()), "E.Id = '5' and 1=0");
});

// A link and a form built from the filter carry the term on, and what they carry still matches nothing.
section('the link and the form', function() use ($first, $second, $nested) {
  $f = new Filter();
  $f->Query(array('terms' => array($first, array('cnj' => 'and') + $nested)));
  parse_str($f->querystring('filter', '&'), $parsed);
  check('the link carries the no-match value', $parsed['filter']['Query']['terms'][1]['val'] ?? null, FilterTerm::NO_MATCH_VAL);
  $g = new Filter();
  $g->Query($parsed['filter']['Query'] ?? array());
  check('the filter built from the link matches nothing', norm($g->sql()), "E.Id = '5' and 1=0");
  check('the hidden fields carry the no-match value', strpos($f->hidden_fields(), 'terms][1][val]" value="'.FilterTerm::NO_MATCH_VAL.'"') !== false, true);
});

// The events ajax adds terms from its advanced search the same way.
section('the advanced search', function() {
  $h = new Filter();
  $h->addTerm(array('cnj' => 'and', 'attr' => 'Id', 'op' => 'IN', 'val' => array('5', '7')));
  $h->addTerms(array(array('cnj' => 'and', 'attr' => 'Name', 'op' => 'LIKE', 'val' => array(array('x')))));
  check('an advanced search of only lists matches nothing', norm($h->sql()), "E.Id IN ('5','7') and 1=0");
});

// The timeline builds a tree from the terms and makes its links from the tree.
section('the timeline tree', function() use ($first, $nested) {
  $t = new Filter();
  $t->Query(array('terms' => array($first, array('cnj' => 'and', 'op' => '!=') + $nested)));
  $t->remove_invalid_terms();
  check('remove_invalid_terms keeps the term that matches nothing', count($t->terms()), 2);
  $tree = $t->tree();
  check('the tree of the filter keeps the no-match value', $tree['right']['right']['data']['value'] ?? null, FilterTerm::NO_MATCH_VAL);
});

// The conditions tested in PHP, not in SQL: a term that matches nothing fails them.
section('the conditions tested in PHP', function() {
  $pre = new FilterTerm(null, array('attr' => 'DiskPercent', 'op' => '<', 'val' => FilterTerm::NO_MATCH_VAL), 0);
  $post = new FilterTerm(null, array('attr' => 'ExistsInFileSystem', 'op' => 'IS', 'val' => FilterTerm::NO_MATCH_VAL), 0);
  check('a pre-sql term with a nested val tests false', $pre->test(), false);
  check('a post-sql term with a nested val tests false', $post->test(new \stdClass()), false);
  check('both are valid, so they are kept', array($pre->valid(), $post->valid()), array(true, true));
  $f = new Filter();
  $f->Query(array('terms' => array(array('attr' => 'DiskPercent', 'op' => '<', 'val' => array(array('9'))))));
  check('a pre-sql condition with a nested val is kept', count($f->pre_sql_conditions()), 1);
  $f = new Filter();
  $f->Query(array('terms' => array(array('attr' => 'AlarmFrames', 'op' => '>', 'val' => array(array('9'))))));
  check('a numeric attr with a nested val matches nothing', norm($f->sql()), '1=0');
});

@unlink($stubdir.'/database.php');
@unlink($stubdir.'/Monitor.php');
@rmdir($stubdir);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
