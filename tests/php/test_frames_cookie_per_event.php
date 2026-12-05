<?php
// The Frames view must not reuse the bootstrap-table cookie of another event.
// A search or page number from event A was restored into event B's table, so
// event B showed A's filtered page (often no rows). The cookie id is scoped to
// the event being viewed.
//
// Run as: php tests/php/test_frames_cookie_per_event.php [path/to/web]

namespace ZM {
  class Event {
    private $id;
    public function __construct($id) { $this->id = $id; }
    public function Id() { return $this->id; }
    public function Name() { return 'Event '.$this->id; }
    public function canView() { return true; }
  }
}

namespace {
  $root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../../web';
  $file = $root.'/skins/classic/views/frames.php';

  $stubdir = sys_get_temp_dir().'/zm_frames_cookie_stubs_'.getmypid();
  @mkdir($stubdir.'/includes', 0700, true);
  file_put_contents($stubdir.'/includes/Frame.php', "<?php\n");
  file_put_contents($stubdir.'/includes/Filter.php', "<?php\n");
  set_include_path($stubdir.PATH_SEPARATOR.get_include_path());
  register_shutdown_function(function () use ($stubdir) {
    @unlink($stubdir.'/includes/Frame.php');
    @unlink($stubdir.'/includes/Filter.php');
    @rmdir($stubdir.'/includes');
    @rmdir($stubdir);
  });

  function canView($what) { return true; }
  function validInt($v) { return is_scalar($v) ? preg_replace('/[^\-\d]/', '', $v) : ''; }
  function validHtmlStr($s) { return htmlspecialchars($s, ENT_QUOTES); }
  function xhtmlHeaders($f, $t) {}
  function getBodyTopHTML() {}
  function getNavBarHTML() {}
  function translate($s) { return $s; }
  function i18n() { return 'en'; }
  function xhtmlFooter() {}

  function renderFrames($file, $eid) {
    $_REQUEST = array('eid' => $eid);
    $view = 'frames';
    ob_start();
    include $file;
    return ob_get_clean();
  }

  function framesCookieId($html) {
    if ( preg_match('/data-cookie-id-table="([^"]+)"/', $html, $m) )
      return $m[1];
    return null;
  }

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ( $got === $want ) {
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
    }
  }

  $first = framesCookieId(renderFrames($file, '5'));
  $second = framesCookieId(renderFrames($file, '6'));
  check('event 5 has a frames cookie id', $first !== null, true);
  check('event 6 has a frames cookie id', $second !== null, true);
  check('event 5 cookie id names the event', $first !== null && strpos($first, '5') !== false, true);
  check('event 6 cookie id names the event', $second !== null && strpos($second, '6') !== false, true);
  check('the two events do not share a frames cookie id', $first !== $second, true);

  echo $failures ? "\n$failures check(s) FAILED\n" : "\nall checks passed\n";
  exit($failures ? 1 : 0);
}
