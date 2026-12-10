<?php
// A WebSite monitor's Path is a URL such as https://user:pass@host/ and it is
// printed into the page by getWebSiteUrl() from two places:
//  - Monitor::getStreamHTML(), used by the watch and montage views;
//  - the WebSite branch of views/montage.php.
// Path() can return that userinfo, for example when the stored User and Pass
// fields no longer match the Path. The credentials are for users who can edit
// the monitor, so a viewer must get the URL without them, while an editor still
// gets Path unchanged.
//
// The real Monitor is loaded with stubbed database and models, and the montage
// branch is evaluated with the same monitor, so no database or web server is
// needed.
// Run as: php tests/php/test_website_path_credentials.php [root]   (root defaults to the repo)

$root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';
$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

// The real helper used by Monitor::Path(), extracted so functions.php and its
// includes are not loaded.
$functions = file_get_contents($root.'/web/includes/functions.php');
if (!preg_match('/^function extract_auth_values_from_url\(.*?^}$/ms', $functions, $m)) {
  echo "FAIL - functions.php has no extract_auth_values_from_url()\n";
  exit(1);
}
eval($m[0]);

// The redaction helper used by the fix.
require_once $root.'/web/includes/log_redact.php';

// Stubs for the database and the related models, as in test_monitor_model.php.
$stub_dir = sys_get_temp_dir().'/zm_website_path_'.getmypid();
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
file_put_contents($stub_dir.'/Server.php', '<?php namespace ZM; class Server extends ZM_Object { protected static $table="Servers"; protected $defaults=array("Id"=>null,"Name"=>""); public static function find_one($p=array(),$o=array()) { $s=new Server(); $s->Id=$p["Id"]; return $s; } }');
file_put_contents($stub_dir.'/Storage.php', '<?php namespace ZM; class Storage extends ZM_Object { protected static $table="Storage"; protected $defaults=array("Id"=>null,"Name"=>"","Path"=>""); public static function find_one($p=array(),$o=array()) { $s=new Storage(); $s->Id=$p["Id"]; return $s; } }');
set_include_path($stub_dir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());

// Constants Monitor.php reads.
foreach (array('ZM_OPT_USE_AUTH'=>false, 'ZM_RAND_STREAM'=>false, 'ZM_MIN_STREAMING_PORT'=>0,
    'ZM_WEB_VIDEO_MAXFPS'=>10, 'ZM_WEB_STREAM_METHOD'=>'jpeg', 'ZM_WEB_VIDEO_BITRATE'=>0,
    'ZM_MPEG_LIVE_FORMAT'=>'', 'ZM_RTSP2WEB_PATH'=>'', 'ZM_GO2RTC_PATH'=>'',
    'AUDIO_MOTION_ENABLED'=>false) as $name => $value) {
  if (!defined($name)) define($name, $value);
}

// Global helpers getStreamHTML() reaches for.
function translate($s) { return $s; }
function reScale($dimension, $scale) { return (int)(($dimension * $scale) / 100); }
function editableMonitor($id) { return !empty($GLOBALS['monitor_editable']); }
function visibleMonitor($id) { return true; }
function canStream() { return true; }
function validInt($v) { return (int)$v; }
function validJsStr($v) { return (string)$v; }
function generateAuthHash($a) { return ''; }
function getImageStreamHTML($id, $src, $width, $height, $title = '') { return '<img id="'.$id.'" src="'.$src.'">'; }
function getImageStill($id, $src, $width, $height, $title = '') { return '<img id="'.$id.'" src="'.$src.'">'; }
function getVideoStreamHTML($id, $src, $width, $height, $format, $title = '') { return '<video id="'.$id.'" src="'.$src.'"></video>'; }
function getWebSiteUrl($id, $src, $width, $height, $title = '') {
  $GLOBALS['website_src'] = $src;
  return '<object id="'.$id.'" data="'.$src.'"></object>';
}

// Globals getStreamHTML() declares global.
$basename = '';
$view = '';
$user = null;

require_once($root.'/web/includes/Object.php');
require_once($root.'/web/includes/Monitor.php');

// The WebSite branch of montage.php, with the same monitor and a capturing
// getWebSiteUrl(). The closing brace is added back after the else marker.
$montageSource = file_get_contents($root.'/web/skins/classic/views/montage.php');
if (!preg_match('/^  if \(\$monitor->Type\(\) == \'WebSite\'\) \{.*?^  \} else \{/ms', $montageSource, $m)) {
  echo "FAIL - montage.php has no WebSite branch\n";
  exit(1);
}
$montageBlock = preg_replace('/ else \{$/', '', $m[0]);

function runMontageBlock($block, $monitor, $options, $scale) {
  $GLOBALS['website_src'] = null;
  ob_start();
  eval($block);
  ob_end_clean();
  return $GLOBALS['website_src'];
}

// Path keeps the userinfo when the stored User/Pass differ from it.
$credPath = 'https://admin:hunter2@camera.local/view';
$monitor = new ZM\Monitor(array(
  'Id' => 1,
  'Name' => 'Front',
  'Type' => 'WebSite',
  'Path' => $credPath,
  'User' => 'stored-user',
  'Pass' => 'stored-pass',
  'Width' => 640,
  'Height' => 480,
  'Orientation' => 'ROTATE_0',
  'ServerId' => 1,
));

// --- Monitor::getStreamHTML() -----------------------------------------------
$GLOBALS['monitor_editable'] = false;
$GLOBALS['website_src'] = null;
$html = $monitor->getStreamHTML(array('width' => '320px', 'height' => '240px'));
check('viewer getStreamHTML src has no userinfo', $GLOBALS['website_src'], 'https://camera.local/view');
check('viewer getStreamHTML html has no password', strpos($html, 'hunter2'), false);

$GLOBALS['monitor_editable'] = true;
$GLOBALS['website_src'] = null;
$monitor->getStreamHTML(array('width' => '320px', 'height' => '240px'));
check('editor getStreamHTML keeps the userinfo', $GLOBALS['website_src'], $credPath);

// --- The WebSite branch of montage.php --------------------------------------
$GLOBALS['monitor_editable'] = false;
$src = runMontageBlock($montageBlock, $monitor, array('width' => '320px', 'height' => '240px'), 50);
check('viewer montage src has no userinfo', $src, 'https://camera.local/view');

$GLOBALS['monitor_editable'] = true;
$src = runMontageBlock($montageBlock, $monitor, array('width' => '320px', 'height' => '240px'), 50);
check('editor montage keeps the userinfo', $src, $credPath);

@unlink($stub_dir.'/database.php');
foreach (array('Control', 'Group', 'Manufacturer', 'Model', 'Zone', 'Server', 'Storage') as $c) @unlink("$stub_dir/$c.php");
@rmdir($stub_dir);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
