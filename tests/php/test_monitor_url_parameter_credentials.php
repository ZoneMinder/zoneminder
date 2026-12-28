<?php
// A user who can view a monitor but not edit it does not get the camera's
// credentials. Cameras also take them as URL parameters (snapshot.cgi?user=..&pwd=..)
// and in the path (rtsp://host/user=..&password=..&channel=1), not only as user:password@.
// Run as: php tests/php/test_monitor_url_parameter_credentials.php [root]

$failures = 0;
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
require_once $root.'/web/includes/log_redact.php';
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$cases = array(
  // credentials as parameters
  'query user and pwd' => array('http://cam/cgi-bin/snapshot.cgi?user=admin&pwd=s3cret', 'http://cam/cgi-bin/snapshot.cgi?user=&pwd='),
  'query usr and password' => array('rtsp://cam/live?usr=admin&password=s3cret', 'rtsp://cam/live?usr=&password='),
  'loginuse and loginpas' => array('http://cam/decoder_control.cgi?loginuse=admin&loginpas=s3cret&command=0', 'http://cam/decoder_control.cgi?loginuse=&loginpas=&command=0'),
  'username and password' => array('http://cam/onvif/device_service?username=admin&password=s3cret', 'http://cam/onvif/device_service?username=&password='),
  'in the path' => array('rtsp://cam:554/user=admin&password=s3cret&channel=1&stream=0.sdp?real_stream', 'rtsp://cam:554/user=&password=&channel=1&stream=0.sdp?real_stream'),
  'usr and psw' => array('http://cam/snap?usr=admin&psw=s3cret', 'http://cam/snap?usr=&psw='),
  'a password with a semicolon' => array('http://cam/snap?user=admin&pwd=a;b&ch=2', 'http://cam/snap?user=&pwd=&ch=2'),
  'a password with a hash' => array('http://cam/snap?user=admin&pwd=a#b&ch=2', 'http://cam/snap?user=&pwd=&ch=2'),
  'a password with a space' => array('http://cam/snap?user=admin&pwd=a b&ch=2', 'http://cam/snap?user=&pwd=&ch=2'),
  'sid' => array('http://cam/snap?sid=1a2b&side=l', 'http://cam/snap?sid=&side=l'),
  'pw' => array('http://cam/snap?usr=admin&pw=s3cret', 'http://cam/snap?usr=&pw='),
  'u and p' => array('http://cam/snap?u=admin&p=s3cret&up=1', 'http://cam/snap?u=&p=&up=1'),
  'upper case names' => array('http://cam/snap?USER=admin&PWD=s3cret', 'http://cam/snap?USER=&PWD='),
  'token and key' => array('http://cam/snap?token=abc123&apikey=k1&auth=YWRtaW46eA==', 'http://cam/snap?token=&apikey=&auth='),
  '; separated' => array('http://cam/snap?user=admin;pwd=s3cret;ch=2', 'http://cam/snap?user=;pwd=;ch=2'),
  'password with a raw / and ?' => array('http://cam/snap?pwd=a/b?c&ch=1', 'http://cam/snap?pwd=&ch=1'),
  'host spec without a scheme' => array('cam.example/?user=admin&pwd=s3cret', 'cam.example/?user=&pwd='),
  'bare parameter list' => array('usr=admin&pwd=s3cret', 'usr=&pwd='),
  'with userinfo as well' => array('http://u:p@cam/ptz?user=admin&pwd=s3cret', 'http://cam/ptz?user=&pwd='),
  'fragment after a password taken as part of it' => array('http://cam/snap?pwd=s3cret#top', 'http://cam/snap?pwd='),
  // what must survive unchanged
  'channel and subtype' => array('rtsp://cam:554/cam/realmonitor?channel=1&subtype=0', 'rtsp://cam:554/cam/realmonitor?channel=1&subtype=0'),
  'value 0' => array('http://cam/snap?stream=0', 'http://cam/snap?stream=0'),
  'no parameters' => array('rtsp://cam:554/h264Preview_01_main', 'rtsp://cam:554/h264Preview_01_main'),
  'accents and CJK' => array("http://cam/Türklingel/カメラ?name=Café&ch=1", "http://cam/Türklingel/カメラ?name=Café&ch=1"),
  'a path segment named users' => array('http://cam/users/list?ch=1', 'http://cam/users/list?ch=1'),
  'device path' => array('/dev/video0', '/dev/video0'),
  'host and port' => array('192.168.1.5:80', '192.168.1.5:80'),
  'empty' => array('', ''),
);
foreach ($cases as $name => $c) check($name, ZM\removeUrlCredentials($c[0]), $c[1]);

