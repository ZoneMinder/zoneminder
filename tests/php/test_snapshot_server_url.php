<?php
// Snapshot view: in a multi-server install the events of a snapshot may have
// been recorded and stored by another server. Event::getThumbnailSrc() returns
// the URL for the event's own server, but the view computed it and then threw
// it away in favour of a relative ?view=image URL, which asked the server
// serving the page for files it does not have.
//
// Includes the real view with stubbed ZM\Snapshot, ZM\Event and web helpers.
// Pass a snapshot.php path as the first argument to test another copy of the
// view (used to show the failure against the pre-fix version).
//
// Run as: php tests/php/test_snapshot_server_url.php [path/to/snapshot.php]

namespace ZM {
  class Snapshot {
    function __construct($id = null) {}
    function Id() { return 5; }
    function CreatedOn() { return '2026-01-01 00:00:00'; }
    function Name() { return 'reference'; }
    function Description() { return 'notes'; }
    function CreatedBy() { return 9; }
    function Events() { return $GLOBALS['snapshot_events']; }
  }

  class Event {
    private $id;
    public function __construct($id) { $this->id = $id; }
    public function Id() { return $this->id; }
    public function canView() { return true; }
    public function getThumbnailSrc($args = array(), $querySep = '&') {
      $GLOBALS['thumb_args'] = $args;
      return 'https://zm2.example/zm/index.php?view=image'.$querySep.'eid='.$this->id
        .$querySep.'fid=snapshot';
    }
  }
}

namespace {
  $viewFile = isset($argv[1]) ? $argv[1]
    : __DIR__.'/../../web/skins/classic/views/snapshot.php';

  $stubdir = sys_get_temp_dir().'/zm_snapshot_server_url_stubs_'.getmypid();
  @mkdir($stubdir.'/includes', 0700, true);
  foreach (array('Event', 'Filter', 'Snapshot') as $f) {
    file_put_contents($stubdir.'/includes/'.$f.'.php', "<?php\n");
  }
  set_include_path($stubdir.PATH_SEPARATOR.get_include_path());

  class StubUser {
    function Id() { return 2; }
  }

  function canView($area, $mid = false) { return $area === 'Snapshots'; }
  function canEdit($area, $mid = false) { return false; }
  function translate($s) { return $s; }
  function validHtmlStr($s) { return htmlspecialchars($s, ENT_QUOTES); }
  function validInt($v) {
    if (!is_scalar($v)) return '';
    return preg_replace('/[^0-9]/', '', (string)$v);
  }
  function xhtmlHeaders($file, $title) {}
  function getBodyTopHTML() {}
  function getNavBarHTML() { return ''; }
  function xhtmlFooter() {}

  define('ZM_FEATURES_SNAPSHOTS', true);

  $GLOBALS['snapshot_events'] = array(new ZM\Event(11));
  $_REQUEST = array('id' => '5');
  $user = new StubUser();
  $view = '';
  ob_start();
  include $viewFile;
  $html = ob_get_clean();

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) {
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
    }
  }

  check('the thumbnail uses the URL built for the event server',
    strpos($html, 'src="https://zm2.example/zm/index.php?view=image&amp;eid=11&amp;fid=snapshot"') !== false,
    true);
  check('the local image URL is not used',
    strpos($html, 'src="?view=image&eid=11&fid=snapshot"') === false,
    true);

  @unlink($stubdir.'/includes/Event.php');
  @unlink($stubdir.'/includes/Filter.php');
  @unlink($stubdir.'/includes/Snapshot.php');
  @rmdir($stubdir.'/includes');
  @rmdir($stubdir);
  check('the snapshot image is asked for at full size',
    array_key_exists('width', $GLOBALS['thumb_args']) && $GLOBALS['thumb_args']['width'] === null
    && $GLOBALS['thumb_args']['fid'] === 'snapshot', true);

  exit($failures ? 1 : 0);
}
