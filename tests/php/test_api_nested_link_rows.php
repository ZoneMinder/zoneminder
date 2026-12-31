<?php
// A row of a many-to-many list may set the other side of the link and nothing else.
// refs GHSA-vwcj-xwrx-6r6g
//
// POST /api/events.json took a Group list, and CakePHP's _saveMulti() puts the id of the saved
// record into each row before it saves the link. A row that carried its own nested link row
// ("GroupsMonitor") was saved from that instead, so a user with Events=Edit could put any
// monitor into any group and so gain access to it. The same worked for an event's Tag list
// and a monitor's Group list. A link's own Id let a row overwrite someone else's link.
//
// Runs CakePHP's own Model::save() code for the links, with a stand-in database.
//
// Run as: php tests/php/test_api_nested_link_rows.php

error_reporting(E_ALL & ~E_DEPRECATED);

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) {
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name\n  got:  ".json_encode($got)."\n  want: ".json_encode($want)."\n";
  }
}

class App {
  public static function uses($class, $package) {}
}
$cake = __DIR__.'/../../web/api/lib/Cake';
require $cake.'/basics.php';
require $cake.'/Core/CakeObject.php';
require $cake.'/Event/CakeEventListener.php';
require $cake.'/Utility/Hash.php';
require $cake.'/Model/Model.php';
require __DIR__.'/../../web/api/app/Model/AppModel.php';

class FakeSource {
  public $rows = array();
  public function name($name) { return $name; }
  public function delete($model, $conditions) {}
  public function insertMulti($model, $fields, $values) {
    foreach ($values as $row) $this->rows[] = array_combine($fields, $row);
  }
}
$source = new FakeSource();

// The model CakePHP makes for a link table: it records what save() would write. Its primary key
// is CakePHP's default, 'id', and MySQL takes that for the Id column.
class LinkModel extends AppModel {
  public $columns;
  public function __construct($alias, $columns) {
    $this->alias = $this->name = $alias;
    $this->primaryKey = 'id';
    $this->columns = $columns;
  }
  public function schema($field = false) { return array_fill_keys($this->columns, array('type' => 'integer')); }
  public function getAssociated($type = null) { return array(); }
  public function getDataSource() { global $source; return $source; }
  public function _isUUIDField($field) { return false; }
  public function create($data = array(), $filterKey = false) { $this->id = false; $this->data = array(); }
  public function find($type = 'first', $query = array()) { return array(); }
  public function save($data = null, $validate = true, $fieldList = array()) {
    global $source;
    $this->data = array();
    $this->set($data);
    $source->rows[] = array_intersect_key($this->data[$this->alias], array_flip($this->columns))
      + ($this->id ? array('updates' => $this->id) : array());
  }
}

class OwnerModel extends AppModel {
  public $GroupsMonitor;
  public $EventsTag;
  public function __construct($alias, $habtm) {
    $this->alias = $this->name = $alias;
    $this->hasAndBelongsToMany = $habtm;
    $this->GroupsMonitor = new LinkModel('GroupsMonitor', array('Id', 'GroupId', 'MonitorId'));
    $this->EventsTag = new LinkModel('EventsTag', array('TagId', 'EventId', 'AssignedDate', 'AssignedBy'));
  }
  public function saveLinks($joined, $id) {
    global $source;
    $source->rows = array();
    $this->_saveMulti($joined, $id, $source);
    return $source->rows;
  }
}

$monitor = new OwnerModel('Monitor', array('Group' => array('with' => 'GroupsMonitor',
  'foreignKey' => 'MonitorId', 'associationForeignKey' => 'GroupId', 'unique' => true)));
$event = new OwnerModel('Event', array('Tag' => array('with' => 'EventsTag',
  'foreignKey' => 'EventId', 'associationForeignKey' => 'TagId', 'unique' => true)));
$group = new OwnerModel('Group', array('Monitor' => array('with' => 'GroupsMonitor',
  'foreignKey' => 'GroupId', 'associationForeignKey' => 'MonitorId', 'unique' => true)));

// Forms that must keep working
check('a list of ids', $monitor->saveLinks(array('Group' => array('5', 6)), 1),
  array(array('MonitorId' => 1, 'GroupId' => '5'), array('MonitorId' => 1, 'GroupId' => 6)));
check('a row with the other id', $monitor->saveLinks(array('Group' => array(array('GroupId' => 5))), 1),
  array(array('GroupId' => 5, 'MonitorId' => 1)));
check('a row as the API returns it',
  $monitor->saveLinks(array('Group' => array(array('Id' => 5, 'Name' => 'Front',
    'GroupsMonitor' => array('Id' => 9, 'GroupId' => 5, 'MonitorId' => 1)))), 1),
  array(array('GroupId' => 5, 'MonitorId' => 1)));
check('the other columns of a link are kept',
  $event->saveLinks(array('Tag' => array(array('TagId' => 3, 'AssignedDate' => '2026-01-01 00:00:00', 'AssignedBy' => null))), 7),
  array(array('TagId' => 3, 'AssignedDate' => '2026-01-01 00:00:00', 'AssignedBy' => null, 'EventId' => 7)));
check('an empty list', $monitor->saveLinks(array('Group' => array()), 1), array());

// Rows that name another record
check('a row can not name another monitor',
  $monitor->saveLinks(array('Group' => array(array('GroupId' => 5, 'MonitorId' => 2))), 1),
  array(array('GroupId' => 5, 'MonitorId' => 1)));
check('nor can a link row nested in it',
  $monitor->saveLinks(array('Group' => array(array('GroupId' => 5, 'GroupsMonitor' => array('GroupId' => 5, 'MonitorId' => 2)))), 1),
  array(array('GroupId' => 5, 'MonitorId' => 1)));
check('nor one nested twice',
  $monitor->saveLinks(array('Group' => array(array('GroupsMonitor' =>
    array('GroupId' => 5, 'GroupsMonitor' => array('GroupId' => 5, 'MonitorId' => 2))))), 1),
  array(array('GroupId' => 5, 'MonitorId' => 1)));
check('a tag row can not name another event',
  $event->saveLinks(array('Tag' => array(array('TagId' => 3, 'EventsTag' => array('TagId' => 3, 'EventId' => 8)))), 7),
  array(array('TagId' => 3, 'EventId' => 7)));
check('a group row can not name another group',
  $group->saveLinks(array('Monitor' => array(array('MonitorId' => 2, 'GroupsMonitor' => array('GroupId' => 6, 'MonitorId' => 2)))), 5),
  array(array('MonitorId' => 2, 'GroupId' => 5)));
foreach (array('Id', 'id') as $key) {
  check("a row can not overwrite another link through $key",
    $monitor->saveLinks(array('Group' => array(array($key => 9, 'GroupId' => 5))), 1),
    array(array('GroupId' => 5, 'MonitorId' => 1)));
}

// An event's groups come from its monitor. The association has the event's id as MonitorId.
$controller = file_get_contents(__DIR__.'/../../web/api/app/Controller/EventsController.php');
foreach (array('add', 'edit') as $action) {
  preg_match('/^  public function '.$action.'\(.*?^  }$/ms', $controller, $m);
  $unset = strpos($m[0], "unset(\$this->request->data['Group'])");
  $save = strpos($m[0], '$this->Event->save(');
  check("events $action drops a Group list before it saves", ($unset !== false and $unset < $save), true);
}

echo "\n".($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
