<?php
// montagereview.php fit and displayinterval parameters.
//
// The page adapts its display interval in tenths of a millisecond and clicknav()
// sends it back as displayinterval=70.2. The view read it with validCardinal(),
// which drops the dot: 70.2 came back as 702, ten times slower. A value that
// holds no digits (fit=x, displayinterval=, an array) made the page script
// print "var fitMode=;" or "var currentDisplayInterval=;" and fail to parse.
//
// The parameter block is cut out of the view by its markers and run with the
// request set up here, so no database or session is needed.
//
// Run: php tests/php/test_montagereview_display_interval.php   (from the repo root)

$passed = 0;
$failed = 0;
function check($label, $ok, $detail = '') {
  global $passed, $failed;
  if ($ok) {
    $passed++;
    echo "  ok $label\n";
  } else {
    $failed++;
    echo "  FAIL $label $detail\n";
  }
}

// The real helpers
$fn = file_get_contents(__DIR__.'/../../web/includes/functions.php');
foreach (array('validCardinal', 'validNum') as $name) {
  if (!preg_match('/^function '.$name.'\(.*?^}/ms', $fn, $m)) {
    echo "  FAIL could not find $name() in functions.php\n";
    exit(1);
  }
  eval($m[0]);
}

$source = file_get_contents(__DIR__.'/../../web/skins/classic/views/montagereview.php');
$start = strpos($source, "\$fitMode = 1;\n");
$end = strpos($source, "\$minTimeSecs = \$maxTimeSecs = 0;");
if ($start === false || $end === false) {
  echo "  FAIL could not find the parameter block\n";
  exit(1);
}
$block = substr($source, $start, $end - $start);

function run_block($block, $request) {
  $_REQUEST = $request;
  $_COOKIE = array();
  $speeds = array(0, 0.1, 0.25, 0.5, 0.75, 1.0, 1.5, 2, 3, 5, 10, 20, 50);
  return (function() use ($block, $speeds) {
    eval($block);
    return get_defined_vars();
  })();
}

// How the page script prints them: var x=, then the value, then a semicolon.
function printed($v) {
  return (string)$v;
}

$v = run_block($block, array());
check('no displayinterval keeps 100', printed($v['initialDisplayInterval']) === '100');
check('no fit keeps 1', printed($v['fitMode']) === '1');

$v = run_block($block, array('displayinterval' => '70.2'));
check('a fractional interval keeps its fraction', printed($v['initialDisplayInterval']) === '70.2',
  'got '.printed($v['initialDisplayInterval']));

$v = run_block($block, array('displayinterval' => '250'));
check('a whole interval is kept', printed($v['initialDisplayInterval']) === '250');

$v = run_block($block, array('displayinterval' => '0'));
check('0 is kept as it was', printed($v['initialDisplayInterval']) === '0');

foreach (array('' => 'empty', 'abc' => 'text', '-5' => 'negative', '1.2.3' => 'two dots') as $bad => $label) {
  $v = run_block($block, array('displayinterval' => $bad));
  check("$label displayinterval falls back to 100", printed($v['initialDisplayInterval']) === '100',
    'got "'.printed($v['initialDisplayInterval']).'"');
}
$v = run_block($block, array('displayinterval' => array('5')));
check('a list displayinterval falls back to 100', printed($v['initialDisplayInterval']) === '100',
  'got "'.printed($v['initialDisplayInterval']).'"');

$v = run_block($block, array('fit' => '0'));
check('fit=0 is kept', printed($v['fitMode']) === '0');
$v = run_block($block, array('fit' => '1'));
check('fit=1 is kept', printed($v['fitMode']) === '1');

foreach (array('' => 'empty', 'x' => 'text') as $bad => $label) {
  $v = run_block($block, array('fit' => $bad));
  check("$label fit falls back to 1", printed($v['fitMode']) === '1', 'got "'.printed($v['fitMode']).'"');
}
$v = run_block($block, array('fit' => array('0')));
check('a list fit falls back to 1', printed($v['fitMode']) === '1', 'got "'.printed($v['fitMode']).'"');

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
