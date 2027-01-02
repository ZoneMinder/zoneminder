<?php
// The monitor page's script and the probe page name monitors. They must not name those the user may not
// view. RTSP stream names stay complete, as two monitors can't share one.
//
// Run as: php tests/php/test_monitor_names_acl.php [root]
namespace ZM {
  function Debug($m) {}
  function urlForLog($s) { return $s; }
}
namespace {
  $web = ($argv[1] ?? __DIR__.'/../..').'/web/skins/classic/views/';
  $rows = array(array('Id'=>5, 'Name'=>'mine', 'RTSPStreamName'=>'mine-stream'), array('Id'=>6, 'Name'=>'denied', 'RTSPStreamName'=>'denied-stream'));
  function canView($area, $mid = false) { return $mid != 6; }
  function translate($s) { return $s; }
  function validJsStr($s) { return $s; }
  function dbQuery($sql, $params = null) { return new ArrayIterator($GLOBALS['rows']); }
  function dbFetchNext($it) { $row = $it->current(); $it->next(); return $row; }
  function dbFetchAll($sql) {
    if (strpos($sql, "'Remote'")) return array(array('Id'=>5, 'Name'=>'mine', 'Host'=>'192.0.2.5'), array('Id'=>6, 'Name'=>'denied', 'Host'=>'u:p@192.0.2.6'));
    if (strpos($sql, "'Ffmpeg'")) return array(array('Id'=>6, 'Name'=>'denied', 'Path'=>'rtsp://192.0.2.7/a'));
    return array();
  }
  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) { echo "ok - $name\n"; return; }
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
  function part($file, $pattern) {
    if (preg_match($pattern, file_get_contents($file), $m)) return $m[0];
    echo "FAIL - code not found in $file\n";
    exit(1);
  }

  $mid = '0';
  ob_start();
  eval(part($web.'js/monitor.js.php', '/^\$query = \$mid \?.*?^\} # end if \$query$/ms'));
  $out = ob_get_clean();
  check('the monitor page does not name a denied monitor', strpos($out, "monitorNames['denied']"), false);
  check('it names the others', strpos($out, "monitorNames['mine']") !== false, true);
  check('it checks every stream name', substr_count($out, 'rtspStreamNames'), 2);
  $monitors = $rows;
  ob_start();
  eval('?>'.part($web.'js/monitor.js.php', '/^const monitors = .*$/m'));
  check('its list of monitors leaves out a denied one', array_column(json_decode(rtrim(substr(ob_get_clean(), 17), ";\n"), true), 'Name'), array('mine'));

  // The probe functions that would reach the network are replaced.
  eval(part($web.'monitorprobe.php', '/^function probeMonitorName\(.*?^\}/ms'));
  eval(part($web.'monitorprobe.php', '/^function probeNetwork\(\).*?^\} # end function probeNetwork\(\)/ms'));
  function get_arp_results() { return array('00:40:8c:00:00:'=>'192.0.2.5', '00:40:8c:00:01:'=>'192.0.2.6', '00:40:8c:00:02:'=>'192.0.2.7', '00:40:8c:00:03:'=>'192.0.2.8'); }
  function probeAxis($ip) { return array('model'=>'Axis', 'monitor'=>array('Host'=>$ip)); }
  check('the probe names only a monitor the user may view', array_values(probeNetwork()),
    array('Axis @ 192.0.2.5 (mine)', 'Axis @ 192.0.2.6', 'Axis @ 192.0.2.7', 'Axis @ 192.0.2.8 - Available'));
  exit($failures ? 1 : 0);
}
