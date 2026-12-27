<?php
// web/index.php must refuse every ajax request (request=...) that has no logged-in user,
// whatever view it names. skins/classic/skin.php runs before the check and turns an empty
// view into 'login', one of the two views that render without a user. A request with no
// view, such as ?request=modal&modal=filterdebug, so reached web/ajax/ anonymously.
// refs GHSA-2rw9-x4r7-qp54, GHSA-vvw3-j4p4-4rgx
//
// The test takes the empty-view rewrite from skin.php and the login check from index.php,
// and runs them in the order index.php runs them.
//
// Run as: php tests/php/test_ajax_requires_login.php [repo-root]

$root = isset($argv[1]) ? rtrim($argv[1], '/') : realpath(__DIR__.'/../..');
$index = file_get_contents($root.'/web/index.php');
$skin = file_get_contents($root.'/web/skins/classic/skin.php');
if ($index === false or $skin === false) {
  fwrite(STDERR, "cannot read web/index.php or web/skins/classic/skin.php under $root\n");
  exit(1);
}

$failures = 0;
function check($name, $ok, $detail = '') {
  global $failures;
  if ($ok) {
    echo "ok - $name\n";
  } else {
    echo "FAIL - $name".($detail === '' ? '' : " ($detail)")."\n";
    $failures++;
  }
}

// The login check: from "if ( ZM_OPT_USE_AUTH and" up to the privacy branch that follows it.
$start = strpos($index, 'if ( ZM_OPT_USE_AUTH and');
$end = $start === false ? false : strpos($index, '} else if ( ZM_SHOW_PRIVACY', $start);
if ($start === false or $end === false) {
  fwrite(STDERR, "could not find the login check in web/index.php\n");
  exit(1);
}
$gate = substr($index, $start, $end - $start).'}';

// The rewrite of an empty view.
if (!preg_match('/if \( empty\(\$view\) \) \{.*?\n\}/s', $skin, $m)) {
  fwrite(STDERR, "could not find the empty view rewrite in skin.php\n");
  exit(1);
}
$rewrite = $m[0];

check('skin.php is included before the login check',
  strpos($index, "getSkinIncludes('skin.php')") < $start);

// Run the check without leaving the process: exit becomes an exception, and the
// constants and functions it uses become test doubles.
class GateExit extends Exception {}
$gate = str_replace('exit;', 'throw new GateExit();', $gate);
$gate = str_replace('ZM_OPT_USE_AUTH', '$GLOBALS[\'use_auth\']', $gate);
$gate = preg_replace('/\bheader\(/', 'test_header(', $gate);
$gate = preg_replace('/\bsession_write_close\(/', 'test_session_close(', $gate);
$gate = preg_replace('/\bzm_session_start\(/', 'test_session_start(', $gate);

define('ZM_BASE_URL', 'http://zm.test');
function test_header($h) { $GLOBALS['headers'][] = $h; }
function test_session_start() {}
function test_session_close() {}

// Returns 'refused' (401), 'login' (sent to the login page) or 'served'.
function run($view, $request, $user, $use_auth = true) {
  global $gate, $rewrite;
  $GLOBALS['use_auth'] = $use_auth;
  $GLOBALS['headers'] = array();
  $_SESSION = array();
  $_SERVER['QUERY_STRING'] = 'request='.$request;
  $_SERVER['PHP_SELF'] = '/zm/index.php';
  $redirect = false;
  if ($user === null) unset($user); // index.php tests isset($user)
  eval($rewrite);
  try {
    eval($gate);
  } catch (GateExit $e) {
    return in_array('HTTP/1.1 401 Unauthorized', $GLOBALS['headers'], true) ? 'refused' : 'exit';
  }
  if ($redirect and strpos($redirect, 'view=login') !== false) return 'login';
  return 'served';
}

$admin = array('Id' => 1, 'Username' => 'admin');

// The request of the advisory: no view at all.
check('no user, no view, request=modal is refused', run('', 'modal', null) === 'refused',
  run('', 'modal', null));
check('no user, no view, request=status is refused', run('', 'status', null) === 'refused');
foreach (array('login', 'none', 'console', 'filter') as $v) {
  check("no user, view=$v, request=modal is refused", run($v, 'modal', null) === 'refused',
    run($v, 'modal', null));
}

// Pages without a user keep working: the login page renders, others go to it.
check('no user, no view, no request shows the login page', run('', '', null) === 'served');
check('no user, view=login, no request shows the login page', run('login', '', null) === 'served');
check('no user, view=console, no request goes to the login page',
  run('console', '', null) === 'login');

// A logged-in user is not affected.
check('logged in, no view, request=modal is served', run('', 'modal', $admin) === 'served');
check('logged in, view=console, request=modal is served',
  run('console', 'modal', $admin) === 'served');

// A user that is not an array (a failed token check left something else) counts as none.
check('a non-array user, no view, request=modal is refused',
  run('', 'modal', 'admin') === 'refused');

// With authentication turned off there is nothing to check.
check('auth off, no view, request=modal is served', run('', 'modal', null, false) === 'served');

if ($failures) {
  echo "$failures failed\n";
  exit(1);
}
echo "all passed\n";
