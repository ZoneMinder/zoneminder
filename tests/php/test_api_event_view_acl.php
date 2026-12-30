<?php
// release-1.36: EventsController::view() against the per-monitor restriction.
// An event on a monitor outside the user's MonitorIds whitelist must be refused
// (401), not answered with a stub carrying the hidden event's neighbours and
// frame ids. 1.36 has no per-monitor Monitors_Permissions ACL; the restriction
// is the legacy user MonitorIds list, and the restricted find() comes back
// empty for such an event, after which view() built the stub by id alone.
//
// Cake, the models and ZM\Event are stubbed, so this runs from a source
// checkout: php tests/php/test_api_event_view_acl.php

namespace ZM {
  class Event {
    public $id;
    public function __construct($id = null) { $this->id = $id; }
    public function Path() { return '/events/'.(is_array($this->id) ? '' : $this->id); }
  }
  function Debug($s) {}
  function Error($s) {}
  function Warning($s) {}
}

namespace {
  class App {
    public static function uses($class, $package) {}
  }
  function __($s) { return $s; }
  class NotFoundException extends Exception {}
  class UnauthorizedException extends Exception {}

  // Events 1 (monitor 1), 2 (monitor 2), 3 (monitor 1). The user's MonitorIds
  // whitelist is monitor 1, so monitor 2 is denied.
  $GLOBALS['events'] = array(
    1 => array('Id' => 1, 'MonitorId' => 1),
    2 => array('Id' => 2, 'MonitorId' => 2),
    3 => array('Id' => 3, 'MonitorId' => 1),
  );
  $user = array('MonitorIds' => '1');

  class StubEventModel {
    public $recursive;
    public $primaryKey = 'Id';
    public $id;
    public function exists($id = null) { return isset($GLOBALS['events'][$id]); }
    public function unbindModel($m) {}
    public function fileExists($e) { return 0; }
    public function fileSize($e) { return 0; }
    public function find($type, $options = array()) {
      if ($type == 'first') {
        $id = null;
        $allowed = null;
        foreach ($options['conditions'] as $c) {
          if (is_array($c) and isset($c['Event.Id'])) $id = $c['Event.Id'];
          if (is_array($c) and isset($c['Event.MonitorId'])) $allowed = $c['Event.MonitorId'];
        }
        if (!isset($GLOBALS['events'][$id])) return array();
        $row = $GLOBALS['events'][$id];
        if ($allowed !== null and !in_array($row['MonitorId'], $allowed)) return array();
        return array('Event' => $row);
      }
      if ($type == 'neighbors') {
        // Like Cake's neighbors find: the nearest ids below and above, among the
        // rows that match the conditions.
        $conditions = isset($options['conditions']) ? (array)$options['conditions'] : array();
        $match = function($row) use ($conditions) {
          foreach ($conditions as $field => $value) {
            if ($field === 'Event.MonitorId' and !in_array($row['MonitorId'], (array)$value)) return false;
          }
          return true;
        };
        $prev = $next = null;
        foreach ($GLOBALS['events'] as $eid => $row) {
          if (!$match($row)) continue;
          if ($eid < $this->id and ($prev === null or $eid > $prev)) $prev = $eid;
          if ($eid > $this->id and ($next === null or $eid < $next)) $next = $eid;
        }
        return array(
          'prev' => $prev === null ? null : array('Event' => array('Id' => $prev)),
          'next' => $next === null ? null : array('Event' => array('Id' => $next)),
        );
      }
      return array();
    }
  }

  class StubFrameModel {
    public function findByEventid($id, $field = null, $order = null) { return array('Frame' => array('FrameId' => 100 + $id)); }
    public function findByEventidAndType($id, $type) { return array('Frame' => array('FrameId' => 100 + $id)); }
  }

  class StubRequest {
    public function query($k) { return null; }
  }

  class AppController {
    public $Event;
    public $Frame;
    public $Config;
    public $request;
    public $viewVars = array();
    public function __construct() {
      $this->Event = new StubEventModel();
      $this->request = new StubRequest();
    }
    public function loadModel($m) { if ($m == 'Frame') $this->Frame = new StubFrameModel(); }
    public function set($v) { $this->viewVars = $v; }
  }

  require_once __DIR__.'/../../web/api/app/Controller/EventsController.php';

  $failures = 0;
  $passes = 0;

  function check($name, $got, $expected) {
    global $failures, $passes;
    if ($got === $expected) {
      $passes++;
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).', expected '.var_export($expected, true).")\n";
    }
  }

  function view($id) {
    $c = new EventsController();
    try {
      $c->view($id);
    } catch (Exception $e) {
      return array(get_class($e), null);
    }
    return array('ok', $c->viewVars['event']['Event']);
  }

  list($r, $e) = view(1);
  check('viewable event is returned', $r, 'ok');
  check('viewable event keeps its own Id', $e['Id'], 1);
  // Event 2 is on the denied monitor, so the next event the user may see is 3.
  // refs GHSA-xw8r-rvhp-hx8f
  check('Next skips an event on a denied monitor', $e['Next'], 3);

  list($r, $e) = view(3);
  check('Prev skips an event on a denied monitor', $e['Prev'], 1);

  list($r, $e) = view(2);
  check('event on a denied monitor is refused with 401', $r, 'UnauthorizedException');
  check('no stub body for an event on a denied monitor', $e, null);

  list($r, $e) = view(99);
  check('missing event is still a 404', $r, 'NotFoundException');

  // A public controller method is an action anyone logged in can call by URL
  // through the default routes. These two are helpers with no monitor check.
  foreach (array('createThumbnail', 'getMaxScoreAlarmFrameId') as $helper) {
    $m = new ReflectionMethod('EventsController', $helper);
    check("$helper is not a public method", $m->isPublic(), false);
  }

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
