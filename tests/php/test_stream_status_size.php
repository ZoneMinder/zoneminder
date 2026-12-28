<?php
// The status of a live stream carries the size of the monitor's picture, so that an
// open page follows a camera that is seen for the first time or changes resolution.
// The reply handling is run here as it is in web/ajax/stream.php. refs #14
//
// Run as: php tests/php/test_stream_status_size.php

namespace ZM {
  class Monitor {
    public static $size;
    public static function find_one($params) {
      if ($params != array('Id'=>5) or !self::$size) return null;
      return new Monitor();
    }
    public function ViewWidth() { return self::$size[0]; }
    public function ViewHeight() { return self::$size[1]; }
  }
}

namespace {
  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) { echo "ok - $name\n"; return; }
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }

  define('MSG_DATA_WATCH', 3);
  define('MSG_DATA_EVENT', 4);
  define('RATE_BASE', 100);
  define('SCALE_BASE', 100);
  define('ZM_OPT_USE_AUTH', false);
  class Reply extends \Exception { public $data; }
  function ajaxResponse($data) { $reply = new Reply(); $reply->data = $data; throw $reply; }
  function ajaxError($message) { throw new \Exception($message); }

  $stub_dir = sys_get_temp_dir().'/zm_stream_size_'.getmypid();
  mkdir($stub_dir.'/includes', 0700, true);
  file_put_contents($stub_dir.'/includes/Monitor.php', '<?php');
  set_include_path($stub_dir.PATH_SEPARATOR.get_include_path());

  $source = file_get_contents(__DIR__.'/../../web/ajax/stream.php');
  $start = strpos($source, "\$data = unpack('ltype', \$msg);");
  $code = substr($source, $start, strpos($source, 'case MSG_DATA_EVENT', $start) - $start).'}';

  function status($code, $size) {
    ZM\Monitor::$size = $size;
    $msg = pack('liidddiiiddiCCCCiCCC', MSG_DATA_WATCH, 5, 0, 0, 0, 0, 0, 100, 0, 0, 100, 100, 0, 0, 1, 0, 0, 0, 0, 0);
    $msg = str_pad($msg, 260, "\0");
    try {
      eval($code);
    } catch (Reply $reply) {
      $status = $reply->data['status'];
      return array($status['monitor'], $status['width'] ?? null, $status['height'] ?? null);
    }
    return 'no reply';
  }

  check('the size is sent as numbers', status($code, array('1280', '720')), array(5, 1280, 720));
  check('no size while it is not known', status($code, array(0, 0)), array(5, null, null));
  check('no size for a monitor that is gone', status($code, null), array(5, null, null));

  unlink($stub_dir.'/includes/Monitor.php');
  rmdir($stub_dir.'/includes');
  rmdir($stub_dir);
  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
