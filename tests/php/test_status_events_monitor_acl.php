<?php
// ajax/status.php answered entity=events for any user with the global Events view
// permission and built the query on Events with no monitor condition, so a user
// denied some monitors listed their events too (all of them by paging with count
// and offset, or one monitor's with id=). The list now keeps to the monitors the
// user can view, and an id naming a monitor the user cannot view is refused.
// refs GHSA-m7qx-qmw9-mjgc
//
// Monitors 1 and 2 are viewable, 3 is not. status.php declares functions, so each
// scenario runs in a child php process and prints the query it would run.
//
// Run as: php tests/php/test_status_events_monitor_acl.php

namespace ZM {
  function Debug($m) {}
  function Error($m) {}
  function Warning($m) {}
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

    $r = $run('restricted_all');
    $check('restricted user, no id: the query keeps to monitors 1 and 2',
      isset($r['sql']) and strpos($r['sql'], 'Events.MonitorId IN (:viewable0,:viewable1)') !== false
      and $r['values'][':viewable0'] === 1 and $r['values'][':viewable1'] === 2, $r);

    $r = $run('restricted_paged');
    $check('restricted user, count and offset: still limited, then paged',
      isset($r['sql']) and preg_match('/WHERE Events\.MonitorId IN \(:viewable0,:viewable1\).* limit 100, 50$/', $r['sql']), $r);

    $r = $run('restricted_denied_id');
    $check('restricted user, id of a monitor they cannot view: refused',
      isset($r['error']) and strpos($r['error'], 'Insufficient permissions for monitor 3') === 0 and !isset($r['sql']), $r);

    $r = $run('restricted_allowed_id');
    $check('restricted user, id of a viewable monitor: that monitor, still within the viewable ones',
      isset($r['sql']) and strpos($r['sql'], 'WHERE Events.MonitorId = :selector0 AND Events.MonitorId IN (:viewable0,:viewable1)') !== false
      and $r['values'][':selector0'] === '2', $r);

    $r = $run('none_viewable');
    $check('user who can view no monitor: matches nothing',
      isset($r['sql']) and strpos($r['sql'], 'WHERE 0 = 1') !== false, $r);

    $r = $run('unrestricted_all');
    $check('user who can view every monitor: the query is unchanged',
      isset($r['sql']) and strpos($r['sql'], 'WHERE') === false and strpos($r['sql'], 'limit 100') !== false, $r);

    $r = $run('unrestricted_id');
    $check('user who can view every monitor, id: only the selector',
      isset($r['sql']) and preg_match('/WHERE Events\.MonitorId = :selector0$/', $r['sql']), $r);

    exit($failures ? 1 : 0);
  }

  class StopRequest extends Exception {}
  define('ZM_OPT_USE_AUTH', false);
  define('ZM_AUTH_RELAY', 'none');
  define('MYSQL_FMT_DATETIME_SHORT', '%y/%m/%d %H:%i:%S');

  class FakeUser {
    public $viewable;
    public $unviewable;
    function __construct($viewable, $unviewable) { $this->viewable = $viewable; $this->unviewable = $unviewable; }
    function viewableMonitorIds() { return $this->viewable; }
    function unviewableMonitorIds() { return $this->unviewable; }
    function Id() { return 7; }
  }

  function canView($area) { return true; }
  function visibleMonitor($mid) { return in_array((int)$mid, $GLOBALS['user']->viewable, true); }
  function daemonCheck() { return true; }
  function getLoad() { return 0; }
  function getDiskPercent() { return 0; }
  function translate($s) { return $s; }
  function validJsStr($v) { return (is_null($v) or is_array($v)) ? '' : strip_tags(addslashes($v)); }
  function validInt($v) { return is_array($v) ? '' : preg_replace('/[^\-\d]/', '', $v); }
  function validCardinal($v) { return is_scalar($v) ? preg_replace('/\D/', '', $v) : ''; }
  function dbFetchOne($sql, $col = null, $params = array()) { return array(); }
  function dbFetchAll($sql, $col = null, $params = array()) {
    $GLOBALS['query'] = array('sql' => $sql, 'values' => $params);
    return array();
  }
  function ajaxResponse($data = array()) { throw new StopRequest('ok'); }
  function ajaxError($m) { $GLOBALS['ajax_error'] = $m; throw new StopRequest($m); }

  $case = $argv[2];
  if (strpos($case, 'restricted_') === 0) {
    $user = new FakeUser(array(1, 2), array(3));
  } else if ($case === 'none_viewable') {
    $user = new FakeUser(array(), array(1, 2, 3));
  } else {
    $user = new FakeUser(array(1, 2, 3), array());
  }
  $_REQUEST = array('entity' => 'events', 'element' => array('Id', 'MonitorId', 'Name'));
  if ($case === 'restricted_denied_id') $_REQUEST['id'] = '3';
  if ($case === 'restricted_allowed_id' or $case === 'unrestricted_id') $_REQUEST['id'] = '2';
  if ($case === 'restricted_paged') { $_REQUEST['count'] = '50'; $_REQUEST['offset'] = '100'; }

  ini_set('display_errors', '0');
  error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);

  $thrown = '';
  try {
    set_include_path($root.'/web'.PATH_SEPARATOR.get_include_path());
    include $root.'/web/ajax/status.php';
  } catch (StopRequest $e) {
  } catch (Throwable $e) {
    $thrown = $e->getMessage();
  }

  $out = isset($GLOBALS['query']) ? $GLOBALS['query'] : array();
  if (isset($GLOBALS['ajax_error'])) $out['error'] = $GLOBALS['ajax_error'];
  if ($thrown !== '') $out['thrown'] = $thrown;
  echo json_encode($out)."\n";
  exit(0);
}
