<?php
// Deleting a storage area must consider every Events and Filters column that
// names it, not only Events.StorageId and Monitors.StorageId. An event can point
// at the area through SecondaryStorageId, and a filter can name it in AutoCopyTo
// or AutoMoveTo. Neither has a foreign key, so a delete would leave them
// dangling: the event loses its copy's owner and zmfilter fails on every match.
//
// The real Storage class and options action are loaded with a stubbed database,
// then the API delete() is eval'd from the controller source against the same
// data.
//
// Run as: php tests/php/test_storage_delete_references.php [repo root]

namespace ZM {
  function Warning($s) {}
  function Error($s) {}
  function Debug($s) {}
  function AuditAction($a, $o, $id, $m) { $GLOBALS['audits'][] = $a.':'.$id; }
}

namespace {
  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';

  $stubdir = sys_get_temp_dir().'/zm_storage_refs_'.getmypid();
  @mkdir($stubdir, 0700, true);
  foreach (array('database.php', 'Event.php') as $stub) {
    file_put_contents($stubdir.'/'.$stub, "<?php\n");
  }
  set_include_path($stubdir.PATH_SEPARATOR.$root.'/web/includes'.PATH_SEPARATOR.get_include_path());
  define('ZM_DIR_EVENTS', '/var/cache/zoneminder/events');

  // id => array('Events'=>n, 'Monitors'=>n, 'Secondary'=>n, 'Filters'=>n)
  $GLOBALS['counts'] = array();
  $GLOBALS['storage_rows'] = array();

  function dbFetchOne($sql, $col = null, $params = array()) {
    if (strpos($sql, 'SELECT * FROM `Storage` WHERE `Id`=?') !== false) {
      $id = $params[0];
      return isset($GLOBALS['storage_rows'][$id]) ? $GLOBALS['storage_rows'][$id] : false;
    }
    $id = isset($params[0]) ? $params[0] : 0;
    $c = isset($GLOBALS['counts'][$id]) ? $GLOBALS['counts'][$id] : array();
    if (strpos($sql, 'AS SecondaryEventCount') !== false) return isset($c['Secondary']) ? $c['Secondary'] : 0;
    // A switched off Copy To or Move To must not count
    if (strpos($sql, 'AS FilterCount') !== false) {
      if (strpos($sql, 'AutoCopy=1 AND AutoCopyTo=?') === false or strpos($sql, 'AutoMove=1 AND AutoMoveTo=?') === false) return 99;
      return isset($c['Filters']) ? $c['Filters'] : 0;
    }
    if (strpos($sql, 'AS EventCount') !== false) return isset($c['Events']) ? $c['Events'] : 0;
    if (strpos($sql, 'AS MonitorCount') !== false) return isset($c['Monitors']) ? $c['Monitors'] : 0;
    return false;
  }

  function dbFetchAll($sql, $col = null, $params = array()) {
    if (strpos($sql, 'SELECT * FROM `Storage` WHERE `Id`=?') !== false) {
      $id = $params[0];
      return isset($GLOBALS['storage_rows'][$id]) ? array($GLOBALS['storage_rows'][$id]) : array();
    }
    return array();
  }

