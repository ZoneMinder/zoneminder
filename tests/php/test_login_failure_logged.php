<?php
// logLoginFailure() from web/includes/auth.php: a failed password login is
// logged once per name and password in a request, however many of the request
// login, the API's second check and the API's error page see it.
// The function is lifted from the source, as auth.php needs a database.
namespace ZM {
  $GLOBALS['warnings'] = array();
  function Warning($message) { $GLOBALS['warnings'][] = $message; }
}
namespace {
  $src = file_get_contents(__DIR__.'/../../web/includes/auth.php');
  if (!preg_match('/^function logLoginFailure\(.*?^}/ms', $src, $m)) { echo "FAIL function not found\n"; exit(1); }
  eval($m[0]);
  $pass = 0; $fail = 0;
  function check($what, $got, $want) {
    global $pass, $fail;
    if ($got === $want) { $pass++; } else { $fail++; echo "FAIL $what: got ".var_export($got, true)."\n"; }
  }
  logLoginFailure('admin', 'guess', 'Invalid username or password');
  check('a failure is logged, with its text', $GLOBALS['warnings'], array('Invalid username or password'));
  logLoginFailure('admin', 'guess', 'Invalid username or password');
  check('the same pair is not logged again', count($GLOBALS['warnings']), 1);
  logLoginFailure('admin', 'guess2', 'Invalid username or password');
  check('another password is', count($GLOBALS['warnings']), 2);
  logLoginFailure('admin2', 'guess', 'Invalid username or password');
  check('another name is', count($GLOBALS['warnings']), 3);
  logLoginFailure('adming', 'uess', 'Invalid username or password');
  check('name and password are not run together', count($GLOBALS['warnings']), 4);
  echo "$pass passed, $fail failed\n";
  exit($fail ? 1 : 0);
}
