<?php
/*
 * The AI dataset save action wrote a blank Number of Classes as NULL to a NOT NULL
 * column, and the AI class save action wrote a new class without a DatasetId, so a
 * crafted or validation-off POST got a raw database error instead of a field error.
 * Both must be refused before the query, leaving the row unchanged, and the valid
 * and edit paths must keep saving as before.
 *
 * Runs the real action files against stubbed globals.
 *
 * Run: php tests/php/test_ai_actions_required_fields.php [zm-root]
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
// Reproduces the real getFormChanges() for these scalar fields: a blank value
// becomes a NULL assignment, and an absent old value counts as a change.
function getFormChanges($old, $new, &$types) {
  $changes = array();
  if (!is_array($new)) return $changes;
  foreach ($new as $key => $value) {
    if (!isset($old[$key]) or $old[$key] != $value) {
      $changes[$key] = $value === '' ? "`$key` = NULL" : "`$key` = ".$value;
    }
  }
  return $changes;
}
function dbFetchOne($sql, $col = NULL, $args = array()) {
  if ($col == 'NextIndex') return 7;
  if ($col == 'ClassName' or $col == 'Taken') return false;
  return $GLOBALS['row_exists'] ? array(
    'Id' => 5, 'Name' => 'old', 'NumClasses' => 3, 'DatasetId' => 1, 'ClassIndex' => 0, 'ClassName' => 'car') : false;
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

function writes($state) {
  $count = 0;
  foreach ($state['queries'] as $sql) {
    if (preg_match('/^\s*(UPDATE|INSERT)/i', $sql)) $count++;
  }
  return $count;
}

function check_refusal($state, $label, $field, $tab) {
  check("$label: reports a field error", stripos($state['error_message'], $field) !== false);
  check("$label: runs no write", writes($state) == 0);
  check("$label: does not redirect", $state['redirect'] === null);
  check("$label: does not refresh the parent", $state['refreshParent'] !== true);
  check("$label: renders the options page", $state['view'] === 'options');
  check("$label: on the $tab tab", $state['tab'] === $tab);
  check("$label: raises no warnings", count($state['problems']) == 0);
}

echo "ai_dataset.php Number of Classes\n";
$s = run_action('ai_dataset.php', array('newDataset' => array('Name' => 'D', 'NumClasses' => '')), false);
check_refusal($s, 'new dataset with blank NumClasses', 'Number of Classes', 'ai_datasets');
$s = run_action('ai_dataset.php', array('newDataset' => array('Name' => 'D')), false);
check_refusal($s, 'new dataset without NumClasses', 'Number of Classes', 'ai_datasets');
$s = run_action('ai_dataset.php', array('id' => '5', 'newDataset' => array('Name' => 'D', 'NumClasses' => '')), true);
check_refusal($s, 'edit with blank NumClasses', 'Number of Classes', 'ai_datasets');

$s = run_action('ai_dataset.php', array('newDataset' => array('Name' => 'D', 'NumClasses' => '5')), false);
check('new dataset with NumClasses 5 saves', $s['error_message'] === '' && writes($s) == 1);
check('and redirects', $s['redirect'] === '?view=options&tab=ai_datasets' && $s['refreshParent'] === true);
$s = run_action('ai_dataset.php', array('id' => '5', 'newDataset' => array('Name' => 'D', 'NumClasses' => '5')), true);
check('edit with NumClasses 5 saves', $s['error_message'] === '' && writes($s) == 1);
check('and redirects', $s['redirect'] === '?view=options&tab=ai_datasets');

echo "ai_class.php DatasetId\n";
$s = run_action('ai_class.php', array('newClass' => array('ClassName' => 'person')), false);
check_refusal($s, 'new class without DatasetId', 'Dataset', 'ai_classes');
$s = run_action('ai_class.php', array('newClass' => array('ClassName' => 'person', 'DatasetId' => '')), false);
check_refusal($s, 'new class with blank DatasetId', 'Dataset', 'ai_classes');
$s = run_action('ai_class.php', array('newClass' => array('ClassName' => 'person', 'DatasetId' => '0')), false);
check_refusal($s, 'new class with DatasetId 0', 'Dataset', 'ai_classes');

$s = run_action('ai_class.php', array('newClass' => array('ClassName' => 'person', 'DatasetId' => '1')), false);
check('new class with DatasetId 1 saves', $s['error_message'] === '' && writes($s) == 1);
check('and redirects', $s['redirect'] === '?view=options&tab=ai_classes' && $s['refreshParent'] === true);
$s = run_action('ai_class.php', array('id' => '5', 'newClass' => array('ClassName' => 'person', 'ClassIndex' => '2')), true);
check('editing an existing class without DatasetId still saves', $s['error_message'] === '' && writes($s) == 1);
check('and redirects', $s['redirect'] === '?view=options&tab=ai_classes');

echo "other required fields\n";
$s = run_action('ai_dataset.php', array('newDataset' => array('Name' => '', 'NumClasses' => '5')), false);
check_refusal($s, 'new dataset with a blank Name', 'Name is required', 'ai_datasets');
$s = run_action('ai_class.php', array('newClass' => array('ClassName' => '', 'DatasetId' => '1')), false);
check_refusal($s, 'new class with a blank ClassName', 'Name is required', 'ai_classes');
$s = run_action('ai_class.php', array('id' => '5', 'newClass' => array('ClassName' => 'person', 'DatasetId' => '1', 'ClassIndex' => '')), true);
check_refusal($s, 'edit with a blank ClassIndex', 'Index is required', 'ai_classes');

echo "ai_model.php Name\n";
$s = run_action('ai_model.php', array('newModel' => array('Name' => '', 'Framework' => 'ONNX')), false);
check_refusal($s, 'new model with a blank Name', 'Name is required', 'ai_models');
$s = run_action('ai_model.php', array('newModel' => array('Framework' => 'ONNX')), false);
check_refusal($s, 'new model without a Name', 'Name is required', 'ai_models');
$s = run_action('ai_model.php', array('id' => '5', 'newModel' => array('Name' => '  ')), true);
check_refusal($s, 'edit with a blank Name', 'Name is required', 'ai_models');

$s = run_action('ai_model.php', array('newModel' => array('Name' => 'yolo', 'Framework' => 'ONNX')), false);
check('new model with a Name saves', $s['error_message'] === '' && writes($s) == 1);
check('and redirects', $s['redirect'] === '?view=options&tab=ai_models' && $s['refreshParent'] === true);
$s = run_action('ai_model.php', array('id' => '5', 'newModel' => array('Framework' => 'ONNX')), true);
check('editing an existing model without sending Name still saves', $s['error_message'] === '' && writes($s) == 1);

echo "\n$tests tests, $failures failures\n";
exit($failures ? 1 : 0);
