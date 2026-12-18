<?php
// TagsController::index() counts each tag's events with one grouped query. That
// query applied the per-monitor view condition but not the deleted-monitor
// condition that the tag list and the event lists apply, so GET /api/tags.json
// counted events of a soft-deleted monitor. The count query's find() settings
// are captured from index(): its Monitors join must leave a deleted monitor
// out, and where pdo_sqlite is available the query is run against a fixture
// holding one live and one deleted monitor.
//   php tests/php/test_api_tags_deleted_monitor_counts.php

$root = isset($argv[1]) ? rtrim($argv[1], '/\\') : dirname(__DIR__, 2);

class BadRequestException extends Exception {}
class UnauthorizedException extends Exception {}
class Component {}
class App { static function uses() {} }
function __($s) { return $s; }

class StubTag {
  public $recursive;
  public $calls = array();
  function schema() {
    $cols = array('Id', 'Name', 'CreateDate', 'CreatedBy', 'LastAssignedDate');
    return array_combine($cols, $cols);
  }
  function find($type, $settings) {
    $this->calls[] = $settings;
    return array();
  }
}
class StubComponents {
  function load($name) { return new FilterComponent(); }
}
class StubRequest {
  public $params = array('named' => array());
}
class AppController {
  public $request;
  public $Components;
  public $FilterComponent;
  public $Tag;
  public $setData = array();
  function __construct() {
    $this->request = new StubRequest();
    $this->Components = new StubComponents();
    $this->Tag = new StubTag();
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
eval('namespace ZM; function Debug($m) {}');
eval(load_php($root.'/web/api/app/Controller/Component/FilterComponent.php'));
eval(load_php($root.'/web/api/app/Controller/TagsController.php'));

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

// The count query must restrict its Events to monitors whose Deleted is false.
function live_monitor_join($settings) {
  foreach (isset($settings['joins']) ? $settings['joins'] : array() as $join) {
    if ($join['table'] !== 'Monitors') continue;
    $text = condition_text(isset($join['conditions']) ? $join['conditions'] : array());
    if (preg_match('/\bDeleted\b\s*=\s*(0|false)\b/i', $text)
      and preg_match('/\.Id\s*=\s*[A-Za-z_]+\.MonitorId\b/i', $text)) return true;
  }
  return false;
}

// The conditions of a find() call as an SQL fragment. This handles the forms
// index() builds: a list of string conditions and nested lists of them.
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

// Run the find() settings of the tag count query against the sqlite fixture.
function count_sql($settings) {
  $fields = isset($settings['fields']) ? implode(', ', $settings['fields']) : 'Tag.*';
  $sql = 'SELECT '.$fields.' FROM Tags AS Tag';
  foreach (isset($settings['joins']) ? $settings['joins'] : array() as $join) {
    $alias = isset($join['alias']) ? $join['alias'] : $join['table'];
    $type = isset($join['type']) ? strtoupper($join['type']) : 'INNER';
    $sql .= ' '.$type.' JOIN '.$join['table'].' AS '.$alias.' ON '.conditions_sql($join['conditions']);
  }
  $where = conditions_sql(isset($settings['conditions']) ? $settings['conditions'] : array());
  if ($where !== '') $sql .= ' WHERE '.$where;
  if (!empty($settings['group'])) $sql .= ' GROUP BY '.implode(', ', (array)$settings['group']);
  return $sql;
}

$controller = new TagsController();
$controller->index();

$count_settings = null;
foreach ($controller->Tag->calls as $settings) {
  if (isset($settings['fields']) and in_array('COUNT(Events.Id) AS VisibleEvents', $settings['fields'], true)) {
    $count_settings = $settings;
    break;
  }
}
check('index() runs the grouped event count', $count_settings !== null, true);
if ($count_settings === null) {
  echo "\n$passes passed, $failures failed\n";
  exit(1);
}
check('the count query counts only live monitors', live_monitor_join($count_settings), true);

if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
  echo "skip - behaviour check needs pdo_sqlite\n";
  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE Tags (Id INTEGER PRIMARY KEY, Name TEXT)');
$db->exec('CREATE TABLE Events_Tags (TagId INTEGER, EventId INTEGER)');
$db->exec('CREATE TABLE Events (Id INTEGER PRIMARY KEY, MonitorId INTEGER)');
$db->exec('CREATE TABLE Monitors (Id INTEGER PRIMARY KEY, Deleted INTEGER)');
$db->exec("INSERT INTO Monitors (Id, Deleted) VALUES (1, 0), (2, 1)");
$db->exec('INSERT INTO Events (Id, MonitorId) VALUES (10, 1), (11, 1), (12, 2)');
$db->exec("INSERT INTO Tags (Id, Name) VALUES (1, 'car'), (2, 'secret')");
$db->exec('INSERT INTO Events_Tags (TagId, EventId) VALUES (1, 10), (1, 12), (2, 12)');

$sql = count_sql($count_settings);
$counts = array();
foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
  $counts[(int)$row['Id']] = (int)$row['VisibleEvents'];
}

// Tag 1 has one event on the live monitor and one on the deleted monitor; tag 2
// has only the deleted monitor's event and so has no counted row at all.
check('the count query leaves the deleted monitor out', $counts, array(1 => 1));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
