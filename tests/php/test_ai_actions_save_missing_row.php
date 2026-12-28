<?php
/*
 * Saving an AI dataset, class or model whose row was deleted in another tab used to run an UPDATE that
 * matched nothing and answer as if it had been saved. It must report the missing row, write nothing and
 * show the error on the options tab. An existing row and a new one (no id) must save as before.
 *
 * Runs the real action files against stubbed globals.
 *
 * Run: php tests/php/test_ai_actions_save_missing_row.php [zm-root]
 */
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$tests = 0; $failures = 0;
function check($label, $cond) {
  global $tests, $failures;
  $tests++;
  if ($cond) echo "  ok   - $label\n"; else { $failures++; echo "  FAIL - $label\n"; }
}

eval('namespace ZM {
  function Warning($m) {} function Error($m) {} function Info($m) {} function Debug($m) {}
  function AuditAction($action, $type, $id, $details) {}
}');
function canEdit($area) { return true; }
function dbInsertId() { return 7; }
function getFormChanges($old, $new, &$types) { return array("Name='COCO'"); }
// The row lookup answers the way the real dbFetchOne does: false when no row has the id.
function dbFetchOne($sql, $col = NULL, $args = array()) {
  if ($col == 'NextIndex') return 7;
  if ($col == 'ClassName') return false;
  if ($col == 'Taken') return false;
  return $GLOBALS['row_exists'] ? array('Id' => 5, 'Name' => 'old', 'NumClasses' => 1,
    'ClassName' => 'old', 'ClassIndex' => 0) : false;
}
function validCardinal($v) { return is_scalar($v) ? (int)$v : 0; }
function daemonCheck() { return false; }
function dbQuery($sql, $args = array()) { $GLOBALS['queries'][] = $sql; return true; }
function dbLastError() { return ''; }
function translate($k) { return $k; }
function validHtmlStr($s) { return htmlspecialchars($s); }

function run_action($file, $request, $row_exists) {
  global $root;
  $src = file_get_contents($root.'/web/includes/actions/'.$file);
  $src = preg_replace('/^<\?php/', '', $src);
  $src = preg_replace('/\?>\s*$/', '', $src);
  $src = preg_replace('/^require_once\(.*$/m', '', $src);
  $problems = array();
  set_error_handler(function ($no, $str) use (&$problems) { $problems[] = $str; return true; });
  $_REQUEST = $request;
  $GLOBALS['row_exists'] = $row_exists;
  $GLOBALS['queries'] = array();
  $fn = function ($action) use ($src) {
    global $error_message, $redirect, $refreshParent, $view;
    $error_message = ''; $redirect = null; $refreshParent = null; $view = null;
    try { eval($src); } catch (\Throwable $e) { return get_class($e).': '.$e->getMessage(); }
    return null;
  };
  $ex = $fn('save');
  restore_error_handler();
  if ($ex) $problems[] = $ex;
  return array(
    'error_message' => $GLOBALS['error_message'],
    'redirect' => $GLOBALS['redirect'],
    'refreshParent' => $GLOBALS['refreshParent'],
    'view' => $GLOBALS['view'],
    'tab' => $_REQUEST['tab'] ?? null,
    'queries' => $GLOBALS['queries'],
    'problems' => $problems,
  );
}

$cases = array(
  array('ai_dataset.php', 'newDataset', 'ai_datasets', array('NumClasses' => '1')),
  array('ai_class.php',   'newClass',   'ai_classes',   array('DatasetId' => '1', 'ClassName' => 'person', 'ClassIndex' => '0')),
  array('ai_model.php',   'newModel',   'ai_models',    array()),
);

foreach ($cases as $case) {
  list($file, $key, $tab, $required) = $case;
  $redirect_to = '?view=options&tab='.$tab;
  echo "$file\n";

  echo "  id of a row that no longer exists:\n";
  $s = run_action($file, array('id' => '5', $key => $required + array('Name' => 'COCO')), false);
  check('reports that the row was not found', strpos($s['error_message'], 'not found') !== false);
  check('runs no write', count($s['queries']) == 0);
  check('does not redirect', $s['redirect'] === null);
  check('does not refresh the parent', $s['refreshParent'] !== true);
  check('renders the options page', $s['view'] === 'options');
  check('on the '.$tab.' tab', $s['tab'] === $tab);
  check('raises no warnings', count($s['problems']) == 0);

  echo "  id of an existing row:\n";
  $s = run_action($file, array('id' => '5', $key => array('Name' => 'COCO')), true);
  check('no error message', $s['error_message'] === '');
  check('runs one UPDATE', count($s['queries']) == 1 && strpos($s['queries'][0], 'UPDATE') === 0);
  check('redirects to '.$redirect_to, $s['redirect'] === $redirect_to);
  check('refreshes the parent', $s['refreshParent'] === true);

  echo "  no id, empty id or id 0 add a new row:\n";
  foreach (array('absent' => array(), 'empty' => array('id' => ''), 'zero' => array('id' => '0')) as $name => $extra) {
    $s = run_action($file, $extra + array($key => $required + array('Name' => 'COCO')), false);
    check("$name: no error message", $s['error_message'] === '');
    check("$name: runs one INSERT", count($s['queries']) == 1 && strpos($s['queries'][0], 'INSERT') === 0);
    check("$name: redirects to $redirect_to", $s['redirect'] === $redirect_to);
  }
}

echo "\n$tests tests, $failures failures\n";
exit($failures ? 1 : 0);
