<?php

namespace ZM {
  class Monitor {
    private $row;
    public function __construct($row) { $this->row = $row; }
    public function Source() {
      return preg_replace('/^.*@/', '', $this->row['Host']).':'.$this->row['Port'];
    }
    public function Path() { return $this->row['Path']; }
  }
}

namespace {
  $failures = 0;
  $passes = 0;

  function check($name, $got, $want) {
    global $failures, $passes;
    if ($got === $want) {
      $passes++;
      echo "  ok $name\n";
    } else {
      $failures++;
      echo "  FAIL $name\n";
      echo '    got:  '.var_export($got, true)."\n";
      echo '    want: '.var_export($want, true)."\n";
    }
  }

  require_once __DIR__.'/../../web/includes/log_redact.php';
  $src = file_get_contents(__DIR__.'/../../web/skins/classic/views/_monitor_filters.php');
  if (!preg_match('/^function monitorMatchesSource\(.*?\n\}/ms', $src, $m)) {
    echo "Could not find monitorMatchesSource() in _monitor_filters.php\n";
    exit(1);
  }
  eval($m[0]);
  $remote = array('Host'=>'admin:secret@10.0.0.5', 'Port'=>'8080', 'Path'=>'', 'Device'=>null);

  check('displayed host and port', monitorMatchesSource($remote, '/10\.0\.0\.5:8080/i') ? true : false, true);
  check('anchored displayed source', monitorMatchesSource($remote, '/^10\.0\.0\.5:8080$/i') ? true : false, true);
  check('credentials are not matched', monitorMatchesSource($remote, '/secret/i') ? true : false, false);
  check('no match', monitorMatchesSource($remote, '/10\.0\.0\.9/i') ? true : false, false);

  $ffmpeg = array('Host'=>'10.0.0.6', 'Port'=>'554', 'Path'=>'http://10.0.0.6/snap.cgi?user=admin&pwd=s3cret', 'Device'=>null);
  check('a right guess of a password parameter', (bool)monitorMatchesSource($ffmpeg, '/pwd=s/i'), false);
  check('a wrong guess of a password parameter', (bool)monitorMatchesSource($ffmpeg, '/pwd=x/i'), false);
  $query = array('Host'=>'10.0.0.8', 'Port'=>'554', 'Path'=>'rtsp://10.0.0.8/cam/realmonitor?channel=2&subtype=0', 'Device'=>null);
  check('a parameter that is no credential is matched', (bool)monitorMatchesSource($query, '/channel=2/i'), true);
  $inpath = array('Host'=>'10.0.0.7', 'Port'=>'554', 'Path'=>'rtsp://10.0.0.7/user=admin&password=s3cret&channel=1', 'Device'=>null);
  check('a password in the path is not matched', (bool)monitorMatchesSource($inpath, '/password=s/i'), false);
  check('the rest of the path is', (bool)monitorMatchesSource($inpath, '/channel=1/i'), true);
  check('no monitor view matches the Source filter against Path() itself',
    preg_match_all('/preg_match\([^\n]*(?<!removeUrlCredentials\()\$Monitor->Path\(\)/', $src), 0);

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
