<?php
// The web editor refuses a zone whose edges cross (includes/actions/zone.php), but the API stored it.
// The Coords rules now refuse it with the reason.
//   php tests/php/test_api_zone_self_intersecting.php

class App { public static function uses($class, $package) {} }
class AppModel {}

require_once __DIR__.'/../../web/api/app/Model/Zone.php';

$passes = 0;
$failures = 0;
function check($ok, $what) {
  global $passes, $failures;
  if ($ok) { $passes++; echo "ok - $what\n"; } else { $failures++; echo "not ok - $what\n"; }
}

function refusal($coords) {
  $model = new Zone();
  foreach ($model->validate['Coords'] as $rule) {
    $name = $rule['rule'];
    $ok = $name === 'notBlank' ? trim((string)$coords) !== '' : $model->$name(array('Coords' => $coords));
    if (!$ok) return $rule['message'];
  }
  return null;
}

check(refusal('0,0 100,100 100,0 0,100') === 'Zone Coords must not have edges that cross', 'a bow tie is refused with the reason');
check(refusal('0,0 100,0 100,100 0,100') === null, 'a square is accepted');
check(refusal('0,0 100,0 50,50 100,100 0,100') === null, 'a concave polygon is accepted');
check(refusal('0.00,0.00 100.00,100.00 100.00,0.00 0.00,100.00') !== null, 'a bow tie with decimals is refused');
check(refusal('0,0 100,0 100,100 0,100 50,0') !== null, 'a vertex touching an edge is refused');
check((new Zone())->simplePolygon(array('Coords' => null)) === true, 'null passes the rule');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
