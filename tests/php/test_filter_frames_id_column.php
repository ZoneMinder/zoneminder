<?php
// A filter term with attr FramesId is accepted by FilterTerm::is_valid_attr(),
// but sql_attr() had no case for it, so it fell through to
// <tablename>.<attr> and emitted F.FramesId. Frames has FrameId, not FramesId,
// so the filter SQL failed with "Unknown column". FramesId must map to
// F.FrameId, just as the neighbouring FramesEventId maps to F.EventId.
//
// Run as: php tests/php/test_filter_frames_id_column.php

namespace ZM;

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

check('FramesId is a valid attr', FilterTerm::is_valid_attr('FramesId'), true);

$sql = term_sql(array('tablename'=>'F', 'attr'=>'FramesId', 'op'=>'=', 'val'=>'12'));
check('FramesId maps to the F.FrameId column', strpos($sql, 'F.FrameId') !== false, true);
check('FramesId never names F.FramesId', strpos($sql, 'F.FramesId') === false, true);

$sql = term_sql(array('tablename'=>'F', 'attr'=>'FramesId', 'op'=>'>=', 'val'=>'3'));
check('FramesId comparison uses F.FrameId', strpos($sql, 'F.FrameId >=') !== false, true);

// The neighbouring mapped attr keeps working.
check('FramesEventId still maps to F.EventId',
  strpos(term_sql(array('tablename'=>'F', 'attr'=>'FramesEventId', 'op'=>'=', 'val'=>'7')), 'F.EventId') !== false, true);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
