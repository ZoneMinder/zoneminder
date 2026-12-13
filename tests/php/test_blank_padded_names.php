<?php
// Names are trimmed before they are checked and saved. A whitespace-only run
// state or tag is refused, padding does not get past the reserved-name or
// case-insensitive duplicate checks, and an optional new Manufacturer or Model
// with only spaces counts as none. The real action files and the real Cake
// model run over stubs, so this works from a source checkout.
//
// Run as: php tests/php/test_blank_padded_names.php [repo root]

namespace ZM {
  function Warning($s) { $GLOBALS['zm_warnings'][] = $s; }
  function Error($s) { $GLOBALS['zm_errors'][] = $s; }
  function Debug($s) {}
  function AuditAction($action, $object, $id, $note) { $GLOBALS['zm_audits'][] = $note; }

  class Manufacturer {
    public static $rows = array();
    public static $lookups = array();
    public static $saved = array();
    public $Id = 0;
    public function Id() { return $this->Id; }
    public static function find_one($where) {
      self::$lookups[] = $where;
      foreach (self::$rows as $row) {
        if ((string)$row['Name'] === (string)$where['Name']) return $row['Object'];
      }
      return null;
    }
    public function save($data) { self::$saved[] = $data; $this->Id = 71; return true; }
    public function get_last_error() { return ''; }
  }

  class Model {
    public static $lookups = array();
    public static $saved = array();
    public $Id = 0;
    public function Id() { return $this->Id; }
    public static function find_one($where) { self::$lookups[] = $where; return null; }
    public function save($data) { self::$saved[] = $data; $this->Id = 72; return true; }
    public function get_last_error() { return ''; }
  }
}

namespace {
  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
  $failures = 0;
  function check($label, $got, $want) {
    global $failures;
    if ($got === $want) {
      echo "ok - $label\n";
    } else {
      $failures++;
      echo "FAIL - $label (got ".var_export($got, true).", want ".var_export($want, true).")\n";
    }
  }

  function canEdit($permission, $id = false) { return true; }
  function packageControl($state) {}
  function validHtmlStr($s) { return htmlspecialchars($s); }
  function getHomeView() { return 'console'; }
  function dbFetchAll($sql, $col = null, $args = array()) {
    return array(array('Id'=>1, 'Capturing'=>'Always', 'Analysing'=>'Always', 'Recording'=>'OnMotion'));
  }
  function dbQuery($sql, $args = array()) {
    $GLOBALS['queries'][] = array($sql, $args);
    return true;
  }

  function runStateAction($request) {
    global $root, $action, $error_message, $redirect, $refreshParent;
    $GLOBALS['queries'] = array();
    $GLOBALS['zm_errors'] = array();
    $GLOBALS['zm_warnings'] = array();
    $GLOBALS['zm_audits'] = array();
    $_REQUEST = $request;
    $action = 'save';
    $error_message = '';
    $redirect = '';
    $refreshParent = false;
    include $root.'/web/includes/actions/state.php';
    return array($GLOBALS['queries'], $error_message, $GLOBALS['zm_errors']);
  }

  echo "run state names\n";
  list($queries, $error) = runStateAction(array('newState'=>'   '));
  check('a whitespace-only run state is not saved', $queries, array());
  check('a whitespace-only run state is reported', $error !== '', true);
  list($queries, $error) = runStateAction(array('newState'=>'  night  '));
  check('a run state name is trimmed before save', $queries[0][1][0] ?? null, 'night');
  check('a padded run state name saves with no error', $error, '');
  list($queries, $error) = runStateAction(array('newState'=>'  stop  '));
  check('a padded reserved run state is not saved', $queries, array());
  check('a padded reserved run state is reported', $error !== '', true);
  list($queries, $error) = runStateAction(array('runState'=>'  night  '));
  check('a selected run state name is trimmed before save', $queries[0][1][0] ?? null, 'night');

  $monitor_src = file_get_contents($root.'/web/includes/actions/monitor.php');
  $pos = strpos($monitor_src, "\$newMonitor['Manufacturer']");
  $start = strrpos(substr($monitor_src, 0, $pos), "\n") + 1;
  $end = strpos($monitor_src, '$monitor = new ZM\Monitor($mid);', $start);
  $monitor_block = substr($monitor_src, $start, $end - $start);

