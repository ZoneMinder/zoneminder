<?php
// A filter Id posted inside the form fields (filter[Id]) picked the row the filter action wrote,
// after the permission check had run on the filter named by the request's Id. A user could Save
// or SaveAs their own filter over somebody else's.
//
// Runs the real web/includes/actions/filter.php, Object.php and Filter.php over a stubbed database.
//
// php tests/php/test_filter_save_posted_id.php [webroot]   (webroot defaults to web/)

namespace ZM {
  function Debug($s) {}
  function Info($s) {}
  function Warning($s) {}
  function Error($s) {}
  function AuditAction(...$a) {}
}

namespace {
  $webroot = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../../web';

  $stubdir = sys_get_temp_dir().'/zm_filter_posted_id_'.getmypid();
  mkdir($stubdir, 0700, true);
  file_put_contents($stubdir.'/database.php', <<<'PHP'
<?php
function dbFetchOne($sql, $col=NULL, $params=NULL) {
  if (strpos($sql, '`Filters`') === false or !isset($GLOBALS['rows'][$params[0]])) return null;
  $row = $GLOBALS['rows'][$params[0]];
  return $col ? $row[$col] : $row;
}
function dbFetchAll($sql, $col=NULL, $params=NULL) { return array(); }
function dbQuery($sql, $params=NULL) { $GLOBALS['writes'][] = array($sql, $params); return true; }
function dbInsertId() { return 99; }
function dbLastError() { return ''; }
function dbError($sql) { return ''; }
function dbEscape($s) { return "'".addslashes($s)."'"; }
PHP
  );
  set_include_path($stubdir.PATH_SEPARATOR.$webroot.PATH_SEPARATOR.$webroot.'/includes');
  require_once($webroot.'/includes/Filter.php');

  if (!function_exists('canView')) { function canView($a) { return true; } }
  if (!function_exists('canEdit')) { function canEdit($a) { return false; } }
  if (!function_exists('validCardinal')) { function validCardinal($v) { return preg_replace('/\D/', '', $v); } }
  if (!function_exists('validInt')) { function validInt($v) { return preg_replace('/[^\-\d]/', '', $v); } }
  if (!function_exists('validStr')) { function validStr($v) { return is_null($v) ? '' : strip_tags($v); } }
  foreach (array('FFMPEG', 'UPLOAD', 'EMAIL', 'MESSAGE') as $opt) define("ZM_OPT_$opt", 0);
  // Save stops the filter's daemon; give it a zmdc.pl that does nothing
  define('ZM_PATH_ZMS', '/cgi-bin/nph-zms');
  define('ZM_PATH_API', '/api');
  define('ZM_PATH_BIN', $stubdir);
  file_put_contents($stubdir.'/zmdc.pl', "#!/bin/sh\n");
  chmod($stubdir.'/zmdc.pl', 0700);

  // User 3 may edit Events but not System, and owns filter 7. Filter 5 is somebody else's.
  $user = new class {
    function Id() { return 3; }
    function canEdit($area) { return $area == 'Events'; }
    function canView($area) { return true; }
    function unviewableMonitorIds() { return array(); }
    function viewableMonitorIds() { return null; }
  };
  $row = array('Query_json' => '{"terms":[]}', 'AutoExecute' => 0, 'AutoExecuteCmd' => '', 'AutoDelete' => 0, 'Background' => 0);
  $rows = array(
    5 => array('Id' => 5, 'Name' => 'Theirs', 'UserId' => 1) + $row,
    7 => array('Id' => 7, 'Name' => 'Mine', 'UserId' => 3) + $row,
  );

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  // The statement and row id of every write the action makes
  function run_action($action_name) {
    global $action, $error_message, $redirect, $user, $webroot;
    $GLOBALS['writes'] = array();
    $action = $action_name;
    $error_message = '';
    $redirect = null;
    $_REQUEST = array('object' => 'filter', 'Id' => '7', 'filter' => array(
      'Id' => '5', 'Name' => 'Taken',
      'Query' => array('sort_field' => 'Id', 'sort_asc' => '1', 'limit' => '', 'terms' => array()),
    ));
    require($webroot.'/includes/actions/filter.php');
    return array_map(function($w) {
      $verb = strtok($w[0], ' ');
      return $verb == 'UPDATE' ? 'UPDATE '.end($w[1]) : $verb;
    }, $GLOBALS['writes']);
  }

  check('Save updates the filter that was checked, not the posted Id', run_action('Save'), array('UPDATE 7'));
  check('SaveAs inserts a copy instead of overwriting the posted Id', run_action('SaveAs'), array('INSERT'));

  unlink($stubdir.'/database.php');
  unlink($stubdir.'/zmdc.pl');
  rmdir($stubdir);
  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
