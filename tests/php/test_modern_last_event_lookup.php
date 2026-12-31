<?php
// The modern skin's console and workspace called ZM\Event::findOne(), which does not exist, for a
// camera with Analysing and Decoding both None: the page answered 500.
// Every static lookup a modern view makes on Event or Monitor has to exist.
//
// Run as: php tests/php/test_modern_last_event_lookup.php

$web = dirname(__DIR__, 2).'/web';
$failures = 0;
function check($n, $ok) {
  global $failures;
  if ($ok) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n\n"; }
}

$methods = array();
foreach (array('Object', 'Event', 'Monitor') as $class) {
  preg_match_all('/static\s+(?:public\s+)?function\s+&?(\w+)/i', file_get_contents("$web/includes/$class.php"), $m);
  $methods[$class] = $m[1];
}

foreach (glob("$web/skins/modern/views/*.php") as $file) {
  $view = basename($file);
  $src = file_get_contents($file);
  preg_match_all('/ZM\\\\(Event|Monitor)::(\w+)\(/', $src, $calls, PREG_SET_ORDER);
  foreach ($calls as $c) {
    check("$view: $c[1]::$c[2]() exists", in_array($c[2], array_merge($methods[$c[1]], $methods['Object'])));
  }
}
exit($failures ? 1 : 0);
