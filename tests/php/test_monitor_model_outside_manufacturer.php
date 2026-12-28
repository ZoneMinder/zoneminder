<?php
// A monitor can carry a ModelId whose model belongs to a different manufacturer
// than its ManufacturerId: the API validates each key on its own. The Model
// list in views/monitor.php was built only from the current ManufacturerId, so
// that stored model was not an option. htmlSelect then drew no selected option
// and the next save posted an empty ModelId, clearing the model. The stored
// model must be added to the list, as ReturnLocation keeps a saved preset that
// the control no longer lists.
//
// Run as: php tests/php/test_monitor_model_outside_manufacturer.php [repo root]

namespace ZM {
  class Model {
    public $Id;
    public $Name;
    public $ManufacturerId;

    function __construct($id, $name, $manufacturer) {
      $this->Id = $id;
      $this->Name = $name;
      $this->ManufacturerId = $manufacturer;
    }
    function Id() { return $this->Id; }
    function Name() { return $this->Name; }
    function ManufacturerId() { return $this->ManufacturerId; }
    function save($data) {
      foreach ($data as $key => $value) $this->$key = $value;
      return true;
    }

    static function find($parameters = array(), $options = array()) {
      $rows = array();
      foreach ($GLOBALS['all_models'] as $model) {
        if ((string)$model->ManufacturerId() === (string)$parameters['ManufacturerId']) {
          $rows[] = $model;
        }
      }
      return $rows;
    }

    static function find_one($parameters = array()) {
      foreach ($GLOBALS['all_models'] as $model) {
        if ((string)$model->Id() === (string)$parameters['Id']) return $model;
      }
      return null;
    }
  }

  class Manufacturer {
    public $Id;
    function __construct($id) { $this->Id = $id; }
    function Id() { return $this->Id; }
    static function find_one($parameters = array()) {
      return isset($GLOBALS['manufacturers'][$parameters['Id']])
        ? new Manufacturer($parameters['Id']) : null;
    }
  }
}

namespace {
  function translate($text) { return $text; }
  function htmlSelect($name, $contents, $values, $behaviours = array()) {
    $GLOBALS['drawn_select'] = array($name, $contents, $values);
    return '';
  }

  class MonitorStub {
    public $manufacturer;
    public $model_id;
    public $stored_model;

    function __construct($manufacturer, $model_id, $stored_model) {
      $this->manufacturer = $manufacturer;
      $this->model_id = $model_id;
      $this->stored_model = $stored_model;
    }
    function ManufacturerId() { return $this->manufacturer; }
    function ModelId() { return $this->model_id; }
    function Model() { return $this->stored_model; }
  }

  $root = isset($argv[1]) ? rtrim($argv[1], '/') : dirname(__DIR__, 2);
  $source = file_get_contents($root.'/web/skins/classic/views/monitor.php');
  $start = strpos($source, "\$models = array(''=>translate('Unknown'));");
  $echo = $start === false ? false : strpos($source, "echo htmlSelect('newMonitor[ModelId]'", $start);
  $end = $echo === false ? false : strpos($source, '?>', $echo);
  if ($start === false || $echo === false || $end === false) {
    echo "FAIL - could not locate the Model options in monitor.php\n";
    exit(1);
  }
  $block = substr($source, $start, $end - $start);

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

  // Manufacturer 1 has model 10. The monitor is stored with ManufacturerId 1
  // and ModelId 20, whose model belongs to manufacturer 2.
  $GLOBALS['all_models'] = array(
    new ZM\Model(10, 'Inside', 1),
    new ZM\Model(20, 'Outside', 2),
  );
  $GLOBALS['manufacturers'] = array(1 => true, 2 => true);
  $monitor = new MonitorStub(1, 20, $GLOBALS['all_models'][1]);

  ob_start();
  eval($block);
  ob_end_clean();

  check('the select was drawn', isset($GLOBALS['drawn_select']));
  if (isset($GLOBALS['drawn_select'])) {
    $contents = $GLOBALS['drawn_select'][1];
    check('the model under the current manufacturer is listed', isset($contents[10]));
    check('the stored model under another manufacturer is listed', isset($contents[20]));
    check('the stored model is still the selected value', $GLOBALS['drawn_select'][2] == 20);
  }

  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
