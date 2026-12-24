<?php
// The report view listed every saved filter in its Filter dropdown and ran whichever filter
// the report named, and saving a report accepted any FilterId. A filter is private to its
// owner (Filter::canView(): the owner or a System viewer), so a user could read the names of
// everyone's filters and run another user's private filter through a report of their own
// (GHSA-qjp3-3p3v-w5x7).
//
// Run as: php tests/php/test_report_foreign_filter.php [web root]

namespace ZM {
  function Warning($m) {}
  function Error($m) {}
  function Debug($m) {}
  class Report {
    public $id;
    function __construct($id = null) { $this->id = $id; }
    function Id() { return $this->id; }
    function FilterId() { return $GLOBALS['report_filter_id']; }
    function Name() { return 'r'; }
    function StartDateTime() { return ''; }
    function EndDateTime() { return ''; }
    function Interval() { return ''; }
    function canEdit() { return true; }
    function changes($v) { return $v; }
    function save($c) { $GLOBALS['saved'] = $c; if (!$this->id) $this->id = 12; return true; }
  }
  class Event {
    public $row;
    function __construct($row) { $this->row = $row; }
    function canView() { return true; }
    function to_json() { return json_encode($this->row); }
  }
  // Filter 5 is the user's own, filter 6 belongs to someone else, 99 doesn't exist.
  class Filter {
    private $id;
    function __construct($id = null) { $this->id = in_array($id, array(5, 6)) ? $id : null; }
    function Id() { return $this->id; }
    function Name() { return $this->id == 5 ? 'MY-FILTER' : 'OTHER-USERS-FILTER'; }
    function canView() { return $this->id == 5; }
    function addRequiredTerm($t) { return $this; }
    static function find() { return array(new Filter(5), new Filter(6)); }
    function Events() {
      return array(new Event(array('Id' => $this->id, 'Name' => 'EVENT-OF-FILTER-'.$this->id)));
    }
  }
}

namespace {
  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web';
  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }
  $stub = sys_get_temp_dir().'/zm_report_foreign_filter_'.getmypid();
  mkdir($stub.'/includes', 0777, true);
  foreach (array('Event', 'Filter', 'Report') as $f) file_put_contents($stub."/includes/$f.php", "<?php\n");
  set_include_path($stub.PATH_SEPARATOR.get_include_path());

  function canView($a) { return true; }
  function canEdit($a) { return true; }
  function validInt($v) { return (int)$v; }
  function validCardinal($v) { return (int)$v; }
  function translate($s) { return $s; }
  function validHtmlStr($s) { return htmlspecialchars($s); }
  function xhtmlHeaders($f, $t) {}
  function getBodyTopHTML() {}
  function getNavBarHTML() { return ''; }
  function xhtmlFooter() {}
  // The dropdown's options, by id.
  $listed = null;
  function htmlSelect($n, $o, $s) {
    global $listed;
    $listed = array();
    foreach ($o as $id => $f) if ($id !== '') $listed[] = $id;
    return '';
  }
  class StubUser {
    function unviewableMonitorIds() { return array(); }
    function viewableMonitorIds() { return array(1); }
    function Id() { return 3; }
  }
  $user = new StubUser();
  $cspNonce = 'n';

  function render($filterId) {
    global $root, $view, $user, $cspNonce;
    $GLOBALS['report_filter_id'] = $filterId;
    $_REQUEST = array('id' => 1);
    $view = 'report';
    ob_start();
    include $root.'/skins/classic/views/report.php';
    return ob_get_clean();
  }

  echo "the view\n";
  $out = render(5);
  check('the dropdown lists only the filters the user may view', $listed, array(5));
  check('a report on the user\'s own filter shows its events', strpos($out, 'EVENT-OF-FILTER-5') !== false, true);
  $out = render(6);
  check('a report on another user\'s filter runs nothing', strpos($out, 'EVENT-OF-FILTER-6'), false);

  echo "saving\n";
  function save($posted) {
    global $root, $action, $redirect, $error_message, $user;
    $_REQUEST = array('Report' => $posted);
    $action = 'save';
    $redirect = null;
    $error_message = '';
    $GLOBALS['saved'] = null;
    include $root.'/includes/actions/report.php';
    return $GLOBALS['saved'];
  }
  check('a report on the user\'s own filter is saved', save(array('Name' => 'n', 'FilterId' => '5'))['FilterId'] ?? null, '5');
  check('a report on another user\'s filter is refused', save(array('Name' => 'n', 'FilterId' => '6')), null);
  check('refusing it says why', $error_message !== '', true);
  check('a report on a filter that does not exist is refused', save(array('Name' => 'n', 'FilterId' => '99')), null);
  check('an array FilterId is refused', save(array('Name' => 'n', 'FilterId' => array('6'))), null);
  check('a report with no filter yet is saved', is_array(save(array('Name' => 'n', 'FilterId' => ''))), true);

  system('rm -rf '.escapeshellarg($stub));
  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
