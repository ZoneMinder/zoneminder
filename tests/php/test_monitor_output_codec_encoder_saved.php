<?php
// The OutputCodecName and Encoder lists on the Storage tab of views/monitor.php are fixed lists.
// A monitor holding a value the list lacks (mjpeg, mpeg4 or hevc_v4l2m2m from an older install or
// the API) was drawn with nothing selected, so the browser sent the first entry, Auto, and the save
// replaced the stored value. The stored value is now offered and selected, and a listed value or
// no value is drawn as before.
//
// Run as: php tests/php/test_monitor_output_codec_encoder_saved.php [repo root]

namespace ZM {
  function Warning($s) { $GLOBALS['warnings']++; }
}

namespace {
  $warnings = 0;
  $root = $argv[1] ?? dirname(__DIR__, 2);
  $monitor_src = file_get_contents($root.'/web/skins/classic/views/monitor.php');
  $functions_src = file_get_contents($root.'/web/includes/functions.php');

  if (!preg_match('/(<li class="OutputCodec">.*?<\/li>)/s', $monitor_src, $m)) {
    echo "FAIL - could not find the OutputCodec row in monitor.php\n";
    exit(1);
  }
  $codec_fragment = $m[1];
  if (!preg_match('/(<li class="Encoder">.*?<\/li>)/s', $monitor_src, $m)) {
    echo "FAIL - could not find the Encoder row in monitor.php\n";
    exit(1);
  }
  $encoder_fragment = $m[1];
  if (!preg_match('/^(function htmlSelect\(.*?^} # end function htmlAttributes)/ms', $functions_src, $m)) {
    echo "FAIL - could not find htmlSelect, htmlOptions and htmlAttributes in functions.php\n";
    exit(1);
  }
  eval($m[1]);

  function translate($s) { return $s; }
  class StubMonitor {
    public $codec, $encoder;
    function __construct($codec, $encoder) { $this->codec = $codec; $this->encoder = $encoder; }
    function OutputCodecName() { return $this->codec; }
    function Encoder() { return $this->encoder; }
  }

  // Returns the values each select ends up with selected, the values it offers, and the warnings logged.
  function render($codec, $encoder) {
    global $codec_fragment, $encoder_fragment, $warnings;
    $warnings = 0;
    $monitor = new StubMonitor($codec, $encoder);
    ob_start();
    eval('?>'.$codec_fragment);
    eval('?>'.$encoder_fragment);
    $html = ob_get_clean();
    $out = array('warnings' => $warnings);
    foreach (array('OutputCodecName', 'Encoder') as $name) {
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

  $codec_list = array('auto', 'h264', 'hevc', 'vp9', 'av1');
  $encoder_list = array('auto', 'libx264', 'h264', 'h264_nvenc', 'h264_omx', 'h264_qsv', 'h264_vaapi',
    'h264_v4l2m2m', 'libx265', 'hevc_nvenc', 'hevc_qsv', 'hevc_vaapi', 'libvpx-vp9', 'vp9_qsv',
    'libsvtav1', 'libaom-av1', 'av1_qsv', 'av1_vaapi', 'av1_nvenc');

  // A stored value outside the list is offered and selected, so the save keeps it.
  foreach (array('mjpeg', 'mpeg4', 'hevc_v4l2m2m') as $v) {
    $r = render($v, 'auto');
    check("codec $v is offered", count(array_keys($r['OutputCodecName']['offered'], $v, true)), 1);
    check("codec $v stays selected", $r['OutputCodecName']['selected'], array($v));
    check("codec $v keeps the base list", array_slice($r['OutputCodecName']['offered'], 0, count($codec_list)), $codec_list);
    check("codec $v logs no warning", $r['warnings'], 0);
  }
  foreach (array('hevc_v4l2m2m', 'mjpeg', 'mpeg4') as $v) {
    $r = render('auto', $v);
    check("encoder $v is offered", count(array_keys($r['Encoder']['offered'], $v, true)), 1);
    check("encoder $v stays selected", $r['Encoder']['selected'], array($v));
    check("encoder $v keeps the base list", array_slice($r['Encoder']['offered'], 0, count($encoder_list)), $encoder_list);
    check("encoder $v logs no warning", $r['warnings'], 0);
  }

  // A value the list offers stays selected, and the list does not grow.
  foreach ($codec_list as $v) {
    $r = render($v, 'auto');
    check("codec $v stays selected", array($r['OutputCodecName']['selected'], $r['warnings']), array(array($v), 0));
    check("codec $v leaves the list as it was", $r['OutputCodecName']['offered'], $codec_list);
  }
  foreach ($encoder_list as $v) {
    $r = render('auto', $v);
    check("encoder $v stays selected", array($r['Encoder']['selected'], $r['warnings']), array(array($v), 0));
    check("encoder $v leaves the list as it was", $r['Encoder']['offered'], $encoder_list);
  }

  // No value does not add an empty entry.
  foreach (array(null, '', false) as $v) {
    $r = render($v, $v);
    $label = json_encode($v);
    check("codec $label leaves the list as it was", $r['OutputCodecName']['offered'], $codec_list);
    check("encoder $label leaves the list as it was", $r['Encoder']['offered'], $encoder_list);
  }

  exit($failures ? 1 : 0);
}
