<?php
// Zone::validCoords() passed non-string values straight to preg_match(),
// causing a PHP 8 TypeError instead of returning false.
//
// Run as: php tests/php/test_zone_valid_coords.php

class App { static function uses($a, $b) {} }
class AppModel {}

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
require_once $root.'/web/api/app/Model/Zone.php';

$zone = new Zone();
$failures = 0;

function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

check('null is allowed', $zone->validCoords(array('Coords' => null)), true);
check('empty string is allowed', $zone->validCoords(array('Coords' => '')), true);
check('valid triangle passes', $zone->validCoords(array('Coords' => '0,0 10,0 10,10')), true);
check('invalid string fails', $zone->validCoords(array('Coords' => '0,0 10,0')), false);
check('array fails without TypeError', $zone->validCoords(array('Coords' => array('0,0 10,0 10,10'))), false);
check('integer fails without TypeError', $zone->validCoords(array('Coords' => 123)), false);
check('object fails without TypeError', $zone->validCoords(array('Coords' => new stdClass())), false);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
