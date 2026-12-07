<?php
// EventsController::consoleEvents() groups events by monitor and counts them.
// It applied the per-monitor view condition but not the deleted-monitor
// condition, so GET /api/events/consoleEvents/1%20day.json reported a count for
// a soft-deleted monitor that /api/monitors.json and the web console leave out.
// The find() settings are captured from consoleEvents(): its Monitors join must
// leave a deleted monitor out, and where pdo_sqlite is available the query is
// run against a fixture with one live and one deleted monitor.
//   php tests/php/test_api_console_events_deleted_monitors.php

$root = isset($argv[1]) ? rtrim($argv[1], '/\\') : dirname(__DIR__, 2);

class BadRequestException extends Exception {}
class UnauthorizedException extends Exception {}
class NotFoundException extends Exception {}
class Component {}
class App { static function uses() {} }
function __($s) { return $s; }

class StubDataSource {
  function value($v, $type = null) { return "'".addslashes($v)."'"; }
}
class StubEvent {
  public $recursive;
  public $found = null;
  function schema() {
    $cols = array('Id', 'MonitorId', 'Name', 'StartDateTime', 'EndDateTime', 'Length');
    return array_combine($cols, $cols);
  }
  function getDataSource() { return new StubDataSource(); }
  function find($type, $settings) { $this->found = $settings; return array(); }
}
class StubComponents {
  function load($name) { return new FilterComponent(); }
}
class StubRequest {
  public $params = array('named' => array());
  function query($k) { return null; }
}
class AppController {
  public $request;
  public $Components;
  public $FilterComponent;
  public $Event;
  public $setData = array();
  function __construct() {
    $this->request = new StubRequest();
    $this->Components = new StubComponents();
    $this->Event = new StubEvent();
  }
  function viewableMonitorCondition($f) { return array(); }
  function set($v) { $this->setData = $v; }
}

function load_php($file) {
  $src = file_get_contents($file);
  if ($src === false) {
    fwrite(STDERR, "cannot read $file\n");
    exit(2);
  }
  $src = preg_replace('/^<\?php/', '', $src);
  return preg_replace('/\?>\s*$/', '', $src);
}
eval(load_php($root.'/web/api/app/Controller/Component/FilterComponent.php'));
$source = load_php($root.'/web/api/app/Controller/EventsController.php');
$source = str_replace("require_once __DIR__ .'/../../../includes/Event.php';", '', $source);
eval($source);

$failures = 0;
$passes = 0;
function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "not ok - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

function condition_text($conds) {
  $parts = array();
  foreach ((array)$conds as $key => $value) {
    if (is_int($key)) $parts[] = is_array($value) ? condition_text($value) : $value;
    else $parts[] = $key.' = '.$value;
  }
  return implode(' AND ', $parts);
}

// The conditions of a find() call as an SQL fragment. This handles the forms
// consoleEvents() builds: a list of string conditions and nested lists of them.
function conditions_sql($conds) {
  $parts = array();
  foreach ($conds as $key => $value) {
    if (is_int($key)) {
      if (is_array($value)) {
        if (!count($value)) continue;
        $part = conditions_sql($value);
        if ($part !== '') $parts[] = $part;
      } else if ((string)$value !== '') {
        $parts[] = $value;
      }
    } else {
      $parts[] = $key.' = '.(is_numeric($value) ? $value : "'".str_replace("'", "''", $value)."'");
    }
  }
  return implode(' AND ', $parts);
}

// Run the find() settings of consoleEvents() against the sqlite fixture. The
// interval is a MySQL expression, so it is translated to sqlite's datetime().
function events_sql($settings) {
  $fields = isset($settings['fields']) ? implode(', ', $settings['fields']) : 'Event.*';
  $sql = 'SELECT '.$fields.' FROM Events AS Event';
  foreach (isset($settings['joins']) ? $settings['joins'] : array() as $join) {
    $alias = isset($join['alias']) ? $join['alias'] : $join['table'];
    $type = isset($join['type']) ? strtoupper($join['type']) : 'INNER';
    $sql .= ' '.$type.' JOIN '.$join['table'].' AS '.$alias.' ON '.conditions_sql($join['conditions']);
  }
  $where = conditions_sql(isset($settings['conditions']) ? $settings['conditions'] : array());
  if ($where !== '') $sql .= ' WHERE '.$where;
  if (!empty($settings['group'])) $sql .= ' GROUP BY '.implode(', ', (array)$settings['group']);
  return preg_replace_callback(
    "/DATE_SUB\\(NOW\\(\\), INTERVAL '([^']+)' ([A-Z_]+)\\)/i",
    function($m) { return "datetime('now', '-".$m[1].' '.strtolower($m[2])."')"; },
    $sql
  );
}

$controller = new EventsController();
$controller->consoleEvents('1 day');
$settings = $controller->Event->found;
check('consoleEvents() runs the grouped count', $settings !== null, true);
if ($settings === null) {
  echo "\n$passes passed, $failures failed\n";
  exit(1);
}

if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
  echo "skip - behaviour check needs pdo_sqlite\n";
  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// Name exists on Monitors as well as on Events, as several columns do
$db->exec('CREATE TABLE Monitors (Id INTEGER PRIMARY KEY, Name TEXT, Deleted INTEGER)');
$db->exec('CREATE TABLE Events (Id INTEGER PRIMARY KEY, MonitorId INTEGER, Name TEXT, StartDateTime TEXT)');
$db->exec("INSERT INTO Monitors (Id, Name, Deleted) VALUES (1, 'a', 0), (2, 'b', 1)");
$db->exec("INSERT INTO Events (Id, MonitorId, Name, StartDateTime) VALUES
  (10, 1, 'ev1', datetime('now', '-1 hour')),
  (11, 1, 'ev2', datetime('now', '-1 hour')),
  (12, 2, 'ev1', datetime('now', '-1 hour'))");

$sql = events_sql($settings);
$results = array();
foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
  $results[(int)$row['MonitorId']] = (int)$row['Count'];
}

check('the deleted monitor has no count', $results, array(1 => 2));

// A named filter on a column both tables have must still run
$filtered = new EventsController();
$filtered->request->params['named'] = array('Name' => 'ev1');
$filtered->consoleEvents('1 day');
$results = array();
foreach ($db->query(events_sql($filtered->Event->found))->fetchAll(PDO::FETCH_ASSOC) as $row) {
  $results[(int)$row['MonitorId']] = (int)$row['Count'];
}
check('a named filter on Name runs and still leaves out the deleted monitor', $results, array(1 => 1));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
