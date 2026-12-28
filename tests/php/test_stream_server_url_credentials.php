<?php
// The credentials in the stream servers' URLs (ZM_GO2RTC_PATH, ZM_RTSP2WEB_PATH,
// ZM_JANUS_PATH) go only to users who can edit the options.
//
//  1. skin.js.php exports the options to every logged-in user. Its loop needs a
//     logged-in page, so the loop is lifted out of the file and run on a stub
//     $zm_config.
//  2. ajax/console.php writes no stream server URL to the page unstripped.
//
// Run: php tests/php/test_stream_server_url_credentials.php

namespace {
  $root = $argv[1] ?? __DIR__.'/../..';
  require_once $root.'/web/includes/log_redact.php';

  $failures = 0;
  $systemEdit = false;
  function canEdit($area) { return $area == 'System' && $GLOBALS['systemEdit']; }
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) {
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name\n  got:  ".var_export($got, true)."\n  want: ".var_export($want, true)."\n";
    }
  }

  // 1. skin.js.php
  $src = file_get_contents($root.'/web/skins/classic/js/skin.js.php');
  if ($src === false or !preg_match('/^\s*foreach \(\$zm_config as \$name=>\$c\) \{.*?^  \}$/ms', $src, $m)) {
    check('the $zm_config loop is in skin.js.php', false, true);
  } else {
    $zm_config = array(
      'ZM_GO2RTC_PATH' => array('Value' => 'http://admin:p#a?s/s@w@go2rtc.lan:1984/api', 'Type' => 'string', 'Private' => 0),
      'ZM_RTSP2WEB_PATH' => array('Value' => 'https://demo:demo-pw@zm.lan/rtsp2web', 'Type' => 'string', 'Private' => 0),
      'ZM_JANUS_PATH' => array('Value' => 'http://zm.lan:8088/janus', 'Type' => 'string', 'Private' => 0),
      'ZM_OPT_GEOLOCATION_TILE_PROVIDER' => array('Value' => 'https://api.mapbox.com/styles/v1/{id}/tiles/{z}/{x}/{y}?access_token={accessToken}', 'Type' => 'string', 'Private' => 0),
      'ZM_FROM_EMAIL' => array('Value' => 'zm@example.com', 'Type' => 'email', 'Private' => 0),
      'ZM_WEB_LOGIN_MESSAGE' => array('Value' => 'Ask: admin:x@example.com', 'Type' => 'text', 'Private' => 0),
      'ZM_FPS' => array('Value' => '5', 'Type' => 'integer', 'Private' => 0),
      'ZM_DB_PASS' => array('Value' => 'dbpw', 'Type' => 'string', 'Private' => 1),
    );
    ob_start();
    eval($m[0]);
    $js = ob_get_clean();
    check('the map tile provider keeps its access key',
      strpos($js, json_encode('https://api.mapbox.com/styles/v1/{id}/tiles/{z}/{x}/{y}?access_token={accessToken}')) !== false, true);
    check('ZM_GO2RTC_PATH exported without its credentials',
      strpos($js, 'const ZM_GO2RTC_PATH = "http:\/\/go2rtc.lan:1984\/api";') !== false, true);
    check('ZM_RTSP2WEB_PATH exported without its credentials',
      strpos($js, 'const ZM_RTSP2WEB_PATH = "https:\/\/zm.lan\/rtsp2web";') !== false, true);
    check('no password reaches the page', preg_match('/p#a|w@go2rtc|demo-pw|dbpw/', $js), 0);
    check('a URL without credentials is unchanged', strpos($js, 'const ZM_JANUS_PATH = "http:\/\/zm.lan:8088\/janus";') !== false, true);
    check('an option that is not a URL is unchanged', strpos($js, 'const ZM_FROM_EMAIL = "zm@example.com";') !== false
      && strpos($js, 'const ZM_WEB_LOGIN_MESSAGE = "Ask: admin:x@example.com";') !== false, true);
    $systemEdit = true;
    ob_start();
    eval($m[0]);
    $js = ob_get_clean();
    $systemEdit = false;
    check('System=Edit gets ZM_GO2RTC_PATH as stored', strpos($js, json_encode($zm_config['ZM_GO2RTC_PATH']['Value'])) !== false, true);
    check('integers still exported as numbers', strpos($js, 'const ZM_FPS = 5;') !== false, true);
  }

  // 2. ajax/console.php
  $console = file_get_contents($root.'/web/ajax/console.php');
  preg_match_all('/ZM_(?:GO2RTC|RTSP2WEB|JANUS)_PATH(?![\'=])/', $console, $uses, PREG_OFFSET_CAPTURE);
  $raw = array();
  foreach ($uses[0] as $use) {
    $before = substr($console, max(0, $use[1] - 40), min(40, $use[1]));
    // A use as a value must go through streamServerUrl(); conditions (&& ZM_X, ? ZM_X) don't output it.
    $after = substr($console, $use[1] + strlen($use[0]), 2);
    $is_condition = preg_match('/(&&|and|\?)\s*$/', $before) && preg_match('/^\s*[?)]/', $after);
    if (!$is_condition and !preg_match('/streamServerUrl\($/', $before)) $raw[] = trim($before).$use[0];
  }
  check('console.php outputs stream server URLs only through streamServerUrl()', $raw, array());

  if (!preg_match('/^function streamServerUrl\(.*?^\}/ms', $console, $f)) {
    check('streamServerUrl() is in console.php', false, true);
  } else {
    eval($f[0]);
    $url = 'http://admin:pw@go2rtc.lan:1984/api?token=abc';
    check('console: a viewer gets the address only', streamServerUrl($url), 'http://go2rtc.lan:1984/api?token=');
    $systemEdit = true;
    check('console: System=Edit gets it as stored', streamServerUrl($url), $url);
  }

  echo "\n".($failures ? "FAILURES: $failures\n" : "All passed\n");
  exit($failures ? 1 : 0);
}
