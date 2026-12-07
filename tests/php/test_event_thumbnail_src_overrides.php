<?php
// Event::getThumbnailSrc() is the per-server image URL builder the views use.
// It used to overwrite fid and the dimensions in the caller's arguments, so a
// caller could not ask for a specific frame or for the image at its own size.
// The object detection modal and the frames list need both: the modal wants
// fid=objdetect without a thumbnail size, and the frames list wants each
// frame's fid. Caller-supplied values are now kept; the defaults still apply.
//
// Extracts and evals the real method, so no database is needed.
//
// Run as: php tests/php/test_event_thumbnail_src_overrides.php [web-root]

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web';

define('ZM_MIN_STREAMING_PORT', 0);
define('ZM_OPT_USE_AUTH', false);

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

function method_source($file, $name) {
  $src = file_get_contents($file);
  if (!preg_match('/^  (?:public )?function '.$name.'\(.*?^  \}/ms', $src, $m)) {
    echo "FAIL - cannot find $name in $file\n";
    exit(1);
  }
  return $m[0];
}

class ServerStub {
  public function UrlToIndex($port = null) { return 'https://zm2.example/zm/index.php'; }
}

eval('#[AllowDynamicProperties]
class EventStub {
  public function __construct() { $this->Id = 5; $this->MonitorId = 1; }
  public function Server() { return new ServerStub(); }
  public function Path() { return "/nonexistent"; }
  public function ThumbnailWidth() { return 48; }
  public function ThumbnailHeight() { return 36; }
  '.method_source($root.'/includes/Event.php', 'getThumbnailSrc').'
}');

function query_of($url) {
  parse_str(parse_url($url, PHP_URL_QUERY), $query);
  return $query;
}

$event = new EventStub();

$query = query_of($event->getThumbnailSrc(array('fid' => 'objdetect', 'width' => null, 'height' => null)));
check('a caller-supplied fid is kept', $query['fid'] ?? null, 'objdetect');
check('the event id is still added', $query['eid'] ?? null, '5');
check('the image view is still requested', $query['view'] ?? null, 'image');
check('a null width is left out', array_key_exists('width', $query), false);
check('a null height is left out', array_key_exists('height', $query), false);

$query = query_of($event->getThumbnailSrc(array('fid' => 7, 'width' => 64, 'height' => 32, 'filename' => '1_5_7.jpg'), '&'));
check('a numeric frame id is kept', $query['fid'] ?? null, '7');
check('caller dimensions are kept', array($query['width'] ?? null, $query['height'] ?? null), array('64', '32'));
check('other caller arguments are passed through', $query['filename'] ?? null, '1_5_7.jpg');

$query = query_of($event->getThumbnailSrc());
check('with no fid the snapshot default still applies', $query['fid'] ?? null, 'snapshot');
check('with no dimensions the thumbnail defaults still apply',
  array($query['width'] ?? null, $query['height'] ?? null), array('48', '36'));

exit($failures ? 1 : 0);
