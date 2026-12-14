<?php
// The filter editor showed a Group term as a single select, so a stored list such as "1,2" lost
// all but one group when the filter was saved. It must be a multiple select named [val][] with
// every stored value selected, as the other list attributes are.
//
// Run as: php tests/php/test_filter_widget_list_values.php [repo root]

namespace ZM;

$failures = 0;
$passes = 0;

function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

$stubdir = sys_get_temp_dir().'/zm_filter_widget_list_stubs_'.getmypid();
@mkdir($stubdir, 0700, true);
foreach (array('database.php', 'Monitor.php') as $stub) {
  file_put_contents($stubdir.'/'.$stub, "<?php\n");
}
$root = isset($argv[1]) ? rtrim($argv[1], '/') : realpath(__DIR__.'/../..');
set_include_path($stubdir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());

if (!defined('STRF_FMT_DATETIME_DB')) define('STRF_FMT_DATETIME_DB', 'Y-m-d H:i:s');
define('ZM_WEB_EVENT_SORT_FIELD', 'StartDateTime');
define('ZM_WEB_EVENT_SORT_ORDER', 'asc');
function dbEscape($s) { return "'".addslashes($s)."'"; }
function dbFetchAll($sql) {
  if (strpos($sql, 'FROM Tags') !== false) {
    return array(array('Id'=>'1', 'Name'=>'a'), array('Id'=>'2', 'Name'=>'b'), array('Id'=>'3', 'Name'=>'c'));
  }
  if (strpos($sql, 'FROM Zones') !== false) {
    return array(
      array('Id'=>'11', 'Name'=>'Driveway', 'MonitorId'=>'1', 'MonitorName'=>'Front'),
      array('Id'=>'12', 'Name'=>'Door', 'MonitorId'=>'1', 'MonitorName'=>'Front'),
    );
  }
  return array();
}
function visibleMonitor($id) { return true; }
function Warning($s) {}
function Error($s) {}
function Debug($s) {}
function Info($s) {}
function translate($s) { return $s; }
function jsonEncode($v) { return json_encode($v); }
function jsonDecode($v) { return json_decode($v, true); }
function validHtmlStr($s) { return htmlspecialchars($s); }
function html_input($n, $t, $v) { return ""; }

// Group::get_dropdown_options() and Monitor::find() would query the database.
class Group {
  static function get_dropdown_options() { return array('1'=>'One', '2'=>'Two', '3'=>'Three'); }
}
class Monitor {
  public static $table = 'Monitors';
  public static $primary_key = 'Id';
  private $name;
  function __construct($name) { $this->name = $name; }
  static function find($parameters = null, $options = null) { return array(new self('Front'), new self('Back')); }
  function canView() { return true; }
  function Name() { return $this->name; }
}
class Storage {
  public static $table = 'Storage';
  public static $primary_key = 'Id';
}

$valSelect = null;
function htmlSelect($name, $contents, $values, $behaviours = false) {
  global $valSelect;
  if (strpos($name, '[val]') !== false) {
    $valSelect = array(
      'suffix' => substr($name, -2) === '[]' ? '[]' : '',
      'multiple' => is_array($behaviours) && !empty($behaviours['multiple']),
      'selected' => array_map('strval', (array)$values),
    );
    sort($valSelect['selected']);
  }
  return '<select name="'.$name.'"></select>';
}

require_once $root.'/web/includes/Filter.php';

$Servers = array();

function rendered($method, $term, $configure = null) {
  global $valSelect;
  $valSelect = null;
  $filter = new Filter();
  if ($configure) $configure($filter);
  $filter->addTerm($term);
  $html = $method == 'widget' ? $filter->widget() : $filter->simple_widget();
  return $valSelect;
}

$s = rendered('widget', array('attr'=>'Group', 'op'=>'IN', 'val'=>'1,2'));
check('Group posts every value as an array', $s ? $s['suffix'] : null, '[]');
check('Group is a multiple select', $s ? $s['multiple'] : null, true);
check('Group shows every saved value selected', $s ? $s['selected'] : null, array('1', '2'));

@unlink($stubdir.'/database.php');
@unlink($stubdir.'/Monitor.php');
@rmdir($stubdir);

echo "\n$passes passed, $failures failed.\n";
exit($failures ? 1 : 0);
