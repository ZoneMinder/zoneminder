<?php
// The filterdebug modal built a filter from the request before it checked anything about the
// user. It needs Events view first. refs GHSA-vvx7-ghpv-jq98
//
// Run as: php tests/php/test_filterdebug_requires_events_view.php

namespace ZM {
class Filter {
  public function __construct($id = null) { $GLOBALS['built']++; }
  public function set($data) { $GLOBALS['built']++; }
  public function canView() { return false; } // stops the modal before it renders
}
}

namespace {
$dir = sys_get_temp_dir().'/zm_filterdebug_'.getmypid();
mkdir($dir.'/includes', 0700, true);
file_put_contents($dir.'/includes/Filter.php', "<?php\n");
set_include_path($dir);
register_shutdown_function(function() use ($dir) { unlink("$dir/includes/Filter.php"); rmdir("$dir/includes"); rmdir($dir); });

function canView($area) { return $GLOBALS['events_view'] and $area == 'Events'; }
function validInt($v) { return (int)$v; }

$failures = 0;
function run($fid, $events_view) {
  $GLOBALS['events_view'] = $events_view;
  $GLOBALS['built'] = 0;
  $_REQUEST = array('fid' => $fid, 'filter' => array('Name' => 'x'));
  $view = 'none';
  include(__DIR__.'/../../web/ajax/modals/filterdebug.php');
  return array($view, $GLOBALS['built'] > 0);
}
foreach (array(
  array('without Events view an unsaved filter is not built', 0, false, array('error', false)),
  array('without Events view a saved filter is not loaded', 5, false, array('error', false)),
  array('with Events view the filter is built and then checked', 0, true, array('error', true)),
) as $c) {
  if (run($c[1], $c[2]) === $c[3]) echo "ok - $c[0]\n"; else { $failures++; echo "FAIL - $c[0]\n"; }
}
exit($failures ? 1 : 0);
}
