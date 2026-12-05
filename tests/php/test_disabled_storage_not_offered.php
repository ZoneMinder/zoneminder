<?php
// The bulk monitor edit Storage select and the filter editor Copy To / Move To
// selects listed every storage area, including disabled ones, so an admin could
// pick an area that was meant to be out of use. They must offer only enabled
// areas, but keep an area that the saved monitor or filter already uses so a
// save does not silently change it.
//
// Run as: php tests/php/test_disabled_storage_not_offered.php [repo root]
//
// Each case runs in a child process because the views declare functions and
// define variables at global scope.

namespace ZM {
  class FakeStorage {
    private $id;
    private $name;
    private $enabled;
    function __construct($id, $name, $enabled = 1) {
      $this->id = $id;
      $this->name = $name;
      $this->enabled = $enabled;
    }
    function Id() { return $this->id; }
    function Name() { return $this->name; }
    function Enabled() { return $this->enabled; }
  }

  class Storage {
    static $all = array();
    static function find($params = array(), $options = array()) {
      $out = array_values(self::$all);
      if (is_array($params) and array_key_exists('Enabled', $params)) {
        $enabled = $params['Enabled'] ? 1 : 0;
        $out = array_values(array_filter($out, function($s) use ($enabled) {
          return (int)$s->Enabled() === $enabled;
        }));
      }
      return $out;
    }
    static function find_one($params = array()) {
      foreach (self::$all as $s) {
        if ((string)$s->Id() === (string)$params['Id']) return $s;
      }
      return null;
    }
  }

  class ZM_Object {
    static function Objects_Indexed_By_Id($class, $params = null) {
      $out = array();
      foreach (Storage::$all as $s) {
        if (is_array($params) and array_key_exists('Enabled', $params)) {
          if ((int)$s->Enabled() !== (int)$params['Enabled']) continue;
        }
        $out[$s->Id()] = $s;
      }
      return $out;
    }
  }

  class Monitor {
    private $id;
    private $storage_id;
    function __construct($id, $storage_id = 0) {
      $this->id = $id;
      $this->storage_id = $storage_id;
    }
    function Id() { return $this->id; }
    function Name() { return 'Monitor '.$this->id; }
    function Deleted() { return false; }
    function StorageId() { return $this->storage_id; }
    function Storage() {
      foreach (Storage::$all as $s) {
        if ((string)$s->Id() === (string)$this->storage_id) return $s;
      }
      return null;
    }
    function __call($name, $args) { return ''; }
    static function find($params) {
      $out = array();
      foreach ($params['Id'] as $id) {
        $out[] = new Monitor($id, isset($GLOBALS['monitor_storage'][$id]) ? $GLOBALS['monitor_storage'][$id] : 0);
      }
      return $out;
    }
    static function getCapturingOptions() { return array('' => 'Any'); }
    static function getAnalysingOptions() { return array('' => 'Any'); }
    static function getRecordingOptions() { return array('' => 'Any'); }
  }

  class Server {
    static function find() { return array(); }
  }

  class Filter {
    private $id;
    private $copy;
    private $move;
    function __construct($id = null, $copy = 0, $move = 0) {
      $this->id = $id;
      $this->copy = $copy;
      $this->move = $move;
    }
    function Id($v = null) { if (func_num_args()) $this->id = $v; return $this->id; }
    function Name() { return 'Filter '.$this->id; }
    function Background() { return 0; }
    function Concurrent() { return 0; }
    function canView() { return true; }
    function addTerm($t) {}
    function terms() { return array(); }
    function set($a) {}
    function AutoCopyTo() { return $this->copy; }
    function AutoMoveTo() { return $this->move; }
    static function find($p = null, $o = null) { return array(new Filter(5)); }
    static function find_one($p) { return new Filter($p['Id'], 2, 0); }
    static function booleanValues() { return array(); }
    static function stateTypes() { return array(); }
    static function attrTypes() { return array(); }
    static function opTypes() { return array(); }
    static function tags_opTypes() { return array(); }
    static function is_isnot_opTypes() { return array(); }
  }

  function getFilterQueryConjunctionTypes() { return array('and' => 'And'); }
  function Debug($m) {}
  function Warning($m) {}
  function Error($m) {}
}

