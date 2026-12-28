<?php
// The Map view is only offered when ZM_OPT_USE_GEOLOCATION is on: getMapHTML()
// hides the navbar item and the monitor form hides the Location tab. Opening
// the view directly still rendered the map and loaded Map.js with the tile
// provider and access token, so geolocation off did not actually turn the map
// off. The view has to refuse itself like the other permission-gated views.
//
// Run as: php tests/php/test_map_view_geolocation_disabled.php [repo root]

define('ZM_OPT_USE_GEOLOCATION', false);

class StopRequest extends Exception {}

$root = $argv[1] ?? dirname(__DIR__, 2);

function translate($s) { return $s; }
function xhtmlHeaders($file, $title) {
  $GLOBALS['rendered'] = true;
  throw new StopRequest('rendered');
}
function getBodyTopHTML() {
  $GLOBALS['rendered'] = true;
  throw new StopRequest('rendered');
}
function getNavBarHTML() { return ''; }
function output_script_if_exists($files, $skin = true) {}
function output_link_if_exists($files, $skin = true) {}
function xhtmlFooter() {}

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) {
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

$GLOBALS['rendered'] = false;
$view = null;
try {
  include $root.'/web/skins/classic/views/map.php';
} catch (StopRequest $e) {
}

check('the map view does not render with geolocation off', $GLOBALS['rendered'], false);
check('the map view switches to the error view', $view, 'error');

echo "\n".($failures ? "FAILURES: $failures\n" : "All passed\n");
exit($failures ? 1 : 0);
