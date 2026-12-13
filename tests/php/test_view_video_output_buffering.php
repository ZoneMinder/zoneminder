<?php
// web/views/view_video.php must clear every output buffer level and lift the
// PHP time limit before streaming a recording, the way the skin's video.php and
// the other download paths do. index.php starts a buffer, and a PHP/Apache with
// zlib.output_compression or another buffered handler can leave more, so calling
// ob_end_clean() once leaves a buffer open and the chunk loop accumulates the
// whole video in RAM instead of sending it. A long recording is also cut off by
// max_execution_time when the limit is not lifted.
//
// view_video.php calls exit(), so each scenario runs in a child php process that
// starts two buffers, includes the view, and records the level and time limit it
// observed at shutdown.
//
// Run as: php tests/php/test_view_video_output_buffering.php

namespace {
  if (!isset($argv[1])) {
    $tmp = sys_get_temp_dir().'/zm_view_video_buffering_'.getmypid();
    @mkdir($tmp.'/includes', 0700, true);
    file_put_contents($tmp.'/includes/Event.php', <<<'PHP'
<?php
namespace ZM {
  function Debug($m) {}
  function Warning($m) {}
  function Error($m) {}
  class Event {
    private $id;
    public function __construct($id = null) { $this->id = $id; }
    public function Id() { return $this->id ? 7 : 0; }
    public function canView($u = null) { return true; }
    public function Path() { return $GLOBALS['zm_video_dir']; }
    public function DefaultVideo() { return 'clip.mp4'; }
  }
}
PHP
    );
    file_put_contents($tmp.'/includes/HttpRange.php', "<?php\n");
    file_put_contents($tmp.'/clip.mp4', str_repeat('video-bytes-', 4096));

    $result = $tmp.'/result.json';
    @unlink($result);
    exec(
      escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '
        .escapeshellarg($tmp).' '.escapeshellarg($result).' > /dev/null 2>&1',
      $ignored, $rc
    );
    $observed = json_decode((string)@file_get_contents($result), true);

    $failures = 0;
    function check($n, $got, $want) {
      global $failures;
      if ($got === $want) {
        echo "ok - $n\n";
      } else {
        $failures++;
        echo "FAIL - $n (got ".var_export($got, true).", want ".var_export($want, true).")\n";
      }
    }

    if (!is_array($observed)) {
      echo "FAIL - child produced no result\n";
      $failures++;
    } else {
      // Any level left here is a buffer the read loop was writing the video into.
      check('every output buffer level is cleared before streaming', $observed['ob_level'], 0);
      check('the PHP time limit is lifted before streaming', $observed['max_execution_time'], '0');
    }

    array_map('unlink', glob($tmp.'/includes/*'));
    @rmdir($tmp.'/includes');
    @unlink($tmp.'/clip.mp4');
    @unlink($result);
    @rmdir($tmp);

    exit($failures ? 1 : 0);
  }

  $tmp = $argv[1];
  $result = $argv[2];
  $GLOBALS['zm_video_dir'] = $tmp;
  set_include_path($tmp.PATH_SEPARATOR.get_include_path());

  function canView($a, $m = false) { return true; }
  function validInt($v) { return is_scalar($v) ? (int)$v : ''; }

  $_REQUEST = array('eid' => '7');
  unset($_SERVER['HTTP_RANGE']);
  @ini_set('max_execution_time', '30');

  // index.php starts one buffer; a buffered handler or caller can leave more.
  ob_start();
  ob_start();
  register_shutdown_function(function () use ($result) {
    file_put_contents($result, json_encode(array(
      'ob_level' => ob_get_level(),
      'max_execution_time' => (string)ini_get('max_execution_time'),
    )));
  });

  include __DIR__.'/../../web/views/view_video.php';
}
