<?php
// The camera probes in monitorprobe.php hand a monitor description to the monitor
// form. Its Type has to be one the form offers: the form compares it with the
// source types case-sensitively. A Vivotek camera's Path has to be a full rtsp URL,
// because saving an Ffmpeg monitor refuses a Path with no protocol.
//
// Run as: php tests/php/test_monitorprobe_results.php

namespace ZM {
  function Debug($s) {}
  function urlForLog($s) { return $s; }
  function Error($s) {}
  function Warning($s) {}
}

namespace {
  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) { echo "  ok $name\n"; return; }
    $failures++;
    echo "  FAIL $name\n    got:  ".var_export($got, true)."\n    want: ".var_export($want, true)."\n";
  }

  // Keeps the probes that read from the camera off the network: every reply is empty.
  class FakeCamera {
    public static $body = '';
    public $context;
    private int $pos = 0;
    function stream_open($path, $mode, $options, &$opened) { $this->pos = 0; return true; }
    function stream_read($n) { $r = substr(self::$body, $this->pos, $n); $this->pos += strlen($r); return $r; }
    function stream_eof() { return $this->pos >= strlen(self::$body); }
    function stream_stat() { return array(); }
  }
  stream_wrapper_unregister('http');
  stream_wrapper_register('http', 'FakeCamera');

  $dir = __DIR__.'/../../web/skins/classic/views/';
  $mp = file_get_contents($dir.'monitorprobe.php');
  foreach (array('Axis', 'Pana', 'Acti', 'Hikvision', 'Ubiquiti', 'Vivotek', 'Wansview') as $name) {
    if (!preg_match('/^function probe'.$name.'\(.*?^\}/ms', $mp, $m)) {
      echo "FAIL - probe$name() not found\n";
      exit(1);
    }
    eval($m[0]);
  }

  // The types the monitor form offers for a source
  $mon = file_get_contents($dir.'monitor.php');
  if (!preg_match('/\$sourceTypes = array\((.*?)\);/s', $mon, $m)) {
    echo "FAIL - \$sourceTypes not found in monitor.php\n";
    exit(1);
  }
  preg_match_all("/^\s*'(\w+)'\s*=>/m", $m[1], $keys);
  $sourceTypes = $keys[1];

  FakeCamera::$body = '';
  foreach (array('Axis', 'Pana', 'Acti', 'Hikvision', 'Ubiquiti', 'Vivotek', 'Wansview') as $name) {
    $camera = call_user_func('probe'.$name, '10.0.0.5');
    check("probe$name gives a Type the monitor form offers", in_array($camera['monitor']['Type'], $sourceTypes, true), true);
  }

  // A camera with no password (the Vivotek default) answers getparam.cgi with quoted values.
  FakeCamera::$body = "system_info_modelname='FD8166A'\nnetwork_rtsp_port='8554'\nnetwork_rtsp_s0_accessname='live.sdp'\n";
  $camera = probeVivotek('10.0.0.5');
  check('Vivotek Path is the full rtsp URL', $camera['monitor']['Path'], 'rtsp://10.0.0.5:8554/live.sdp');
  check('Vivotek model is read', $camera['model'], 'Vivotek FD8166A');
  check('Vivotek reports no Port key', array_key_exists('Port', $camera['monitor']), false);

  FakeCamera::$body = "network_rtsp_s0_accessname='/live.sdp'\n";
  check('Vivotek default port and a leading slash', probeVivotek('10.0.0.5')['monitor']['Path'], 'rtsp://10.0.0.5:554/live.sdp');

  FakeCamera::$body = "network_rtsp_port='abc'\nnetwork_rtsp_s0_accessname='live.sdp'\n";
  check('Vivotek port that is not digits is ignored', probeVivotek('10.0.0.5')['monitor']['Path'], 'rtsp://10.0.0.5:554/live.sdp');

  FakeCamera::$body = '';
  check('Vivotek without a reply keeps the default Path', probeVivotek('10.0.0.5')['monitor']['Path'], 'rtsp://10.0.0.5:554');

  exit($failures ? 1 : 0);
}
