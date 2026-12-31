<?php
// Tests web/views/image.php and web/views/view_video.php by including the real
// views against stubbed Event/Frame classes and a fake ffmpeg script.
// Each scenario runs in a child php process because the views declare
// functions and call exit().
//
// Run: php tests/php/test_image_view.php   (from the repo root)

$root = realpath(__DIR__.'/../..');
// Optional: php test_image_view.php <dir containing web/> to test another tree.
if (PHP_SAPI !== 'cli-server' && isset($argv[1])) putenv('ZM_TEST_ROOT='.realpath($argv[1]));
if (getenv('ZM_TEST_ROOT')) $root = getenv('ZM_TEST_ROOT');

if (PHP_SAPI === 'cli-server') {
  // ---- router: run one request against one view ----
  $cfgFile = $_GET['cfg'];
  $cfg = json_decode(file_get_contents($cfgFile), true);
  $root = $cfg['root'];
  $GLOBALS['ZMT'] = $cfg;
  $_REQUEST = $cfg['request'];
  set_include_path($cfg['stubdir'].PATH_SEPARATOR.$root.'/web'.PATH_SEPARATOR.$root.'/web/includes');
  define('ZM_EVENT_IMAGE_DIGITS', 5);
  define('ZM_PATH_FFMPEG', $cfg['ffmpeg']);
  define('ZM_ENABLE_CSRF_MAGIC', false);
  set_error_handler(function($no, $str) use ($cfgFile) {
    file_put_contents($cfgFile.'.errors', $str."\n", FILE_APPEND);
    return true;
  });
  // The server runs with imagecreatefromjpeg disabled so this stand-in can count full decodes.
  function imagecreatefromjpeg($path) {
    file_put_contents($GLOBALS['ZMT']['decodeLog'], "1\n", FILE_APPEND);
    return imagecreatefromstring(file_get_contents($path));
  }
  function canView($what) { return in_array($what, $GLOBALS['ZMT']['canView']); }
  function canEdit($what) { return false; }
  function validInt($input) {
    if (!is_scalar($input)) return '';
    return preg_replace('/[^\-\d]/', '', $input);
  }
  ob_start();
  $view = '';
  include $root.'/web/views/'.$cfg['view'].'.php';
  exit();
}

// ---- parent ----
$passed = 0;
$failed = 0;
function check($label, $ok, $detail = '') {
  global $passed, $failed;
  if ($ok) {
    $passed++;
    echo "  ok $label\n";
  } else {
    $failed++;
    echo "  FAIL $label $detail\n";
  }
}

$tmp = sys_get_temp_dir().'/zm_image_view_'.getmypid();
mkdir($tmp, 0700, true);
mkdir($tmp.'/inc/includes', 0700, true);

file_put_contents($tmp.'/inc/includes/Event.php', <<<'EOT'
<?php
namespace ZM;
function Debug($s) {}
function Info($s) {}
function Warning($s) {}
function Error($s) {}
class Event {
  private $d = array();
  public function __construct($id = 0) {
    $e = $GLOBALS['ZMT']['event'];
    if ($id == $e['Id'] or (is_array($id) and in_array($e['Id'], $id))) $this->d = $e;
  }
  public static function find_one($p) {
    $e = new Event($p['Id']);
    return $e->Id() ? $e : null;
  }
  public function canView() { return true; }
  public function Id() { return isset($this->d['Id']) ? $this->d['Id'] : 0; }
  public function MonitorId() { return 1; }
  public function Path() { return $this->d['Path']; }
  public function SaveJPEGs() { return $this->d['SaveJPEGs']; }
  public function DefaultVideo() { return $this->d['DefaultVideo']; }
  public function MaxScore() { return 0; }
  public function Frames() { return $this->d['Frames']; }
  public function Width() { return isset($this->d['Width']) ? $this->d['Width'] : 0; }
  public function Height() { return isset($this->d['Height']) ? $this->d['Height'] : 0; }
  public function EndDateTime() { return $this->d['EndDateTime']; }
  public function DiskSpace($v) {}
  public function find_virtual_frame($fid) {
    $f = new Frame();
    $f->FrameId($fid);
    $f->Delta($fid * 0.1);
    return $f;
  }
}
EOT);
file_put_contents($tmp.'/inc/includes/Frame.php', <<<'EOT'
<?php
namespace ZM;
class Frame {
  private $d = array('FrameId' => 0, 'Delta' => 0);
  public static function find_one($p, $o = array()) {
    foreach ($GLOBALS['ZMT']['frames'] as $row) {
      $ok = true;
      foreach ($p as $k => $v) if (!isset($row[$k]) or $row[$k] != $v) $ok = false;
      if ($ok) { $f = new Frame(); $f->d = $row; return $f; }
    }
    return null;
  }
  public function FrameId($n = null) { if ($n !== null) $this->d['FrameId'] = $n; return $this->d['FrameId']; }
  public function Delta($n = null) { if ($n !== null) $this->d['Delta'] = $n; return $this->d['Delta']; }
  public function Id($n = null) { if ($n !== null) $this->d['Id'] = $n; return isset($this->d['Id']) ? $this->d['Id'] : 0; }
}
EOT);

