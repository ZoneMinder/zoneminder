<?php
// MariaDB lists the default of the tinytext Device column as the two characters '' (quotes
// included), and Model::create() filled a new monitor with that text, so a monitor added through
// the API without a Device was saved with a Device of '' in quotes. Monitor::create() now starts
// the Device empty. Other columns and a Device sent in the request are left as they are.
// The Cake model is stubbed; create() below follows Model::create() in lib/Cake/Model/Model.php.
//
//   php tests/php/test_api_monitor_device_default.php [repo-root]

class App { public static function uses($class, $package) {} }

class AppModel {
  public $alias = 'Monitor';
  public $primaryKey = 'Id';
  public $id = false;
  public $data = array();
  public static $deviceDefault = "''";
  public function schema() {
    return array(
      'Id' => array('type' => 'integer', 'default' => null),
      'Name' => array('type' => 'string', 'default' => ''),
      'Type' => array('type' => 'string', 'default' => 'Local'),
      'Device' => array('type' => 'text', 'default' => self::$deviceDefault),
      'Port' => array('type' => 'string', 'default' => ''),
    );
  }
  public function set($data) {
    foreach ($data as $field => $value) $this->data[$this->alias][$field] = $value;
  }
  public function create($data = array(), $filterKey = false) {
    $defaults = array();
    $this->id = false;
    $this->data = array();
    foreach ((array)$this->schema() as $field => $properties) {
      if ($this->primaryKey !== $field && isset($properties['default']) && $properties['default'] !== '') {
        $defaults[$field] = $properties['default'];
      }
    }
    $this->set($defaults);
    $this->set($data);
    return $this->data;
  }
}

$repoRoot = $argv[1] ?? realpath(__DIR__.'/../..');
require_once "$repoRoot/web/api/app/Model/Monitor.php";

$passes = 0;
$failures = 0;
function check($ok, $what) {
  global $passes, $failures;
  if ($ok) { $passes++; echo "ok - $what\n"; } else { $failures++; echo "not ok - $what\n"; }
}

$m = new Monitor();
$m->create();
check($m->data['Monitor']['Device'] === '', "a new monitor's Device starts empty, not as the text ''");
check($m->data['Monitor']['Type'] === 'Local', 'the other defaults are kept');

$m->create(array('Device' => '/dev/video0'));
check($m->data['Monitor']['Device'] === '/dev/video0', 'a Device passed to create() is kept');

AppModel::$deviceDefault = '';
$m = new Monitor();
$m->create();
check(!isset($m->data['Monitor']['Device']), 'a database that reports an empty default leaves Device unset, as before');
check($m->validDevicePath(array('Device' => '')) === true, 'an empty Device is valid');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
