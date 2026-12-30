<?php
// go2rtc credentials stay on the server, and the reverse-proxy check only lets
// through the websocket of a ZoneMinder stream. refs #8236
//
//  1. go2rtcStreamMonitorId() (web/includes/go2rtc.php): which X-Original-URI
//     values name a monitor's stream, and which are refused.
//  2. skin.js.php exports URL options (ZM_GO2RTC_PATH, ZM_RTSP2WEB_PATH) to
//     every logged-in user without their user:password@. Its loop needs a
//     logged-in page, so the loop is lifted out of the file and run on a stub
//     $zm_config, as test_config_file_private.php does for config.php.
//  3. ajax/console.php writes no stream server URL to the page unstripped.
//
// Run: php tests/php/test_go2rtc_credentials.php

namespace {
  $root = $argv[1] ?? __DIR__.'/../..';
  require_once $root.'/web/includes/log_redact.php';
  require_once __DIR__.'/fixtures/json_for_script.php';
  require_once $root.'/web/includes/go2rtc.php';

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) {
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name\n  got:  ".var_export($got, true)."\n  want: ".var_export($want, true)."\n";
    }
  }

  // 1. stream names
  $allowed = array(
    '/go2rtc/api/ws?src=7' => 7,
    '/api/ws?src=12_h264' => 12,
    '/go2rtc/api/ws?src=3_ZoneMinderPrimary' => 3,
    '/go2rtc/api/ws?src=3_CameraDirectPrimary' => 3,
    '/go2rtc/api/ws?src=3_CameraDirectSecondary' => 3,
    'http://zm.example/go2rtc/api/ws?src=4' => 4,
    '/go2rtc/api/ws?src=5&token=eyJ.x.y' => 5,
    '/go2rtc/api/ws?token=eyJ.x.y&src=5_h264' => 5,
  );
  foreach ($allowed as $uri => $want) check("allowed: $uri", go2rtcStreamMonitorId($uri), $want);

  $refused = array(
    null, '', '/go2rtc/api/ws', '/go2rtc/api/ws?src=', '/go2rtc/api/ws?src=0', '/go2rtc/api/ws?src=007',
    '/go2rtc/api/streams', '/go2rtc/api/streams?src=7', '/go2rtc/api/ws/x?src=7', '/go2rtc/api/webrtc?src=7',
    '/go2rtc/api/ws?src=7_Other', '/go2rtc/api/ws?src=7_h264x', '/go2rtc/api/ws?src=-7',
    '/go2rtc/api/ws?src=rtsp%3A%2F%2F10.0.0.1%2Fx', '/go2rtc/api/ws?src=exec%3Aid', '/go2rtc/api/ws?src=ffmpeg%3A7',
    '/go2rtc/api/ws?src=7&src=8', '/go2rtc/api/ws?src=7&dst=exec%3Aid', '/go2rtc/api/ws?url=7',
    '/go2rtc/api/ws?src=7%0a', '/go2rtc/api/ws?src=7%00', '/go2rtc/api/ws?src=12345678901',
    '/go2rtc/api/ws?%73rc=7&src=8', 'http:///go2rtc/api/ws?src=7',
    '/go2rtc/api/ws?src=7&token=a&token=b', '/go2rtc/api/ws?token=a', '/go2rtc/api/ws?src=7&auth=abc',
  );
  foreach ($refused as $uri) {
    $why = '';
    $got = go2rtcStreamMonitorId($uri, $why);
    check('refused: '.var_export($uri, true).($why ? " ($why)" : ''), $got, null);
  }

  // 2. skin.js.php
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
    check('integers still exported as numbers', strpos($js, 'const ZM_FPS = 5;') !== false, true);
  }

  // 3. ajax/console.php
  $console = file_get_contents($root.'/web/ajax/console.php');
  preg_match_all('/ZM_(?:GO2RTC|RTSP2WEB|JANUS)_PATH(?![\'=])/', $console, $uses, PREG_OFFSET_CAPTURE);
  $raw = array();
  foreach ($uses[0] as $use) {
    $before = substr($console, max(0, $use[1] - 40), min(40, $use[1]));
    // A use as a value must go through configValueWithoutCredentials(); conditions (&& ZM_X, ? ZM_X) don't output it.
    $after = substr($console, $use[1] + strlen($use[0]), 2);
    $is_condition = preg_match('/(&&|and|\?)\s*$/', $before) && preg_match('/^\s*[?)]/', $after);
    if (!$is_condition and !preg_match('/configValueWithoutCredentials\($/', $before)) $raw[] = trim($before).$use[0];
  }
  check('console.php outputs stream server URLs only through configValueWithoutCredentials()', $raw, array());

  echo "\n".($failures ? "FAILURES: $failures\n" : "All passed\n");
  exit($failures ? 1 : 0);
}