// A fake ffmpeg: logs its arguments and writes a small jpeg to the last argument.
$ffmpegLog = $tmp.'/ffmpeg.log';
$srcJpg = $tmp.'/src.jpg';
$im = imagecreatetruecolor(64, 48);
imagejpeg($im, $srcJpg);
file_put_contents($tmp.'/ffmpeg', "#!/bin/sh\nfor a in \"\$@\"; do l=\"\$a\"; done\nprintf '%s\\n' \"\$*\" >> ".escapeshellarg($ffmpegLog)."\ncp ".escapeshellarg($srcJpg)." \"\$l\"\n");
chmod($tmp.'/ffmpeg', 0700);

$port = 20000 + (getmypid() % 20000);
$base = 'http://127.0.0.1:'.$port;
$server = proc_open(array(PHP_BINARY, '-d', 'disable_functions=imagecreatefromjpeg', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log='.$tmp.'/php.log', '-S', '127.0.0.1:'.$port, __FILE__),
  array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
for ($i = 0; $i < 50; $i++) {
  $c = @fsockopen('127.0.0.1', $port);
  if ($c) { fclose($c); break; }
  usleep(100000);
}

$scn = 0;
function run_view($view, $request, $eventOver = array(), $files = array(), $opts = array()) {
  global $tmp, $scn, $ffmpegLog, $srcJpg, $root;
  $scn++;
  $dir = $tmp.'/ev'.$scn;
  mkdir($dir, 0700, true);
  foreach ($files as $name => $content) {
    file_put_contents($dir.'/'.$name, $content === true ? file_get_contents($srcJpg) : $content);
  }
  if (isset($opts['touch'])) foreach ($opts['touch'] as $name => $when) touch($dir.'/'.$name, $when);
  @unlink($ffmpegLog);
  @unlink($tmp.'/decodes'.$scn);
  $event = array_merge(array(
    'Id' => 5, 'Path' => $dir, 'SaveJPEGs' => 0, 'DefaultVideo' => '',
    'Frames' => 30, 'EndDateTime' => '2026-01-01 00:00:00',
  ), $eventOver);
  $cfg = array(
    'view' => $view, 'request' => $request, 'event' => $event,
    'frames' => isset($opts['frames']) ? $opts['frames'] : array(),
    'canView' => isset($opts['canView']) ? $opts['canView'] : array('Events', 'Snapshots'),
    'stubdir' => $tmp.'/inc', 'ffmpeg' => $tmp.'/ffmpeg',
    'root' => $root, 'decodeLog' => $tmp.'/decodes'.$scn,
  );
  file_put_contents($tmp.'/cfg'.$scn.'.json', json_encode($cfg));
  $errFile = $tmp.'/cfg'.$scn.'.json.errors';
  @unlink($errFile);
  $ctx = stream_context_create(array('http' => array('ignore_errors' => true, 'timeout' => 20)));
  $body = @file_get_contents($GLOBALS['base'].'/?cfg='.urlencode($tmp.'/cfg'.$scn.'.json'), false, $ctx);
  $res = array('headers' => isset($http_response_header) ? $http_response_header : array(), 'status' => 0);
  if ($res['headers'] && preg_match('@^HTTP/\S+ (\d+)@', $res['headers'][0], $m)) $res['status'] = (int)$m[1];
  $res['body'] = (string)$body;
  $res['errors'] = file_exists($errFile) ? array_values(array_filter(explode("\n", file_get_contents($errFile)))) : array();
  $res['fatal'] = $res['status'] >= 500;
  $res['raw'] = $res['body'];
  $res['dir'] = $dir;
  $res['decodes'] = file_exists($tmp.'/decodes'.$scn) ? count(file($tmp.'/decodes'.$scn)) : 0;
  $res['ffmpeg'] = file_exists($ffmpegLog) ? trim(file_get_contents($ffmpegLog)) : '';
  return $res;
}
function header_of($res, $name) {
  foreach ($res['headers'] as $h) {
    if (stripos($h, $name.':') === 0) return trim(substr($h, strlen($name) + 1));
  }
  return null;
}

echo "control: stored frame is served as is\n";
$r = run_view('image', array('eid' => 5, 'fid' => 3), array(), array('00003-capture.jpg' => true),
  array('frames' => array(array('EventId' => 5, 'FrameId' => 3, 'Delta' => 0.3))));
check("image/jpeg content type", header_of($r, "Content-type") === "image/jpeg", json_encode($r["headers"]));
check('bytes are the stored jpeg', $r['body'] === file_get_contents($srcJpg));

echo "control: width and height scale the image\n";
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'width' => 32, 'height' => 24), array(), array('00003-capture.jpg' => true),
  array('frames' => array(array('EventId' => 5, 'FrameId' => 3, 'Delta' => 0.3))));
