<?php
// A name that a unique key already holds used to reach MySQL: UserPreferenceController::edit() saved a
// Name the same user already had, ai_dataset.php inserted a Name another dataset had and ai_class.php
// inserted a ClassName another class of the dataset had. Each answered a raw duplicate key error (or a
// 500 for the Cake save) instead of a message. They now check the unique key first and refuse the save.
//
// The UserPreference model is loaded against a stub AppModel. The AI action files are run against
// stubbed database helpers that answer the way the real tables would.
//
// Run: php tests/php/test_duplicate_name_messages.php [zm-root]
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$tests = 0;
$failures = 0;
function check($label, $got, $want) {
  global $tests, $failures;
  $tests++;
  if ($got === $want) {
    echo "  ok   - $label\n";
  } else {
    $failures++;
    echo "  FAIL - $label (got ".var_export($got, true).', want '.var_export($want, true).")\n";
  }
}

echo "UserPreference model\n";
class App { public static function uses($class, $package) {} }
class AppModel {
  public $alias = 'UserPreference';
  public $primaryKey = 'Id';
  public $id = null;
  public $data = array();
  public $rows = array();
  // Answers find('count') and find('first') for the conditions the rule builds, including "Id !=".
  public function find($type, $options = array()) {
    $matches = array();
    foreach ($this->rows as $row) {
      $ok = true;
      foreach (($options['conditions'] ?? array()) as $key => $want) {
        $field = substr($key, strlen($this->alias) + 1);
        $negate = false;
        if (substr($field, -3) === ' !=') {
          $field = substr($field, 0, -3);
          $negate = true;
        }
        $got = array_key_exists($field, $row) ? $row[$field] : null;
        $equal = ($got == $want);
        if ($negate ? $equal : !$equal) { $ok = false; break; }
      }
      if ($ok) $matches[] = $row;
    }
    if ($type === 'count') return count($matches);
    return $matches ? array($this->alias => $matches[0]) : false;
  }
}
require_once $root.'/web/api/app/Model/UserPreference.php';

// Whether every rule on $field accepts $data, run the way Cake runs them.
function accepts($model, $field, $data) {
  $model->data = array($model->alias => $data);
  foreach (($model->validate[$field] ?? array()) as $set) {
    if (!array_key_exists($field, $data)) continue;
    $rule = (array)$set['rule'];
    $method = array_shift($rule);
    if (method_exists($model, $method)) $ok = $model->$method(array($field => $data[$field]), ...$rule);
    else return null;
    if ($ok !== true) return false;
  }
  return true;
}

$pref = new UserPreference();
$pref->rows = array(
  array('Id' => 5, 'UserId' => 1, 'Name' => 'montage', 'Value' => 'a'),
  array('Id' => 6, 'UserId' => 1, 'Name' => 'other', 'Value' => 'b'),
  array('Id' => 7, 'UserId' => 2, 'Name' => 'montage', 'Value' => 'c'),
);
check('a new name for the user is accepted', accepts($pref, 'Name', array('UserId' => 1, 'Name' => 'layout')), true);
check('a name the same user already has is refused', accepts($pref, 'Name', array('UserId' => 1, 'Name' => 'montage')), false);
check('the same name for another user is accepted', accepts($pref, 'Name', array('UserId' => 3, 'Name' => 'montage')), true);
check('an edit keeps its own name', accepts($pref, 'Name', array('Id' => 5, 'UserId' => 1, 'Name' => 'montage')), true);
check('an edit to a name the same user has is refused', accepts($pref, 'Name', array('Id' => 6, 'UserId' => 1, 'Name' => 'montage')), false);
check('a refused edit given as strings is refused', accepts($pref, 'Name', array('Id' => '6', 'UserId' => '1', 'Name' => 'montage')), false);
check('an edit without UserId takes the owner from the stored row',
  accepts($pref, 'Name', array('Id' => 6, 'Name' => 'montage')), false);
check('an edit without UserId keeps its own name',
  accepts($pref, 'Name', array('Id' => 5, 'Name' => 'montage')), true);
check('a list Name is left to AppModel', accepts($pref, 'Name', array('UserId' => 1, 'Name' => array('montage'))), true);
check('the rule carries a message',
  $pref->validate['Name']['uniquePerUser']['message'] ?? null, 'Name already used by the same user');

