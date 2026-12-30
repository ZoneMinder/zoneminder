<?php
// ajax/watch.php lists the latest events of the monitor named by mid. It only
// checked the Events view permission, so a user limited to some monitors could
// list the events of the others. It now refuses a monitor the user cannot view.
// refs GHSA-269x-6q95-gqp5
//
// The user is limited to monitor 1. Event 5 is on monitor 1, event 7 on monitor 2.
//
// This runs the real ajax/watch.php, Event.php, Object.php and functions.php.
// Only the database, the logger and the two auth.php functions are replaced.
// ajaxError() and ajaxResponse() end the script, so each case runs in a child
// php process.
//
// Run as: php tests/php/test_ajax_watch_monitor_acl.php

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
    // Refused: an error, no rows, and the events query was not run.
    $refused = function ($r) {
      return isset($r['error']) and strpos($r['error'], 'Insufficient permissions') === 0
        and !isset($r['response']) and empty($r['queries']);
    };
    $names = function ($r) {
      $names = array();
      if (isset($r['response']['rows'])) foreach ($r['response']['rows'] as $row) $names[] = $row['Name'];
      return $names;
    };

    $r = $run('restricted_denied');
    $check('mid=2: a monitor the user cannot view is refused', $refused($r), $r);
    $r = $run('restricted_denied_suffix');
    $check('mid=2abc: cleaned to 2 and refused', $refused($r), $r);
    $r = $run('restricted_denied_list');
    $check('mid[]=2: lists nothing', !$names($r) and empty($r['queries']), $r);
    $r = $run('restricted_allowed');
    $check('mid=1: the events of a viewable monitor are listed',
      !isset($r['error']) and $names($r) === array('Event 5'), $r);
    $r = $run('unrestricted_denied');
    $check('a user who can view every monitor still lists monitor 2',
      !isset($r['error']) and $names($r) === array('Event 7'), $r);

    exit($failures ? 1 : 0);
  }

  // ---- child: one request against the real handler ----

  class TestDateTimeFormatter { function format($t) { return 'formatted'; } }

  $stubdir = sys_get_temp_dir().'/zm_watch_monitor_acl_'.getmypid();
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
  define('SCALE_BASE', 100);
  define('ZM_DIR_EVENTS', sys_get_temp_dir());
  define('ZM_BASE_URL', '');
  define('ZM_WEB_LIST_THUMB_WIDTH', 48);
  define('ZM_WEB_LIST_THUMB_HEIGHT', 0);
  define('ZM_WEB_VIDEO_MAXFPS', 30);
  define('ZM_PATH_ZMS', '/cgi-bin/nph-zms');
  define('ZM_MIN_STREAMING_PORT', 0);
  define('ZM_RAND_STREAM', false);
  define('ZM_WEB_SCALE_THUMBS', false);

  $EVENTS = array(
    5 => array('Id' => '5', 'MonitorId' => '1', 'StorageId' => '0', 'Name' => 'Event 5', 'Cause' => 'Motion', 'Notes' => 'front door', 'StartDateTime' => '2026-11-15 02:00:00', 'EndDateTime' => '2026-11-15 02:01:00', 'Length' => '60.00', 'Width' => '640', 'Height' => '480', 'DefaultVideo' => ''),
    7 => array('Id' => '7', 'MonitorId' => '2', 'StorageId' => '0', 'Name' => 'Event 7', 'Cause' => 'Motion', 'Notes' => 'back door', 'StartDateTime' => '2026-11-15 02:14:00', 'EndDateTime' => '2026-11-15 02:15:00', 'Length' => '60.00', 'Width' => '640', 'Height' => '480', 'DefaultVideo' => ''),
  );
  $GLOBALS['queries'] = array();

  function fakeQuery($sql, $params) {
    global $EVENTS;
    $params = is_array($params) ? array_values($params) : array();
    if (strpos($sql, 'FROM `Events` WHERE `Id`=?') !== false) {
      $e = (int)$params[0];
      return isset($EVENTS[$e]) ? array($EVENTS[$e]) : array();
    }
    if (strpos($sql, 'FROM `Monitors`') !== false) {
      return array(array('Id' => (string)$params[0], 'Name' => 'Monitor '.$params[0], 'Width' => '640', 'Height' => '480'));
    }
    // The query watch.php builds, with the monitor id written into it.
    if (preg_match('/FROM `Events` AS E WHERE MonitorId = (\d+) /', $sql, $m)) {
      $GLOBALS['queries'][] = $sql;
      $rows = array();
      foreach ($EVENTS as $event) if ($event['MonitorId'] == $m[1]) $rows[] = $event;
      return $rows;
    }
    return array();
  }
  function dbFetchAll($sql, $col = false, $params = NULL) { return fakeQuery($sql, $params); }
  function dbFetchOne($sql, $col = false, $params = NULL) {
    $rows = fakeQuery($sql, $params);
    if (!count($rows)) return false;
    return $col ? $rows[0][$col] : $rows[0];
  }
  function dbQuery($sql, $params = NULL) { return fakeQuery($sql, $params); }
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
  $user = array('Id' => 2, 'Username' => 'lowview', 'Events' => 'View', 'Monitors' => 'View',
    'MonitorIds' => (strpos($case, 'unrestricted_') === 0) ? '' : '1');
  $dateTimeFormatter = new TestDateTimeFormatter();

  $_REQUEST = array('limit' => '50', 'sort' => 'Id', 'order' => 'desc');
  if (substr($case, -8) === '_allowed') {
    $_REQUEST['mid'] = '1';
  } else if (substr($case, -7) === '_suffix') {
    $_REQUEST['mid'] = '2abc';
  } else if (substr($case, -5) === '_list') {
    $_REQUEST['mid'] = array('2');
  } else {
    $_REQUEST['mid'] = '2';
  }

  ini_set('display_errors', '0');
  error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);

  // The real ajaxError() and ajaxResponse() print the answer and exit, so the
  // answer is collected when the script ends.
  $GLOBALS['thrown'] = '';
  ob_start();
  register_shutdown_function(function () {
    $answer = json_decode(ob_get_clean(), true);
    $out = array('queries' => $GLOBALS['queries']);
    if (isset($answer['result']) and $answer['result'] === 'Ok') $out['response'] = $answer;
    if (isset($answer['result']) and $answer['result'] === 'Error') $out['error'] = $answer['message'];
    if ($GLOBALS['thrown'] !== '') $out['thrown'] = $GLOBALS['thrown'];
    echo json_encode($out)."\n";
  });

  try {
    require_once('includes/Event.php');
    require_once('includes/Monitor.php');
    include $root.'/web/ajax/watch.php';
  } catch (Throwable $e) {
    $GLOBALS['thrown'] = get_class($e).': '.$e->getMessage();
  }
  exit(0);
}
