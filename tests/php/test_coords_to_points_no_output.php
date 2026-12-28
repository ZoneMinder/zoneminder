<?php
// coordsToPoints() parses a zone's Coords and returns false for a string that
// is not a polygon. It used to echo the offending Coords back into the
// caller's response. That text reached the zone/zones pages and, through the
// API monitor resize (MonitorsController::resizeZones), the JSON body of a
// monitor edit, where it is not JSON. A parser must not write to the response.
//
// Run as: php tests/php/test_coords_to_points_no_output.php [root]

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';

$src = file_get_contents($root.'/web/includes/functions.php');
if ($src === false || !preg_match('/^function coordsToPoints\(.*?^}$/ms', $src, $m)) {
  echo "FAIL coordsToPoints() not found in functions.php\n";
  exit(1);
}
eval($m[0]);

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

// Run the parser and capture whatever it prints.
function parseQuiet($coords, &$out) {
  ob_start();
  $ret = coordsToPoints($coords);
  $out = ob_get_clean();
  return $ret;
}

$out = null;
check('an empty Coords is not a polygon', parseQuiet('', $out), false);
check('an empty Coords prints nothing', $out, '');

$out = null;
check('a string with no points is not a polygon', parseQuiet('not-coords', $out), false);
check('a string with no points prints nothing', $out, '');

$out = null;
$points = parseQuiet('10,10 20,20 30,10', $out);
check('a valid polygon is parsed', count($points), 3);
check('a valid polygon prints nothing', $out, '');

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