echo "\nAI action files\n";
eval('namespace ZM {
  function Warning($m) {} function Error($m) {} function Info($m) {} function Debug($m) {}
  function AuditAction($action, $type, $id, $details) {}
}');
function canEdit($area) { return true; }
function dbInsertId() { return 7; }
function validCardinal($v) { return is_scalar($v) ? (int)$v : 0; }
function daemonCheck() { return false; }
function translate($key) { return $GLOBALS['lang'][$key] ?? $key; }
function validHtmlStr($s) { return htmlspecialchars($s); }
function dbLastError() { return ''; }
function getFormChanges($old, $new, &$types) {
  $changes = array();
  foreach ($new as $key => $value) {
    if (is_scalar($value)) $changes[] = "`$key` = '".$value."'";
  }
  return $changes;
}
function dbQuery($sql, $params = array()) {
  $GLOBALS['queries'][] = $sql;
  return true;
}
// Answers from in-memory copies of the two tables the same way the real queries do.
function dbFetchOne($sql, $col = NULL, $params = array()) {
  if ($col == 'NextIndex') {
    $next = 0;
    foreach ($GLOBALS['classes'] as $row) {
      if ($row['DatasetId'] == $params[0] and $row['ClassIndex'] >= $next) $next = $row['ClassIndex'] + 1;
    }
    return $next;
  }
  if (strpos($sql, 'FROM AI_Datasets') !== false) {
    foreach ($GLOBALS['datasets'] as $row) {
      if ($col == 'Taken' and $row['Name'] === $params[0] and $row['Id'] != $params[1]) return $row['Name'];
      if ($col === NULL and $row['Id'] == $params[0]) return $row;
    }
    return false;
  }
  if (strpos($sql, 'FROM AI_Object_Classes') !== false) {
    foreach ($GLOBALS['classes'] as $row) {
      if ($col == 'ClassName' and $row['DatasetId'] == $params[0]
          and $row['ClassIndex'] == $params[1] and $row['Id'] != $params[2]) return $row['ClassName'];
      if ($col == 'Taken' and $row['DatasetId'] == $params[0]
          and $row['ClassName'] === $params[1] and $row['Id'] != $params[2]) return $row['ClassName'];
      if ($col === NULL and $row['Id'] == $params[0]) return $row;
    }
    return false;
  }
  return false;
}

$GLOBALS['lang'] = array(
  'DatasetNameInUse' => 'A dataset named %1$s already exists',
  'ClassNameInUse'   => '%1$s is already in that dataset',
  'ClassIndexInUse'  => 'Index %1$s is already used by %2$s in this dataset',
);
$GLOBALS['datasets'] = array(
  array('Id' => 1, 'Name' => 'COCO'),
  array('Id' => 2, 'Name' => 'LISA'),
);
$GLOBALS['classes'] = array(
  array('Id' => 1, 'DatasetId' => 1, 'ClassName' => 'person', 'ClassIndex' => 0),
  array('Id' => 2, 'DatasetId' => 1, 'ClassName' => 'car', 'ClassIndex' => 1),
  array('Id' => 3, 'DatasetId' => 2, 'ClassName' => 'cat', 'ClassIndex' => 0),
);

// Runs an action file; returns its effects on the globals the actions set and the writes it ran.
function run_action($file, $action, $request) {
  global $root;
  $src = file_get_contents($root.'/web/includes/actions/'.$file);
  $src = preg_replace('/^<\?php/', '', $src);
  $src = preg_replace('/\?>\s*$/', '', $src);
  $src = preg_replace('/^require_once\(.*$/m', '', $src);
  $problems = array();
  set_error_handler(function ($no, $str) use (&$problems) { $problems[] = $str; return true; });
  $_REQUEST = $request;
  $GLOBALS['queries'] = array();
  $fn = function ($action) use ($src) {
    global $error_message, $redirect, $refreshParent, $view;
    $error_message = ''; $redirect = null; $refreshParent = null; $view = null;
    try { eval($src); } catch (\Throwable $e) { return get_class($e).': '.$e->getMessage(); }
    return null;
  };
  $ex = $fn($action);
  restore_error_handler();
  $state = array(
    'error_message' => $GLOBALS['error_message'],
    'redirect' => $GLOBALS['redirect'],
    'refreshParent' => $GLOBALS['refreshParent'],
    'view' => $GLOBALS['view'],
    'tab' => $_REQUEST['tab'] ?? null,
    'queries' => $GLOBALS['queries'],
    'problems' => $problems,
  );
  if ($ex) $state['problems'][] = $ex;
  return $state;
}

