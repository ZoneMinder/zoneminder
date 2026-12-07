<?php
// Options > Storage lists every storage area in the shared database, but the
// DiskSpace and Free columns are measured on the web server's own filesystem.
// For an area owned by another server those numbers are 0 (with an Error for
// the missing path) or this server's numbers when the paths match, so the page
// must list the row without measuring or showing either figure. Local and
// unassigned areas keep theirs.
//
// The real _options_storage.php partial is loaded with ZM\Storage and the
// helpers it calls stubbed, so no database or zm.conf is needed.
//
// Run as: php tests/php/test_storage_options_other_server.php   (from the repo root)

namespace ZM {
  class Filter {
    public function addTerm($term) { return $this; }
    public function querystring() { return ''; }
  }

  class Storage {
    public static $areas = array();
    public $id;
    public $name;
    public $serverId;
    public $total;
    public $used;

    public function __construct($id, $name, $serverId, $total, $used) {
      $this->id = $id;
      $this->name = $name;
      $this->serverId = $serverId;
      $this->total = $total;
      $this->used = $used;
    }
    public static function find($parameters = array(), $options = array()) {
      return self::$areas;
    }
    public function Id() { return $this->id; }
    public function Name($new = null) { return $this->name; }
    public function Path() { return '/events/'.$this->id; }
    public function Type() { return 'local'; }
    public function Scheme() { return 'Medium'; }
    public function ServerId() { return $this->serverId; }
    public function Server() { return new Server(); }
    public function disk_total_space() {
      $GLOBALS['disk_calls'][] = $this->id.':total';
      return $this->total;
    }
    public function disk_used_space() {
      $GLOBALS['disk_calls'][] = $this->id.':used';
      return $this->used;
    }
    public function event_disk_space() { return 0; }
    public function EventCount() { return 0; }
    public function MonitorCount() { return 0; }
    public function SecondaryEventCount() { return 0; }
    public function FilterCount() { return 0; }
  }

  class Server {
    public function Name() { return 'localhost'; }
  }
}

namespace {
  define('ZM_SERVER_ID', 2);

  $failures = 0;
  $tests = 0;
  function check($label, $cond, $detail = '') {
    global $tests, $failures;
    $tests++;
    if ($cond) {
      echo "  ok  - $label\n";
    } else {
      $failures++;
      echo "  NOT OK - $label".($detail === '' ? '' : " ($detail)")."\n";
    }
  }

  function canView($area) { return true; }
  function canEdit($area) { return true; }
  function translate($string) { return $string; }
  function human_filesize($bytes) { return 'SZ'.$bytes; }
  function validHtmlStr($input) {
    if (is_null($input)) return '';
    return htmlspecialchars($input, ENT_QUOTES);
  }
  function makeLink($url, $label, $condition = 1, $options = '') {
    if ($condition) return '<a href="'.$url.'"'.($options ? ' '.$options : '').'>'.$label.'</a>';
    return $label;
  }

  $root = dirname(__DIR__, 2);
  $GB = 1024 * 1024 * 1024;
  \ZM\Storage::$areas = array(
    new \ZM\Storage(1, 'Local', 2, 100 * $GB, 10 * $GB),
    new \ZM\Storage(2, 'Unassigned', 0, 200 * $GB, 20 * $GB),
    new \ZM\Storage(3, 'Remote', 3, 300 * $GB, 30 * $GB),
  );

  $view = 'options';
  $tab = 'storage';
  $canEdit = false;
  $user = new class {
    public function unviewableMonitorIds() { return array(); }
    public function viewableMonitorIds() { return array(); }
  };

  $GLOBALS['disk_calls'] = array();
  ob_start();
  include($root.'/web/skins/classic/views/_options_storage.php');
  $html = ob_get_clean();

  function row($html, $name) {
    if (!preg_match('/<tr>(?:(?!<\/tr>).)*?'.preg_quote($name, '/').'(?:(?!<\/tr>).)*?<\/tr>/s', $html, $m)) {
      return null;
    }
    return $m[0];
  }

  function cell($row, $class) {
    if (!preg_match('/<td class="'.$class.'">(.*?)<\/td>/s', $row, $m)) return null;
    return trim($m[1]);
  }

  check('local area is listed', row($html, 'Local') !== null);
  check('unassigned area is listed', row($html, 'Unassigned') !== null);
  check('other server area is still listed', row($html, 'Remote') !== null);

  $local = row($html, 'Local');
  $unassigned = row($html, 'Unassigned');
  $remote = row($html, 'Remote');

  check('local area shows its used and total space',
    strpos(cell($local, 'colDiskSpace'), 'SZ'.(10 * $GB)) !== false && strpos(cell($local, 'colDiskSpace'), 'SZ'.(100 * $GB)) !== false,
    cell($local, 'colDiskSpace'));
  check('unassigned area shows its used and total space',
    strpos(cell($unassigned, 'colDiskSpace'), 'SZ'.(20 * $GB)) !== false && strpos(cell($unassigned, 'colDiskSpace'), 'SZ'.(200 * $GB)) !== false,
    cell($unassigned, 'colDiskSpace'));
  check('other server area shows no disk figures',
    cell($remote, 'colDiskSpace') === '' && cell($remote, 'colFree') === '',
    'disk=['.cell($remote, 'colDiskSpace').'] free=['.cell($remote, 'colFree').']');
  check('other server area is not measured',
    !in_array('3:total', $GLOBALS['disk_calls'], true) && !in_array('3:used', $GLOBALS['disk_calls'], true),
    implode(',', $GLOBALS['disk_calls']));

  echo "\n$tests tests, $failures failures\n";
  exit($failures ? 1 : 0);
}
?>