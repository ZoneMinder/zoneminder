<?php
// UsersController::edit() decided "the password is empty, leave it unchanged"
// with empty(), which is true for the string "0". An admin edit (and a self
// edit) with Password "0" therefore dropped the field and answered Saved while
// the supplied password was never stored. The web add path was fixed in
// includes/actions/user.php; this is the API edit copy of that test.
//
// UsersController can't be loaded without CakePHP, so edit() and
// selfEditData() are taken from the source and run against stubs.
// Run: php tests/php/test_api_users_edit_password_zero.php [repo-root]

$failures = 0;
$passes = 0;
function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$root = isset($argv[1]) ? rtrim($argv[1], '/') : dirname(__DIR__, 2);
$source = file_get_contents($root.'/web/api/app/Controller/UsersController.php');

function method_source($source, $name) {
  $start = strpos($source, 'function '.$name.'(');
  $open = strpos($source, '{', $start);
  $depth = 0;
  for ($i = $open; $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if (($source[$i] == '}') && (--$depth == 0)) break;
  }
  return str_replace('private function', 'public function',
    substr($source, $start, $i - $start + 1));
}

class BadRequestException extends Exception {}
class UnauthorizedException extends Exception {}
class NotFoundException extends Exception {}
class MethodNotAllowedException extends Exception {}
function __($s) { return $s; }
define('ZM_USER_SELF_EDIT', true);
define('ZM_PATH_WEB', sys_get_temp_dir().'/zm_edit_password_zero_'.getmypid());

class FakeUser {
  private $system;
  private $id;
  function __construct($system, $id) { $this->system = $system; $this->id = $id; }
  function System() { return $this->system; }
  function canEdit($section) { return $section == 'System' && $this->system == 'Edit'; }
  function Id() { return $this->id; }
}
class FakeModel {
  public $id, $primaryKey = 'Id', $alias = 'User', $saved = null, $valid = true;
  public $validationErrors = array();
  function exists($id = null) { return true; }
  function save($data, $v = true, $f = array()) { $this->saved = $data; return $this->valid; }
}
class FakeRequest {
  public $method, $data = array();
  function __construct($method, $data) { $this->method = $method; $this->data = $data; }
  function is($m) { return strtolower($m) == strtolower($this->method); }
  function allowMethod() {
    foreach (func_get_args() as $m) if ($this->is($m)) return true;
    throw new MethodNotAllowedException();
  }
}
class FakeResponse { public $code = 200; function statusCode($c = null) { if ($c) $this->code = $c; return $this->code; } }

$methods = method_source($source, 'edit')."\n".method_source($source, 'selfEditData');
eval('class UsersHarness {
  public $request, $response, $User, $vars;
  function set($v) { $this->vars = $v; }
  function pinRequestId($model, $id) {
    $alias = $model->alias;
    $key = $model->primaryKey;
    if (isset($this->request->data[$alias]) and is_array($this->request->data[$alias])) {
      unset($this->request->data[$alias][$key]);
    }
    unset($this->request->data[$key]);
    $model->id = $id;
  }
  '.$methods.'
}');

function run_edit($system, $uid, $id, $data) {
  global $user;
  $user = new FakeUser($system, $uid);
  $h = new UsersHarness();
  $h->request = new FakeRequest('POST', $data);
  $h->response = new FakeResponse();
  $h->User = new FakeModel();
  try { $h->edit($id); } catch (Exception $e) { return array(get_class($e), $h); }
  return array('ok', $h);
}

list($r, $h) = run_edit('Edit', 1, 5, array('User' => array('Name' => 'cam', 'Password' => '0')));
check('admin edit returns Saved', array($r, $h->vars['message']), array('ok', 'Saved'));
check('admin edit keeps Password "0" for the model', $h->User->saved['User']['Password'] ?? null, '0');

list($r, $h) = run_edit('Edit', 1, 5, array('User' => array('Name' => 'cam', 'Password' => '')));
check('admin edit drops an empty Password', array_key_exists('Password', $h->User->saved['User']), false);

list($r, $h) = run_edit('Edit', 1, 5, array('Password' => '0'));
check('bare admin edit keeps Password "0"', $h->User->saved['Password'] ?? null, '0');

list($r, $h) = run_edit('View', 5, 5, array('User' => array('Password' => '0', 'HomeView' => 'console')));
check('self edit returns Saved', array($r, $h->vars['message']), array('ok', 'Saved'));
check('self edit keeps Password "0" for the model', $h->User->saved['User']['Password'] ?? null, '0');
check('self edit keeps the other allowed field', $h->User->saved['User']['HomeView'], 'console');

list($r, $h) = run_edit('View', 5, 5, array('User' => array('Password' => '', 'HomeView' => 'console')));
check('self edit drops an empty Password', array_key_exists('Password', $h->User->saved['User']), false);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
