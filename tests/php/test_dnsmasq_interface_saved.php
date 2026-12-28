<?php
/*
 * Detector for the dnsmasq interface select losing a saved value:
 *  - get_networks() drops lo and an interface may no longer be present, so a
 *    saved interface= value could be missing from the select. The first
 *    interface then showed as selected and Save rewrote the config with it.
 *
 * Run: php tests/php/test_dnsmasq_interface_saved.php [repo root]
 */
namespace ZM {
  function Debug($m) {}
  function Warning($m) { $GLOBALS['warnings'][] = $m; }
}
namespace {
$tests = 0;
$failures = 0;
function check($label, $cond) {
  global $tests, $failures;
  $tests++;
  if ($cond) echo "  ok  - $label\n"; else { $failures++; echo "  NOT OK - $label\n"; }
}
function extract_block($src, $needle) {
  $sig = strpos($src, $needle);
  if ($sig === false) return null;
  $brace = strpos($src, '{', $sig + strlen($needle));
  $depth = 0;
  for ($i = $brace; $i < strlen($src); $i++) {
    if ($src[$i] === '{') $depth++;
    elseif ($src[$i] === '}') {
      $depth--;
      if ($depth === 0) return substr($src, $sig, $i - $sig + 1);
    }
  }
  return null;
}
function selected_values($html) {
  preg_match_all('/<option value="([^"]*)"( selected="selected")?/', $html, $m, PREG_SET_ORDER);
  $selected = array();
  foreach ($m as $o) if (!empty($o[2])) $selected[] = $o[1];
  return $selected;
}
function offered_values($html) {
  preg_match_all('/<option value="([^"]*)"/', $html, $m);
  return $m[1];
}
function translate($s) { return $s; }
function htmlAttributes($attributes, $exclude=[]) {
  $html = '';
  if (!is_array($attributes)) return $html;
  foreach ($attributes as $key => $val) {
    if (in_array($key, $exclude, true) || $val === null || $val === false) continue;
    $html .= ' '.htmlspecialchars($key).'="'.htmlspecialchars($val).'"';
  }
  return $html;
}
function get_networks() {
  return array(
    'default' => 'eth0',
    'eth0' => 'eth0 192.168.1.5/24',
    'eth1' => 'eth1 10.0.0.5/24',
  );
}

$root = $argv[1] ?? dirname(__DIR__, 2);
$view = file_get_contents($root.'/web/skins/classic/views/_options_dnsmasq.php');
$functions_src = file_get_contents($root.'/web/includes/functions.php');

if (!preg_match('/^function htmlSelect\(.*?^} # end function htmlOptions/ms', $functions_src, $m)) {
  echo "NOT OK - could not find htmlSelect and htmlOptions in functions.php\n";
  exit(1);
}
eval($m[0]);

$fragment = extract_block($view, "if (\$name == 'interface')");
if ($fragment === null) {
  echo "NOT OK - could not find the interface row in the view\n";
  exit(1);
}

function render($saved) {
  global $fragment, $warnings;
  $warnings = array();
  $name = 'interface';
  $dnsmasq_config = array('interface' => $saved);
  ob_start();
  eval($fragment);
  $html = ob_get_clean();
  return array(
    'offered' => offered_values($html),
    'selected' => selected_values($html),
    'warnings' => $warnings,
  );
}

$r = render('lo');
check('a saved interface missing from the list is offered', in_array('lo', $r['offered'], true));
check('a saved interface missing from the list stays selected', $r['selected'] === array('lo'));
check('offering the saved interface logs no warning', $r['warnings'] === array());

$r = render('wlan9');
check('an interface that is gone is offered', in_array('wlan9', $r['offered'], true));
check('an interface that is gone stays selected', $r['selected'] === array('wlan9'));

$r = render('eth1');
check('a listed saved interface stays selected', $r['selected'] === array('eth1'));
check('a listed saved interface is offered once', array_keys($r['offered'], 'eth1', true) === array(1));
check('a listed saved interface logs no warning', $r['warnings'] === array());

$r = render('');
check('no saved interface still selects the default', $r['selected'] === array('eth0'));
check('no saved interface adds no empty entry', !in_array('', $r['offered'], true));

echo "\n$tests tests, $failures failures\n";
exit($failures ? 1 : 0);
}
