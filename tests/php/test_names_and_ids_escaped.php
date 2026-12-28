<?php
// Names and ids that reached pages unescaped: the monitor and zone names in the zone and
// plugin headings, the server's fields in its modal, and a filter[Id] sent alongside Id.
// Also detaintPath(), which took '://' out only once, so '::////' became '://'.
// refs GHSA-72c3-g86w-f587 GHSA-wqmm-rmvc-pc7r GHSA-wgqf-6fjf-7gxw
//
// Run as: php tests/php/test_names_and_ids_escaped.php

error_reporting(E_ALL & ~E_DEPRECATED);
$web = __DIR__.'/../../web';
$bad = '"><script>x</script>\'';
$failures = 0;
function check($name, $cond) {
  global $failures;
  if ($cond) echo "ok - $name\n"; else { $failures++; echo "FAIL - $name\n"; }
}
foreach (array('validInt', 'validJsStr', 'validHtmlStr', 'detaintPath') as $f) {
  preg_match('/^function '.$f.'\(.*?^}/ms', file_get_contents("$web/includes/functions.php"), $m) or die("no $f\n");
  eval($m[0]);
}
function translate($s) { return $s; }

// Stands in for a monitor, server or filter whose every field is hostile.
class Hostile {
  function __call($fn, $args) { return $GLOBALS['bad']; }
}
// Runs the PHP lines of a file that match a pattern, and gives what they print.
function render($file, $pattern, $vars) {
  $lines = preg_grep($pattern, file($file));
  if (!$lines) die("nothing matches $pattern in $file\n");
  extract($vars);
  ob_start();
  eval('?>'.implode('', $lines));
  return ob_get_clean();
}
function clean($html) { return strpos($html, '<script') === false and strpos($html, $GLOBALS['bad']) === false; }

$vars = array('monitor' => new Hostile(), 'Server' => new Hostile(), 'filter' => new Hostile(), 'plugin' => 'p', 'newZone' => array('Name' => $bad));
check('zone heading', clean(render("$web/skins/classic/views/zone.php", '/<h2>/', $vars)));
check('plugin heading', clean(render("$web/skins/classic/views/plugin.php", '/<h2>/', $vars)));
$modal = render("$web/ajax/modals/server.php", '/modal-title|name="newServer\[(Name|Protocol|Hostname|Port|PathTo\w+)\]/', $vars);
check('server modal', substr_count($modal, 'newServer[') == 7 and clean($modal));
check('filter id in the page', clean(render("$web/skins/classic/views/filter.php", '/echo [^;]*\$filter->Id\(\)\)? \?>/', $vars)));
check('filter id in the script', clean(render("$web/skins/classic/views/js/filter.js.php", '/\$filter->Id\(\)/', $vars)));

preg_match('/^\$fid = 0;\n(.*?)^\$filter = null;/ms', file_get_contents("$web/skins/classic/views/filter.php"), $m) or die("no fid block\n");
foreach (array(
  array('filter[Id] alone', array('filter' => array('Id' => "3$bad")), '3', '3'),
  array('filter[Id] with Id', array('Id' => '5', 'filter' => array('Id' => $bad)), '5', '5'),
  array('Id alone', array('Id' => "5$bad"), '5', null),
  array('neither', array(), 0, null),
) as $c) {
  $_REQUEST = $c[1];
  $fid = 0;
  eval($m[1]);
  check("$c[0]: only digits reach the filter", $fid === $c[2] and ($_REQUEST['filter']['Id'] ?? null) === $c[3]);
}

foreach (array('php://filter/x' => 'phpfilter/x', 'php::////filter' => 'phpfilter', 'a:::///////b' => 'ab', '..././etc' => 'etc', '/var/x' => 'var/x', 'css/a.css' => 'css/a.css') as $in => $want) {
  $got = detaintPath($in);
  check("detaintPath($in)", strpos($got, '://') === false and strpos($got, '../') === false and ($in != 'css/a.css' or $got === $want));
}
exit($failures ? 1 : 0);
