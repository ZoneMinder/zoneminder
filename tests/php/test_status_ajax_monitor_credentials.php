<?php
// The monitor entity of web/ajax/status.php returns Host, Path, ControlAddress and
// ControlDevice, which hold the camera's user:password@ or pwd=. Those credentials are
// for users who can edit the monitor, so a caller who cannot edit it must get the
// fields without the credentials, while a caller who can edit it still gets them
// unchanged.
//
// The functions are taken from status.php and called with stubbed SQL, permission and request
// so no database or web server is needed.
// Run as: php tests/php/test_status_ajax_monitor_credentials.php [root]   (root defaults to the repo)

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
  if (!preg_match('/^function collectData\(\).*?^\}/ms', $source, $m)) {
    echo "FAIL - web/ajax/status.php has no collectData()\n";
    exit(1);
  }
  $collectSource = $m[0];
  // statusHideMonitorCredentials() is the fix under test; the original tree does not have it yet.
  $hideSource = null;
  if (preg_match('/^function statusHideMonitorCredentials\(.*?^\}/ms', $source, $m)) $hideSource = $m[0];

  $GLOBALS['statusData'] = array('monitor' => array(
    'object' => 'Monitor',
    'table' => 'Monitors',
    'limit' => 1,
    'selector' => 'Monitors.Id',
    'elements' => array(
      'Id' => array('sql' => 'Monitors.Id'),
      'Name' => true,
      'Host' => true,
      'Path' => true,
      'ControlAddress' => true,
      'ControlDevice' => true,
    ),
  ));
  function validJsStr($s) { return $s; }
  function validInt($v) { return (int)$v; }
  function ajaxError($m) { $GLOBALS['ajaxErrors'][] = $m; }
  function editableMonitor($id) { return in_array($id, $GLOBALS['editable']); }
  // collectData() binds the selector as :selector0, so reset($values) is the monitor id.
  function dbFetchOne($sql, $col = NULL, $values = array()) {
    $row = $GLOBALS['rows'][(int)reset($values)] ?? false;
    if (!$row or empty($GLOBALS['as_requested'])) return $row;
    // Like MySQL, which names a column as the query wrote it.
    $selected = array();
    preg_match('/^select (.*?) from /is', $sql, $m);
    foreach (explode(',', $m[1]) as $column) {
      $name = trim(preg_replace('/^.*(?:\.| as )/i', '', trim($column)), '` ');
      foreach ($row as $k => $v) if (strcasecmp($k, $name) == 0) $selected[$name] = $v;
    }
    return $selected;
  }
}

namespace ZM {
  function Debug($m) {}
  function Error($m) {}
  class Monitor {
    private $row;
    function __construct($row) { $this->row = $row; }
    function Id() { return is_array($this->row) ? $this->row['Id'] : $this->row; }
    function canView() { return true; }
  }
}

namespace {
  eval($collectSource);
  if ($hideSource !== null) eval($hideSource);

  $row = array(
    'Name' => 'Porch',
    'Host' => 'admin:hunter2@10.0.0.9',
    'Path' => 'rtsp://admin:hunter2@10.0.0.9/live',
    'ControlAddress' => 'root:camsecret@10.0.0.9:80',
    'ControlDevice' => 'usr=admin&pwd=ptzsecret',
  );
  $GLOBALS['rows'] = array(
    1 => array('Id' => 1) + $row,
    2 => array('Id' => 2) + $row,
  );
  // Monitor 1 is only viewable; monitor 2 may be edited.
  $GLOBALS['editable'] = array(2);

  $_REQUEST = array('entity' => 'monitor', 'id' => 1);
  $result = collectData();
  check('id 1 keeps the Name', $result['Name'], 'Porch');
  check('id 1 Host without userinfo', $result['Host'], '10.0.0.9');
  check('id 1 Path without userinfo', $result['Path'], 'rtsp://10.0.0.9/live');
  check('id 1 ControlAddress without userinfo', $result['ControlAddress'], '10.0.0.9:80');
  check('id 1 ControlDevice without credentials', $result['ControlDevice'], '');
  $json = json_encode($result);
  check('id 1 json has no Host password', strpos($json, 'hunter2'), false);
  check('id 1 json has no ControlAddress password', strpos($json, 'camsecret'), false);
  check('id 1 json has no ControlDevice password', strpos($json, 'ptzsecret'), false);

  $_REQUEST = array('entity' => 'monitor', 'id' => 2);
  $result = collectData();
  check('id 2 Host unchanged', $result['Host'], 'admin:hunter2@10.0.0.9');
  check('id 2 Path unchanged', $result['Path'], 'rtsp://admin:hunter2@10.0.0.9/live');
  check('id 2 ControlAddress unchanged', $result['ControlAddress'], 'root:camsecret@10.0.0.9:80');
  check('id 2 ControlDevice unchanged', $result['ControlDevice'], 'usr=admin&pwd=ptzsecret');

  $GLOBALS['rows'][1]['ControlDevice'] = null;
  $GLOBALS['rows'][1]['ControlAddress'] = null;
  $_REQUEST = array('entity' => 'monitor', 'id' => 1);
  $result = collectData();
  check('id 1 ControlDevice that is not set stays null', $result['ControlDevice'], null);
  check('id 1 ControlAddress that is not set stays null', $result['ControlAddress'], null);
  $GLOBALS['rows'][1] = array('Id' => 1) + $row;

  // Element names are taken in any case.
  $GLOBALS['as_requested'] = true;
  $_REQUEST = array('entity' => 'monitor', 'id' => 1, 'element' => array('id', 'path', 'HOST', 'controladdress', 'controldevice'));
  $result = collectData();
  check('id 1 path in lower case without userinfo', $result['path'] ?? null, 'rtsp://10.0.0.9/live');
  check('id 1 HOST in upper case without userinfo', $result['HOST'] ?? null, '10.0.0.9');
  check('id 1 controladdress in lower case without userinfo', $result['controladdress'] ?? null, '10.0.0.9:80');
  check('id 1 controldevice in lower case empty', $result['controldevice'] ?? null, '');
  $_REQUEST['id'] = 2;
  $result = collectData();
  check('id 2 path in lower case unchanged', $result['path'] ?? null, 'rtsp://admin:hunter2@10.0.0.9/live');

  exit($failures ? 1 : 0);
}
