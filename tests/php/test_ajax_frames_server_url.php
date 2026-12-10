<?php
// The Frames list builds a thumbnail URL per frame. When the event was
// recorded by another server, the list still built a relative ?view=image URL,
// so server A was asked for the frame files that only server B has. The list
// now asks the event for the URL, which points at the event's server and
// carries the auth relay.
//
// Includes the real ajax/frames.php with stubbed ZM\Event and web helpers.
// Pass a frames.php path as the first argument to test another copy (used to
// show the failure against the pre-fix version).
//
// Run as: php tests/php/test_ajax_frames_server_url.php [path/to/ajax/frames.php]

namespace {
  $zmFramesFile = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web/ajax/frames.php';

  define('ZM_WEB_LIST_THUMBS', 1);
  define('ZM_EVENT_IMAGE_DIGITS', 6);
  define('ZM_WEB_LIST_THUMB_WIDTH', 48);
  define('ZM_WEB_LIST_THUMB_HEIGHT', 0);

  $stubdir = sys_get_temp_dir().'/zm_frames_server_url_stubs_'.getmypid();
  @mkdir($stubdir.'/includes', 0700, true);
  file_put_contents($stubdir.'/includes/Filter.php', "<?php\nnamespace ZM;\nclass Filter {}\n");
  set_include_path($stubdir.PATH_SEPARATOR.get_include_path());

  class Fmt { public function format($t) { return '2026-01-01 00:00:00'; } }
  $dateTimeFormatter = new Fmt();
  class TestUser { public function Username() { return 'tester'; } }
  $user = new TestUser();

  function canView($area) { return true; }
  function validInt($v) { return (int)$v; }
  function validHtmlStr($s) { return htmlspecialchars((string)$s); }
  function ajaxError($m) { $GLOBALS['out'] = 'error: '.$m; }
  function ajaxResponse($d) { $GLOBALS['out'] = $d; }
  function dbFetchAll($sql, $col = null, $args = null) {
    return array(array(
      'FrameId' => 7, 'EventId' => 5, 'Type' => 'Alarm',
      'TimeStamp' => '2026-01-01 00:00:00', 'Delta' => 0, 'Score' => 80,
    ));
  }
  function dbFetchOne($sql, $col = null, $args = null) { return 0; }
}

namespace ZM {
  class Monitor {
    public function ViewWidth() { return 640; }
    public function ViewHeight() { return 480; }
  }
  class Event {
    public static $calls = array();
    private $id;
    public function __construct($id) { $this->id = (int)$id; }
    public function canView() { return true; }
    public function Monitor() { return new Monitor(); }
    public function MonitorId() { return 1; }
    public function Path() { return '/nonexistent-zm-frames-server-url'; }
    public function Width() { return 1280; }
    public function Height() { return 720; }
    public function Server() {
      return new class {
        public function Id() { return 2; }
        public function UrlToIndex($port = null) { return 'https://zm2.example/zm/index.php'; }
      };
    }
    public function getThumbnailSrc($args = array(), $querySep = '&') {
      self::$calls[] = $args;
      $query = $args;
      $query['eid'] = $this->id;
      $query['view'] = 'image';
      return 'https://zm2.example/zm/index.php?'.http_build_query($query, '', $querySep);
    }
  }
  function Error($m) {}
}

namespace {
  $_REQUEST = array('task' => 'query', 'eid' => '5');
  include $GLOBALS['zmFramesFile'];

  $data = is_array($GLOBALS['out'] ?? null) ? $GLOBALS['out'] : array();
  $thumb = $data['rows'][0]['Thumbnail'] ?? '';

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

  check('the thumbnail is requested from the event server',
    strpos($thumb, 'src="https://zm2.example/zm/index.php?') !== false,
    true);
  check('the local image URL is not used',
    strpos($thumb, 'src="?view=image') === false,
    true);
  check('the thumbnail keeps the frame id', strpos($thumb, 'fid=7') !== false, true);
  check('the full image is requested from the event server',
    strpos($thumb, 'full_img_src="https://zm2.example/zm/index.php?') !== false,
    true);

  $thumbArgs = \ZM\Event::$calls[0] ?? array();
  $fullArgs = \ZM\Event::$calls[1] ?? array();
  check('the thumbnail carries its dimensions',
    ($thumbArgs['width'] ?? null) === 48 && ($thumbArgs['height'] ?? null) === 36, true);
  check('the full image omits the thumbnail dimensions',
    array_key_exists('width', $fullArgs) && $fullArgs['width'] === null
      && $fullArgs['height'] === null, true);

  @unlink($stubdir.'/includes/Filter.php');
  @rmdir($stubdir.'/includes');
  @rmdir($stubdir);
  exit($failures ? 1 : 0);
}
