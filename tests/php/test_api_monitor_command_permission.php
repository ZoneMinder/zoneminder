<?php
// Security regression test: the monitor API must check the event commands it is going to save.
//
// {"Monitor":{"Id":1},"EventEndCommand":"x"} passed the System edit check, which found no command
// in the Monitor entry. pinRequestId() then took the Id out, which left the entry empty, and for an
// empty entry Model::set() saves the bare top level fields: the command went in.
// refs GHSA-vcrj-35c6-g97c
//
// Runs the real MonitorsController and CakePHP's real Model::save(), up to the point where the
// row would be written.
//
// Run as: php tests/php/test_api_monitor_command_permission.php

namespace ZM {
  function Debug($m) {}
  function Info($m) {}
  function Warning($m) {}
  function Error($m) {}
}

namespace {

error_reporting(E_ALL & ~E_DEPRECATED);
$root = realpath(__DIR__.'/../..');
$tmp = sys_get_temp_dir().'/zm_api_monitor_command_'.getmypid();
mkdir("$tmp/Cake", 0700, true);
register_shutdown_function(function() use ($tmp) {
  @unlink("$tmp/Cake/bootstrap.php");
  @unlink("$tmp/database.php");
  @rmdir("$tmp/Cake");
  @rmdir($tmp);
});
// cmake fills in this template's folders
file_put_contents("$tmp/Cake/bootstrap.php",
  preg_replace('/@[A-Z_]+@/', $tmp, file_get_contents("$root/web/api/lib/Cake/bootstrap.php.in")));

// Found before web/includes/database.php, which would connect to a database
file_put_contents("$tmp/database.php", '<?php');

define('DS', '/');
define('ROOT', "$root/web/api");
define('APP_DIR', 'app');
define('APP', ROOT.'/app/');
define('WEBROOT_DIR', 'webroot');
define('WWW_ROOT', APP.'webroot/');
define('CAKE_CORE_INCLUDE_PATH', ROOT.'/lib');
define('ZM_OPT_USE_AUTH', 1);
set_include_path($tmp.PATH_SEPARATOR.ROOT.'/lib'.PATH_SEPARATOR.get_include_path());
$boot = false;
require 'Cake/bootstrap.php';
error_reporting(E_ALL & ~E_DEPRECATED);
Configure::write('Cache.disable', true);

trait CrudControllerTrait {}
// The caller may edit this monitor.
function editableMonitor($mid) { return true; }
function visibleMonitor($mid) { return true; }

App::uses('Controller', 'Controller');
App::uses('Model', 'Model');
App::uses('DataSource', 'Model/Datasource');
App::uses('CakeRequest', 'Network');
App::uses('CakeResponse', 'Network');
require_once "$root/web/includes/Object.php";
require_once "$root/web/includes/Monitor.php";
require_once "$root/web/includes/User.php";
require_once APP.'Controller/AppController.php';
require_once APP.'Controller/MonitorsController.php';

// Thrown in place of the write, with the columns that were about to be written.
class RowWritten extends Exception {
  public $row;
  public function __construct($row) { parent::__construct('written'); $this->row = $row; }
}

class RecordingSource extends DataSource {
  public function begin() { return true; }
  public function commit() { return true; }
  public function rollback() { return true; }
  public function update(Model $model, $fields = null, $values = null, $conditions = null) {
    throw new RowWritten(array_combine($fields, $values));
  }
  public function create(Model $model, $fields = null, $values = null) {
    throw new RowWritten(array_combine($fields, $values));
  }
}

class MonitorStandIn extends Model {
  public $name = 'Monitor';
  public $alias = 'Monitor';
  private $source;
  public function __construct() {
    $this->source = new RecordingSource();
    $this->useTable = false;
    parent::__construct(false, false);
    $this->useTable = $this->table = 'Monitors';
    $this->primaryKey = 'Id';
  }
  public function getDataSource() { return $this->source; }
  public function schema($field = false) {
    $columns = array_fill_keys(array('Id', 'Name', 'EventStartCommand', 'EventEndCommand'),
      array('type' => 'string', 'null' => true, 'default' => null, 'length' => 255));
    if ($field === false) return $columns;
    return isset($columns[$field]) ? $columns[$field] : null;
  }
  public function hasField($name, $checkVirtual = false) {
    return is_string($name) and isset($this->schema()[$name]);
  }
  public function exists($id = null) { return ($id or $this->id) ? true : false; }
  public function find($type = 'first', $query = array()) {
    global $command;
    return array('Monitor' => array('Id' => 1, 'Name' => 'Lobby', 'EventStartCommand' => $command, 'EventEndCommand' => $command));
  }
}

// What a request does: 'refused', or the columns it would write.
function request($action, $body, $system) {
  global $user;
  $user = new ZM\User(array('Id' => 5, 'Username' => 'operator', 'System' => $system, 'Monitors' => 'Create', 'RoleId' => 0));
  $_SERVER['REQUEST_METHOD'] = $action == 'add' ? 'POST' : 'PUT';
  $request = new CakeRequest('/monitors/1.json', false);
  $request->data = $body;
  $controller = new MonitorsController($request, new CakeResponse());
  $controller->Monitor = new MonitorStandIn();
  try {
    if ($action == 'add') $controller->add();
    else $controller->edit(1);
  } catch (UnauthorizedException $e) {
    return 'refused';
  } catch (RowWritten $e) {
    return $e->row;
  }
  return 'nothing written';
}

// The commands the monitor has now.
$command = '';

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) {
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".json_encode($got).', want '.json_encode($want).")\n";
  }
}