  function runMonitorBlock($block, $newMonitor) {
    global $error_message;
    ZM\Manufacturer::$rows = array();
    ZM\Manufacturer::$lookups = array();
    ZM\Manufacturer::$saved = array();
    ZM\Model::$lookups = array();
    ZM\Model::$saved = array();
    $error_message = '';
    eval($block);
    return array($newMonitor, $error_message);
  }

  echo "\nnew Manufacturer and Model names\n";
  list($m, $error) = runMonitorBlock($monitor_block,
    array('ManufacturerId'=>'', 'Manufacturer'=>'   ', 'ModelId'=>'', 'Model'=>''));
  check('a whitespace-only Manufacturer is not looked up', ZM\Manufacturer::$lookups, array());
  check('a whitespace-only Manufacturer is not saved', ZM\Manufacturer::$saved, array());
  check('a whitespace-only Manufacturer reports no error', $error, '');

  list($m, $error) = runMonitorBlock($monitor_block,
    array('ManufacturerId'=>'', 'Manufacturer'=>'  Acme  ', 'ModelId'=>'', 'Model'=>''));
  check('a Manufacturer is looked up trimmed', ZM\Manufacturer::$lookups[0]['Name'] ?? null, 'Acme');
  check('a Manufacturer is saved trimmed', ZM\Manufacturer::$saved[0]['Name'] ?? null, 'Acme');
  check('the new Manufacturer id is used', $m['ManufacturerId'], 71);

  list($m, $error) = runMonitorBlock($monitor_block,
    array('ManufacturerId'=>'71', 'Manufacturer'=>'', 'ModelId'=>'', 'Model'=>'  X100  '));
  check('a Model is looked up trimmed', ZM\Model::$lookups[0]['Name'] ?? null, 'X100');
  check('a Model is saved trimmed', ZM\Model::$saved[0]['Name'] ?? null, 'X100');
  check('the new Model id is used', $m['ModelId'], 72);

  class App { public static function uses($class, $package) {} }
  class Model {
    public $alias = 'Tag';
    public $id = false;
    public $data = array();
    public $validate = array();
    public $validationErrors = array();
    public static $tags = array();
    public function schema() {
      return array(
        'Name' => array('type'=>'string', 'length'=>64, 'null'=>false),
        'Id' => array('type'=>'integer', 'null'=>false),
      );
    }
    public function query($sql, $params = array()) {
      if (strpos($sql, 'SELECT Name') === 0) {
        return isset(self::$tags[$params[0]])
          ? array(array('Tags' => array('Name' => self::$tags[$params[0]])))
          : array();
      }
      $rows = array();
      foreach (self::$tags as $id => $name) {
        if ($id != $params[1] and mb_strtolower($name) === mb_strtolower($params[0])) {
          $rows[] = array('Tags' => array('Id' => $id));
        }
      }
      return $rows;
    }
    public function invalidate($field, $message) { $this->validationErrors[$field] = $message; }
  }
  require_once $root.'/web/api/app/Model/AppModel.php';
  require_once $root.'/web/api/app/Model/Tag.php';

  function tagNameResult($name, $id) {
    $tag = new Tag();
    $tag->id = $id;
    $tag->data = array('Tag' => array('Name' => $name));
    $tag->beforeValidate();
    $trimmed = $tag->data['Tag']['Name'];
    $accepted = true;
    foreach ($tag->validate['Name'] as $rule) {
      $method = $rule['rule'][0];
      if ($method === 'notBlank') {
        $accepted = trim($trimmed) !== '';
      } else {
        $accepted = $tag->$method(array('Name' => $trimmed));
      }
      if (!$accepted) break;
    }
    return array($accepted, $trimmed);
  }

  echo "\nTag names\n";
  Model::$tags = array(1 => 'dog', 2 => 'Cat');
  list($accepted, $trimmed) = tagNameResult('  Dog  ', false);
  check('a padded new tag name is trimmed before save', $trimmed, 'Dog');
  check('a padded tag name does not get past the duplicate check', $accepted, false);
  list($accepted, $trimmed) = tagNameResult('  bird  ', false);
  check('an unused padded tag name is trimmed', $trimmed, 'bird');
  check('an unused padded tag name is accepted', $accepted, true);
  list($accepted, $trimmed) = tagNameResult('   ', false);
  check('a whitespace-only tag name is refused', $accepted, false);

  echo "\n".($failures ? "$failures failed\n" : "all passed\n");
  exit($failures ? 1 : 0);
}
