<?php
// Monitor::getStreamSrc() and Monitor::getStreamHTML() compute a percentage
// scale with intval(), which truncates. A pixel width or height below 1% of the
// monitor (a 48px thumbnail on a 7680px wide camera) truncates to 0, and
// getStreamSrc() treats scale <= 0 as "unscaled" (100), so the request fetches
// full-resolution frames instead of the tiny stream. The same truncation drops
// the fraction from scales like 62.5.
// Run as: php tests/php/test_monitor_scale_floor.php

error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);

$root = __DIR__.'/../..';
$monitor_php = getenv('ZM_TEST_MONITOR_PHP');
if (!$monitor_php) $monitor_php = $root.'/web/includes/Monitor.php';

$failures = 0;
$passes = 0;
function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

// Stubs for the database and the related models, as in test_monitor_zero_size_stream.php.
$stub_dir = sys_get_temp_dir().'/zm_monitor_scale_floor_'.getmypid();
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
    'ZM_MPEG_LIVE_FORMAT'=>'', 'ZM_RTSP2WEB_PATH'=>'', 'ZM_GO2RTC_PATH'=>'') as $name => $value) {
  if (!defined($name)) define($name, $value);
}

function translate($s) { return $s; }
function reScale($dimension, $scale) { return (int)(($dimension * $scale) / 100); }
function editableMonitor($id) { return true; }
function visibleMonitor($id) { return true; }
function canStream() { return true; }
function validInt($v) { return (int)$v; }
function validJsStr($v) { return (string)$v; }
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

function call($monitor, $method, $args) {
  try {
    return $monitor->$method($args);
  } catch (\Throwable $e) {
    return 'THREW: '.get_class($e).': '.$e->getMessage();
  }
}

function has_scale($s, $scale) {
  return is_string($s) and strpos($s, 'THREW:') !== 0
    and preg_match('/scale='.$scale.'(?:&|&amp;|$)/', $s) === 1;
}

$wide = new ZM\Monitor(array('Id'=>3, 'Width'=>7680, 'Height'=>4320, 'ServerId'=>1, 'Orientation'=>'ROTATE_0'));

// --- getStreamSrc from a pixel width / height ------------------------------
$src = call($wide, 'getStreamSrc', array('width'=>48));
check('48px on a 7680px monitor asks for scale 1, not full size', has_scale($src, 1), true);
check('48px on a 7680px monitor does not ask for scale 100', has_scale($src, 100), false);

$src = call($wide, 'getStreamSrc', array('height'=>27));
check('27px on a 4320px monitor asks for scale 1, not full size', has_scale($src, 1), true);
check('27px on a 4320px monitor does not ask for scale 100', has_scale($src, 100), false);

$src = call($wide, 'getStreamSrc', array('width'=>4800));
check('4800px on a 7680px monitor rounds 62.5 up to scale 63', has_scale($src, 63), true);

// --- getStreamHTML from a px width ----------------------------------------
$html = call($wide, 'getStreamHTML', array('width'=>'48px'));
check('a 48px stream element renders scale 1, not full size',
  is_string($html) and strpos($html, 'imageFeed') !== false and has_scale($html, 1) and !has_scale($html, 100), true);

$html = call($wide, 'getStreamHTML', array('width'=>'4800px'));
check('a 4800px stream element renders scale 63',
  is_string($html) and has_scale($html, 63), true);

@unlink($stub_dir.'/database.php');
foreach (array('Control', 'Group', 'Manufacturer', 'Model', 'Zone', 'Server', 'Storage') as $c) @unlink("$stub_dir/$c.php");
@rmdir($stub_dir);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