foreach (array('edit', 'add') as $action) {
  foreach (array('EventStartCommand', 'EventEndCommand') as $field) {
    $bodies = array(
      'in the Monitor entry' => array('Monitor' => array($field => 'CMD')),
      'at the top level' => array($field => 'CMD'),
      'beside an empty Monitor entry' => array('Monitor' => array(), $field => 'CMD'),
      'beside a Monitor entry with only an Id' => array('Monitor' => array('Id' => 1), $field => 'CMD'),
      'beside a Monitor entry with an empty Id' => array('Monitor' => array('Id' => null), $field => 'CMD'),
    );
    foreach ($bodies as $where => $body) {
      check("$action: $field $where is refused without System edit", request($action, $body, 'None'), 'refused');
    }
    $row = request($action, $bodies['beside a Monitor entry with only an Id'], 'Edit');
    check("$action: the same request is saved with System edit", is_array($row) ? $row[$field] : $row, 'CMD');
  }
  $row = request($action, array('Monitor' => array('Id' => 1, 'Name' => 'Door')), 'None');
  check("$action: a name is still saved without System edit", is_array($row) ? $row['Name'] : $row, 'Door');
}

// save() stores a null, so leaving one out of the check let a monitor editor clear the command.
$command = 'admin.sh';
foreach (array('EventStartCommand', 'EventEndCommand') as $field) {
  foreach (array('null' => null, 'an empty value' => '') as $name => $value) {
    check("edit: clearing $field with $name is refused without System edit",
      request('edit', array('Monitor' => array($field => $value)), 'None'), 'refused');
  }
  check("edit: clearing $field with null at the top level is refused without System edit",
    request('edit', array($field => null), 'None'), 'refused');
  $row = request('edit', array('Monitor' => array($field => null)), 'Edit');
  check("edit: clearing $field is saved with System edit", is_array($row) ? $row : 'refused', array($field => null));
}
$row = request('edit', array('Monitor' => array('EventEndCommand' => 'admin.sh', 'Name' => 'Door')), 'None');
check('edit: sending the command back unchanged is saved', is_array($row) ? $row['Name'] : $row, 'Door');

echo "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
}
