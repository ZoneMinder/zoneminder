<?php
// The Events and Logs API lists, and the generic status pager, sort in SQL. Sorting on a
// column that many rows share gives the tied rows no fixed order, so the same row can be
// on two pages while another is on none. Each list now ends its order with the primary key.
// Run as: php tests/php/test_api_pagination_tiebreak.php [repo root]

namespace ZM {
  function Debug($m) {}
  function Error($m) {}
  function Warning($m) {}
  class Event {
    public function __construct($row = null) {}
    public function MaxScoreFrameId() { return 1; }
    public function Path() { return '/x'; }
    public function Id() { return 7; }
    public function canView() { return true; }
  }
}

namespace {
  if (isset($argv[1]) && $argv[1] === '--status') {
    $root = $argv[3];
    $entity = $argv[2];
    class StopRequest extends Exception {}
    define('ZM_OPT_USE_AUTH', false);
    define('ZM_AUTH_RELAY', 'none');
    define('MYSQL_FMT_DATETIME_SHORT', '%y/%m/%d %H:%i:%S');
    function canView($area) { return true; }
    function validJsStr($v) { return (is_null($v) or is_array($v)) ? '' : strip_tags(addslashes($v)); }
    function validInt($v) { return is_array($v) ? '' : preg_replace('/[^\-\d]/', '', $v); }
    function validCardinal($v) { return is_scalar($v) ? preg_replace('/\D/', '', $v) : ''; }
    function dbFetchOne($sql, $col = null, $params = array()) { $GLOBALS['sqls'][] = $sql; return 0; }
    function dbFetchAll($sql, $col = null, $params = array()) { $GLOBALS['sqls'][] = $sql; return array(); }
    function ajaxResponse($data = array()) { throw new StopRequest('ok'); }
    function ajaxError($m) { throw new StopRequest($m); }

    if ($entity == 'events') {
      $_REQUEST = array('entity' => 'events', 'sort' => 'Name ASC', 'element' => array('Name'));
    } else {
      $_REQUEST = array('entity' => 'frames', 'id' => '7', 'sort' => 'Type ASC', 'element' => array('EventId', 'FrameId', 'Type'));
    }
    try {
      set_include_path($root.'/web'.PATH_SEPARATOR.get_include_path());
      include $root.'/web/ajax/status.php';
    } catch (StopRequest $e) {
    }
    $sql = isset($GLOBALS['sqls'][0]) ? preg_replace('/\s+/', ' ', $GLOBALS['sqls'][0]) : '';
    if ($entity == 'events') {
      $ok = strpos($sql, 'ORDER BY `Name` ASC, `Id`') !== false;
      echo ($ok ? 'ok' : 'FAIL').' - status events order ends with Id'.($ok ? '' : " ($sql)")."\n";
    } else {
      $ok = strpos($sql, 'ORDER BY `Type` ASC, `EventId`, `FrameId`') !== false;
      echo ($ok ? 'ok' : 'FAIL').' - status frames order ends with the composite key'.($ok ? '' : " ($sql)")."\n";
    }
    exit($ok ? 0 : 1);
  }

  $root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';
  $failures = 0;
  $passes = 0;
  function check($name, $got, $want) {
    global $failures, $passes;
    if ($got === $want) {
      $passes++;
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
    }
  }

  function method_source($source, $signature) {
    $start = strpos($source, $signature);
    if ($start === false) return '';
    $open = strpos($source, '{', $start);
    $depth = 0;
    for ($i = $open; $i < strlen($source); $i++) {
      if ($source[$i] == '{') $depth++;
      else if ($source[$i] == '}' && --$depth == 0) break;
    }
    return preg_replace('/require_once [^;]*;/', '', substr($source, $start, $i - $start + 1), 1);
  }

  // The fake Paginator does what Cake does: the query sort, when present, replaces the
  // configured order. A tiebreak must survive that or it is not in the real page query.
  class FakePaginator {
    public $settings;
    public $request;
    public $order;
    public function paginate($model) {
      $options = $this->settings;
      foreach (array('limit', 'sort', 'page', 'direction') as $key) {
        if (isset($this->request->query[$key])) $options[$key] = $this->request->query[$key];
      }
      if (isset($options['sort'])) {
        $direction = isset($options['direction']) ? strtolower($options['direction']) : '';
        if ($direction !== 'desc') $direction = 'asc';
        $options['order'] = array($options['sort'] => $direction);
      }
      $this->order = isset($options['order']) ? $options['order'] : array();
      return array();
    }
  }
  class FakeRequest {
    public $params = array('named' => array());
    public $query = array();
    public function query($key) { return isset($this->query[$key]) ? $this->query[$key] : null; }
  }

