<?php
// An Id posted inside the form fields (Report[Id], snapshot[Id], newStorage[Id]) picked the row
// the save wrote, after the permission check had run on the record named by the request's id. A
// user could save over somebody else's report or snapshot.
//
// Runs the real action files, Object.php and the model classes over a stubbed database.
//
// php tests/php/test_save_posted_id.php [webroot]   (webroot defaults to web/)

namespace ZM {
  function Debug($s) {}
  function Info($s) {}
  function Warning($s) {}
  function Error($s) {}
  function AuditAction(...$a) {}
}

namespace {
  $webroot = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../../web';

  $stubdir = sys_get_temp_dir().'/zm_posted_id_'.getmypid();
  mkdir($stubdir, 0700, true);
  file_put_contents($stubdir.'/database.php', <<<'PHP'
<?php
function dbFetchOne($sql, $col=NULL, $params=NULL) {
  foreach ($GLOBALS['rows'] as $table => $rows) {
    if (strpos($sql, '`'.$table.'`') === false or !$params or !isset($rows[$params[0]])) continue;
    return $col ? $rows[$params[0]][$col] : $rows[$params[0]];
  }
  return null;
}
function dbFetchAll($sql, $col=NULL, $params=NULL) { return array(); }
function dbQuery($sql, $params=NULL) { $GLOBALS['writes'][] = array($sql, $params); return true; }
function dbInsertId() { return 99; }
function dbLastError() { return ''; }
function dbError($sql) { return ''; }
function dbEscape($s) { return "'".addslashes($s)."'"; }
PHP
  );
  // The actions require 'includes/Report.php' and the like from the web root
  set_include_path($stubdir.PATH_SEPARATOR.$webroot.PATH_SEPARATOR.$webroot.'/includes');
  require_once($webroot.'/includes/Report.php');
  require_once($webroot.'/includes/Snapshot.php');
  require_once($webroot.'/includes/Storage.php');

  if (!function_exists('canView')) { function canView($a) { return true; } }
  if (!function_exists('canEdit')) { function canEdit($a) { return $GLOBALS['user']->canEdit($a); } }
  if (!function_exists('validCardinal')) { function validCardinal($v) { return preg_replace('/\D/', '', $v); } }
  if (!function_exists('validInt')) { function validInt($v) { return preg_replace('/[^\-\d]/', '', $v); } }

  // User 3 owns record 7 and may not edit Events or System. Record 5 is somebody else's.
  class TestUser {
    public $areas = array();
    function Id() { return 3; }
    function canEdit($area) { return in_array($area, $this->areas); }
    function canView($area) { return true; }
    function __call($name, $args) { return null; }
  }
  $user = new TestUser();
  $rows = array(
    'Reports' => array(5 => array('Id'=>5, 'Name'=>'Theirs', 'CreatedBy'=>1), 7 => array('Id'=>7, 'Name'=>'Mine', 'CreatedBy'=>3)),
    'Snapshots' => array(5 => array('Id'=>5, 'Name'=>'Theirs', 'CreatedBy'=>1), 7 => array('Id'=>7, 'Name'=>'Mine', 'CreatedBy'=>3)),
    'Storage' => array(5 => array('Id'=>5, 'Name'=>'Theirs', 'Path'=>'/a'), 7 => array('Id'=>7, 'Name'=>'Mine', 'Path'=>'/b')),
  );

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  // The row ids of every UPDATE the action makes
  function run_save($file, $request) {
    global $action, $error_message, $redirect, $user, $webroot, $view, $refreshParent;
    $GLOBALS['writes'] = array();
    $action = 'save';
    $error_message = '';
    $redirect = null;
    $_REQUEST = $request;
    require($webroot.'/includes/actions/'.$file);
    $updated = array();
    foreach ($GLOBALS['writes'] as $w) {
      if (strtok($w[0], ' ') == 'UPDATE') $updated[] = (int)end($w[1]);
    }
    return $updated;
  }

  $user->areas = array('Events');
  check('report save updates the report that was checked',
    run_save('report.php', array('id'=>'7', 'Report'=>array('Id'=>'5', 'Name'=>'Taken'))), array(7));
  $user->areas = array();
  check('snapshot save updates the snapshot that was checked',
    run_save('snapshot.php', array('id'=>'7', 'snapshot'=>array('Id'=>'5', 'Name'=>'Taken'))), array(7));
  $user->areas = array('System');
  check('storage save updates the area named by the request',
    run_save('storage.php', array('id'=>'7', 'newStorage'=>array('Id'=>'5', 'Name'=>'Taken', 'Path'=>'/c'))), array(7));

  unlink($stubdir.'/database.php');
  rmdir($stubdir);
  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
