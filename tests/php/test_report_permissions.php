<?php
// The report views had their permission checks commented out, so any logged-in user, one
// with Events=None included, could open any report and read the events of its filter. The
// report action had no check at all: anyone could create, change or delete any report and
// point it at any saved filter, other users' private filters included. The view also listed
// every saved filter's name. (GHSA-qjp3-3p3v-w5x7)
//
// Reports need Events: view to see them, edit to change them. They list and run only
// filters the user may view, and leave out events of monitors the user may not view.
//
// Run as: php tests/php/test_report_permissions.php [web root]

namespace ZM {
  function Warning($m) {}
  function Error($m) {}
  function Debug($m) {}
  class Report {
    public $id;
    function __construct($id = null) { $this->id = in_array($id, array(1, 12)) ? $id : null; }
    function Id() { return $this->id; }
    function FilterId() { return $GLOBALS['report_filter_id']; }
    function Name() { return 'r'; }
    function StartDateTime() { return ''; }
    function EndDateTime() { return ''; }
    function Interval() { return ''; }
    function canEdit() { return $GLOBALS['can_edit']; }
    function changes($v) { return $v; }
    function save($c) { $GLOBALS['saved'] = $c; if (!$this->id) $this->id = 12; return true; }
    function delete() { $GLOBALS['deleted'] = true; }
  }
  class Event {
    public $row;
    function __construct($row) { $this->row = $row; }
    function canView() { return $this->row['MonitorId'] == 1; }
    function to_json() { return json_encode($this->row); }
  }
  // Filter 5 is the user's own, filter 6 belongs to someone else, 99 doesn't exist.
  class Filter {
    private $id;
    function __construct($id = null) { $this->id = in_array($id, array(5, 6)) ? $id : null; }
    function Id() { return $this->id; }
    function Name() { return 'filter'.$this->id; }
    function canView() { return $this->id == 5; }
    function addTerm($t) { return $this; }
    function addRequiredTerm($t) { return $this; }
    static function find() { return array(new Filter(5), new Filter(6)); }
    function Events() {
      return array(new Event(array('Id' => 1, 'MonitorId' => 1, 'Name' => 'VISIBLE-'.$this->id)),
                   new Event(array('Id' => 2, 'MonitorId' => 2, 'Name' => 'HIDDEN-MONITOR-EVENT')));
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
  $stub = sys_get_temp_dir().'/zm_report_perm_'.getmypid();
  mkdir($stub.'/includes', 0777, true);
  foreach (array('Event', 'Filter', 'Report') as $f) file_put_contents($stub."/includes/$f.php", "<?php\n");
  set_include_path($stub.PATH_SEPARATOR.get_include_path());

  $GLOBALS['can_view'] = true;
  $GLOBALS['can_edit'] = true;
  function canView($a) { return $GLOBALS['can_view']; }
  function canEdit($a) { return $GLOBALS['can_edit']; }
  function validInt($v) { return (int)$v; }
  function validCardinal($v) { return (int)$v; }
  function translate($s) { return $s; }
  function validHtmlStr($s) { return htmlspecialchars($s); }
  function xhtmlHeaders($f, $t) {}
  function getBodyTopHTML() {}
  function getNavBarHTML() { return ''; }
  function xhtmlFooter() {}
  function i18n() { return 'en'; }
  $listed = null;
  function htmlSelect($n, $o, $s) {
    global $listed;
    $listed = array();
    foreach ($o as $id => $f) if ($id !== '') $listed[] = $id;
    return '';
  }
  class StubUser {
    public $events = 'Edit';
    function unviewableMonitorIds() { return array(2); }
    function viewableMonitorIds() { return array(1); }
    function Id() { return 3; }
    function canEdit($area) { return $area == 'Events' and $this->events == 'Edit'; }
  }
  $user = new StubUser();
  $cspNonce = 'n';

  function render($file, $request, $filterId = 5) {
    global $root, $view, $user, $cspNonce;
    $GLOBALS['report_filter_id'] = $filterId;
    $_REQUEST = $request;
    $view = basename($file, '.php');
    ob_start();
    include $root.'/skins/classic/views/'.$file;
    return ob_get_clean();
  }

  echo "the views need Events view\n";
  $GLOBALS['can_view'] = false;
  $out = render('report.php', array('id' => 1));
  check('report view without Events shows the error page', $view, 'error');
  check('report view without Events prints no events', strpos($out, 'events['), false);
  $out = render('reports.php', array());
  check('reports list without Events shows the error page', $view, 'error');
  $GLOBALS['can_view'] = true;

  echo "the report view\n";
  $out = render('report.php', array('id' => 7));
  check('a report id that matches no report shows the error page', $view, 'error');
  $out = render('report.php', array('id' => 1), 5);
  check('the view stays for a permitted user', $view, 'report');
  check('the dropdown lists only the filters the user may view', $listed, array(5));
  check('events of the report\'s filter are shown', strpos($out, 'VISIBLE-5') !== false, true);
  check('events of a monitor the user cannot view are left out', strpos($out, 'HIDDEN-MONITOR-EVENT'), false);
  $out = render('report.php', array('id' => 1), 6);
  check('a report on another user\'s filter runs nothing', strpos($out, 'VISIBLE-6'), false);

  echo "the action needs Events edit\n";
  function act($action_, $request) {
    global $root, $action, $redirect, $error_message, $user;
    $_REQUEST = $request;
    $action = $action_;
    $redirect = null;
    $error_message = '';
    $GLOBALS['saved'] = null;
    $GLOBALS['deleted'] = false;
    include $root.'/includes/actions/report.php';
    return $GLOBALS['saved'];
  }
  $GLOBALS['can_edit'] = false;
  check('creating a report without Events edit is refused', act('save', array('Report' => array('Name' => 'n'))), null);
  check('refusing it says why', $error_message !== '', true);
  check('changing a report without Events edit is refused', act('save', array('id' => 1, 'Report' => array('Name' => 'n'))), null);
  act('delete', array('id' => 1));
  check('deleting a report without Events edit is refused', $GLOBALS['deleted'], false);
  $GLOBALS['can_edit'] = true;

  check('a report on the user\'s own filter is saved', act('save', array('Report' => array('Name' => 'n', 'FilterId' => '5'))), array('Name' => 'n', 'FilterId' => '5'));
  check('a report on another user\'s filter is refused', act('save', array('Report' => array('Name' => 'n', 'FilterId' => '6'))), null);
  check('a report on a filter that does not exist is refused', act('save', array('Report' => array('Name' => 'n', 'FilterId' => '99'))), null);
  check('an array FilterId is refused', act('save', array('Report' => array('Name' => 'n', 'FilterId' => array('6')))), null);
  check('a posted Id is not saved', act('save', array('id' => 1, 'Report' => array('Id' => 12, 'Name' => 'n'))), array('Name' => 'n'));
  check('saving a report id that matches no report saves nothing', act('save', array('id' => 7, 'Report' => array('Name' => 'n'))), null);
  check('and goes back to the list', $redirect, '?view=reports');
  act('delete', array('id' => 1));
  check('deleting with Events edit works', $GLOBALS['deleted'], true);

  echo "Report::canEdit()\n";
  $src = file_get_contents($root.'/includes/Report.php');
  if (!preg_match('/^  public function canEdit\(.*?^  \}\n/ms', $src, $m)) {
    check('Report.php defines canEdit()', false, true);
  } else {
    eval('class RealReportCanEdit { '.$m[0].' }');
    $r = new RealReportCanEdit();
    $user->events = 'Edit';
    check('a user with Events edit may edit reports', $r->canEdit(), true);
    $user->events = 'View';
    check('a user with Events view may not', $r->canEdit(), false);
    $saved_user = $user;
    $user = null;
    check('no user may not', $r->canEdit(), false);
    $user = $saved_user;
  }

  system('rm -rf '.escapeshellarg($stub));
  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