$size = @getimagesizefromstring($r['body']);
check('scaled to 32x24', $size && $size[0] == 32 && $size[1] == 24);

echo "view_video.php on an event with no video file\n";
// DefaultVideo is empty, so the path is the event directory itself. fopen()
// succeeds on a directory, so the view answered 200 with Content-Length 4096
// and no body instead of 404.
$r = run_view('view_video', array('eid' => 5));
check('answers 404', $r['status'] === 404, 'status='.var_export($r['status'], true));
check('does not announce a 4096 byte body', header_of($r, 'Content-Length') === null);
check('no PHP warnings', $r['errors'] === array(), json_encode($r['errors']));

echo "image.php Content-Disposition for objdetect gif and mp4\n";
foreach (array('objdetect_gif' => 'gif', 'objdetect_mp4' => 'mp4') as $fid => $ext) {
  $r = run_view('image', array('eid' => 5, 'fid' => $fid), array(), array('objdetect.'.$ext => 'GIF89a-not-really-an-image'));
  $cd = (string)header_of($r, 'Content-Disposition');
  check("$fid file name ends in .$ext", preg_match('/_objdetect\.'.$ext.'"$/', $cd) === 1, $cd);
}

echo "image.php scale on a jpeg that cannot be decoded\n";
// A zero length jpeg (zmc has created the file but not written it yet).
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'scale' => 50), array(), array('00003-capture.jpg' => ''),
  array('frames' => array(array('EventId' => 5, 'FrameId' => 3, 'Delta' => 0.3))));
check('no fatal error', !$r['fatal'], 'status='.$r['status'].' '.@file_get_contents($tmp.'/php.log'));

echo "image.php fid past the last frame of a closed event\n";
$ev = array('DefaultVideo' => 'video.mp4', 'Frames' => 30);
$r = run_view('image', array('eid' => 5, 'fid' => 400), $ev, array('video.mp4' => 'x'));
check('answers 404', $r['status'] === 404, 'status='.var_export($r['status'], true));
check('does not run ffmpeg', $r['ffmpeg'] === '', $r['ffmpeg']);
check('does not create an image file', !file_exists($r['dir'].'/00400-capture.jpg'));
$r = run_view('image', array('eid' => 5, 'fid' => 25), $ev, array('video.mp4' => 'x'));
check('last-frames-in-range fid is still extracted', file_exists($r['dir'].'/00025-capture.jpg') && $r['ffmpeg'] !== '');
$r = run_view('image', array('eid' => 5, 'fid' => 400), array_merge($ev, array('EndDateTime' => null)), array('video.mp4' => 'x'));
check('open event (Frames not final) is not clamped', file_exists($r['dir'].'/00400-capture.jpg'));

echo "image.php with a list of event ids\n";
$r = run_view('image', array('eid' => array(5, 6), 'fid' => 3), array(), array('00003-capture.jpg' => true));
check('answers 400', $r['status'] === 400, 'status='.var_export($r['status'], true));
check('does not send the image', $r['body'] !== file_get_contents($srcJpg));

echo "image.php fractional width\n";
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'width' => '32.5', 'height' => '24'), array(), array('00003-capture.jpg' => true),
  array('frames' => array(array('EventId' => 5, 'FrameId' => 3, 'Delta' => 0.3))));
check('no deprecation raised', $r['errors'] === array(), json_encode($r['errors']));
check('cache file name uses whole pixels', count(glob($r['dir'].'/00003-capture-32x24.jpg')) === 1, implode(',', array_map('basename', glob($r['dir'].'/*'))));

