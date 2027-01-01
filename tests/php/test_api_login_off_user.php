<?php
// With ZM_OPT_USE_AUTH off, AppController::beforeFilter() did not include auth.php and left
// the global $user empty. The actions that ask canEdit(), canView() or Monitor->canEdit()
// then refused everybody, and the alarm action called zmuCredentials(), which auth.php
// defines: a client without a login could not edit a monitor (401) or trigger an alarm (500).
//
// CakePHP can't be loaded here, so beforeFilter() and the top-level block of auth.php are
// taken from the source and run with stand-ins. $defaultUser is the one in config.php.in.
//
// Run as: php tests/php/test_api_login_off_user.php

namespace ZM {
  function Debug($m) {}
  function Info($m) {}
  function Warning($m) {}
  function Error($m) {}
}

namespace {
  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  define('ZM_OPT_USE_API', 1);
  define('ZM_OPT_USE_AUTH', 0);
  define('ZM_OPT_USE_LEGACY_API_AUTH', 1);

  class UnauthorizedException extends Exception {}
  class Configure { static function read($k) { return null; } static function write($k, $v) {} }
  function __($s) { return $s; }
  class ApiRequest {
    public $params = array('controller' => 'monitors', 'action' => 'edit');
    public function query($k) { return null; }
    public function data($k) { return null; }
    public function is($type) { return true; }
  }

  $web = __DIR__.'/../../web';
  $auth = file_get_contents($web.'/includes/auth.php');
  $start = strpos($auth, "\nif (ZM_OPT_USE_AUTH) {\n");
  $config = file_get_contents($web.'/includes/config.php.in');
  $app = file_get_contents($web.'/api/app/Controller/AppController.php');
  if ($start === false
      or !preg_match('/^\$GLOBALS\[\'defaultUser\'\] = array\(.*?^\);$/ms', $config, $default)
      or !preg_match('/^  public function beforeFilter\(\) \{.*?^  \}/ms', $app, $filter)
      or !preg_match('/^function canEdit\(.*?^\}$/ms', $auth, $can_edit)
      or !preg_match('/^function zmuCredentials\(.*?^\}$/ms', $auth, $zmu)) {
    echo "FAIL - could not find the code to test\n";
    exit(1);
  }
  eval($default[0]);

  // The parts of auth.php that count here: two of its functions, and what it does when included.
  $auth_part = tempnam(sys_get_temp_dir(), 'zmauth');
  file_put_contents($auth_part, "<?php\n".$can_edit[0]."\n".$zmu[0].substr($auth, $start));
  $method = preg_replace('#__DIR__ ?\.\'/\.\./\.\./\.\./includes/auth\.php\'#', '$GLOBALS["auth_part"]', $filter[0]);
  $method = preg_replace('#require_once __DIR__ ?\.\'/\.\./\.\./\.\./includes/session\.php\';#', '', $method);
  eval('#[AllowDynamicProperties]
  class BeforeFilterHarness {
    public $request; public $params;
    public function __construct() { $this->request = new ApiRequest(); $this->params = (object)$this->request->params; }
    protected function requireOwnRequest() {}
    '.$method.' }');

  $GLOBALS['user'] = null;
  $h = new BeforeFilterHarness();
  $h->beforeFilter();
  unlink($auth_part);

  check('login off: $user is the default user', isset($GLOBALS['user']['Username']) ? $GLOBALS['user']['Username'] : null, 'admin');
  check('login off: canEdit() lets the request through', function_exists('canEdit') && canEdit('Monitors'), true);
  check('login off: zmuCredentials() exists and adds nothing', function_exists('zmuCredentials') ? zmuCredentials() : null, '');

  exit($failures ? 1 : 0);
}
