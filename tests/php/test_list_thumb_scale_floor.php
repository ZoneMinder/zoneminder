<?php
// The event list thumbnails in ajax/events.php and ajax/watch.php compute
// intval(5*100*ZM_WEB_LIST_THUMB_WIDTH / event width). For an event wider than
// 5*100*ZM_WEB_LIST_THUMB_WIDTH the ratio truncates to 0, and zms reads
// scale=0 as unscaled (100), so hovering the thumbnail downloads a
// full-resolution frame. A fractional ratio (62.5) also loses its fraction.
// The scale handed to getStreamSrc() must be rounded and floored at 1.
// Run as: php tests/php/test_list_thumb_scale_floor.php

namespace ZM {
  function Debug($m) {}
  function Warning($m) {}
  function Error($m) {}
  function Info($m) {}
  class Filter {
    public $terms = array();
    public static function parse($f) { return new Filter(); }
    public static function buildSortSql($sort, $order, $resolve) { return $resolve($sort).' '.$order; }
    public function addTerm($t) { return $this; }
    public function addRequiredTerm($t) { return $this; }
    public function addTerms($t, $o = null) { return $this; }
    public function sql() { return 'E.Id > 0'; }
    public function post_sql_conditions() { return array(); }
    public function test_pre_sql_conditions() { return true; }
    public function test_post_sql_conditions($e) { return true; }
    public function limit() { return 0; }
    public function sort_asc() { return true; }
    public function sort_field() { return 'StartDateTime'; }
  }
  class Storage { public static function find() { return array(); } }
  class Event {
    private $row;
    public function __construct($row) { $this->row = is_array($row) ? $row : array('Id' => $row); }
    public function remove_from_cache() {}
    public function Id() { return $this->row['Id']; }
    public function canView() { return true; }
    public function Monitor() { return new class { public function Deleted() { return false; } }; }
    public function Width() { return $this->row['Width']; }
    public function Height() { return $this->row['Height']; }
    public function ThumbnailWidth() { return 100; }
    public function ThumbnailHeight() { return 100; }
    public function DefaultVideo() { return ''; }
    public function DiskSpace() { return 0; }
    public function StartDateTime() { return '2026-01-01 00:00:00'; }
    public function Length() { return 10; }
    public function getThumbnailSrc($a, $s) { return 'thumb.jpg'; }
    public function getStreamSrc($a, $s) {
      if (isset($a['scale'])) $GLOBALS['stream_scales'][] = (int)$a['scale'];
      return 'stream.jpg';
    }
  }
}

namespace {
  class Done extends \Exception {}

