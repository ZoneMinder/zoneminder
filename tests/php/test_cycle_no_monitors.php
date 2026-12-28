<?php
// The Cycle view with no monitor to show, because there are none, they are all
// set to None or the filters hide them, called Id() on null and answered with a
// 500 instead of "There are no monitors to view.". This renders the real
// views/cycle.php with and without a monitor. refs #6009
//
// Run as: php tests/php/test_cycle_no_monitors.php

namespace ZM {
  function Error($message) {}
  class Monitor {
    private $row;
    function __construct($row) { $this->row = $row; }
    function getStreamHTML($options) { return 'STREAM'.$this->row['Id']; }
    // Id(), Name(), JanusEnabled() and so on: the column, or 0.
    function __call($name, $args) { return isset($this->row[$name]) ? $this->row[$name] : 0; }
  }
}

namespace {
  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
  $failures = 0;
  function check($name, $ok) {
    global $failures;
    if (!$ok) $failures++;
    echo ($ok ? 'ok' : 'FAIL').' - '.$name."\n";
  }

  $scales = array();
  define('ZM_WEB_DEFAULT_SCALE', 100);
  define('SCALE_BASE', 100);
  function canView($area) { return true; }
  function canStream() { return true; }
  function translate($s) { return $s; }
  function validHtmlStr($s) { return htmlspecialchars($s, ENT_QUOTES); }
  function validInt($s) { return (int)$s; }
  function reScale($dimension) { return $dimension; }
  function zm_session_start() {}
  function noCacheHeaders() {}
  function xhtmlHeaders($file, $title) {}
  function xhtmlFooter() { echo 'FOOTER'; }
  function getNavBarHTML() { return ''; }
  function getBodyTopHTML() { return ''; }
  function htmlSelect($name, $contents, $current, $behaviours = array()) { return ''; }
  function cache_bust($file) { return $file; }

  // cycle.php includes _monitor_filters.php, which needs the database. The
  // include path is searched before cycle.php's own directory.
  $stubs = sys_get_temp_dir().'/zm_cycle_'.getmypid();
  mkdir($stubs, 0700);
  file_put_contents($stubs.'/_monitor_filters.php', '');
  function buildMonitorsFilters() {
    global $testMonitors;
    return array('filterBar' => '', 'displayMonitors' => $testMonitors, 'storage_areas' => array(), 'servers' => array());
  }
  set_include_path($stubs);

  function render($monitors) {
    global $root, $scales, $testMonitors;
    $testMonitors = $monitors;
    $view = 'cycle';
    $level = ob_get_level();
    ob_start();
    try {
      include $root.'/web/skins/classic/views/cycle.php';
      return ob_get_clean();
    } catch (Error $e) {
      while (ob_get_level() > $level) ob_end_clean();
      return 'THREW '.$e->getMessage();
    }
  }
  function monitor($id, $function) {
    return array('Id' => $id, 'Name' => 'm'.$id, 'Function' => $function, 'Width' => 640, 'Height' => 480, 'DefaultScale' => 100);
  }

  foreach (array(
    'no monitors' => array(),
    'only a monitor set to None' => array(monitor(1, 'None')),
  ) as $name => $monitors) {
    $html = render($monitors);
    if (strpos($html, 'THREW') === 0) echo '  '.$html."\n";
    check($name.': says there are no monitors', strpos($html, 'There are no monitors to view.') !== false);
    check($name.': the page is complete', substr(rtrim($html), -6) === 'FOOTER');
  }

  $html = render(array(monitor(1, 'None'), monitor(7, 'Monitor')));
  check('one monitor: it is shown', strpos($html, 'STREAM7') !== false and strpos($html, 'id="imageFeed7"') !== false);
  check('one monitor: no message', strpos($html, 'There are no monitors to view.') === false);
  check('one monitor: the page is complete', substr(rtrim($html), -6) === 'FOOTER');

  unlink($stubs.'/_monitor_filters.php');
  rmdir($stubs);
  exit($failures ? 1 : 0);
}