echo "ai_dataset.php\n";
$s = run_action('ai_dataset.php', 'save', array('newDataset' => array('Name' => 'COCO', 'NumClasses' => '1')));
check('an existing dataset name is refused with a message', strpos($s['error_message'], 'already exists') !== false, true);
check('the raw database error is not shown', strpos($s['error_message'], 'Duplicate entry') === false, true);
check('the refused insert runs no write', count($s['queries']), 0);
check('the refused insert does not redirect', $s['redirect'], null);
check('the refused insert does not refresh', $s['refreshParent'], null);
check('the refused insert renders the options page', $s['view'], 'options');
check('the refused insert shows the datasets tab', $s['tab'], 'ai_datasets');
check('the refused insert raises no warnings', $s['problems'], array());

$s = run_action('ai_dataset.php', 'save', array('id' => '1', 'newDataset' => array('Name' => 'LISA', 'NumClasses' => '1')));
check('renaming to another dataset name is refused with a message', strpos($s['error_message'], 'already exists') !== false, true);
check('the refused rename runs no write', count($s['queries']), 0);
check('the refused rename does not redirect', $s['redirect'], null);

$s = run_action('ai_dataset.php', 'save', array('id' => '1', 'newDataset' => array('Name' => 'COCO', 'NumClasses' => '1')));
check('saving a dataset with its own name is accepted', $s['error_message'], '');
check('saving a dataset with its own name runs one UPDATE', count($s['queries']) === 1 && strpos($s['queries'][0], 'UPDATE') === 0, true);
check('saving a dataset with its own name redirects', $s['redirect'], '?view=options&tab=ai_datasets');

$s = run_action('ai_dataset.php', 'save', array('newDataset' => array('Name' => 'LISA2', 'NumClasses' => '1')));
check('a new dataset name is accepted', $s['error_message'], '');
check('a new dataset name runs one INSERT', count($s['queries']) === 1 && strpos($s['queries'][0], 'INSERT') === 0, true);

echo "ai_class.php\n";
$s = run_action('ai_class.php', 'save', array('newClass' => array('DatasetId' => '1', 'ClassName' => 'person', 'ClassIndex' => '2')));
check('an existing class name in the dataset is refused with a message', strpos($s['error_message'], 'already in that dataset') !== false, true);
check('the raw database error is not shown', strpos($s['error_message'], 'Duplicate entry') === false, true);
check('the refused class insert runs no write', count($s['queries']), 0);
check('the refused class insert does not redirect', $s['redirect'], null);
check('the refused class insert does not refresh', $s['refreshParent'], null);
check('the refused class insert renders the options page', $s['view'], 'options');
check('the refused class insert shows the classes tab', $s['tab'], 'ai_classes');
check('the refused class insert raises no warnings', $s['problems'], array());

$s = run_action('ai_class.php', 'save', array('newClass' => array('DatasetId' => '2', 'ClassName' => 'person', 'ClassIndex' => '1')));
check('the same class name in another dataset is accepted', $s['error_message'], '');
check('the same class name in another dataset runs one INSERT', count($s['queries']) === 1 && strpos($s['queries'][0], 'INSERT') === 0, true);

$s = run_action('ai_class.php', 'save', array('id' => '1', 'newClass' => array('DatasetId' => '1', 'ClassName' => 'person', 'ClassIndex' => '0')));
check('a class keeps its own name and index', $s['error_message'], '');
check('a class keeping its own name runs one UPDATE', count($s['queries']) === 1 && strpos($s['queries'][0], 'UPDATE') === 0, true);

$s = run_action('ai_class.php', 'save', array('id' => '1', 'newClass' => array('DatasetId' => '1', 'ClassName' => 'car', 'ClassIndex' => '0')));
check('renaming to another class name in the dataset is refused', strpos($s['error_message'], 'already in that dataset') !== false, true);
check('the refused class rename runs no write', count($s['queries']), 0);

$s = run_action('ai_class.php', 'save', array('id' => '1', 'newClass' => array('DatasetId' => '1', 'ClassName' => 'person', 'ClassIndex' => '1')));
check('a taken index is still refused', strpos($s['error_message'], 'already used by') !== false, true);
check('the refused index runs no write', count($s['queries']), 0);

echo "\n$tests tests, $failures failures\n";
exit($failures ? 1 : 0);
