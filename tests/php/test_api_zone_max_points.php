<?php
// Zones.NumCoords is a tinyint unsigned, and beforeSave() writes the number of points into it. An API
// zone add or edit with 256 points or more reached MySQL with NumCoords 256 and answered 500 with
// "Out of range value for column 'NumCoords'". The Coords rules now refuse more than 255 points, so the
// API answers 400 with the reason, as it does for fewer than 3 points.
//
// Runs the Coords rules the way Cake does, one rule at a time, stopping at the first that fails:
//   php tests/php/test_api_zone_max_points.php

class App { public static function uses($class, $package) {} }
class AppModel {}

require_once __DIR__.'/../../web/api/app/Model/Zone.php';

$passes = 0;
$failures = 0;
function check($ok, $what) {
  global $passes, $failures;
  if ($ok) { $passes++; echo "ok - $what\n"; } else { $failures++; echo "not ok - $what\n"; }
}

// The message of the first Coords rule that refuses the value, or null.
function refusal($coords) {
  $model = new Zone();
  foreach ($model->validate['Coords'] as $rule) {
    $name = $rule['rule'];
    if ($name === 'notBlank') {
      $ok = trim((string)$coords) !== '';
    } else {
      $ok = $model->$name(array('Coords' => $coords));
    }
    if (!$ok) return $rule['message'];
  }
  return null;
}

function points($n) {
  $p = array();
  // Points around a circle, so the edges do not cross
  for ($i = 0; $i < $n; $i++) $p[] = sprintf('%.3f,%.3f', 5000 + 4000 * cos(2 * M_PI * $i / $n), 5000 + 4000 * sin(2 * M_PI * $i / $n));
  return implode(' ', $p);
}

check(refusal(points(3)) === null, '3 points are accepted');
check(refusal(points(255)) === null, '255 points are accepted');
check(refusal(points(256)) === 'Zone Coords can have at most 255 points', '256 points are refused with the reason');
check(refusal(points(1000)) === 'Zone Coords can have at most 255 points', '1000 points are refused with the reason');
check(refusal(str_replace(' ', "\n", points(256))) === 'Zone Coords can have at most 255 points', '256 points on separate lines are refused');
check(refusal(points(2)) === 'Zone Coords must be at least 3 points written x,y x,y x,y', '2 points still get the format message');
check(refusal(points(256).' 5') !== null, 'a malformed list is still refused');
$zone = new Zone();
check($zone->maxCoords(array('Coords' => null)) === true, 'the count rule lets null through');
check($zone->maxCoords(array('Coords' => '')) === true, 'the count rule lets an empty string through');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
?>