  $eventsSource = file_get_contents($root.'/web/api/app/Controller/EventsController.php');
  $eventsMethod = method_source($eventsSource, 'public function index(');
  foreach (array('renameLegacyTimeParams', 'datetimeConditions') as $helper) {
    $helperMethod = method_source($eventsSource, 'private function '.$helper.'(');
    if ($helperMethod !== '') $eventsMethod .= "\n".$helperMethod;
  }
  class FakeEventModel {
    public $recursive;
    public $found;
    public function schema() { return array('Id' => 1, 'StartDateTime' => 1, 'Name' => 1, 'MonitorId' => 1); }
    public function find($type, $options) { $this->found = $options; return array(); }
  }
  class FakeFilter {
    public function qualifyFields($p, $f, $u = array()) { return $p; }
    public function buildFilter($p, $v = null) { return array(); }
  }
  class FakeComponents { public function load($name) { return new FakeFilter(); } }
  eval('class FakeEventsController {
    public $Event; public $request; public $Components; public $Paginator;
    public function viewableMonitorCondition($f) { return array(); }
    public function filterColumns() { return array(); }
    public function requireScalarSort() {}
    public function set($a) {}
    '.$eventsMethod.'
  }');

  function run_events($query) {
    $c = new FakeEventsController();
    $c->Event = new FakeEventModel();
    $c->request = new FakeRequest();
    $c->request->query = $query;
    $c->Components = new FakeComponents();
    $c->Paginator = new FakePaginator();
    $c->Paginator->request = $c->request;
    $c->index();
    return $c;
  }
  $user = null;

  $c = run_events(array('sort' => 'Name', 'direction' => 'desc', 'limit' => '2'));
  check('events page sort keeps Name first and Id last', $c->Paginator->order, array('Event.Name' => 'desc', 'Event.Id' => 'asc'));
  $c = run_events(array('sort' => 'StartDateTime', 'direction' => 'sideways', 'page' => '2'));
  check('events page defaults the direction and still ends with Id', $c->Paginator->order, array('Event.StartDateTime' => 'asc', 'Event.Id' => 'asc'));
  $c = run_events(array('sort' => 'Id', 'direction' => 'desc', 'limit' => '2'));
  check('events page sorting by Id does not repeat it', $c->Paginator->order, array('Event.Id' => 'desc'));
  $c = run_events(array('sort' => 'Name', 'direction' => 'desc'));
  check('events find without a page keeps its order', $c->Event->found['order'], array('Event.Name' => 'desc'));

  $logsSource = file_get_contents($root.'/web/api/app/Controller/LogsController.php');
  $logsMethod = method_source($logsSource, 'public function index(');
  preg_match('/public\s+\$paginate\s*=\s*array\(.*?\);/s', $logsSource, $paginateMatch);
  $paginateDecl = isset($paginateMatch[0]) ? $paginateMatch[0] : 'public $paginate = array();';
  class FakeLogModel {
    public function schema() { return array('Id' => 1, 'TimeKey' => 1, 'Component' => 1); } public $recursive; }
  eval('class FakeLogsController {
    public $Log; public $request; public $Components; public $Paginator;
    '.$paginateDecl.'
    public function requireScalarSort() {}
    public function set($a) {}
    '.$logsMethod.'
  }');

  function run_logs($query) {
    $c = new FakeLogsController();
    $c->Log = new FakeLogModel();
    $c->request = new FakeRequest();
    $c->request->query = $query;
    $c->Components = new FakeComponents();
    $c->Paginator = new FakePaginator();
    $c->Paginator->request = $c->request;
    $c->index();
    return $c;
  }

  $c = run_logs(array());
  check('logs default page sort ends with Id', $c->Paginator->order, array('Log.TimeKey' => 'asc', 'Log.Id' => 'asc'));
  $c = run_logs(array('sort' => 'Component', 'direction' => 'desc'));
  check('logs page sort keeps Component first and Id last', $c->Paginator->order, array('Log.Component' => 'desc', 'Log.Id' => 'asc'));
  $c = run_logs(array('sort' => 'Id', 'direction' => 'desc'));
  check('logs page sorting by Id does not repeat it', $c->Paginator->order, array('Log.Id' => 'desc'));

  foreach (array('events', 'frames') as $entity) {
    $out = array();
    $rc = 0;
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' --status '.$entity.' '.escapeshellarg($root).' 2>&1', $out, $rc);
    echo implode("\n", $out)."\n";
    if ($rc) $failures++;
    else $passes++;
  }

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
