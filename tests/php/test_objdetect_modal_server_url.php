<?php
// The object detection modal on an Events page served by server A can be
// opened for an event recorded by server B. The modal noticed the event was
// remote and skipped the local file check, but still built a relative
// ?view=image URL, so the browser asked server A for the detection image that
// only server B has. It now asks the event for the URL, which names the
// recording server and carries the auth relay.
//
// Includes the real modal with a stubbed ZM\Event. Pass an objdetect.php path
// as the first argument to test another copy (used to show the pre-fix failure).
//
// Run as: php tests/php/test_objdetect_modal_server_url.php [path/to/objdetect.php]

namespace ZM {
  class EventServer {
    public function Id() { return 2; }
  }

  class Event {
    public static $calls = array();
    private $eid;
    public function __construct($eid) { $this->eid = $eid; }
    public static function find_one(array $criteria) {
      return new Event(isset($criteria['Id']) ? $criteria['Id'] : 0);
    }
    public function canView() { return true; }
    public function Path() { return '/nonexistent-zm-objdetect-server-url'; }
    public function Server() { return new EventServer(); }
    public function getThumbnailSrc($args = array(), $querySep = '&') {
      self::$calls[] = $args;
      return 'https://zm2.example/zm/index.php?view=image'.$querySep.'eid='.$this->eid
        .$querySep.'fid='.$args['fid'];
    }
  }

  function Error($message) {}
}

namespace {
  $root = isset($argv[1]) ? $argv[1]
    : __DIR__.'/../../web/ajax/modals/objdetect.php';

  function validInt($value) { return preg_replace('/[^\-\d]/', '', $value); }
  function validCardinal($value) { return preg_replace('/\D/', '', $value); }
  function translate($text) { return $text; }

  define('ZM_SERVER_ID', 1);

  $_REQUEST = array('eid' => '12');
  ob_start();
  include $root;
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

  check('the image is requested from the event server',
    strpos($html, 'src="https://zm2.example/zm/index.php?view=image&amp;eid=12&amp;fid=objdetect"') !== false,
    true);
  check('the local image URL is not used',
    strpos($html, 'src="?view=image') === false,
    true);

  $call = \ZM\Event::$calls ? \ZM\Event::$calls[0] : null;
  check('the detection image keeps fid=objdetect', $call ? $call['fid'] : null, 'objdetect');
  check('the modal asks for the image at its own size', $call && array_key_exists('width', $call) && $call['width'] === null && $call['height'] === null, true);

  exit($failures ? 1 : 0);
}
