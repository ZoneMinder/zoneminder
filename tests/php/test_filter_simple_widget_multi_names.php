<?php
// The inline filter bar on the events and montage review pages is rendered by
// Filter::simple_widget() and (on montage review) submitted natively, without
// the jQuery filter editor. A multiple select whose name lacks [] posts only
// the last selected option, so Tags, Group, Monitor, MonitorName, ServerId,
// StorageId, AlarmedZoneId and Notes must render as [val][] and the "clear"
// button's data-select-target must match that same name.
//
// Run as: php tests/php/test_filter_simple_widget_multi_names.php [root]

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

$root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';
$stubdir = sys_get_temp_dir().'/zm_filter_multi_names_stubs_'.getmypid();
@mkdir($stubdir, 0700, true);
foreach (array('database.php', 'Monitor.php') as $stub) {
  file_put_contents($stubdir.'/'.$stub, "<?php\n");
}
set_include_path($stubdir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());

if (!defined('STRF_FMT_DATETIME_DB')) define('STRF_FMT_DATETIME_DB', 'Y-m-d H:i:s');
define('ZM_WEB_EVENT_SORT_FIELD', 'StartDateTime');
define('ZM_WEB_EVENT_SORT_ORDER', 'asc');
function dbEscape($s) { return "'".addslashes($s)."'"; }
function dbFetchAll($sql) {
  if (strpos($sql, 'FROM Tags') !== false) {
    return array(array('Id'=>'1', 'Name'=>'a'), array('Id'=>'2', 'Name'=>'b'));
  }
  if (strpos($sql, 'FROM Zones') !== false) {
    return array(
      array('Id'=>'11', 'Name'=>'Driveway', 'MonitorId'=>'1', 'MonitorName'=>'Front'),
      array('Id'=>'12', 'Name'=>'Door', 'MonitorId'=>'1', 'MonitorName'=>'Front'),
    );
  }
  if (strpos($sql, 'FROM `Storage`') !== false) {
    return array(array('Id'=>'1', 'Name'=>'one'), array('Id'=>'2', 'Name'=>'two'));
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

$selects = array();
function htmlSelect($name, $contents, $values, $behaviours = false) {
  global $selects;
  $selects[] = array(
    'name' => $name,
    'values' => $values,
    'multiple' => is_array($behaviours) and !empty($behaviours['multiple']),
  );
  return '<select name="'.$name.'"></select>';
}

require_once $root.'/web/includes/Filter.php';

// Stubs for the lookups simple_widget() makes for terms it has to list.
class Group {
  static function get_dropdown_options() { return array('1'=>'one', '2'=>'two'); }
}
class Monitor {
  public $Name;
  function __construct($name) { $this->Name = $name; }
  static function find($parameters = array(), $options = array()) {
    return array(new self('Front'), new self('Rear'));
  }
  function Id() { return $this->Name; }
  function Name() { return $this->Name; }
  function canView() { return true; }
}
class Storage extends ZM_Object {
  protected static $table = 'Storage';
  protected $defaults = array('Id' => null, 'Name' => '');
  function Id() { return $this->Id; }
  function Name() { return $this->Name; }
}

$Servers = array();

function render_term($attr, $val) {
  global $selects;
  $selects = array();
  $filter = new Filter();
  $filter->addTerm(array('attr'=>$attr, 'op'=>'=', 'val'=>$val));
  $html = $filter->simple_widget();
  return array($html, $selects);
}

$multi = array(
  'Tags'         => '1,2',
  'Group'        => '1,2',
  'Monitor'      => '1,2',
  'MonitorName'  => 'Front,Rear',
  'ServerId'     => '1,2',
  'StorageId'    => '1,2',
  'AlarmedZoneId'=> '11,12',
  'Notes'        => 'Motion,person',
);

foreach ($multi as $attr => $val) {
  list($html, $rendered) = render_term($attr, $val);
  $select = $rendered ? $rendered[count($rendered) - 1] : null;
  check($attr.' renders a select', $select === null, false);
  check($attr.' select is multiple', $select['multiple'], true);
  check($attr.' select name ends in [val][]', substr($select['name'], -7), '[val][]');
  check($attr.' keeps every stored value selected',
    array_map('strval', (array)$select['values']), explode(',', $val));

  preg_match_all('/data-select-target="([^"]+)"/', $html, $matches);
  check($attr.' clear button targets the same name',
    array_values(array_unique($matches[1])), array($select['name']));
}

// Single-valued terms must keep the plain [val] name: montage review looks the
// DateTime value element up by that exact name.
list($html, $rendered) = render_term('DateTime', '2024-01-02 03:04:05');
check('DateTime still renders a text input named [val]',
  strpos($html, 'name="filter[Query][terms][0][val]"') !== false, true);
check('DateTime is not renamed to [val][]', strpos($html, '[val][]'), false);

list($html, $rendered) = render_term('Archived', '0');
$select = $rendered[count($rendered) - 1];
check('Archived select is not multiple', $select['multiple'], false);
check('Archived name ends in [val]', substr($select['name'], -5), '[val]');

@unlink($stubdir.'/database.php');
@unlink($stubdir.'/Monitor.php');
@rmdir($stubdir);

echo "\n$passes passed, $failures failed.\n";
exit($failures ? 1 : 0);