echo "image.php virtual frame number is not echoed into the file name\n";
$r = run_view('image', array('eid' => 5, 'fid' => '2"x'), array(), array('00002-capture.jpg' => true));
check('file name holds only the frame number', header_of($r, 'Content-Disposition') === 'inline; filename="1_5_2.jpg"', (string)header_of($r, 'Content-Disposition'));

echo "image.php with no fid and no Events permission\n";
$r = run_view('image', array(), array(), array(), array('canView' => array()));
check('no undefined index warning', $r['errors'] === array(), json_encode($r['errors']));

echo "image.php Cache-Control for snapshot and alarm images\n";
// snapshot.jpg and alarm.jpg are rewritten while the event is recording.
foreach (array('snapshot', 'alarm') as $fid) {
  $r = run_view('image', array('eid' => 5, 'fid' => $fid), array('EndDateTime' => null), array($fid.'.jpg' => true));
  $cc = (string)header_of($r, 'Cache-Control');
  check("$fid of an open event is served", $r['status'] === 200, 'status='.$r['status']);
  check("$fid of an open event is not cached for a day", strpos($cc, 'max-age=86400') === false && $cc !== '', $cc);
  $r = run_view('image', array('eid' => 5, 'fid' => $fid), array(), array($fid.'.jpg' => true));
  check("$fid of a finished event keeps the day long max-age", header_of($r, 'Cache-Control') === 'max-age=86400', (string)header_of($r, 'Cache-Control'));
  $exp = strtotime((string)header_of($r, 'Expires'));
  check("$fid of a finished event: Expires matches max-age", $exp !== false && abs($exp - (time() + 86400)) < 120, (string)header_of($r, 'Expires'));
}

echo "image.php scale of an analysis image smaller than its event\n";
// The source is 64x48. In a 128x96 event, 50% is 64x48, the size the full frames get.
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'scale' => 50), array('Width' => 128, 'Height' => 96),
  array('00003-capture.jpg' => true), array('frames' => array(array('EventId' => 5, 'FrameId' => 3, 'Delta' => 0.3))));
$size = @getimagesizefromstring($r['body']);
check('scaled from the size of the event', $size && $size[0] == 64 && $size[1] == 48, 'status='.$r['status'].' '.json_encode($size ? array_slice($size, 0, 2) : $size));
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'scale' => 50), array('Width' => 64, 'Height' => 48),
  array('00003-capture.jpg' => true), array('frames' => array(array('EventId' => 5, 'FrameId' => 3, 'Delta' => 0.3))));
$size = @getimagesizefromstring($r['body']);
check('a frame of the size of the event is scaled from its own size', $size && $size[0] == 32 && $size[1] == 24, 'status='.$r['status']);

echo "image.php cached thumbnail with only a width\n";
// The source is a truncated jpeg: its header gives the size but it cannot be
// decoded, so a fresh cache hit must be served without decoding the source.
$frames = array('frames' => array(array('EventId' => 5, 'FrameId' => 3, 'Delta' => 0.3)));
$headerOnly = substr(file_get_contents($srcJpg), 0, 300);
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'width' => 32), array(),
  array('00003-capture.jpg' => $headerOnly, '00003-capture-32x24.jpg' => 'CACHED-THUMBNAIL'),
  array_merge($frames, array('touch' => array('00003-capture.jpg' => time() - 100, '00003-capture-32x24.jpg' => time()))));
check('fresh cached thumbnail is served without decoding the source', $r['body'] === 'CACHED-THUMBNAIL', 'status='.$r['status'].' len='.strlen($r['body']));
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'height' => 24), array(),
  array('00003-capture.jpg' => $headerOnly, '00003-capture-32x24.jpg' => 'CACHED-THUMBNAIL'),
  array_merge($frames, array('touch' => array('00003-capture.jpg' => time() - 100, '00003-capture-32x24.jpg' => time()))));
check('same with only a height', $r['body'] === 'CACHED-THUMBNAIL', 'status='.$r['status']);
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'width' => 32), array(),
  array('00003-capture.jpg' => true, '00003-capture-32x24.jpg' => 'STALE-THUMBNAIL'),
  array_merge($frames, array('touch' => array('00003-capture.jpg' => time(), '00003-capture-32x24.jpg' => time() - 100))));
