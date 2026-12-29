<?php
// The monitor entity of web/ajax/status.php takes the credentials out of Host, Path,
// ControlAddress and ControlDevice for a user who can't edit the monitor. Without an id
// the request walks all monitors by offset, so sort=Path still told the order of the
// stored values, credentials included. Those columns must not reach ORDER BY.
//
// collectData() and $statusData are taken from status.php and run with a stubbed
// database, so no web server is needed.
// Run as: php tests/php/test_status_sort_credentials.php [root]

namespace ZM {
  function Debug($m) {}
  function Error($m) {}
  class Monitor {
    private $row;
    function __construct($row) { $this->row = $row; }
    function Id() { return $this->row['Id']; }
    function canView() { return true; }
  }
}

namespace {
  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  $root = $argv[1] ?? __DIR__.'/../..';
  require_once $root.'/web/includes/log_redact.php';
  $source = file_get_contents($root.'/web/ajax/status.php');
  foreach (array('/^\$statusData = array\(.*?^\);/ms', '/^function statusHideMonitorCredentials\(.*?^\}/ms',
      '/^function collectData\(\).*?^\}/ms') as $re) {
    if (!preg_match($re, $source, $m)) {
      echo "FAIL - $re not found in web/ajax/status.php\n";
      exit(1);
    }
    $code[] = $m[0];
  }

  define('MYSQL_FMT_DATETIME_SHORT', '%y/%m/%d %H:%i:%S');
  function validJsStr($s) { return $s; }
  function validInt($v) { return (int)$v; }
  function ajaxError($m) {}
  function editableMonitor($id) { return false; }
  function dbFetchOne($sql, $col = NULL, $values = array()) { $GLOBALS['sql'] = $sql; return array('Id' => 1); }
  eval(implode("\n", $code));

  // The ORDER BY of the query the request makes, or '' without one.
  function order_by($sort, $elements) {
    $GLOBALS['sql'] = '';
    $_REQUEST = array('entity' => 'monitor', 'element' => $elements, 'sort' => $sort);
    collectData();
    return preg_match('/ ORDER BY (.*?) limit /', $GLOBALS['sql'], $m) ? $m[1] : '';
  }

  foreach (array('Host', 'Path', 'ControlAddress', 'ControlDevice') as $column) {
    check("sort=$column", order_by($column, array('Id', $column)), '');
    check("sort=$column DESC", order_by($column.' DESC', array('Id', $column)), '');
    $lower = strtolower($column);
    check("sort=$lower", order_by($lower, array('Id', $lower)), '');
  }
  check('sort=Name,Path keeps Name', order_by('Name,Path', array('Id', 'Name', 'Path')), '`Name`, `Id`');
  check('sort=Name', order_by('Name', array('Id', 'Name')), '`Name`, `Id`');
  check('sort=Sequence DESC', order_by('Sequence DESC', array('Id', 'Sequence')), '`Sequence` DESC, `Id`');

  // The two lists must name the same columns: hide one more and its order must go too.
  $all = array_fill_keys(array_keys($statusData['monitor']['elements']), 'user:secret@10.0.0.9');
  $hidden = array();
  foreach (statusHideMonitorCredentials(array('Id' => 1) + $all) as $field => $value) {
    if ($field != 'Id' and $value !== $all[$field]) $hidden[] = $field;
  }
  check('some columns are hidden', count($hidden) >= 4, true);
  foreach ($hidden as $field) check("hidden $field does not sort", order_by($field, array('Id', $field)), '');

  exit($failures ? 1 : 0);
}
