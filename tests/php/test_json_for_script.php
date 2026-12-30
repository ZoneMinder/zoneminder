<?php
// jsonForScript() prints a value into a <script> block. json_encode() alone leaves
// "<!--<script>" as it is, and "</script>" too with JSON_UNESCAPED_SLASHES, so a name with
// one in it changed where the block ends. It also returns false for invalid UTF-8, which
// prints nothing and breaks the script.
// Run as: php tests/php/test_json_for_script.php

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

require_once __DIR__.'/fixtures/json_for_script.php';

$values = array(
  'a script end tag' => 'Front</script><script>alert(1)</script>',
  'a script inside a comment' => '<!--<script>',
  'quotes and an ampersand' => "Bob's \"R&D\" door",
  'a backslash and a newline' => "a\\b\nc",
  'accents' => 'Türklingel',
  'a URL' => 'http://zm.lan:8088/janus',
  'an integer' => 5,
  'a boolean' => false,
  'null' => null,
  'a list' => array('a', '<b>'),
  'a map' => array('Name' => "</script>'", 'Id' => 1),
);
foreach ($values as $name => $value) {
  $js = jsonForScript($value);
  check("$name reads back the same", json_decode($js, true), $value);
  check("$name has no <, >, & or '", strpbrk($js, "<>&'"), false);
}
check('invalid UTF-8 is substituted', json_decode(jsonForScript("bad\xB1name")), "bad\u{FFFD}name");

// skin.js.php prints every server with to_json(). Object.php needs a database, so only the
// method is loaded.
preg_match('/^  public function to_json\(.*?^  }\n/ms',
  file_get_contents(__DIR__.'/../../web/includes/Object.php'), $m);
eval('class FakeServer { public $defaults = array("Name" => ""); public $Name; '.$m[0].' }');
$server = new FakeServer();
$server->Name = '<!--<script>';
check('to_json() keeps the name', json_decode($server->to_json(), true)['Name'], '<!--<script>');
check('to_json() has no <', strpos($server->to_json(), '<'), false);

// The aspect ratio is a text field. The other two are lists on the Options page, but any
// text can be stored for them. Only the line that prints each one is run.
define('ZM_WEB_FILTER_SETTINGS_POSITION', "</script>'");
define('ZM_DEFAULT_ASPECT_RATIO', "<!--<script>'");
define('ZM_WEB_EVENTS_VIEW', '</script>');
foreach (array(
  'js/skin.js.php' => array('filter_settings_position', ZM_WEB_FILTER_SETTINGS_POSITION),
  'views/js/monitor.js.php' => array('defaultAspectRatio', ZM_DEFAULT_ASPECT_RATIO),
  'views/js/console.js.php' => array('ZM_WEB_EVENTS_VIEW', ZM_WEB_EVENTS_VIEW),
) as $file => list($const, $value)) {
  preg_match("/^(?:const|var) $const = (.*);$/m", file_get_contents(__DIR__.'/../../web/skins/classic/'.$file), $m);
  ob_start();
  eval('?>'.$m[1]);
  $js = ob_get_clean();
  check("$const reads back the same", json_decode($js, true), $value);
  check("$const has no <", strpos($js, '<'), false);
}

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
