<?php
// release-1.36: the API must not answer an action a controller does not define.
// AppController mapped index/add/edit/view/keyvalue/category to generic Crud
// actions, and CrudControllerTrait ran them for any action missing from a
// controller. Those handlers apply none of the controller's permission checks,
// so a user with only View could call configs/add, controls/add, controls/edit,
// and <anything>/keyvalue or /category. Unmapped, a missing action is a 404.
//
// Runs the real CrudControllerTrait against AppController's real Crud config,
// with Cake stubbed: php tests/php/test_api_no_crud_fallback.php

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).', want '.var_export($want, true).")\n"; }
}

class MissingActionException extends Exception {}
class CakeRequest { public $action; }

// Cake's Controller::invokeAction() runs a public method named for the action,
// and throws MissingActionException when there is none.
class Controller {
  public $Crud;
  public function invokeAction(CakeRequest $request) {
    if (!method_exists($this, $request->action)) throw new MissingActionException($request->action);
    return $this->{$request->action}();
  }
}

// CrudComponent::isActionMapped() is true only for an action in the 'actions' config.
class StubCrud {
  public $actions;
  public $executed = null;
  public function __construct($actions) { $this->actions = $actions; }
  public function isActionMapped($action) { return !empty($this->actions[$action]); }
  public function execute() { $this->executed = true; return 'crud'; }
}

require $root.'/web/api/app/Plugin/Crud/Lib/CrudControllerTrait.php';

// AppController's $components, read from the source.
$src = file_get_contents($root.'/web/api/app/Controller/AppController.php');
if (!preg_match('/public \$components = (\[.*?\n  \]);/s', $src, $m)) {
  echo "FAIL - could not find AppController::\$components\n";
  exit(1);
}
$components = eval('return '.$m[1].';');
$actions = $components['Crud.Crud']['actions'];

class ControlsLike extends Controller {
  use CrudControllerTrait;
  public function index() { return 'own index'; }
}

function dispatch($action) {
  global $actions;
  $c = new ControlsLike();
  $c->Crud = new StubCrud($actions);
  // AppController's Crud component registers itself for dispatch like this.
  $c->dispatchComponents = array('Crud' => true);
  $request = new CakeRequest();
  $request->action = $action;
  try {
    return $c->invokeAction($request);
  } catch (MissingActionException $e) {
    return '404';
  }
}

check('an action the controller defines still runs', dispatch('index'), 'own index');
foreach (array('add', 'edit', 'view', 'keyvalue', 'category') as $action) {
  check("an undefined $action is a 404, not a generic Crud action", dispatch($action), '404');
}
check('no Crud actions are mapped', $actions, array());

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
