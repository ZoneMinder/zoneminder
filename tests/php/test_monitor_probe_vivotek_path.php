<?php
/*
 * probeVivotek() in web/includes/monitor_probe.php serves the Add Monitors
 * page. An Ffmpeg monitor reads its stream from Path, never from Port, so the
 * RTSP port reported by the camera has to be part of the Path. A missing or
 * non-digit port falls back to 554.
 *
 * Run: php tests/php/test_monitor_probe_vivotek_path.php
 */

$root = dirname(__DIR__, 2);
$src = file_get_contents($root.'/web/includes/monitor_probe.php');

$tests = 0;
$failures = 0;
function check($label, $cond) {
  global $tests, $failures;
  $tests++;
  if (!$cond) $failures++;
  echo ($cond ? '  ok  - ' : '  NOT OK - ').$label."\n";
}

function extract_function($src, $name) {
  // token_get_all ignores the braces inside strings and comments, which the
  // text scanner used by other tests cannot handle for this function.
  $tokens = token_get_all($src);
  $offset = 0;
  $start = null;
  $depth = 0;
  $seen = false;
  $count = count($tokens);
  for ($i = 0; $i < $count; $i++) {
    $token = $tokens[$i];
    $text = is_array($token) ? $token[1] : $token;
    if (!$seen) {
      if (is_array($token) && $token[0] === T_FUNCTION) {
        $j = $i + 1;
        while ($j < $count && is_array($tokens[$j]) &&
            in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
          $j++;
        }
        if ($j < $count && is_array($tokens[$j]) &&
            $tokens[$j][0] === T_STRING && $tokens[$j][1] === $name) {
          $seen = true;
          $start = $offset;
        }
      }
    } else {
      if ($text === '{') {
        $depth++;
      } elseif ($text === '}') {
        $depth--;
        if ($depth === 0) {
          return substr($src, $start, $offset + strlen($text) - $start);
        }
      }
    }
    $offset += strlen($text);
  }
  return null;
}

eval('namespace ZM;
function Debug($m) {}
function urlForLog($u) { return $u; }
class Control { static function find_one($f) { return null; } }
');

$GLOBALS['vivotek_reply'] = '';
function wget($method, $url, $username, $password) {
  return $GLOBALS['vivotek_reply'];
}

foreach (['probe_userinfo', 'probeVivotek'] as $name) {
  $fn = extract_function($src, $name);
  if ($fn === null) {
    echo "FAIL - $name() not found\n";
    exit(1);
  }
  eval($fn);
}

function vivotek_path($reply) {
  $GLOBALS['vivotek_reply'] = $reply;
  $cameras = probeVivotek('10.0.0.5', null, null);
  return $cameras[0]['monitor'] ?? [];
}

$monitor = vivotek_path("network_rtsp_port='8554'\nnetwork_rtsp_s0_accessname='live.sdp'\n");
check('reported RTSP port is in the Ffmpeg Path',
  ($monitor['Path'] ?? '') === 'rtsp://root:@10.0.0.5:8554/live.sdp');
check('the unused Port field is not filled', !array_key_exists('Port', $monitor));

$monitor = vivotek_path("network_rtsp_port='abc'\nnetwork_rtsp_s0_accessname='live.sdp'\n");
check('a non-digit reported port falls back to 554',
  ($monitor['Path'] ?? '') === 'rtsp://root:@10.0.0.5:554/live.sdp');
check('a non-digit port is not copied into the unused Port field',
  !array_key_exists('Port', $monitor));

$monitor = vivotek_path("network_rtsp_s0_accessname='live.sdp'\n");
check('a missing port defaults to 554',
  ($monitor['Path'] ?? '') === 'rtsp://root:@10.0.0.5:554/live.sdp');

echo "\n$tests tests, $failures failures\n";
exit($failures ? 1 : 0);
