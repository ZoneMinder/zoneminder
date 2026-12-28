<?php
// The API login and the zmu pass-through read the password from pass or password, in the query or
// the body, with a truthiness test, so a password of "0" was taken as none. They share
// AppController::requestPassword() now, which only a missing or empty value fails.
//
// Run: php tests/php/test_api_request_password_zero.php [repo root]

$root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';

function extract_method($file, $name) {
  $source = file_get_contents($file);
  $pos = strpos($source, "function $name(");
  if ($pos === false) return null;
  $lineStart = strrpos(substr($source, 0, $pos), "\n");
  $start = ($lineStart === false) ? 0 : $lineStart + 1;
  $depth = 0;
  for ($i = strpos($source, '{', $pos); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  return substr($source, $start, $i - $start + 1);
}

$method = extract_method($root.'/web/api/app/Controller/AppController.php', 'requestPassword');
$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}
check('AppController has requestPassword()', $method !== null, true);
if ($method === null) { echo "\n$failures failed\n"; exit(1); }

class StubRequest {
  public $q = array();
  public $d = array();
  function query($k) { return isset($this->q[$k]) ? $this->q[$k] : null; }
  function data($k) { return isset($this->d[$k]) ? $this->d[$k] : null; }
}
eval('class Harness { public $request; function __construct() { $this->request = new StubRequest(); } '.$method.' function get() { return $this->requestPassword(); } }');

function password($q, $d) {
  $h = new Harness();
  $h->request->q = $q;
  $h->request->d = $d;
  return $h->get();
}

check('query pass=0', password(array('pass' => '0'), array()), '0');
check('body pass=0', password(array(), array('pass' => '0')), '0');
check('query password=0', password(array('password' => '0'), array()), '0');
check('body password=0', password(array(), array('password' => '0')), '0');
check('an empty pass falls through to password', password(array('pass' => ''), array('password' => '0')), '0');
check('an ordinary password', password(array('pass' => 'secret'), array()), 'secret');
check('an empty password is none', password(array('pass' => ''), array()), null);
check('no password is none', password(array(), array()), null);
check('an array is none', password(array(), array('pass' => array('a'))), null);

foreach (array('HostController', 'MonitorsController') as $c) {
  $src = file_get_contents($root.'/web/api/app/Controller/'.$c.'.php');
  check("$c reads the password through requestPassword()", strpos($src, '$this->requestPassword()') !== false, true);
}

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
