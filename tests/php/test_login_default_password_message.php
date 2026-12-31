<?php
// The password admin is refused even when it is the right one. The login page then only
// said "Invalid username or password", so somebody who had turned authentication on with
// the default account could not tell why they were locked out. It now says what is wrong.
//
// The real login action and login view are run with stand-ins.
// Run as: php tests/php/test_login_default_password_message.php

namespace ZM { function Error($s) {} function Debug($s) {} function Info($s) {} function Warning($s) {} }

namespace {
  $web = __DIR__.'/../../web';
  $failures = 0;
  function check($name, $ok) {
    global $failures;
    if ($ok) echo "ok - $name\n"; else { $failures++; echo "FAIL - $name\n"; }
  }
  if (!preg_match("/^define\('ZM_DEFAULT_PASSWORD_REFUSED', .*$/m", file_get_contents($web.'/includes/auth.php'), $m)) {
    echo "FAIL - no ZM_DEFAULT_PASSWORD_REFUSED in auth.php\n";
    exit(1);
  }
  eval($m[0]);
  define('ZM_AUTH_TYPE', 'builtin');
  define('ZM_OPT_USE_AUTH', 1);
  define('ZM_WEB_TITLE', 'ZoneMinder');
  function zm_session_start() {}
  function xhtmlHeaders($f, $t) {}
  function xhtmlFooter() {}
  function getNavBarHTML() { return ''; }
  function translate($s) { return $s; }
  function validHtmlStr($s) { return htmlspecialchars($s); }
  function validStr($s) { return $s; }

  // $refusal is what validateUser() said, which auth.php leaves in $ret.
  function login_page($web, $refusal) {
    $_SESSION = array();
    $_REQUEST = array('username' => 'admin', 'password' => 'x');
    $_GET = array();
    $action = 'login';
    $user = null;
    $ret = array(false, $refusal);
    $cspNonce = '';
    ob_start();
    @include $web.'/includes/actions/login.php';
    include $web.'/skins/classic/views/login.php';
    return ob_get_clean();
  }

  $why = htmlspecialchars(ZM_DEFAULT_PASSWORD_REFUSED);
  $page = login_page($web, ZM_DEFAULT_PASSWORD_REFUSED);
  check('the page says that the password admin is refused', strpos($page, $why) !== false);
  check('and not that it was wrong', strpos($page, 'Invalid username or password') === false);
  check('the page still counts it as a failed login', !empty($_SESSION['loginFailed']));

  $page = login_page($web, 'Login denied for user "admin"');
  check('a wrong password gets the general message', strpos($page, 'Invalid username or password') !== false);
  check('and nothing about the password admin', strpos($page, $why) === false);

  exit($failures ? 1 : 0);
}
