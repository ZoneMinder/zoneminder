<?php
// Monitor::getStreamHTML() renders the <video> element used for Janus, RTSP2Web
// and Go2RTC with its width and height from the options. The watch and cycle
// views offer a width of '100%', but the style passed it through validInt(),
// which strips the %, so the player came out 100px wide instead of filling
// the page. A dimension in % has to keep its unit.
//
// Run as: php tests/php/test_monitor_video_width_percent.php
// The Monitor.php under test can be chosen with
//   ZM_TEST_MONITOR_PHP=/path/to/Monitor.php

// A percentage width is valid; silence the validInt warning some stubs emit.
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);

$root = __DIR__.'/../..';
$monitor_php = getenv('ZM_TEST_MONITOR_PHP');
if (!$monitor_php) $monitor_php = $root.'/web/includes/Monitor.php';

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

$stub_dir = sys_get_temp_dir().'/zm_monitor_percent_stream_'.getmypid();
@mkdir($stub_dir);
file_put_contents($stub_dir.'/database.php', <<<'STUB'
<?php
namespace {
function dbQuery($sql, $params = null) { return true; }
function dbLastError() { return ''; }
function dbError($sql) { return ''; }
function dbInsertId() { return 1; }
function dbFetchAll($sql, $col = null, $params = null) { return array(); }
function dbFetchOne($sql, $col = null, $params = null) { return null; }
}
namespace ZM { function Debug($m) {} function Warning($m) {} function Error($m) {} function Info($m) {} }
STUB
);
foreach (array('Control', 'Group', 'Manufacturer', 'Model', 'Zone') as $c) {
  file_put_contents("$stub_dir/$c.php", "<?php namespace ZM; class $c extends ZM_Object { protected static \$table='{$c}s'; protected \$defaults=array('Id'=>null,'Name'=>''); public static function find_one(\$p=array(),\$o=array()) { return null; } public static function find(\$p=array(),\$o=array()) { return array(); } }");
}
file_put_contents($stub_dir.'/Server.php', '<?php namespace ZM; class Server extends ZM_Object { protected static $table="Servers"; protected $defaults=array("Id"=>null,"Name"=>""); public static function find_one($p=array(),$o=array()) { $s=new Server(); $s->Id=$p["Id"]; return $s; } public function UrlToZMS($port=null) { return "http://zm/cgi-bin/nph-zms"; } }');
file_put_contents($stub_dir.'/Storage.php', '<?php namespace ZM; class Storage extends ZM_Object { protected static $table="Storage"; protected $defaults=array("Id"=>null,"Name"=>"","Path"=>""); public static function find_one($p=array(),$o=array()) { $s=new Storage(); $s->Id=$p["Id"]; return $s; } }');
set_include_path($stub_dir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());

foreach (array('ZM_OPT_USE_AUTH'=>false, 'ZM_RAND_STREAM'=>false, 'ZM_MIN_STREAMING_PORT'=>0,
    'ZM_WEB_VIDEO_MAXFPS'=>10, 'ZM_WEB_STREAM_METHOD'=>'jpeg', 'ZM_WEB_VIDEO_BITRATE'=>0,
    'ZM_MPEG_LIVE_FORMAT'=>'', 'ZM_RTSP2WEB_PATH'=>'', 'ZM_GO2RTC_PATH'=>'/go2rtc') as $name => $value) {
  if (!defined($name)) define($name, $value);
}

function translate($s) { return $s; }
function reScale($dimension, $scale) { return (int)(($dimension * $scale) / 100); }
function editableMonitor($id) { return true; }
function visibleMonitor($id) { return true; }
function canStream() { return true; }
function validInt($v) { return preg_replace('/[^\-\d]/', '', (string)$v); }
function generateAuthHash($a) { return ''; }
function getImageStreamHTML($id, $src, $width, $height, $title = '') { return '<img id="'.$id.'" src="'.$src.'">'; }
function getImageStill($id, $src, $width, $height, $title = '') { return '<img id="'.$id.'" src="'.$src.'">'; }
function getVideoStreamHTML($id, $src, $width, $height, $format, $title = '') { return '<video id="'.$id.'" src="'.$src.'"></video>'; }
function getWebSiteUrl($id, $src, $width, $height, $title = '') { return '<iframe id="'.$id.'" src="'.$src.'"></iframe>'; }

$basename = '';
$view = '';
$user = null;

require_once($root.'/web/includes/Object.php');
require_once($monitor_php);

$monitor = new ZM\Monitor(array(
  'Id'=>7, 'Width'=>640, 'Height'=>480, 'ServerId'=>1, 'Orientation'=>'ROTATE_0',
  'Go2RTCEnabled'=>1,
));

$html = $monitor->getStreamHTML(array('width'=>'100%', 'height'=>'auto', 'scale'=>0, 'mode'=>'single'));
$style = preg_match('/<video id="liveStream7"[^>]*style="([^"]*)"/', $html, $m) ? $m[1] : null;
check('a percentage width keeps its % in the video style', $style, 'width:100%;');

$html = $monitor->getStreamHTML(array('width'=>'320px', 'height'=>'240px', 'scale'=>0, 'mode'=>'single'));
$style = preg_match('/<video id="liveStream7"[^>]*style="([^"]*)"/', $html, $m) ? $m[1] : null;
check('a px width and height still render in px', $style, 'width:320px;height:240px;');

array_map('unlink', glob($stub_dir.'/*'));
@rmdir($stub_dir);
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
