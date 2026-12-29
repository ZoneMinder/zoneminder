<?php
// The zones API listed the zones of any monitor to a user limited to some monitors:
// forMonitor() had no check, index() gave find() its condition in a form Cake ignores, and
// with no view() of its own zones/<id> was answered by Crud's, which checks nothing.
// refs GHSA-hw39-qpjw-p7cg
//
// The methods are taken from the source and run against a stand-in Zone model.
//
// Run as: php tests/php/test_api_zone_reads_check_monitor.php

error_reporting(E_ALL & ~E_DEPRECATED);
class UnauthorizedException extends Exception {}
class NotFoundException extends Exception {}
function __($s) { return $s; }
$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) { echo "ok - $name\n"; return; }
  $failures++;
  echo "FAIL - $name (got ".json_encode($got).", want ".json_encode($want).")\n";
}
$web = __DIR__.'/../../web';
preg_match('/^function visibleMonitor\(.*?^}/ms', file_get_contents("$web/includes/auth.php"), $m) or die("no visibleMonitor\n");
eval($m[0]);
$src = file_get_contents("$web/api/app/Controller/ZonesController.php");
$methods = '';
foreach (array('forMonitor', 'index', 'view') as $f) {
  if (preg_match('/^  public function '.$f.'\(.*?^  }/ms', $src, $m)) $methods .= $m[0]."\n";
  else check("the controller has its own $f()", false, true);
}

// Zone 10 is on monitor 1, zone 20 on monitor 2. As in Cake, only 'conditions' limits a find.
class FakeZone {
  public $recursive, $primaryKey = 'Id';
  function find($type, $options = array()) {
    if ($type == 'first') {
      $id = $options['conditions']['Zone.Id'];
      $mids = array(10 => 1, 20 => 2);
      return isset($mids[$id]) ? array('Zone' => array('Id' => $id, 'MonitorId' => $mids[$id])) : array();
    }
    $conditions = (is_array($options) and isset($options['conditions'])) ? $options['conditions'] : array();
    $found = array();
    foreach (array(10 => 1, 20 => 2) as $id => $mid) {
      foreach ($conditions as $field => $want) {
        if (!in_array($field, array('MonitorId', 'Zone.MonitorId'))) throw new Exception("Unknown column $field");
        if (!in_array($mid, (array)$want)) continue 2;
      }
      $found[] = $id;
    }
    return $found;
  }
}
class FakeMonitor { function exists($id) { return in_array($id, array(1, 2)); } }
eval('class ZonesHarness { public $Zone, $Monitor, $vars;
  function __construct() { $this->Zone = new FakeZone(); $this->Monitor = new FakeMonitor(); }
  function loadModel($m) {}
  function set($v) { $this->vars = $v; }
  '.$methods.' }');

function run($u, $action, $id = null) {
  global $user;
  $user = $u;
  $h = new ZonesHarness();
  if (!method_exists($h, $action)) return 'answered by Crud';
  try { $id === null ? $h->$action() : $h->$action($id); } catch (Exception $e) { return get_class($e); }
  return $action == 'view' ? $h->vars['zone']['Zone']['Id'] : $h->vars['zones'];
}
$limited = array('Id' => 2, 'Monitors' => 'View', 'MonitorIds' => '1');
$all = array('Id' => 1, 'Monitors' => 'View', 'MonitorIds' => '');

check('limited user: zones of a monitor they may see', run($limited, 'forMonitor', '1'), array(10));
check('limited user: zones of another monitor are refused', run($limited, 'forMonitor', '2'), 'UnauthorizedException');
check('limited user: the list has only their monitor', run($limited, 'index'), array(10));
check('limited user: a zone of a monitor they may see', run($limited, 'view', 10), 10);
check('limited user: a zone of another monitor is refused', run($limited, 'view', 20), 'UnauthorizedException');
check('unlimited user: zones of any monitor', run($all, 'forMonitor', '2'), array(20));
check('unlimited user: the whole list', run($all, 'index'), array(10, 20));
check('login off: zones of any monitor', run(null, 'forMonitor', '2'), array(20));
check('login off: the whole list', run(null, 'index'), array(10, 20));
check('unlimited user: any zone', run($all, 'view', 20), 20);
check('login off: any zone', run(null, 'view', 20), 20);
check('a zone that does not exist', run($all, 'view', 99), 'NotFoundException');
check('a monitor that does not exist', run($all, 'forMonitor', '9'), 'NotFoundException');
exit($failures ? 1 : 0);
