<?php
// Cloning a monitor kept the source's RTSPStreamName, so the clone and the
// source both asked for the same RTSP path. The server serves only one of them
// and its authenticator maps that name to a single monitor, so the other
// monitor's viewers could be handed the wrong camera. A new monitor starts
// with no stream name; the clone must too.
// Run: php tests/php/test_monitor_clone_rtspstreamname.php <repo root>
namespace ZM {
  class Monitor {
    private array $d = ['Id'=>3, 'Name'=>'Front', 'WebColour'=>'#112233', 'RTSPStreamName'=>'front'];
    function __construct($id = 0) {}
    function __call($f, $a) { if ($a) $this->d[$f] = $a[0]; return $this->d[$f] ?? null; }
    function GroupIds() { return []; }
  }
}
namespace {
  function validCardinal($v) { return (int)$v; }
  function random_colour() { return '#abcdef'; }
  define('ZM_OPT_X10', 0);
  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
  $src = file_get_contents($root.'/web/skins/classic/views/monitor.php');
  if (!preg_match('/^if \(isset\(\$_REQUEST\[\'dupId\'\]\)\) \{\n(.*?)^\}\n/ms', $src, $m)) {
    echo "[FAIL] dupId block not found\n";
    exit(1);
  }
  $_REQUEST = ['dupId'=>3];
  $monitors_by_name = [];
  $mid = null;
  eval($m[1]);
  $ok = ($monitor->RTSPStreamName() !== 'front') && $monitor->RTSPStreamName() === '';
  echo $ok ? "[PASS] clone gets no RTSP stream name from the source\n" : "[FAIL] clone kept RTSP stream name '".$monitor->RTSPStreamName()."'\n";
  exit($ok ? 0 : 1);
}
