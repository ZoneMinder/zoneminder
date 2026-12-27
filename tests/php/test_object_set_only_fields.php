<?php
// ZM_Object::set() and changes() called any method whose name matched a key in the data
// they were given. That data is usually a request array, so filter[save] or filter[execute]
// ran Filter::save() or Filter::execute(). Only field accessors may be called that way.
// refs GHSA-vvx7-ghpv-jq98
//
// They also assigned any property named by a key. filter[_sql] replaced the SQL that Filter
// caches, and the filterdebug modal put it into a query, so a user with Events view could
// read any table. A property the class declares for its own use is not a field either.
//
// Run as: php tests/php/test_object_set_only_fields.php

namespace {
error_reporting(E_ALL & ~E_DEPRECATED);
$failures = 0;
function check($name, $cond) {
  global $failures;
  if ($cond) { echo "ok - $name\n"; } else { $failures++; echo "FAIL - $name\n"; }
}

$root = __DIR__.'/../..';

// Object.php and the classes include their neighbours by bare name. Real copies of the
// classes under test, empty stand-ins for the rest.
$dir = sys_get_temp_dir().'/zm_object_set_'.getmypid();
mkdir($dir, 0700);
foreach (array('Object', 'Filter', 'Event', 'Monitor', 'Group') as $f) copy("$root/web/includes/$f.php", "$dir/$f.php");
foreach (array('database', 'functions', 'FilterTerm', 'Storage', 'Server', 'Control', 'Zone', 'Event_Data', 'Frame', 'Snapshot') as $f) {
  file_put_contents("$dir/$f.php", "<?php\n");
}
register_shutdown_function(function() use ($dir) { array_map('unlink', glob("$dir/*.php")); rmdir($dir); });
set_include_path($dir);

define('ZM_WEB_EVENT_SORT_FIELD', 'Id');
define('ZM_WEB_EVENT_SORT_ORDER', 'asc');
function translate($s) { return $s; }
function jsonEncode($v) { return json_encode($v); }
function jsonDecode($v) { return json_decode($v, true); }
function array_recursive_diff($a, $b) { return $a == $b ? array() : array(1); }
$GLOBALS['perms'] = array('Events' => 'View');
function canView($area) { return in_array($GLOBALS['perms'][$area] ?? 'None', array('View', 'Edit')); }
function canEdit($area) { return ($GLOBALS['perms'][$area] ?? 'None') == 'Edit'; }
function validInt($v) { return (int)$v; }
}

namespace ZM {
function Warning($s) {}
function Error($s) {}
function Debug($s) {}
}

namespace {
foreach (array('Object', 'Filter', 'Event', 'Monitor', 'Group') as $f) require_once("$f.php");

// Records any call that is not to a field accessor.
class Recorder extends ZM\ZM_Object {
  protected static $table = 'Recorders';
  protected static $setters = array('Extra');
  protected $defaults = array('Id' => null, 'Name' => '', 'Path' => '');
  public $called = array(), $Extra;
  public $internal = 'kept';
  protected $_cache = 'kept';
  public function cache() { return $this->_cache; }
  public function fields() { return $this->defaults; }
  public function Path($new = null) { if ($new !== null) $this->{'Path'} = $new.'/'; return $this->{'Path'} ?? ''; }
  public function Extra($new = null) { if ($new !== null) $this->Extra = $new; return $this->Extra; }
  public function save($v = null) { $this->called[] = 'save'; }
  public function delete() { $this->called[] = 'delete'; }
  public function execute($v = null) { $this->called[] = 'execute'; }
}

foreach (array('set', 'changes') as $how) {
  foreach (array('save', 'delete', 'execute', 'SAVE', 'Execute') as $method) {
    $o = new Recorder();
    $o->$how(array($method => array('Name' => 'x')));
    check("$how() does not call $method()", $o->called === array());
  }
}
$o = new Recorder();
$o->set(array('Name' => 'n', 'Path' => '/p', 'Extra' => 5));
check('set() still assigns a plain field', $o->Name() === 'n');
check('set() still uses the accessor of a field', $o->Path() === '/p/');
check('set() still uses a listed accessor', $o->Extra === 5);
check('changes() still reports a changed field', $o->changes(array('Name' => 'm')) === array('Name' => 'm'));

// A property the class declares, and does not list as a field, is its own.
foreach (array('set', 'changes') as $how) {
  $o = new Recorder();
  $r = $o->$how(array('internal' => 'x', '_cache' => 'x', '_last_error' => 'x', 'defaults' => array('Evil' => 1)));
  check("$how() leaves a declared public property alone", $o->internal === 'kept');
  check("$how() leaves a declared protected property alone", $o->cache() === 'kept');
  check("$how() leaves \$defaults alone", $o->fields() === array('Id' => null, 'Name' => '', 'Path' => ''));
  if ($how == 'changes') check('changes() reports none of them', $r === array());
}

// The SQL, query string and hidden fields a filter caches cannot come from the request.
$f = new ZM\Filter();
$f->set(array(
  '_sql' => '1) UNION SELECT Password FROM Users -- ',
  '_querystring' => 'injected-querystring',
  '_hidden_fields' => '<script>injected</script>',
  '_pre_sql_conditions' => 'injected',
  '_post_sql_conditions' => 'injected',
));
check('a filter does not take its SQL from the request', strpos($f->sql(), 'UNION') === false);
check('a filter does not take its query string from the request', strpos($f->querystring(), 'injected') === false);
check('a filter does not take its hidden fields from the request', strpos($f->hidden_fields(), 'injected') === false);
check('a filter does not take its pre SQL conditions from the request', $f->pre_sql_conditions() === array());
check('a filter does not take its post SQL conditions from the request', $f->post_sql_conditions() === array());
$f = new ZM\Filter();
$changes = $f->changes(array('_sql' => '1 OR 1', 'Name' => 'n'));
check('changes() on a filter reports the field and not the SQL', $changes === array('Name' => 'n'));

// The request arrays the views and actions pass in still work.
$f = new ZM\Filter();
$f->set(array(
  'Name' => 'f',
  'Query' => array('terms' => array(array('attr' => 'Id', 'op' => '=', 'val' => '1')), 'limit' => '7'),
));
check('a filter still takes its Query from the request', $f->limit() === 7 and count($f->terms()) === 1);
$f->set(array('sort_field' => 'Name', 'sort_asc' => '1', 'limit' => '9'));
check('a filter still takes sort and limit from the request', $f->sort_field() === 'Name' and $f->limit() === 9);

$m = new ZM\Monitor();
$m->set(array('Name' => 'cam', 'GroupIds' => array('3', '4')));
check('a monitor still takes its groups from the request', $m->GroupIds() === array('3', '4'));

// Every accessor that takes one new value is a field or is listed, so none was cut off.
foreach (array('Event' => array('Storage', 'SecondaryStorage', 'DiskSpace'),
               'Monitor' => array('ViewWidth', 'ViewHeight', 'Storage', 'Groups', 'connKey', 'GroupIds', 'SignalCheckColour'),
               'Group' => array('depth')) as $class => $accessors) {
  $c = 'ZM\\'.$class;
  $r = new ReflectionMethod($c, 'isSetter');
  if (PHP_VERSION_ID < 80100) $r->setAccessible(true);
  foreach ($accessors as $a) check("$class::$a may be set", $r->invoke(new $c(), $a));
}

exit($failures ? 1 : 0);
}
