<?php
// ajax/status.php answered the event, frames, frame, frameimage, nearframe and
// nearevents entities for any event once the user had the Events view
// permission, so a user limited to some monitors could read the events and
// frames of the others. These entities now refuse an event whose monitor the
// user cannot view. refs GHSA-269x-6q95-gqp5
//
// The user is limited to monitor 1. Event 5 is on monitor 1, event 7 on
// monitor 2, events 11 and 75 on monitor 1 and event 10 on monitor 2.
//
// This runs the real ajax/status.php, Event.php, Object.php and functions.php.
// Only the database, the logger and the two auth.php functions are replaced.
// status.php declares functions, so each case runs in a child php process.
//
// Run as: php tests/php/test_ajax_status_event_view.php

namespace ZM {
  function Debug($m) {}
  function Info($m) {}
  function Warning($m) {}
  function Error($m) {}
}

namespace {
  $root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';

  if (!isset($argv[2])) {
    $failures = 0;
    $run = function ($case) use ($root) {
      $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '
        .escapeshellarg($root).' '.escapeshellarg($case).' 2>/dev/null';
      $output = array();
      exec($cmd, $output);
      return json_decode(implode("\n", $output), true) ?: array('raw' => implode("\n", $output));
    };
    $check = function ($name, $ok, $detail) use (&$failures) {
      if (!$ok) $failures++;
      echo ($ok ? 'ok' : 'FAIL').' - '.$name.($ok ? '' : ' ('.json_encode($detail).')')."\n";
    };
    // Refused: the named error, no answer, and no query that reads the event's rows.
    $refused = function ($r, $error) {
      return isset($r['error']) and strpos($r['error'], $error) === 0
        and !isset($r['response']) and empty($r['reads']);
    };

    foreach (array('event', 'frames', 'frame', 'frameimage', 'nearframe', 'nearevents') as $entity) {
      $r = $run($entity.'_denied');
      $check($entity.': an event on a monitor the user cannot view is refused',
        $refused($r, 'Insufficient permissions'), $r);
    }

    $r = $run('event_allowed');
    $check('event: a viewable event is returned',
      !isset($r['error']) and isset($r['response']['event']['Name']) and $r['response']['event']['Name'] === 'Event 5', $r);
    $r = $run('frames_allowed');
    $check('frames: the frames of a viewable event are returned',
      !isset($r['error']) and isset($r['response']['frames'][0]['EventId']) and $r['response']['frames'][0]['EventId'] == 5, $r);
    $r = $run('frame_allowed');
    $check('frame: a frame of a viewable event is returned',
      !isset($r['error']) and isset($r['response']['frame']['Score']) and $r['response']['frame']['Score'] == 55, $r);
    $r = $run('frameimage_allowed');
    $check('frameimage: a frame of a viewable event is read',
      !isset($r['error']) and isset($r['reads']) and array_unique($r['reads']) === array(5), $r);
    $r = $run('frameimage_named');
    $check('frameimage: id[eventId]=5&id[frameId]=3, as event.js sends it, reads event 5',
      !isset($r['error']) and isset($r['reads']) and array_unique($r['reads']) === array(5), $r);
    $r = $run('nearframe_allowed');
    $check('nearframe: the near frame of a viewable event is returned',
      !isset($r['error']) and isset($r['response']['frame']['EventId']) and $r['response']['frame']['EventId'] == 5, $r);

    $r = $run('event_unrestricted');
    $check('event: a user who can view every monitor still gets event 7',
      !isset($r['error']) and isset($r['response']['event']['Name']) and $r['response']['event']['Name'] === 'Event 7', $r);

    $r = $run('frames_noid');
    $check('frames: no id is refused, not answered with the frames of every event',
      $refused($r, 'Event id required'), $r);
    $r = $run('event_missing');
    $check('event: an unknown event is refused', $refused($r, 'Event not found'), $r);
    $r = $run('event_array');
    $check('event: id[]=7 is refused', $refused($r, 'Insufficient permissions'), $r);
    $r = $run('event_forged_row');
    $check('event: id[Id]=7&id[MonitorId]=1 is not taken as an event record', $refused($r, 'Insufficient permissions'), $r);
    $r = $run('event_mixed');
    $check('event: id=5-7 is refused', $refused($r, 'Event not found'), $r);

    // The query cleans the id with strip_tags() first, which drops '<5': 75 is checked, so 7 must not be read.
    foreach (array('event', 'frames') as $entity) {
      $r = $run($entity.'_tag');
      $check($entity.': id=7<5 reads the event that was checked',
        !isset($r['error']) and isset($r['reads']) and array_unique($r['reads']) === array(75), $r);
    }

    // The check and the code that reads the frames must agree on which event was named.
    $r = $run('frameimage_keys');
    $check('frameimage: a viewable id placed before id[0]=7 does not open event 7',
      !in_array(7, isset($r['reads']) ? $r['reads'] : array(7)), $r);
    $r = $run('nearframe_keys');
    $check('nearframe: a viewable id placed before id[0]=7 does not open event 7',
      !in_array(7, isset($r['reads']) ? $r['reads'] : array(7)), $r);
    $r = $run('frameimage_exponent');
    $check('frameimage: 1e1 is cleaned to the viewable event 11 and does not open event 10',
      !in_array(10, isset($r['reads']) ? $r['reads'] : array(10)), $r);
    $r = $run('nearframe_exponent');
    $check('nearframe: 1e1 is cleaned to the viewable event 11 and does not open event 10',
      !in_array(10, isset($r['reads']) ? $r['reads'] : array(10)), $r);

    exit($failures ? 1 : 0);
  }

