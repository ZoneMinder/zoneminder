<?php
// The monitor entity of web/ajax/status.php returns Host, Path, ControlAddress and
// ControlDevice, which hold the camera's credentials. Only a user who can edit the
// monitor gets them. The request picks the fields, in any case and with or without
// the Id, so the monitor asked for decides, not the row.
//
// The functions are taken from status.php and run with stubbed SQL and permissions.
// Run as: php tests/php/test_status_ajax_monitor_credentials.php [root]

namespace {
  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
  require_once $root.'/web/includes/log_redact.php';
  $source = file_get_contents($root.'/web/ajax/status.php');
  $functions = '';
  foreach (array('collectData', 'statusHideMonitorCredentials') as $name) {
    if (!preg_match('/^function '.$name.'\(.*?^\}/ms', $source, $m)) {
      check("$name() found in status.php", false, true);
      exit(1);
    }
    $functions .= $m[0]."\n";
  }

  $statusData = array('monitor' => array(
    'permission' => 'Monitors',
    'table' => 'Monitors',
    'limit' => 1,
    'selector' => 'Monitors.Id',
    'elements' => array(
      'Id' => array('sql' => 'Monitors.Id'),
      'Name' => true, 'Host' => true, 'Path' => true, 'ControlAddress' => true, 'ControlDevice' => true,
    ),
  ));
  function validJsStr($s) { return $s; }
  function validInt($v) { return (int)$v; }
  function ajaxError($m) { echo "ajaxError: $m\n"; }
  function canView($area, $mid = 0) { return true; }
  function visibleMonitor($mid) { return true; }
  function canEdit($area, $mid = 0) {
    if (!$GLOBALS['editable']) return false;
    return !$mid or in_array($mid, $GLOBALS['editable']);
  }
  // Like MySQL, which names a column as the query wrote it.
  function dbFetchOne($sql, $col = NULL, $values = NULL) {
    $selected = array();
    preg_match('/^select (.*?) from /is', $sql, $m);
    foreach (explode(',', $m[1]) as $column) {
      $name = trim(preg_replace('/^.*(?:\.| as )/i', '', trim($column)), '` ');
      foreach ($GLOBALS['row'] as $k => $v) if (strcasecmp($k, $name) == 0) $selected[$name] = $v;
    }
    return $selected;
  }
}

namespace ZM {
  function Debug($m) {}
  function Error($m) {}
  function Warning($m) {}
}

namespace {
  eval($functions);

  $row = array('Id' => 1, 'Name' => 'Porch',
    'Host' => 'admin:hunter2@10.0.0.9',
    'Path' => 'rtsp://admin:hunter2@10.0.0.9/live?user=admin&pwd=hunter2&channel=1',
    'ControlAddress' => 'root:camsecret@10.0.0.9:80',
    'ControlDevice' => 'usr=admin&pwd=ptzsecret',
  );
  $hidden = array('Id' => 1, 'Name' => 'Porch', 'Host' => '10.0.0.9',
    'Path' => 'rtsp://10.0.0.9/live?user=&pwd=&channel=1', 'ControlAddress' => '10.0.0.9:80', 'ControlDevice' => '');
  $fields = array('Host', 'Path', 'ControlAddress', 'ControlDevice');

  function ask($request) {
    $_REQUEST = array_merge(array('entity' => 'monitor'), $request);
    return collectData();
  }

  $user = array('Monitors' => 'View', 'MonitorIds' => '');
  $editable = array();
  check('viewer: every field, no credentials', ask(array('id' => 1)), $hidden);
  check('viewer: without the Id', ask(array('id' => 1, 'element' => $fields)), array_intersect_key($hidden, array_flip($fields)));
  foreach (array('strtoupper', 'strtolower') as $case) {
    check("viewer: $case names", array_values(ask(array('id' => 1, 'element' => array_map($case, $fields)))),
      array_values(array_intersect_key($hidden, array_flip($fields))));
  }

  $user = array('Monitors' => 'Edit', 'MonitorIds' => '');
  $editable = array(1, 2);
  check('editor: as stored', ask(array('id' => 1)), $row);
  check('editor of every monitor, no id: as stored', ask(array()), $row);

  $user = array('Monitors' => 'Edit', 'MonitorIds' => '2');
  $editable = array(2);
  check('editor of another monitor only: no credentials', ask(array('id' => 1)), $hidden);
  check('editor of some monitors, no id: no credentials', ask(array()), $hidden);

  $user = array('Monitors' => 'View', 'MonitorIds' => '');
  $editable = array();
  $row['ControlDevice'] = null;
  $seen = ask(array('id' => 1));
  check('a field that is not set stays null', $seen['ControlDevice'], null);

  echo $failures ? "$failures failure(s)\n" : "all passed\n";
  exit($failures ? 1 : 0);
}
