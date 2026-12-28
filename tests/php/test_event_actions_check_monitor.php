<?php
// The classic event actions checked the global Events permission and then changed whatever
// event ids the request named, so a user limited to some monitors could delete or archive
// events of the others. Each event's own monitor decides. refs GHSA-34x2-mw89-c52f
//
// Run as: php tests/php/test_event_actions_check_monitor.php

namespace ZM {
function Warning($s) {}
function Error($s) {}
function Info($s) {}
function Debug($s) {}

// Event 1 is on a monitor the user may see, event 2 is not. The checks are the real
// Event::canView() and canEdit(), taken from the source.
class EventBase {
  protected $Id, $MonitorId;
  public function __construct($id) {
    if ($id == 1 or $id == 2) { $this->Id = (int)$id; $this->MonitorId = (int)$id; }
  }
  public function Id() { return $this->Id; }
  public function Archived() { return 0; }
  public function delete() { $GLOBALS['done'][] = 'delete '.$this->Id; }
}
}

namespace {
error_reporting(E_ALL & ~E_DEPRECATED);
$root = __DIR__.'/../..';

function extract_function($source, $signature) {
  $start = strpos($source, $signature);
  if ($start === false) die("no $signature\n");
  $depth = 0;
  for ($i = strpos($source, '{', $start); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  return substr($source, $start, $i - $start + 1);
}
$event = file_get_contents("$root/web/includes/Event.php");
eval('namespace ZM; class Event extends EventBase { '
  .extract_function($event, 'function canView($u=null)').' '.extract_function($event, 'function canEdit($u=null)').' }');
eval(extract_function(file_get_contents("$root/web/includes/functions.php"), 'function deleteEvent('));
eval(extract_function(file_get_contents("$root/web/ajax/events.php"), 'function archiveRequest('));

function canEdit($area) { return $GLOBALS['user'][$area] == 'Edit'; }
function validCardinal($v) { return is_scalar($v) ? preg_replace('/\D/', '', $v) : ''; }
function getAffectedIds($name) { return (array)$_REQUEST[$name]; }
function dbQuery($sql, $params) {
  $GLOBALS['done'][] = (preg_match('/SET (\w+)/', $sql, $m) ? $m[1] : '?').' '.end($params);
}
class FakeDb { function beginTransaction() {} function commit() {} }
$dbConn = new FakeDb();

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".json_encode($got).")\n"; }
}
function login($events) {
  $GLOBALS['user'] = array('Id' => 9, 'Username' => 'u', 'Events' => $events, 'Snapshots' => 'None', 'MonitorIds' => '1');
  $GLOBALS['done'] = array();
}
function action($file, $action, $request) {
  global $root, $dbConn, $user;
  $_REQUEST = $request;
  include("$root/web/includes/actions/$file.php");
  return $GLOBALS['done'];
}

foreach (array('archive' => 'Archived 1', 'unarchive' => 'Archived 1', 'delete' => 'delete 1') as $a => $want) {
  login('Edit');
  check("events form: $a touches only the event on the user's monitor", action('events', $a, array('eids' => array('1', '2'))), array($want));
  login('Edit');
  check("event form: $a works on the user's monitor", action('event', $a, array('eid' => '1')), array($want));
  login('Edit');
  check("event form: $a is refused on another monitor", action('event', $a, array('eid' => '2')), array());
  login('View');
  check("event form: $a needs Events edit", action('event', $a, array('eid' => '1')), array());
}
login('Edit');
check('event form: rename is refused on another monitor', action('event', 'rename', array('eid' => '2', 'eventName' => 'x')), array());
login('Edit');
check('event form: rename works on the user\'s monitor', action('event', 'rename', array('eid' => '1', 'eventName' => 'x')), array('Name 1'));

login('View');
archiveRequest('archive', '2');
check('ajax: a viewer cannot archive an event of another monitor', $done, array());
login('View');
archiveRequest('archive', '1');
check('ajax: a viewer can still archive an event they can see', $done, array('Archived 1'));
login('Edit');
archiveRequest('unarchive', '2');
check('ajax: unarchive is refused on another monitor', $done, array());
login('Edit');
archiveRequest('archive', '77');
check('ajax: an event that does not exist is refused', $done, array());

exit($failures ? 1 : 0);
}