  // ---- child: one request against the real handler ----

  class TestDateTimeFormatter { function format($t) { return 'formatted'; } }

  $stubdir = sys_get_temp_dir().'/zm_status_event_view_'.getmypid();
  @mkdir($stubdir, 0700, true);
  // Object.php and Storage.php pull in database.php, which would connect to MySQL.
  file_put_contents($stubdir.'/database.php', "<?php\n");
  file_put_contents($stubdir.'/logger.php', "<?php\n");
  register_shutdown_function(function () use ($stubdir) {
    @unlink($stubdir.'/database.php'); @unlink($stubdir.'/logger.php'); @rmdir($stubdir);
  });
  set_include_path($stubdir.PATH_SEPARATOR.$root.'/web'.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());

  define('ZM_OPT_USE_AUTH', false);
  define('ZM_AUTH_RELAY', 'none');
  define('MYSQL_FMT_DATETIME_SHORT', '%y/%m/%d %H:%i:%S');
  define('SCALE_BASE', 100);
  define('ZM_EVENT_IMAGE_DIGITS', 5);
  define('ZM_DIR_EVENTS', sys_get_temp_dir());
  define('ZM_BASE_URL', '');
  define('ZM_WEB_SCALE_THUMBS', false);

  $EVENTS = array(
    5 => array('Id' => '5', 'MonitorId' => '1', 'StorageId' => '0', 'Name' => 'Event 5', 'Notes' => 'front door', 'StartDateTime' => '2026-11-15 02:00:00', 'EndDateTime' => '2026-11-15 02:01:00', 'DefaultVideo' => ''),
    7 => array('Id' => '7', 'MonitorId' => '2', 'StorageId' => '0', 'Name' => 'Event 7', 'Notes' => 'back door', 'StartDateTime' => '2026-11-15 02:14:00', 'EndDateTime' => '2026-11-15 02:15:00', 'DefaultVideo' => ''),
    10 => array('Id' => '10', 'MonitorId' => '2', 'StorageId' => '0', 'Name' => 'Event 10', 'Notes' => 'back door', 'StartDateTime' => '2026-11-15 03:14:00', 'EndDateTime' => '2026-11-15 03:15:00', 'DefaultVideo' => ''),
    11 => array('Id' => '11', 'MonitorId' => '1', 'StorageId' => '0', 'Name' => 'Event 11', 'Notes' => 'front door', 'StartDateTime' => '2026-11-15 04:00:00', 'EndDateTime' => '2026-11-15 04:01:00', 'DefaultVideo' => ''),
    75 => array('Id' => '75', 'MonitorId' => '1', 'StorageId' => '0', 'Name' => 'Event 75', 'Notes' => 'front door', 'StartDateTime' => '2026-11-15 05:00:00', 'EndDateTime' => '2026-11-15 05:01:00', 'DefaultVideo' => ''),
  );
  $GLOBALS['reads'] = array();

