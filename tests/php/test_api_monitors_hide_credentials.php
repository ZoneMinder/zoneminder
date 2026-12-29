<?php
// The API returns the camera credentials (User, Pass, ONVIF_Username,
// ONVIF_Password, ControlDevice and those inside Host, Path, SecondPath,
// ONVIF_URL and ControlAddress) only to a user who can edit that monitor: in the
// monitor index and view, and in the Monitor rows of groups and events. A user
// without Monitors Edit can't filter the index by those columns either.
//
// The controllers can't be loaded without CakePHP, so the methods are taken from
// the source and run with stand-ins.
// Run as: php tests/php/test_api_monitors_hide_credentials.php [root]

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
require_once $root.'/web/includes/log_redact.php';
$source = array();
foreach (array('App', 'Monitors', 'Groups', 'Events') as $c) {
  $source[$c] = file_get_contents("$root/web/api/app/Controller/{$c}Controller.php");
}

function extractMethod($source, $name) {
  if (!preg_match('/(public|private|protected) function '.$name.'\(/', $source, $m, PREG_OFFSET_CAPTURE)) {
    check("$name() found", false, true);
    exit(1);
  }
  $start = $m[0][1];
  $open = strpos($source, '{', $start);
  $depth = 0;
  for ($i = $open; $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  return preg_replace('/^(private|protected)/', 'public', substr($source, $start, $i - $start + 1));
}

class BadRequestException extends Exception {}
class NotFoundException extends Exception {}
class UnauthorizedException extends Exception {}
function __($s) { return $s; }

// $user is an array in 1.36, and canEdit() takes the area and a monitor id.
// $GLOBALS['editable'] holds the ids this user may edit.
function canEdit($area, $mid = 0) {
  if ($area != 'Monitors' or !$GLOBALS['editable']) return false;
  return !$mid or in_array($mid, $GLOBALS['editable']);
}

$row = array(
  'Id' => 7, 'Name' => 'Porch', 'User' => 'admin', 'Pass' => 'hunter2',
  'ONVIF_Username' => 'onvif', 'ONVIF_Password' => 'onvifpass',
  'Host' => 'root:s3cret@cam.example', 'Path' => 'rtsp://admin:hunter2@10.0.0.9:554/live?x=a@b',
  'SecondPath' => 'rtsp://u:p@10.0.0.9/sub', 'ONVIF_URL' => 'http://o:q@10.0.0.9/onvif',
  'ControlAddress' => 'user:pw@192.168.1.5:80',
  'ControlDevice' => 'usr=admin&pwd=hunter2',
);
$hidden = array_merge($row, array(
  'User' => '', 'Pass' => '', 'ONVIF_Username' => '', 'ONVIF_Password' => '',
  'Host' => 'cam.example', 'Path' => 'rtsp://10.0.0.9:554/live?x=a@b',
  'SecondPath' => 'rtsp://10.0.0.9/sub', 'ONVIF_URL' => 'http://10.0.0.9/onvif',
  'ControlAddress' => '192.168.1.5:80', 'ControlDevice' => '',
));

eval('class HideCtl { '.extractMethod($source['App'], 'monitorCredentialColumns')
  .extractMethod($source['App'], 'hideCredentials').extractMethod($source['Monitors'], 'refuseCredentialFilter').' }');
$ctl = new HideCtl();

$user = array('Username' => 'stub', 'Monitors' => 'View');
$editable = array();
check('viewer: the same fields, no credentials', $ctl->hideCredentials($row), $hidden);
$editable = array(7);
check('editor: the row as stored', $ctl->hideCredentials($row), $row);
$editable = array(8);
check('editor of another monitor: no credentials', $ctl->hideCredentials($row), $hidden);
$editable = array(7);
$noid = $row; unset($noid['Id']);
$noid_hidden = $hidden; unset($noid_hidden['Id']);
check('a row without an Id has no credentials', $ctl->hideCredentials($noid), $noid_hidden);
$user = null;
$editable = array();
check('authentication off: the row as stored', $ctl->hideCredentials($row), $row);
$user = array('Username' => 'stub', 'Monitors' => 'View');
$seen = $ctl->hideCredentials(array_merge($row, array('Path' => 'rtsp://admin:hun/ter2@10.0.0.9:554/live',
  'SecondPath' => 'rtsp://u:p#w@10.0.0.9/sub', 'ControlAddress' => null, 'Host' => 'root@cam.example')));
check('a / in the Path password is hidden', $seen['Path'], 'rtsp://10.0.0.9:554/live');
check('a # in the SecondPath password is hidden', $seen['SecondPath'], 'rtsp://10.0.0.9/sub');
check('a user name alone is hidden', $seen['Host'], 'cam.example');
check('a field that is not set stays null', $seen['ControlAddress'], null);

function filterRefused($ctl, $named) {
  try { $ctl->refuseCredentialFilter($named); } catch (BadRequestException $e) { return true; }
  return false;
}
foreach ($ctl->monitorCredentialColumns() as $column) {
  foreach (array($column, strtolower($column), "$column LIKE", "$column REGEXP") as $attribute) {
    check("viewer: filter $attribute refused", filterRefused($ctl, array('Name' => 'x', $attribute => 'x')), true);
  }
}
check('viewer: filter Name allowed', filterRefused($ctl, array('Name' => 'x', 'Id >=' => '1')), false);
$editable = array(7);
check('editor: filter Pass allowed', filterRefused($ctl, array('Pass' => 'x')), false);
$editable = array();
$user = null;
check('authentication off: filter Pass allowed', filterRefused($ctl, array('Pass' => 'x')), false);

// Every action that returns Monitor rows runs them through hideCredentials().
foreach (array(
  array('Monitors', 'index', '$monitors[$key][\'Monitor\'] = $this->hideCredentials('),
  array('Monitors', 'view', '$monitor[\'Monitor\'] = $this->hideCredentials('),
  array('Groups', 'index', '$groups[$g][\'Monitor\'][$m] = $this->hideCredentials('),
  array('Events', 'view', '$event[\'Monitor\'] = $this->hideCredentials('),
) as $c) {
  $body = extractMethod($source[$c[0]], $c[1]);
  $hide = strpos($body, $c[2]);
  check("$c[0]::$c[1]() hides credentials before it answers", $hide !== false and $hide < strrpos($body, '$this->set('), true);
}
$body = extractMethod($source['Monitors'], 'index');
$refuse = strpos($body, '$this->refuseCredentialFilter(');
check('Monitors::index() checks the filter before it is built', $refuse !== false and $refuse < strpos($body, '->buildFilter('), true);

echo $failures ? "$failures failure(s)\n" : "all passed\n";
exit($failures ? 1 : 0);
