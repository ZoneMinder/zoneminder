<?php
// The console Events column headers link to the events view filtered to the
// monitors the console is listing. When a filter leaves no monitor, the Monitor
// term had an empty value, which FilterTerm drops, so the link opened every
// event. It now names monitor 0, which no event has. With monitors listed the
// link is unchanged.
//
// Run as: php tests/php/test_console_header_no_monitors.php [root]

$root = isset($argv[1]) ? $argv[1] : realpath(__DIR__.'/../..');
$passes = 0;
$failures = 0;

function check($label, $got, $want) {
  global $passes, $failures;
  if ($got === $want) {
    $passes++;
    echo "  ok $label\n";
  } else {
    $failures++;
    echo "  FAIL $label\n";
    echo '    got:  '.var_export($got, true)."\n";
    echo '    want: '.var_export($want, true)."\n";
  }
}

function translate($text) { return $text; }
function canView($area) { return true; }
define('ZM_WEB_EVENTS_VIEW', 'events');

$functions = file_get_contents($root.'/web/includes/functions.php');
if (!preg_match('/^function addFilterTerm\(.*?\n\}/ms', $functions, $m)) {
  echo "Could not find addFilterTerm() in web/includes/functions.php\n";
  exit(1);
}
eval($m[0]);

// parseFilter() normally feeds the terms through ZM\Filter, which sql() drops
// when the value is empty. Record what the header hands to it instead.
function parseFilter(&$filter) {
  $GLOBALS['seen'][] = $filter['Query']['terms'];
  $filter['querystring'] = '';
  return $filter;
}

$src = file_get_contents($root.'/web/skins/classic/views/console.php');
if (!preg_match('/foreach \( array_keys\(\$eventCounts\) as \$i \) \{.*?\} \/\/ end foreach eventCounts/ms', $src, $m)) {
  echo "Could not find the event count header block in web/skins/classic/views/console.php\n";
  exit(1);
}
$block = $m[0];

function header_term($display_ids, $selected_ids) {
  global $block;
  $GLOBALS['seen'] = array();
  $eventCounts = array('Total' => array(
    'title' => 'Events',
    'filter' => array('Query' => array('terms' => array())),
  ));
  $displayMonitorIds = $display_ids;
  $colAllAvailableMonitors = $selected_ids;
  ob_start();
  eval($block);
  ob_end_clean();
  foreach ($GLOBALS['seen'][0] as $term) {
    if (isset($term['attr']) and $term['attr'] == 'Monitor') return $term;
  }
  return null;
}

$term = header_term(array(), array());
check('no displayed monitors limits the header link to monitor 0', $term ? $term['val'] : null, '0');

$term = header_term(array(5), array());
check('one displayed monitor still limits the header link to it', $term ? $term['val'] : null, '5');

$term = header_term(array(5, 7), array(4, 5, 7));
check('several displayed monitors still limits the header link to them', $term ? $term['val'] : null, '5,7');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
