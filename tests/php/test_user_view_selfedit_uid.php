<?php
// A user who may only edit their own profile gets the user page for that one and no other. '3.0' and
// '3e0' equal 3, but the page loads the id with everything but the digits removed, 30. Without a uid
// there is no undefined index notice.
//
// Run: php tests/php/test_user_view_selfedit_uid.php [root]
define('ZM_USER_SELF_EDIT', 1);
$system = false;
function canEdit($a) { return $GLOBALS['system']; }
class StubUser { function Id() { return 3; } }
set_error_handler(function($no, $str) { throw new ErrorException($str); });
$src = file_get_contents(($argv[1] ?? __DIR__.'/../..').'/web/skins/classic/views/user.php');
if (!preg_match('/^\$selfEdit = .*?^\}/ms', $src, $m)) { echo "FAIL - check not found\n"; exit(1); }

$failures = 0;
function check($name, $request, $user, $want) {
  global $failures, $m;
  $_REQUEST = $request;
  $view = 'user';
  try { eval($m[0]); }
  catch (ErrorException $e) { $view = $e->getMessage(); }
  if ($view === $want) { echo "ok - $name\n"; return; }
  $failures++;
  echo "FAIL - $name (view is $view)\n";
}
$me = new StubUser();
check('no uid', array(), $me, 'error');
check('own uid', array('uid'=>'3'), $me, 'user');
foreach (array('30', '3.0', '3e0', '', '0') as $uid) check("uid '$uid'", array('uid'=>$uid), $me, 'error');
check('a list of uids', array('uid'=>array('3')), $me, 'error');
$system = true;
check('an administrator, any uid', array('uid'=>'30'), $me, 'user');
check('an administrator, a new user', array(), $me, 'user');
exit($failures ? 1 : 0);