  if (!isset($argv[1])) {
    $failures = 0;
    foreach (array('events', 'watch') as $scenario) {
      echo "--- $scenario\n";
      passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$scenario, $rc);
      if ($rc) $failures++;
    }
    exit($failures ? 1 : 0);
  }

  $stubdir = sys_get_temp_dir().'/zm_thumb_scale_stubs_'.getmypid();
  @mkdir($stubdir.'/includes', 0700, true);
  file_put_contents($stubdir.'/includes/Filter.php', "<?php\n");
  file_put_contents($stubdir.'/mf.php', "<?php\n");
  set_include_path($stubdir.PATH_SEPARATOR.get_include_path());
  register_shutdown_function(function() use ($stubdir) {
    @unlink($stubdir.'/includes/Filter.php'); @unlink($stubdir.'/mf.php');
    @rmdir($stubdir.'/includes'); @rmdir($stubdir);
  });

  define('ZM_WEB_LIST_THUMB_WIDTH', 100);
  define('ZM_WEB_VIDEO_MAXFPS', 30);
  class TestUser {
    public function Username() { return 'tester'; }
    public function unviewableMonitorIds() { return array(); }
    public function viewableMonitorIds() { return array(); }
  }
  class Fmt { public function format($t) { return ''; } }
  $user = new TestUser();
  $dateTimeFormatter = new Fmt();

  function canView($a, $m = false) { return true; }
  function canEdit($a, $m = false) { return true; }
  function getSkinFile($f) { return $GLOBALS['stubdir'].'/mf.php'; }
  function getFilteredMonitorIds() { return null; }
  function validHtmlStr($s) { return htmlspecialchars((string)$s); }
  function validInt($v) { return (int)$v; }
  function validCardinal($v) { return is_scalar($v) ? preg_replace('/\D/', '', $v) : ''; }
  function translate($s) { return $s; }
  function human_filesize($n) { return $n.'B'; }
  function ajaxError($m) { $GLOBALS['out'] = 'error: '.$m; throw new Done(); }
  function ajaxResponse($d) { $GLOBALS['out'] = $d; throw new Done(); }

  $GLOBALS['stubdir'] = $stubdir;
  $notices = array();
  set_error_handler(function($no, $str) use (&$notices) { $notices[] = $str; return true; });

  // First row: ratio 0.05, which truncates to 0. Second: ratio 62.5.
  $GLOBALS['test_rows'] = array(
    array('Id' => 1, 'MonitorId' => 1, 'StorageId' => 0, 'Name' => 'wide', 'Monitor' => 'Front',
      'Cause' => '', 'Tags' => '', 'Archived' => 0, 'Emailed' => 0, 'Notes' => '',
      'Length' => 10, 'DiskSpace' => 0, 'StartDateTime' => '2026-01-01 00:00:00',
      'EndDateTime' => '2026-01-01 00:00:10', 'Width' => 1000000, 'Height' => 1000),
    array('Id' => 2, 'MonitorId' => 1, 'StorageId' => 0, 'Name' => 'fraction', 'Monitor' => 'Front',
      'Cause' => '', 'Tags' => '', 'Archived' => 0, 'Emailed' => 0, 'Notes' => '',
      'Length' => 10, 'DiskSpace' => 0, 'StartDateTime' => '2026-01-01 00:00:00',
      'EndDateTime' => '2026-01-01 00:00:10', 'Width' => 800, 'Height' => 600),
  );
  function dbQuery($sql, $params = array()) { return $GLOBALS['test_rows']; }
  function dbFetchNext($q) { return array_shift($GLOBALS['test_rows']); }
  function dbFetchAll($sql, $col = false, $params = null) { return $GLOBALS['test_rows']; }
  function dbFetchOne($sql, $col = false, $params = null) { return count($GLOBALS['test_rows']); }
  function dbError($sql) { return ''; }

  $GLOBALS['stream_scales'] = array();
  $scenario = $argv[1];
  if ($scenario === 'events') {
    $_REQUEST = array('task' => 'query', 'sort' => 'StartDateTime', 'order' => 'asc', 'limit' => '10');
    $file = __DIR__.'/../../web/ajax/events.php';
  } else {
    $_REQUEST = array('mid' => '1', 'limit' => '10', 'sort' => 'Id', 'order' => 'desc');
    $file = __DIR__.'/../../web/ajax/watch.php';
  }

  try {
    include $file;
  } catch (Done $e) {
  } catch (\Throwable $e) {
    echo "FAIL - $scenario threw ".get_class($e).': '.$e->getMessage()."\n";
    exit(1);
  }

  $ok = null;
  switch ($scenario) {
  case 'events':
    $ok = $GLOBALS['out'];
    break;
  case 'watch':
    $ok = $GLOBALS['out'];
    break;
  }

  $scales = $GLOBALS['stream_scales'];
  $passed = 0;
  $failed = 0;
  function check($label, $got, $want) {
    global $passed, $failed;
    if ($got === $want) { $passed++; echo "  ok $label\n"; }
    else { $failed++; echo "  FAIL $label (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  check($scenario.' list returned two rows', is_array($ok) && isset($ok['rows']) && count($ok['rows']) === 2, true);
  check($scenario.' scale is floored at 1 for a very wide event', isset($scales[0]) ? $scales[0] : null, 1);
  check($scenario.' scale rounds 62.5 up to 63', isset($scales[1]) ? $scales[1] : null, 63);

  exit($failed ? 1 : 0);
}
