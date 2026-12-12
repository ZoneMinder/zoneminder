<?php
// The Default Rate and Default Scale lists on the Viewing tab of views/monitor.php offer a fixed
// set of values. A monitor holding one the list lacks (a rate of 400 or a scale of 50 from an older
// version or the API) is drawn with the default selected, 1x for the rate and Auto for the scale,
// which the Monitor class gives as DefaultRate 100 and DefaultScale 0, so the next save stores that.
// It was drawn with nothing selected, so the browser sent the first entry: for the rate that was
// Stop, not the default. htmlOptions() also logged a "not in contents" warning for it.
// A value the list offers, and 0, are drawn as before. No value (null or empty) is unsupported too.
//
// Run as: php tests/php/test_monitor_default_rate_scale_saved.php [repo root]

namespace ZM {
  function Warning($s) { $GLOBALS['warnings']++; }
}

namespace {
  $warnings = 0;
  $root = $argv[1] ?? dirname(__DIR__, 2);
  $monitor_src = file_get_contents($root.'/web/skins/classic/views/monitor.php');
  $config_src = file_get_contents($root.'/web/skins/classic/includes/config.php');
  $functions_src = file_get_contents($root.'/web/includes/functions.php');
  $monitor_class_src = file_get_contents($root.'/web/includes/Monitor.php');

  if (!preg_match('/(<label><\?php echo translate\(\'DefaultRate\'\).*?)<li>\s*<label><\?php echo translate\(\'DefaultCodec\'\)/s', $monitor_src, $m)) {
    echo "FAIL - could not find the Default Rate and Default Scale rows in monitor.php\n";
    exit(1);
  }
  $fragment = $m[1];
  if (!preg_match('/^(\$rates = array\(.*?^\);)/ms', $config_src, $m)) {
    echo "FAIL - could not find \$rates in the skin config\n";
    exit(1);
  }
  $rates_def = $m[1];
  if (!preg_match('/^(\$scales = array\(.*?^\);)/ms', $config_src, $m)) {
    echo "FAIL - could not find \$scales in the skin config\n";
    exit(1);
  }
  $scales_def = $m[1];
  if (!preg_match('/^(function htmlSelect\(.*?^} # end function htmlOptions)/ms', $functions_src, $m)) {
    echo "FAIL - could not find htmlSelect and htmlOptions in functions.php\n";
    exit(1);
  }
  eval($m[1]);

  // The defaults the stub reports are the ones in the Monitor class.
  if (!preg_match("/'DefaultRate'\s*=>\s*(\d+),/", $monitor_class_src, $r) or !preg_match("/'DefaultScale'\s*=>\s*(\d+),/", $monitor_class_src, $s)) {
    echo "FAIL - could not find DefaultRate and DefaultScale in the Monitor class defaults\n";
    exit(1);
  }
  $class_defaults = array('DefaultRate' => (int)$r[1], 'DefaultScale' => (int)$s[1]);

  function translate($s) { return $s; }
  class StubMonitor {
    public $rate, $scale;
    function __construct($rate, $scale) { $this->rate = $rate; $this->scale = $scale; }
    function DefaultRate() { return $this->rate; }
    function DefaultScale() { return $this->scale; }
    function getDefaults() { global $class_defaults; return $class_defaults; }
  }

  // Returns the values each select ends up with selected, the values it offers, and the warnings logged.
  function render($rate, $scale) {
    global $fragment, $rates_def, $scales_def, $warnings;
    $warnings = 0;
    $monitor = new StubMonitor($rate, $scale);
    eval($rates_def);
    eval($scales_def);
    ob_start();
    eval('?>'.$fragment);
    $html = ob_get_clean();
    $out = array('warnings' => $warnings);
    foreach (array('DefaultRate', 'DefaultScale') as $name) {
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

  $rate_list = array('0', '25', '50', '100', '200', '500', '1000', '1600');
  $scale_list = array('0', '100', 'fit_to_width', '480px', '640px', '800px', '1024px', '1280px', '1600px');

  check('the class default rate is 100 and the class default scale is 0', $class_defaults, array('DefaultRate' => 100, 'DefaultScale' => 0));

  // An unsupported value is drawn as the default, and the lists do not grow.
  foreach (array(null, '', false, 400, '400', 2500, '75', -100, '-100', '1e2', '100.5', 12.5, 'abc', true, array('100'), array()) as $v) {
    $r = render($v, '0');
    $label = 'rate '.json_encode($v);
    check("$label is drawn as 1x", $r['DefaultRate']['selected'], array('100'));
    check("$label leaves the list as it was", $r['DefaultRate']['offered'], $rate_list);
    check("$label logs no warning", $r['warnings'], 0);
  }
  foreach (array(null, '', false, 50, '50', '12.5', 12.5, '400', '75', 'abc', '100.0', '-1', true, array('0'), array()) as $v) {
    $r = render(100, $v);
    $label = 'scale '.json_encode($v);
    check("$label is drawn as Auto", $r['DefaultScale']['selected'], array('0'));
    check("$label leaves the list as it was", $r['DefaultScale']['offered'], $scale_list);
    check("$label logs no warning", $r['warnings'], 0);
  }

  // A value the list offers stays selected, and 0 is one.
  foreach ($rate_list as $v) {
    $r = render($v, '0');
    check("rate $v stays selected", array($r['DefaultRate']['selected'], $r['warnings']), array(array($v), 0));
    check("rate (int) $v stays selected", render((int)$v, '0')['DefaultRate']['selected'], array($v));
  }
  foreach ($scale_list as $v) {
    $r = render(100, $v);
    check("scale $v stays selected", array($r['DefaultScale']['selected'], $r['warnings']), array(array($v), 0));
  }
  check('scale (int) 0 stays selected', render(100, 0)['DefaultScale']['selected'], array('0'));
  check('scale (int) 100 stays selected', render(100, 100)['DefaultScale']['selected'], array('100'));

  // A float that is a listed value is that value.
  check('rate 100.0 stays selected', render(100.0, '0')['DefaultRate']['selected'], array('100'));
  check('scale 100.0 stays selected', render(100, 100.0)['DefaultScale']['selected'], array('100'));

  exit($failures ? 1 : 0);
}