// The API's hideCredentials(), lifted out of AppController
function extractMethod($source, $name) {
  if (!preg_match('/(public|private|protected) function '.$name.'\(/', $source, $m, PREG_OFFSET_CAPTURE)) return '';
  $start = $m[0][1];
  $open = strpos($source, '{', $start);
  $depth = 0;
  for ($i = $open; $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  return substr($source, $start, $i - $start + 1);
}
$app = file_get_contents($root.'/web/api/app/Controller/AppController.php');
$method = extractMethod($app, 'hideCredentials');
check('hideCredentials found in AppController', $method !== '', true);
eval('class UrlCredCtl { '.str_replace('protected function', 'public function', $method).' }');
class UrlCredMonitor {
  public $edit;
  function __construct($edit) { $this->edit = $edit; }
  function canEdit() { return $this->edit; }
}
$row = array(
  'Id' => 7,
  'Host' => 'cam.example/?user=admin&pwd=hostpw',
  'Path' => 'http://cam.example/cgi-bin/snapshot.cgi?user=admin&pwd=pathpw',
  'SecondPath' => 'rtsp://cam.example:554/user=admin&password=secondpw&channel=1&stream=1.sdp',
  'ONVIF_URL' => 'http://cam.example/onvif/device_service?username=admin&password=onvifpw',
  'ControlAddress' => 'http://ctl:ctlpw@cam.example/ptz?loginuse=admin&loginpas=controlpw',
);
$ctl = new UrlCredCtl();
check('an editor gets the row as stored', $ctl->hideCredentials($row, new UrlCredMonitor(true)), $row);
$seen = $ctl->hideCredentials($row, new UrlCredMonitor(false));
foreach (array('Host' => 'hostpw', 'Path' => 'pathpw', 'SecondPath' => 'secondpw', 'ONVIF_URL' => 'onvifpw', 'ControlAddress' => 'controlpw') as $field => $secret) {
  check("a viewer's $field has no password", strpos($seen[$field], $secret), false);
  check("a viewer's $field has no user name", strpos($seen[$field], 'admin'), false);
}
check("a viewer's ControlAddress has no userinfo", $seen['ControlAddress'], 'http://cam.example/ptz?loginuse=&loginpas=');
check("a viewer's SecondPath keeps its other parameters", $seen['SecondPath'], 'rtsp://cam.example:554/user=&password=&channel=1&stream=1.sdp');

// The web UI call sites that hand a monitor's URL fields to a viewer
foreach (array(
  'web/ajax/status.php' => 'statusHideMonitorCredentials',
  'web/ajax/console.php' => 'exportStripCredentials',
) as $file => $function) {
  $source = file_get_contents($root.'/'.$file);
  $at = strpos($source, 'function '.$function);
  $body = ($at === false) ? '' : substr($source, $at, 900);
  check("$function uses removeUrlCredentials", strpos($body, 'ZM\\removeUrlCredentials(') !== false, true);
}
$watch = file_get_contents($root.'/web/skins/classic/views/js/watch.js.php');
check('watch.js.php Path and SecondPath use removeUrlCredentials', substr_count($watch, 'ZM\\removeUrlCredentials(') >= 2, true);

echo $failures ? "$failures failure(s)\n" : "all passed\n";
exit($failures ? 1 : 0);
