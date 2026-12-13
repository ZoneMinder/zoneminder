<?php
// The Download modal builds its event list from a filter with
// SELECT ... FROM Events AS E WHERE <filter>. It did not join Monitors or
// apply Monitors.Deleted, so a filter that matches the Events list still
// downloaded (and counted and sized) events on soft-deleted monitors.
//
// Run as: php tests/php/test_download_modal_deleted_monitor.php [root]

namespace ZM {
  function Error($m) {}
  function Warning($m) {}

  class Filter {
    public static function parse($f) { return new Filter(); }
    public function sql() { return 'E.Id > 0'; }
    public function hidden_fields() { return ''; }
    public function addTerm($term) { return $this; }
  }

  class Event {
    private $id;
    public function __construct($id) { $this->id = (int)$id; }
    public function Id() { return isset($GLOBALS['event_ids'][$this->id]) ? $GLOBALS['event_ids'][$this->id] : null; }
    public function __get($name) { return $name === 'Id' ? $this->Id() : null; }
    public function canView() { return $this->Id() !== null; }
    public function DiskSpace() { return 100; }
  }
}

namespace {
  $root = isset($argv[1]) ? rtrim($argv[1], '/') : dirname(__DIR__, 2);

  $tmp = __DIR__.'/.tmp_download_deleted_monitor_'.getmypid();
  @mkdir($tmp.'/includes', 0700, true);
  @mkdir($tmp.'/exports', 0700, true);
  file_put_contents($tmp.'/includes/Filter.php', "<?php\n");
  define('ZM_DIR_EXPORTS', $tmp.'/exports');
  set_include_path($tmp.PATH_SEPARATOR.get_include_path());

  function canView($area) { return true; }
  function validCardinal($v) { return is_scalar($v) ? preg_replace('/\D/', '', $v) : ''; }
  function validInt($v) { return (int)$v; }
  function validHtmlStr($v) { return htmlspecialchars((string)$v); }
  function translate($s) { return $s; }
  function generateConnKey() { return 1; }
  function getCSRFinputHTML() { return ''; }
  function human_filesize($n) { return $n.'B'; }

  // Events on storage 3: two on active monitors, one on the soft-deleted
  // monitor 2. The unfiltered events list would show two.
  $GLOBALS['events'] = array(
    array('Id' => 1, 'MonitorId' => 1, 'DiskSpace' => 100),
    array('Id' => 2, 'MonitorId' => 1, 'DiskSpace' => 100),
    array('Id' => 3, 'MonitorId' => 2, 'DiskSpace' => 100),
  );
  $GLOBALS['deleted_monitors'] = array(2 => true);
  $GLOBALS['event_ids'] = array(1 => 1, 2 => 2, 3 => 3);
  $GLOBALS['result'] = array();
  $GLOBALS['result_pos'] = 0;

  function dbQuery($sql, $params = null) {
    $rows = $GLOBALS['events'];
    // Honour the monitor condition only when the query asks for it, so the
    // test fails on the old query that exported deleted monitors' events.
    if (preg_match('/\bM\.Deleted\s*=\s*(false|0)\b/i', $sql)) {
      $rows = array_filter($rows, function($e) {
        return empty($GLOBALS['deleted_monitors'][$e['MonitorId']]);
      });
    }
    $GLOBALS['result'] = array_values($rows);
    $GLOBALS['result_pos'] = 0;
    return true;
  }
  function dbFetchNext($result, $col = false) {
    if (!isset($GLOBALS['result'][$GLOBALS['result_pos']])) return false;
    return $GLOBALS['result'][$GLOBALS['result_pos']++];
  }

  $_REQUEST = array('filter' => 'all');
  ob_start();
  include $root.'/web/ajax/modals/download.php';
  $html = ob_get_clean();

  $failures = 0;
  function check($name, $ok) {
    global $failures;
    if ($ok) {
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name\n";
    }
  }

  check('the download leaves out the event on the soft-deleted monitor',
    strpos($html, 'Downloading 2 events.') !== false);
  check('the downloaded size covers only the visible events',
    strpos($html, 'approximately 200B') !== false);

  @unlink($tmp.'/includes/Filter.php');
  @rmdir($tmp.'/includes');
  @rmdir($tmp.'/exports');
  @rmdir($tmp);
  exit($failures ? 1 : 0);
}
