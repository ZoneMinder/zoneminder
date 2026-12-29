<?php
// The montage page wrote a layout's stored positions into its script as they were saved,
// so a string in them could close the script and add its own markup.
// refs GHSA-r44j-mvj8-cg9w
//
// Run as: php tests/php/test_montage_layout_script.php

error_reporting(E_ALL & ~E_DEPRECATED);
$web = __DIR__.'/../../web';
$failures = 0;
function check($name, $cond) {
  global $failures;
  if ($cond) echo "ok - $name\n"; else { $failures++; echo "FAIL - $name\n"; }
}
preg_match('/^function validJsStr\(.*?^}/ms', file_get_contents("$web/includes/functions.php"), $m) or die("no validJsStr\n");
eval($m[0]);
class Layout {
  private $p;
  function __construct($p) { $this->p = $p; }
  function Id() { return 1; }
  function Name() { return 'Wide'; }
  function Positions() { return $this->p; }
}
$src = file_get_contents("$web/skins/classic/views/js/montage.js.php");
preg_match('/<\?php\s*global \$layouts;.*?\/\/ end foreach layout/s', $src, $m) or die("no layouts block\n");
function positions($stored) {
  global $layouts, $m;
  $layouts = array(new Layout($stored));
  ob_start();
  eval('?>'.$m[0]);
  $js = ob_get_clean();
  preg_match('/"Positions":\s*(.*)}\s*;/s', $js, $p) or die("no positions in $js\n");
  return array($js, trim($p[1]));
}

$good = '{ "default":{"float":"left", "width":"33.3%"}, "mId_1":{"top":"0px"} }';
list($js, $p) = positions($good);
check('stored positions keep their values', json_decode($p, true) === json_decode($good, true));
$bad = '{"default":{"float":"</script><script>alert(1)</script>"}}';
list($js, $p) = positions($bad);
check('a string cannot close the script', stripos($js, '</script') === false);
check('and still reads back the same', json_decode($p, true) === json_decode($bad, true));
foreach (array('nothing stored' => null, 'text that is not JSON' => 'x', 'an empty string' => '') as $name => $stored) {
  list($js, $p) = positions($stored);
  check("$name gives an empty layout", $p === '{}');
}
exit($failures ? 1 : 0);
