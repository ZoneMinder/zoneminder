<?php
// A camera preset can carry the monitor's ModelId (MonitorPresets.ModelId).
// Applying one from the Monitor page copied its connection fields but never
// its ModelId, so the new monitor came up with Manufacturer and Model Unknown.
// The preset block must select ModelId and, with it, the manufacturer that
// model belongs to.
//
// Run as: php tests/php/test_monitor_preset_model_refs.php [repo root]

namespace ZM {
  class Model {
    public $Id;
    public $ManufacturerId;
    function __construct($id, $manufacturer) {
      $this->Id = $id;
      $this->ManufacturerId = $manufacturer;
    }
    function Id() { return $this->Id; }
    function ManufacturerId() { return $this->ManufacturerId; }
    static function find_one($parameters = array()) {
      if (isset($GLOBALS['preset_model']) and
          (string)$GLOBALS['preset_model']->Id() === (string)$parameters['Id']) {
        return $GLOBALS['preset_model'];
      }
      return null;
    }
  }
}

namespace {
  class MonitorStub {
    public $calls = array();
    function __call($name, $args) {
      $this->calls[$name] = $args[0];
      return null;
    }
  }

  function dbFetchOne($sql, $column = null, $parameters = array()) {
    $GLOBALS['preset_sql'] = $sql;
    $row = $GLOBALS['preset_row'];
    // Reply with the columns the SQL actually asks for, so a column the view
    // forgets to select is not magically present in the stub's answer.
    if (preg_match('/^\s*SELECT\s+(.*?)\s+FROM\s+MonitorPresets/is', $sql, $m)) {
      $columns = array_map('trim', explode(',', $m[1]));
      $row = array_intersect_key($row, array_flip($columns));
    }
    return $row;
  }

  $root = isset($argv[1]) ? rtrim($argv[1], '/') : dirname(__DIR__, 2);
  $source = file_get_contents($root.'/web/skins/classic/views/monitor.php');
  $start_marker = "if (!empty(\$_REQUEST['preset'])) {";
  $end_marker = '} # end if preset';
  $start = strpos($source, $start_marker);
  $end = $start === false ? false : strpos($source, $end_marker, $start);
  if ($start === false || $end === false) {
    echo "FAIL - could not locate the preset block in monitor.php\n";
    exit(1);
  }
  $block = substr($source, $start, $end + strlen($end_marker) - $start);

  $failures = 0;
  function check($label, $ok) {
    global $failures;
    if ($ok) {
      echo "ok - $label\n";
    } else {
      $failures++;
      echo "FAIL - $label\n";
    }
  }

  $GLOBALS['preset_model'] = new ZM\Model(42, 7);
  $GLOBALS['preset_row'] = array(
    'Type' => 'Ffmpeg',
    'Device' => '/dev/video0',
    'Host' => 'camera',
    'ModelId' => 42,
  );
  $monitor = new MonitorStub();
  $_REQUEST = array('preset' => 5);

  ob_start();
  eval($block);
  ob_end_clean();

  check('the preset query selects ModelId', strpos($GLOBALS['preset_sql'], 'ModelId') !== false);
  check('applying the preset sets ModelId', isset($monitor->calls['ModelId']) && $monitor->calls['ModelId'] == 42);
  check('applying the preset sets the model\'s manufacturer',
    isset($monitor->calls['ManufacturerId']) && $monitor->calls['ManufacturerId'] == 7);

  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
