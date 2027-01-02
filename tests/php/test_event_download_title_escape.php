<?php
// views/event.php prints Event::DefaultVideo() into the download button's title
// attribute without escaping it. A filename containing a double quote breaks
// out of the attribute, so the title is truncated and an attribute (an event
// handler, for example) can be injected. The filename is only validated to be a
// bare filename, not against quotes, so it can reach this page from the API.
//
// Run as: php tests/php/test_event_download_title_escape.php [event.php | root]

$arg = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$path = is_file($arg) ? $arg : rtrim($arg, '/').'/web/skins/classic/views/event.php';
$src = file_get_contents($path);
if ($src === false) {
  echo "FAIL - could not read $path\n";
  exit(1);
}
if (!preg_match('/<a id="downloadBtn".*?<\/a>/s', $src, $m)) {
  echo "FAIL - could not find the download button in $path\n";
  exit(1);
}

function translate($s) { return $s; }
function validHtmlStr($s) {
  if (is_null($s) or is_array($s)) return '';
  return htmlspecialchars($s, ENT_QUOTES);
}
class EventStub {
  public $video;
  public function __construct($video) { $this->video = $video; }
  public function getStreamSrc($args, $sep = '&') { return '?view=view_video&eid=1'; }
  public function DefaultVideo() { return $this->video; }
}

$failures = 0;
$passes = 0;
function check($name, $ok, $detail = '') {
  global $failures, $passes;
  if ($ok) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name".($detail !== '' ? "\n  $detail" : '')."\n";
  }
}

function render_download_button($block, $video) {
  $Event = new EventStub($video);
  ob_start();
  eval('?>'.$block);
  return ob_get_clean();
}

$html = render_download_button($m[0], 'cam" onmouseover="alert(1).mp4');
check('the quoted filename is escaped in the title attribute',
  strpos($html, 'title="Download cam&quot; onmouseover=&quot;alert(1).mp4"') !== false,
  trim($html));
check('no second attribute is injected',
  strpos($html, '" onmouseover="') === false,
  trim($html));

$html = render_download_button($m[0], 'clip.mp4');
check('a plain filename still shows in the title',
  strpos($html, 'title="Download clip.mp4"') !== false,
  trim($html));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
