<?php
// ZM_Object::set() and changes() take an array whose keys name the fields to assign. That
// array is usually part of the request, so its keys are the client's choice.
//
// A key naming a method that is not a field accessor must not call it: filter[save] or
// filter[execute] ran Filter::save() or Filter::execute(). refs GHSA-vvx7-ghpv-jq98
//
// A key naming a property the class declares for its own use must not assign it either.
// filter[_sql] replaced the SQL that Filter caches, and the filterdebug modal put it into a
// query, so a user with Events view could read any table.
//
// Run: php tests/php/test_object_set_only_fields.php   (from the repo root)

namespace {
error_reporting(E_ALL & ~E_DEPRECATED);
$root = __DIR__.'/../..';
$failures = 0;
function check($label, $ok) {
  global $failures;
  if (!$ok) $failures++;
  printf("[%s] %s\n", $ok ? 'PASS' : 'FAIL', $label);
}

// Object.php and Filter.php require their neighbours by include_path, so stubs in front
// of the real ones let them load without a database.
$stub_dir = sys_get_temp_dir().'/zm_object_set_'.getmypid();
@mkdir($stub_dir, 0700);
foreach (array('database', 'FilterTerm', 'Monitor') as $f) file_put_contents("$stub_dir/$f.php", "<?php\n");
set_include_path($stub_dir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());

define('ZM_WEB_EVENT_SORT_FIELD', 'Id');
define('ZM_WEB_EVENT_SORT_ORDER', 'asc');
function jsonEncode($v) { return json_encode($v); }
function jsonDecode($v) { return json_decode($v, true); }
function array_recursive_diff($a, $b) { return $a == $b ? array() : array(1); }
function scalar_values_differ($a, $b) { return $a != $b; }
}

namespace ZM {
function Debug($m) {}
function Info($m) {}
function Warning($m) {}
function Error($m) {}
}

namespace {
require_once('Filter.php');
array_map('unlink', glob("$stub_dir/*.php"));
@rmdir($stub_dir);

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

  // A property the class declares, and does not list as a field, is its own.
  $o = new Recorder();
  $r = $o->$how(array('internal' => 'x', '_cache' => 'x', '_last_error' => 'x', 'defaults' => array('Evil' => 1)));
  check("$how() leaves a declared public property alone", $o->internal === 'kept');
  check("$how() leaves a declared protected property alone", $o->cache() === 'kept');
  check("$how() leaves \$defaults alone", $o->fields() === array('Id' => null, 'Name' => '', 'Path' => ''));
  if ($how == 'changes') check('changes() reports none of them', $r === array());
}

$o = new Recorder();
$o->set(array('Name' => 'n', 'Path' => '/p', 'Extra' => 5));
check('set() still assigns a plain field', $o->Name() === 'n');
check('set() still uses the accessor of a field', $o->Path() === '/p/');
check('set() still uses a listed accessor', $o->Extra === 5);
check('changes() still reports a changed field', $o->changes(array('Name' => 'm')) === array('Name' => 'm'));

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
if (method_exists($f, 'debugSql')) {
  check('the SQL of the filterdebug modal has none of it', strpos($f->debugSql(), 'UNION') === false);
}
$f = new ZM\Filter();
check('changes() on a filter reports the field and not the SQL',
  $f->changes(array('_sql' => '1 OR 1', 'Name' => 'n')) === array('Name' => 'n'));

// The request arrays the views pass in still work.
$f = new ZM\Filter();
$f->set(array('Name' => 'f', 'Query' => array('sort_field' => 'Name', 'sort_asc' => '0', 'limit' => '7')));
check('a filter still takes its name and Query from the request',
  $f->Name() === 'f' and $f->sort_field() === 'Name' and $f->limit() === 7);

echo $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
}