namespace {
  class ReachedStorageAreas extends Exception {}

  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  function canEdit($a, $id = null) { return true; }
  function canView($a) { return true; }
  function validCardinal($v) { return preg_replace('/\D/', '', $v); }
  function validInt($v) { return preg_replace('/[^\-\d]/', '', $v); }
  function translate($s) { return $s; }
  function parseSort() {}
  function xhtmlHeaders($f = null, $t = null) {}
  function xhtmlFooter() {}
  function getBodyTopHTML() {}
  function getNavBarHTML() { return ''; }
  function makeHelpLink($s) { return ''; }
  function validHtmlStr($s) { return $s; }
  function getSkinFile($f) { return $GLOBALS['stubdir'].'/'.$f; }
  function htmlOptions($options, $selected = null) {
    $html = '';
    foreach ($options as $value => $label) {
      if (is_object($label) and method_exists($label, 'Name')) $label = $label->Name();
      $sel = ((string)$value === (string)$selected) ? ' selected="selected"' : '';
      $html .= '<option value="'.htmlspecialchars($value).'"'.$sel.'>'.htmlspecialchars($label).'</option>';
    }
    return $html;
  }
  function htmlSelect($name, $contents, $selected = null, $attributes = null) {
    return '<select name="'.$name.'">'.htmlOptions($contents, $selected).'</select>';
  }
  function dbFetchAll($sql) { throw new ReachedStorageAreas(); }

  $root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';
  $case = isset($argv[2]) ? $argv[2] : null;

  if ($case === null) {
    $failures = 0;
    foreach (array('monitors-unsaved', 'monitors-saved', 'filter-unsaved', 'filter-saved') as $c) {
      $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '
           .escapeshellarg($root).' '.escapeshellarg($c);
      $out = array();
      exec($cmd, $out, $rc);
      echo "== $c ==\n".implode("\n", $out)."\n";
      if ($rc !== 0) $failures++;
    }
    echo $failures ? "\n$failures case(s) FAILED\n" : "\nall cases passed\n";
    exit($failures ? 1 : 0);
  }

  $failures = 0;
  $stubdir = sys_get_temp_dir().'/zm_disabled_storage_'.getmypid();
  @mkdir($stubdir.'/includes', 0700, true);
  foreach (array('Object', 'Storage', 'Filter', 'FilterTerm', 'Monitor', 'Zone', 'User', 'logpanel') as $f) {
    file_put_contents($stubdir.'/includes/'.$f.'.php', "<?php\n");
  }
  set_include_path($stubdir.PATH_SEPARATOR.get_include_path());

  ZM\Storage::$all = array(
    1 => new ZM\FakeStorage(1, 'Enabled area', 1),
    2 => new ZM\FakeStorage(2, 'Disabled area', 0),
  );

  if (strpos($case, 'monitors-') === 0) {
    $GLOBALS['monitor_storage'] = ($case === 'monitors-saved') ? array(3 => 2) : array(1 => 1);
    $_REQUEST = array('mids' => array_keys($GLOBALS['monitor_storage']));
    $view = 'monitors';
    $monitors = null;
    $cspNonce = '';
    ob_start();
    include $root.'/web/skins/classic/views/monitors.php';
    $out = ob_get_clean();

    if (!preg_match('/<select name="newMonitor\[StorageId\]">(.*?)<\/select>/s', $out, $m)) {
      echo "FAIL - the bulk Storage select was not rendered\n";
      $failures++;
    } else {
      preg_match_all('/<option value="([^"]*)"/', $m[1], $mm);
      $values = $mm[1];
      check('an enabled area is offered', in_array('1', $values, true), true);
      if ($case === 'monitors-unsaved') {
        check('a disabled area that no monitor uses is not offered', in_array('2', $values, true), false);
      } else {
        check('the disabled area the monitor already uses stays selectable', in_array('2', $values, true), true);
      }
    }
  } else {
    $_REQUEST = ($case === 'filter-saved') ? array('Id' => '5') : array();
    $storageareas = null;
    $actionStorageAreas = null;
    try {
      include $root.'/web/skins/classic/views/filter.php';
    } catch (ReachedStorageAreas $e) {
    }

    check('the StorageId term list still has the disabled area',
      in_array('2', array_map('strval', array_keys((array)$storageareas)), true), true);
    $keys = array_map('strval', array_keys((array)$actionStorageAreas));
    check('an enabled area is offered', in_array('1', $keys, true), true);
    if ($case === 'filter-unsaved') {
      check('a disabled area that no filter uses is not offered', in_array('2', $keys, true), false);
    } else {
      check('the disabled area the filter already uses stays selectable', in_array('2', $keys, true), true);
    }
  }

  foreach (glob($stubdir.'/includes/*') as $f) unlink($f);
  @rmdir($stubdir.'/includes');
  @rmdir($stubdir);
  echo $failures ? "\n$failures failed\n" : "\nall checks passed\n";
  exit($failures ? 1 : 0);
}