$size = @getimagesizefromstring($r['body']);
check('stale cache is regenerated at 32x24', $size && $size[0] == 32 && $size[1] == 24);
check('stale cache file is rewritten', @getimagesize($r['dir'].'/00003-capture-32x24.jpg') !== false);
// File times are whole seconds here, and an event can write snapshot.jpg again
// in the second its thumbnail was made.
$now = time();
$r = run_view('image', array('eid' => 5, 'fid' => 'snapshot', 'width' => 32), array('EndDateTime' => ''),
  array('snapshot.jpg' => true, 'snapshot-32x24.jpg' => 'STALE-THUMBNAIL'),
  array('touch' => array('snapshot.jpg' => $now, 'snapshot-32x24.jpg' => $now)));
$size = @getimagesizefromstring($r['body']);
check('a cached thumbnail from the same second as its source is regenerated', $size && $size[0] == 32 && $size[1] == 24, 'len='.strlen($r['body']));
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'width' => 32), array(), array('00003-capture.jpg' => true), $frames);
$size = @getimagesizefromstring($r['body']);
check('absent cache is created at 32x24', $size && $size[0] == 32 && $size[1] == 24 && file_exists($r['dir'].'/00003-capture-32x24.jpg'));

echo "image.php counts full decodes of the source\n";
// The source is 64x48, so each of these requests means a 32x24 thumbnail.
$fresh = array_merge($frames, array('touch' => array('00003-capture.jpg' => time() - 100, '00003-capture-32x24.jpg' => time())));
foreach (array('width' => 32, 'height' => 24, 'scale' => 50) as $key => $value) {
  $r = run_view('image', array('eid' => 5, 'fid' => 3, $key => $value), array(),
    array('00003-capture.jpg' => true, '00003-capture-32x24.jpg' => 'CACHED-THUMBNAIL'), $fresh);
  check("fresh cached thumbnail, $key only: served", $r['body'] === 'CACHED-THUMBNAIL', 'status='.$r['status']);
  check("fresh cached thumbnail, $key only: source not decoded", $r['decodes'] === 0, 'decodes='.$r['decodes']);
}
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'width' => 32), array(), array('00003-capture.jpg' => true), $frames);
check('cache miss decodes the source once', $r['decodes'] === 1, 'decodes='.$r['decodes']);
check('cache miss writes the thumbnail it sent', $r['body'] !== '' && $r['body'] === @file_get_contents($r['dir'].'/00003-capture-32x24.jpg'));
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'scale' => 50), array(), array('00003-capture.jpg' => true), $frames);
$size = @getimagesize($r['dir'].'/00003-capture-32x24.jpg');
check('scale-only cache miss decodes once and writes the 32x24 thumbnail', $r['decodes'] === 1 && $size && $size[0] == 32, 'decodes='.$r['decodes']);
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'width' => 32), array(),
  array('00003-capture.jpg' => true, '00003-capture-32x24.jpg' => 'STALE-THUMBNAIL'),
  array_merge($frames, array('touch' => array('00003-capture.jpg' => time(), '00003-capture-32x24.jpg' => time() - 100))));
check('source newer than the thumbnail decodes once and regenerates it', $r['decodes'] === 1 && @getimagesize($r['dir'].'/00003-capture-32x24.jpg') !== false, 'decodes='.$r['decodes']);

echo "image.php source whose header gives a zero height\n";
// getimagesize() reads the size from the SOF marker without decoding, so a
// corrupt file can report a zero height that the decode would have refused.
$zeroHeight = file_get_contents($srcJpg);
$sof = strpos($zeroHeight, "\xFF\xC0");
$zeroHeight[$sof + 5] = "\0";
$zeroHeight[$sof + 6] = "\0";
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'width' => 32), array(), array('00003-capture.jpg' => $zeroHeight), $frames);
$size = @getimagesizefromstring($r['body']);
check('with only a width, the error image is sent at 32x240', $size && $size[0] == 32 && $size[1] == 240, 'status='.$r['status'].' len='.strlen($r['body']));
$r = run_view('image', array('eid' => 5, 'fid' => 3, 'height' => 24), array(), array('00003-capture.jpg' => $zeroHeight), $frames);
$size = @getimagesizefromstring($r['body']);
check('with only a height, the error image is sent at 320x24', $size && $size[0] == 320 && $size[1] == 24, 'status='.$r['status'].' len='.strlen($r['body']));

echo "\n$passed passed, $failed failed\n";
proc_terminate($server);
exec('rm -rf '.escapeshellarg($tmp));
exit($failed ? 1 : 0);
