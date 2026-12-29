<?php
// The monitor entity of web/ajax/status.php walks all monitors by offset when no id is
// given, one row at a time. Sorting by Host, Path, ControlAddress or ControlDevice then
// tells the order of the stored values, credentials included, even to a user who isn't
// sent those values. Those columns must not reach ORDER BY.
//
// collectData() and $statusData are taken from status.php and run with a stubbed
// database, so no web server is needed.
// Run as: php tests/php/test_status_sort_credentials.php [root]

namespace ZM {
  function Debug($m) {}
  function Error($m) {}
  class Monitor {
    private $row;
    function __construct($row = null) { $this->row = $row; }
    function Id() { return 1; }
    function canView($u = null) { return true; }
  }
}

namespace {
  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
  $source = file_get_contents($root.'/web/ajax/status.php');
  $code = array();
  foreach (array('/^\$statusData = array\(.*?^\);/ms', '/^function collectData\(\).*?^\}/ms') as $re) {
    if (!preg_match($re, $source, $m)) {
      echo "FAIL - $re not found in web/ajax/status.php\n";
      exit(1);
    }
    $code[] = $m[0];
  }
  // With credential hiding, collectData() also calls the helper that hides them.
  if (preg_match('/^function statusHideMonitorCredentials\(.*?^\}/ms', $source, $m)) {
    $code[] = $m[0];
    if (file_exists($root.'/web/includes/log_redact.php')) require_once $root.'/web/includes/log_redact.php';
  }

  // Any constant status.php's specs name, defined as a harmless value.
  foreach (array('MYSQL_FMT_DATETIME_SHORT', 'ZM_PATH_ZMU', 'ZM_DIR_EVENTS') as $c) if (!defined($c)) define($c, '');
  function translate($s) { return $s; }
  function validJsStr($s) { return $s; }
  function validInt($v) { return (int)$v; }
  function ajaxError($m) { $GLOBALS['ajax_error'] = $m; }
  function canView($area, $mid = null) { return true; }
  function visibleMonitor($mid) { return true; }
  function editableMonitor($mid) { return false; }
  function canEdit($area, $mid = null) { return false; }
  function getZmuCommand($s) { return ''; }
  function dbFetchOne($sql, $col = NULL, $values = array()) { $GLOBALS['sql'] = $sql; return array('Id' => 1); }
  function dbFetchAll($sql, $col = NULL, $values = array()) { $GLOBALS['sql'] = $sql; return array(array('Id' => 1)); }
  $user = null;  // not restricted to some monitors
  eval(implode("\n", $code));

  // The ORDER BY of the query the request makes, or '' without one.
  function order_by($sort, $elements) {
    $GLOBALS['sql'] = '';
    $_REQUEST = array('entity' => 'monitor', 'element' => $elements, 'sort' => $sort);
    collectData();
    return preg_match('/ ORDER BY (.*?) limit /i', $GLOBALS['sql'], $m) ? $m[1] : '';
  }

  foreach (array('Host', 'Path', 'ControlAddress', 'ControlDevice') as $column) {
    check("sort=$column", order_by($column, array('Type', $column)), '');
    check("sort=$column DESC", order_by($column.' DESC', array('Type', $column)), '');
    $lower = strtolower($column);
    check("sort=$lower", order_by($lower, array('Type', $lower)), '');
  }
  // An ordinary column still sorts, also next to a refused one.
  $type = order_by('Type', array('Type'));
  check('sort=Type sorts', $type !== '', true);
  check('sort=Type,Path keeps only Type', order_by('Type,Path', array('Type', 'Path')), $type);
  check('sort=Type DESC', preg_match('/DESC/', order_by('Type DESC', array('Type'))) === 1, true);

  exit($failures ? 1 : 0);
}
