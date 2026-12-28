<?php
// The reference and alarm reference blend lists on the Analysis tab of
// views/monitor.php offer a fixed set of fast blend percentages. A monitor
// holding one the list lacks (10 from the old schema default, or any value
// written through the API) was drawn with no option selected, so the browser
// sent the first entry 0 and the next save replaced the stored percentage.
// htmlOptions() also logged a "not in contents" warning for it. A stored value
// the list lacks is now kept in the list and selected, so a save leaves it as
// is. A value the list offers, and 0, are drawn as before.
//
// Run as: php tests/php/test_monitor_blend_percent_saved.php [repo root]

namespace ZM {
  function Warning($s) { $GLOBALS['warnings']++; }
}

namespace {
  $warnings = 0;
  $root = $argv[1] ?? dirname(__DIR__, 2);
  $monitor_src = file_get_contents($root.'/web/skins/classic/views/monitor.php');
  $functions_src = file_get_contents($root.'/web/includes/functions.php');

  if (!preg_match('/^(\$fastblendopts = array\(.*?^\s*\);)/ms', $monitor_src, $m)) {
    echo "FAIL - could not find \$fastblendopts in monitor.php\n";
    exit(1);
  }
  $fastblendopts_def = $m[1];
  if (!preg_match('/^(\$fastblendopts_alarm = array\(.*?^\s*\);)/ms', $monitor_src, $m)) {
    echo "FAIL - could not find \$fastblendopts_alarm in monitor.php\n";
    exit(1);
  }
  $fastblendopts_alarm_def = $m[1];

  if (!preg_match('/(<li class="RefBlendPerc">.*?AlarmRefBlendPerc.*?<\/li>)/s', $monitor_src, $m)) {
    echo "FAIL - could not find the blend rows in monitor.php\n";
    exit(1);
  }
  $fragment = $m[1];

  if (!preg_match('/^(function htmlSelect\(.*?^} # end function htmlOptions)/ms', $functions_src, $m)) {
    echo "FAIL - could not find htmlSelect and htmlOptions in functions.php\n";
    exit(1);
  }
  eval($m[1]);

  // The fix keeps the saved value by adding it to the option list. Pull in that
  // helper when it is there; the original fragment does not call it.
  $helper = '';
  if (preg_match('/^(function percentOptionsWithSaved\(.*?^})/ms', $monitor_src, $m)) {
    $helper = $m[1];
    eval($helper);
  }
  function translate($s) { return $s; }
  class StubMonitor {
    public $ref, $alarm;
    function __construct($ref, $alarm) { $this->ref = $ref; $this->alarm = $alarm; }
    function RefBlendPerc() { return $this->ref; }
    function AlarmRefBlendPerc() { return $this->alarm; }
  }

  // Returns the values each select offers and has selected, and the warnings logged.
  function render($ref, $alarm) {
    global $fragment, $fastblendopts_def, $fastblendopts_alarm_def, $warnings;
    $warnings = 0;
    $monitor = new StubMonitor($ref, $alarm);
    eval($fastblendopts_def);
    eval($fastblendopts_alarm_def);
    ob_start();
    eval('?>'.$fragment);
    $html = ob_get_clean();
    $out = array('warnings' => $warnings);
    foreach (array('RefBlendPerc', 'AlarmRefBlendPerc') as $name) {
      preg_match('/<select name="newMonitor\['.$name.'\]".*?<\/select>/s', $html, $sel);
      preg_match_all('/<option value="([^"]*)"( selected="selected")?/', $sel[0], $opts, PREG_SET_ORDER);
      $offered = array();
      $selected = array();
      foreach ($opts as $o) {
        $offered[] = $o[1];
        if (!empty($o[2])) $selected[] = $o[1];
      }
      $out[$name] = array('offered' => $offered, 'selected' => $selected);
    }
    return $out;
  }

  // A notice, warning or deprecation in the rows fails the test.
  set_error_handler(function($no, $str) { throw new ErrorException($str); });
  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) {
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".json_encode($got).", want ".json_encode($want).")\n";
    }
  }

  $ref_list = array('0', '1', '3', '6', '12', '25', '50');
  $alarm_list = array('0', '1', '3', '6', '12', '25', '50');

  // A value the lists lack is kept selectable and selected, so the save keeps it.
  foreach (array(10, '10', 10.0, 12.5, '12.5', 100) as $v) {
    $r = render($v, '0');
    $label = 'ref '.json_encode($v);
    check("$label is selected rather than the first option", $r['RefBlendPerc']['selected'], array((string)$v));
    check("$label stays listed", in_array((string)$v, $r['RefBlendPerc']['offered'], true), true);
    check("$label leaves the known options", array_values(array_intersect($r['RefBlendPerc']['offered'], $ref_list)), $ref_list);
    check("$label logs no warning", $r['warnings'], 0);

    $r = render('0', $v);
    $label = 'alarm '.json_encode($v);
    check("$label is selected rather than the first option", $r['AlarmRefBlendPerc']['selected'], array((string)$v));
    check("$label stays listed", in_array((string)$v, $r['AlarmRefBlendPerc']['offered'], true), true);
    check("$label leaves the known options", array_values(array_intersect($r['AlarmRefBlendPerc']['offered'], $alarm_list)), $alarm_list);
    check("$label logs no warning", $r['warnings'], 0);
  }

  // A value the lists offer stays selected, and 0 is one.
  foreach ($ref_list as $v) {
    $r = render($v, '0');
    check("ref $v stays selected", array($r['RefBlendPerc']['selected'], $r['RefBlendPerc']['offered'], $r['warnings']), array(array($v), $ref_list, 0));
    check("ref (int) $v stays selected", render((int)$v, '0')['RefBlendPerc']['selected'], array($v));
  }
  foreach ($alarm_list as $v) {
    $r = render('0', $v);
    check("alarm $v stays selected", array($r['AlarmRefBlendPerc']['selected'], $r['AlarmRefBlendPerc']['offered'], $r['warnings']), array(array($v), $alarm_list, 0));
  }

  // No value (null or empty) is unsupported too and leaves the lists as they were.
  foreach (array(null, '') as $v) {
    $r = render($v, $v);
    check('ref '.json_encode($v).' leaves the list as it was', $r['RefBlendPerc']['offered'], $ref_list);
    check('alarm '.json_encode($v).' leaves the list as it was', $r['AlarmRefBlendPerc']['offered'], $alarm_list);
  }

  exit($failures ? 1 : 0);
}