  // MySQL compares a string with an integer column as a number: '7abc' is 7, '1e1' is 10.
  function asMysqlNumber($v) { return (int)floatval(is_scalar($v) ? $v : 0); }
  function frameRow($eid) {
    return array('EventId' => (string)$eid, 'FrameId' => '3', 'Type' => 'Alarm', 'TimeStamp' => '2026-11-15 02:14:01',
      'TimeStampShort' => '26/11/15 02:14:01', 'Delta' => '1.00', 'Score' => (string)($eid * 11));
  }
  // The request's own queries. What ZM_Object runs to load the event for the
  // permission check is not counted as a read.
  function fakeQuery($sql, $params) {
    global $EVENTS;
    $params = is_array($params) ? array_values($params) : array();
    if (strpos($sql, 'FROM `Events` WHERE `Id`=?') !== false) {
      $e = asMysqlNumber($params[0]);
      return isset($EVENTS[$e]) ? array($EVENTS[$e]) : array();
    }
    if (strpos($sql, 'FROM `Monitors`') !== false) {
      return array(array('Id' => (string)$params[0], 'Name' => 'Monitor '.$params[0]));
    }
    // Which table the query reads, leaving out the subselects of the column list.
    $outer = $sql;
    do { $outer = preg_replace('/\([^()]*\)/', '', $outer, -1, $n); } while ($n);
    if (preg_match('/FROM (Events|Frames)\b/', $outer, $m)) {
      if (!count($params)) { $GLOBALS['reads'][] = 'all'; return array(frameRow(5), frameRow(7)); }
      $e = asMysqlNumber($params[0]);
      $GLOBALS['reads'][] = $e;
      if (!isset($EVENTS[$e])) return array();
      return array($m[1] == 'Events' ? $EVENTS[$e] : frameRow($e));
    }
    return array();
  }
  function dbFetchAll($sql, $col = false, $params = NULL) { return fakeQuery($sql, $params); }
  function dbFetchOne($sql, $col = false, $params = NULL) {
    $rows = fakeQuery($sql, $params);
    if (!count($rows)) return false;
    return $col ? $rows[0][$col] : $rows[0];
  }
  function dbQuery($sql, $params = NULL) { fakeQuery($sql, $params); return false; }
  function dbError($sql) {}
  function dbEscape($s) { return $s; }
  function translate($s) { return $s; }

  // The same rules as auth.php, which cannot be loaded here: it starts a session.
  function visibleMonitor($mid) {
    global $user;
    return ( $user && empty($user['MonitorIds']) || in_array($mid, explode(',', $user['MonitorIds'])) );
  }
  function canView($area, $mid = false) {
    global $user;
    return ( $user && ($user[$area] == 'View' || $user[$area] == 'Edit') && ( !$mid || visibleMonitor($mid) ) );
  }

  $case = $argv[2];
  list($entity, $kind) = explode('_', $case, 2);
  $user = array('Id' => 2, 'Username' => 'lowview', 'Events' => 'View', 'Monitors' => 'View',
    'MonitorIds' => ($kind === 'unrestricted') ? '' : '1');
  $dateTimeFormatter = new TestDateTimeFormatter();

  $eid = ($kind === 'allowed') ? '5' : '7';
  $_REQUEST = array('entity' => $entity);
  if ($kind === 'noid') {
  } else if ($kind === 'missing') {
    $_REQUEST['id'] = '99';
  } else if ($kind === 'array') {
    $_REQUEST['id'] = array('7');
  } else if ($kind === 'forged_row') {
    $_REQUEST['id'] = array('Id' => '7', 'MonitorId' => '1');
  } else if ($kind === 'mixed') {
    $_REQUEST['id'] = '5-7';
  } else if ($kind === 'tag') {
    $_REQUEST['id'] = '7<5';
  } else if ($kind === 'named') {
    $_REQUEST['id'] = array('eventId' => '5', 'frameId' => '3');
  } else if ($kind === 'keys') {
    $_REQUEST['id'] = array(9 => '5', 0 => '7', 1 => '3');
  } else if ($kind === 'exponent') {
    $_REQUEST['id'] = array('1e1', '3');
  } else if ($entity === 'frame' or $entity === 'frameimage' or $entity === 'nearframe') {
    $_REQUEST['id'] = array($eid, '3');
  } else {
    $_REQUEST['id'] = $eid;
  }

  ini_set('display_errors', '0');
  error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);

  // The real ajaxError() and ajaxResponse() print the answer and exit, so the
  // answer is collected when the script ends.
  $GLOBALS['thrown'] = '';
  ob_start();
  register_shutdown_function(function () {
    $answer = json_decode(ob_get_clean(), true);
    $out = array('reads' => $GLOBALS['reads']);
    if (isset($answer['result']) and $answer['result'] === 'Ok') $out['response'] = $answer;
    if (isset($answer['result']) and $answer['result'] === 'Error') $out['error'] = $answer['message'];
    if ($GLOBALS['thrown'] !== '') $out['thrown'] = $GLOBALS['thrown'];
    echo json_encode($out)."\n";
  });

  try {
    require_once('includes/Event.php');
    require_once('includes/Monitor.php');
    include $root.'/web/ajax/status.php';
  } catch (Throwable $e) {
    $GLOBALS['thrown'] = get_class($e).': '.$e->getMessage();
  }
  exit(0);
}
