<?php
// The Frames view must not restore one event's search text or page number into
// another event's table. Those two are left out of the persisted table state.
// The cookie id stays shared, so the other settings (sort, columns, page size)
// follow the user between events without a new set of cookies per event.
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
    return preg_match('/data-cookie-id-table="([^"]+)"/', $html, $m) ? $m[1] : null;
  }
  function framesCookieList($html) {
    return preg_match('/data-cookies-enabled="([^"]+)"/', html_entity_decode($html), $m) ? $m[1] : null;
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

  $htmlA = renderFrames($file, '5');
  $htmlB = renderFrames($file, '6');
  check('the cookie id is shared by every event', framesCookieId($htmlA) === framesCookieId($htmlB) && framesCookieId($htmlA) !== null, true);
  $list = framesCookieList($htmlA);
  check('the persisted state is a list', $list !== null, true);
  check('the search text is not persisted', strpos((string)$list, 'searchText') === false, true);
  check('the page number is not persisted', strpos((string)$list, 'pageNumber') === false, true);
  check('the column choice is persisted', strpos((string)$list, 'bs.table.hiddenColumns') !== false && strpos((string)$list, 'bs.table.columns') !== false, true);
  check('the sort is persisted', strpos((string)$list, 'bs.table.sortName') !== false, true);

  echo $failures ? "\n$failures check(s) FAILED\n" : "\nall checks passed\n";
  exit($failures ? 1 : 0);
}
