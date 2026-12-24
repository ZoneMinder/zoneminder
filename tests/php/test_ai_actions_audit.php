<?php
/*
 * The AI dataset/class/model actions write an audit line for each save and
 * delete that happened, as the other Options objects (servers, storage, roles,
 * users) do, and none for one that failed. The id in the line is digits only.
 *
 * Run: php tests/php/test_ai_actions_audit.php [zm-root]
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
  function AuditAction($action, $type, $id, $details) { $GLOBALS["audits"][] = "$action $type $id [$details]"; }
}');
function canEdit($area) { return true; }
function getFormChanges($old, $new, &$types) { return array('Name' => "Name='COCO'"); }
function dbFetchOne($sql, $col = NULL, $args = array()) {
  if ($col == 'NextIndex') return 0;
  if ($col == 'ClassName' or $col == 'Taken') return false;
  return array('Id' => 3, 'Name' => 'old', 'ClassName' => 'old', 'ClassIndex' => 1, 'NumClasses' => 80);
}
function validCardinal($input) { return is_scalar($input) ? preg_replace('/\D/', '', $input) : ''; }
function daemonCheck() { return false; }
function dbQuery($sql, $args = array()) { return $GLOBALS['db_ok'] ? true : null; }
function dbInsertId() { return '7'; }
function dbLastError() { return 'db error'; }
function translate($k) { return $k; }
function validHtmlStr($s) { return htmlspecialchars($s); }

// Runs an action file and returns the audit lines it wrote.
function run_action($file, $action, $request, $db_ok) {
  global $root;
  $src = file_get_contents($root.'/web/includes/actions/'.$file);
  $src = preg_replace('/^<\?php/', '', $src);
  $src = preg_replace('/\?>\s*$/', '', $src);
  $src = preg_replace('/^require_once\(.*$/m', '', $src);
  $_REQUEST = $request;
  $GLOBALS['db_ok'] = $db_ok;
  $GLOBALS['audits'] = array();
  $fn = function ($action) use ($src) {
    global $error_message, $redirect, $refreshParent, $view;
    $error_message = ''; $redirect = null; $refreshParent = null;
    try { eval($src); } catch (\Throwable $e) { $GLOBALS['audits'][] = get_class($e).': '.$e->getMessage(); }
  };
  set_error_handler(function () { return true; });
  $fn($action);
  restore_error_handler();
  return $GLOBALS['audits'];
}

$cases = array(
  array('ai_dataset.php', 'ai_dataset', 'newDataset', array('Name' => 'COCO', 'NumClasses' => 80)),
  array('ai_class.php',   'ai_class',   'newClass',   array('ClassName' => 'COCO', 'ClassIndex' => 5, 'DatasetId' => 1)),
  array('ai_model.php',   'ai_model',   'newModel',   array('Name' => 'COCO')),
);
foreach ($cases as $case) {
  list($file, $type, $field, $row) = $case;
  echo "$file\n";
  $a = run_action($file, 'delete', array('markIds' => array('1', '2')), true);
  check('delete writes one line per row', $a === array("delete $type 1 []", "delete $type 2 []"));
  $a = run_action($file, 'delete', array('markIds' => array('1')), false);
  check('a delete that failed writes none', $a === array());
  $a = run_action($file, 'delete', array('markIds' => array("4 action=delete target=user\n")), true);
  check('the id in the line is digits only', $a === array("delete $type 4 []"));
  $a = run_action($file, 'save', array($field => $row), true);
  check('create writes a line with the new id', $a === array("create $type 7 [Changed: Name]"));
  $a = run_action($file, 'save', array('id' => '3', $field => $row), true);
  check('update writes a line with the row id', $a === array("update $type 3 [Changed: Name]"));
  $a = run_action($file, 'save', array('id' => '3', $field => $row), false);
  check('a save that failed writes none', $a === array());
}
echo "\n$tests tests, $failures failures\n";
exit($failures ? 1 : 0);