  function dbQuery($sql, $params = array()) {
    $GLOBALS['queries'][] = array($sql, $params);
    return true;
  }
  function dbLastError() { return ''; }
  function canEdit($area) { return true; }
  function validCardinal($v) { return ctype_digit((string)$v) ? (int)$v : 0; }
  function validHtmlStr($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
  function __($s) { return $s; }

  require_once 'Storage.php';

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) {
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
    }
  }

  foreach (array(10, 11, 12, 13, 14) as $id) {
    $GLOBALS['storage_rows'][$id] = array('Id' => $id, 'Name' => 'S'.$id, 'Path' => '/events/'.$id);
  }
  $GLOBALS['counts'] = array(
    10 => array('Events' => 0, 'Monitors' => 0, 'Secondary' => 0, 'Filters' => 0),
    11 => array('Events' => 2, 'Monitors' => 0, 'Secondary' => 0, 'Filters' => 0),
    12 => array('Events' => 0, 'Monitors' => 1, 'Secondary' => 0, 'Filters' => 0),
    13 => array('Events' => 0, 'Monitors' => 0, 'Secondary' => 3, 'Filters' => 0),
    14 => array('Events' => 0, 'Monitors' => 0, 'Secondary' => 0, 'Filters' => 1),
  );

  // The counts the delete paths rely on come from the columns that point here.
  // Use ids the options run below does not touch, because the constructor caches
  // these instances and find_one would return one without a Name.
  $GLOBALS['counts'][90] = array('Events' => 0, 'Monitors' => 0, 'Secondary' => 3, 'Filters' => 0);
  $GLOBALS['counts'][91] = array('Events' => 0, 'Monitors' => 0, 'Secondary' => 0, 'Filters' => 1);
  $storage = new ZM\Storage(array('Id' => 90));
  check('secondary event copy is counted', $storage->SecondaryEventCount(), 3);
  $storage = new ZM\Storage(array('Id' => 91));
  check('filter copy or move target is counted', $storage->FilterCount(), 1);
  $storage = new ZM\Storage(array('Id' => 92));
  check('secondary copy count is zero when unused', $storage->SecondaryEventCount(), 0);
  check('filter count is zero when unused', $storage->FilterCount(), 0);

  // Options > Storage deletes only the area nothing points at.
  chdir($root.'/web');
  $GLOBALS['queries'] = array();
  $GLOBALS['audits'] = array();
  $error_message = '';
  $action = 'delete';
  $_REQUEST = array('object' => 'storage', 'markIds' => array('10', '11', '12', '13', '14'));
  include $root.'/web/includes/actions/options.php';

  $deleted = array_map(function($q) { return $q[1][0]; }, $GLOBALS['queries']);
  check('only the unreferenced storage is deleted', $deleted, array(10));
  check('only the deleted storage is audited', $GLOBALS['audits'], array('delete:10'));
  check("refusal names the storage with copied events", strpos($error_message, "S13") !== false, true);
  check('refusal names the storage used by a filter', strpos($error_message, 'S14') !== false, true);

  // The API delete refuses the same two areas.
  class FakeRequest {
    function allowMethod() {}
  }
  class FakeStorageModel {
    public $id;
    public $deleted = false;
    function exists() { return true; }
    function delete() { $this->deleted = true; return true; }
  }
  class BadRequestException extends Exception {}
  class NotFoundException extends Exception {}
  class UnauthorizedException extends Exception {}
  class InternalErrorException extends Exception {}

  $source = file_get_contents($root.'/web/api/app/Controller/StorageController.php');
  $start = strpos($source, 'public function delete(');
  if ($start === false) { echo "FAIL - API delete() not found\n"; exit(1); }
  $open = strpos($source, '{', $start);
  $depth = 0;
  for ($i = $open; $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  $method = substr($source, $start, $i - $start + 1);
  // __DIR__ in eval'd code is the test directory, so drop the storage require.
  $method = preg_replace('/^[ \t]*require_once[^\n]*\n/m', '', $method);

  eval('class FakeStorageCtl {
    public $Storage;
    public $request;
    public $deleted = false;
    function set($a) { $this->deleted = true; }
    '.$method.'
  }');

  class FakeUser {
    function System() { return 'Edit'; }
    function canEdit($section) { return $section == 'System'; }
  }

  function apiDelete($id, $storage) {
    global $user;
    $user = new FakeUser();
    $c = new FakeStorageCtl();
    $c->request = new FakeRequest();
    $c->Storage = $storage;
    try {
      $c->delete($id);
    } catch (Exception $e) {
      return get_class($e);
    }
    return 'deleted';
  }

  check('API deletes the unreferenced storage', apiDelete(10, new FakeStorageModel()), 'deleted');
  check('API refuses storage with copied events', apiDelete(13, new FakeStorageModel()), 'BadRequestException');
  check('API refuses storage used by a filter', apiDelete(14, new FakeStorageModel()), 'BadRequestException');

  array_map('unlink', glob($stubdir.'/*'));
  rmdir($stubdir);
  exit($failures ? 1 : 0);
}
