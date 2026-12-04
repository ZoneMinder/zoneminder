<?php
// The zone editor lets a point be dragged across an edge. The browser check
// exists, but the server has to reject the same shapes, so its self
// intersection test must agree with the browser for polygons with vertical
// edges too. The old linesIntersect() computed a vertical intersection as
// (slope * x) * intercept and used an undefined slope when both edges were
// vertical, which made it reject valid polygons and miss real crossings.
//
// The helpers are taken from web/includes/functions.php by name, since that
// file needs the generated config to be included.
//
//   php tests/php/test_zone_self_intersect.php

$source = file_get_contents(__DIR__.'/../../web/includes/functions.php');
foreach (array('linesIntersect', 'isSelfIntersecting') as $name) {
  if (!preg_match('/^(?:\/\/[^\n]*\n)*function '.$name.'\(.*?^}\n/ms', $source, $m)) {
    echo "not ok - $name not found in functions.php\n";
    exit(1);
  }
  eval($m[0]);
}
$debug = false;

$passes = 0;
$failures = 0;
function check($name, $actual, $expected) {
  global $passes, $failures;
  if ($actual === $expected) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "not ok - $name: expected ".var_export($expected, true).', got '.var_export($actual, true)."\n";
  }
}

function points($pairs) {
  return array_map(function($p) { return array('x' => $p[0], 'y' => $p[1]); }, $pairs);
}

check('a square is not self intersecting',
  isSelfIntersecting(points(array(array(0, 0), array(100, 0), array(100, 100), array(0, 100)))),
  false);
check('a point added on an edge is not self intersecting',
  isSelfIntersecting(points(array(array(0, 0), array(50, 0), array(100, 0), array(100, 100), array(0, 100)))),
  false);
check('a bow tie is self intersecting',
  isSelfIntersecting(points(array(array(0, 0), array(100, 100), array(100, 0), array(0, 100)))),
  true);
check('a crossing of a vertical edge is self intersecting',
  isSelfIntersecting(points(array(array(5, 10), array(5, 20), array(10, 20), array(0, 10)))),
  true);
check('a valid polygon with vertical edges is not self intersecting',
  isSelfIntersecting(points(array(array(0, 0), array(3, 5), array(3, 1), array(8, 6), array(2, 5)))),
  false);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
