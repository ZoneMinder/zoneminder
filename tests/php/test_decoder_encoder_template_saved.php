<?php
// The Decoder list on the Source tab of views/monitor.php and the encoder list of the encoder
// template modal are fixed lists. A stored value they lack (hevc_v4l2m2m, mjpeg, mpeg4 or
// av1_vaapi from an older install or the API) was drawn with nothing selected, so the browser sent
// the first entry and the save replaced the stored value. The stored value is now offered and
// selected, and a listed value or no value is drawn as before.
//
// Run as: php tests/php/test_decoder_encoder_template_saved.php [repo root]

namespace ZM {
  function Warning($s) { /* htmlOptions warns about a value the list lacks */ }
}

namespace {
  $root = $argv[1] ?? dirname(__DIR__, 2);
  $monitor_src = file_get_contents($root.'/web/skins/classic/views/monitor.php');
  $functions_src = file_get_contents($root.'/web/includes/functions.php');

  if (!preg_match('/(<li class="Decoder">.*?<\/li>)/s', $monitor_src, $m)) {
    echo "FAIL - could not find the Decoder row in monitor.php\n";
    exit(1);
  }
  $decoder_fragment = $m[1];
  if (!preg_match('/^(function htmlSelect\(.*?^} # end function htmlAttributes)/ms', $functions_src, $m)) {
    echo "FAIL - could not find htmlSelect, htmlOptions and htmlAttributes in functions.php\n";
    exit(1);
  }
  eval($m[1]);

  function translate($s) { return $s; }
  function canEdit($a) { return true; }
  function ajaxError($s) { echo "ajaxError $s\n"; }
  function validHtmlStr($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
  function dbFetchOne($sql, $col, $args) { return $GLOBALS['row']; }
  class StubMonitor {
    public $decoder;
    function __construct($d) { $this->decoder = $d; }
    function Decoder() { return $this->decoder; }
  }

  function options($html, $select_pattern) {
    preg_match($select_pattern, $html, $sel);
    preg_match_all('/<option value="([^"]*)"( selected="selected")?/', $sel[0] ?? '', $opts, PREG_SET_ORDER);
    $offered = array();
    $selected = array();
    foreach ($opts as $o) {
      $offered[] = $o[1];
      if (!empty($o[2])) $selected[] = $o[1];
    }
    return array('offered' => $offered, 'selected' => $selected);
  }

  function render_decoder($v) {
    global $decoder_fragment;
    $monitor = new StubMonitor($v);
    ob_start();
    eval('?>'.$decoder_fragment);
    return options(ob_get_clean(), '/<select name="newMonitor\[Decoder\]".*?<\/select>/s');
  }

  function render_modal($encoder) {
    global $root, $row;
    $_REQUEST['id'] = 5;
    $row = array('Id' => 5, 'Encoder' => $encoder, 'Name' => 'n', 'Description' => '', 'Params' => '');
    ob_start();
    include $root.'/web/ajax/modals/encoderTemplate.php';
    return options(ob_get_clean(), '/<select id="EtEncoder".*?<\/select>/s');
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

  $base = render_decoder('auto')['offered'];
  $modal_base = render_modal('libx264')['offered'];

  foreach (array('hevc_v4l2m2m', 'mjpeg', 'mpeg4', 'av1_vaapi') as $v) {
    $r = render_decoder($v);
    check("decoder $v is offered once", count(array_keys($r['offered'], $v, true)), 1);
    check("decoder $v stays selected", $r['selected'], array($v));
    check("decoder $v keeps the base list", array_slice($r['offered'], 0, count($base)), $base);
  }
  foreach (array('h264_nvenc2', 'mjpeg', 'libvpx-vp9', 'av1_nvenc') as $v) {
    $r = render_modal($v);
    check("template encoder $v is offered once", count(array_keys($r['offered'], $v, true)), 1);
    check("template encoder $v stays selected", $r['selected'], array($v));
  }

  foreach (array('auto', 'h264', 'hevc_vaapi', 'av1_cuvid') as $v) {
    $r = render_decoder($v);
    check("decoder $v stays selected", $r['selected'], array($v));
    check("decoder $v leaves the list as it was", $r['offered'], $base);
  }
  foreach (array('libx264', 'hevc_vaapi') as $v) {
    $r = render_modal($v);
    check("template encoder $v stays selected", $r['selected'], array($v));
    check("template encoder $v leaves the list as it was", $r['offered'], $modal_base);
  }
  foreach (array(null, '', false) as $v) {
    check('decoder '.json_encode($v).' adds no entry', render_decoder($v)['offered'], $base);
    check('template encoder '.json_encode($v).' adds no entry', render_modal($v)['offered'], $modal_base);
  }

  exit($failures ? 1 : 0);
}
