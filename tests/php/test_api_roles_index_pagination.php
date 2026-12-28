<?php
// GET /api/roles.json is paged, 20 roles to a page, but answered only the roles of the first page
// and nothing that said there were more, so a client could not tell that roles were missing. The
// users and logs lists answer the paging data next to the list; roles now does as well.
//
// RolesController can't be loaded without CakePHP, so index() is taken from the source and run
// against stubs.
//   php tests/php/test_api_roles_index_pagination.php

$passes = 0;
$failures = 0;
function check($name, $got, $want) {
  global $passes, $failures;
  if ($got === $want) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

if (!class_exists('UnauthorizedException')) { class UnauthorizedException extends Exception {} }
if (!function_exists('__')) { function __($s) { return $s; } }

class FakePaginator {
  public $roles = array();
  function paginate($model) { return $this->roles; }
}
class FakeRequest {
  public $params = array();
}

$source = file_get_contents(__DIR__.'/../../web/api/app/Controller/RolesController.php');
$start = strpos($source, 'public function index(');
$depth = 0;
for ($i = strpos($source, '{', $start); $i < strlen($source); $i++) {
  if ($source[$i] == '{') $depth++;
  else if ($source[$i] == '}' && --$depth == 0) break;
}
eval('class RolesHarness {
  public $Role, $Paginator, $request, $vars = array();
  function set($v) { $this->vars = array_merge($this->vars, $v); }
  function requireScalarSort() {}
  '.substr($source, $start, $i - $start + 1).' }');

$paging = array('page' => 2, 'current' => 5, 'count' => 25, 'pageCount' => 2, 'limit' => 20);
$h = new RolesHarness();
$h->Role = new stdClass();
$h->Paginator = new FakePaginator();
$h->Paginator->roles = array(array('Role' => array('Id' => 21)), array('Role' => array('Id' => 22)));
$h->request = new FakeRequest();
$h->request->params = array('paging' => array('Role' => $paging));
$user = null;
$h->index();

check('the roles of the page are answered', $h->vars['roles'], $h->Paginator->roles);
check('the paging data is answered', isset($h->vars['pagination']) ? $h->vars['pagination'] : null, $paging);
check('the roles and the paging data are serialized', isset($h->vars['_serialize']) ? $h->vars['_serialize'] : null, array('roles', 'pagination'));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
?>
