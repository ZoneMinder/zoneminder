<?php
// Files in a skin's views directory whose names start with _ are parts of a view:
// the Options view checks the System permission and then includes
// _options_users.php and the others, which make no check of their own. index.php
// must not serve one as ?view=_options_users. refs GHSA-j5gp-7mvm-vwfg
//
// Runs the real web/index.php in a folder with stand-in includes and a small
// skin, once per request in its own process.
//
// Run as: php tests/php/test_view_partials_not_served.php

namespace ZM {
  class User { public function __call($n, $a) { return 'tester'; } }
  function Debug($s) {}
  function Warning($s) {}
  function Error($s) {}
  function redactForLog($r) { return $r; }
}

namespace {
if (isset($argv[1])) {
  // The child: one request for the view named in argv[1].
  chdir($argv[2]);
  set_include_path($argv[2]);
  define('ZM_DIR_EXPORTS', '/nonexistent');
  define('ZM_OPT_USE_AUTH', true);
  define('ZM_SHOW_PRIVACY', false);
  define('ZM_ENABLE_CSRF_MAGIC', false);
  $_SERVER += array('REQUEST_URI' => '/zm/index.php', 'QUERY_STRING' => '');
  $_SERVER['REQUEST_METHOD'] = 'GET';
  $_REQUEST = $_GET = array('view' => $argv[1]);
  $_SESSION = array();
  function zm_session_start() {}
  function zm_setcookie($n, $v, $o = array()) {}
  function CORSHeaders() {}
  function zm_authenticate_request() { $GLOBALS['user'] = new ZM\User(); }
  function CSPHeaders($view, $nonce) {}
  function csrf_check() {}
  function zm_random_bytes($n) { return random_bytes($n); }
  function getHomeView() { return 'console'; }
  function enabledSkins() { return array('classic'); }
  function defaultSkin() { return 'classic'; }
  function canEdit($a) { return false; }
  function check_timezone() {}
  function detaintPath($path) { return str_replace('../', '', $path); }
  function getSkinIncludes($file, $includeBase = false, $asOverride = false) {
    return file_exists("skins/classic/$file") ? array("skins/classic/$file") : array();
  }
  include __DIR__.'/../../web/index.php';
  exit(0);
}

$dir = sys_get_temp_dir().'/zm_view_partials_'.getmypid();
foreach (array('includes', 'skins/classic/css/base', 'skins/classic/views/sub') as $d) mkdir("$dir/$d", 0700, true);
preg_match_all('/require_once\(?\s*[\'"](includes\/[\w\/-]+\.php)/', file_get_contents(__DIR__.'/../../web/index.php'), $m);
foreach ($m[1] as $inc) {
  if (!is_dir(dirname("$dir/$inc"))) mkdir(dirname("$dir/$inc"), 0700, true);
  file_put_contents("$dir/$inc", "<?php\n");
}
file_put_contents("$dir/includes/auth.php", "<?php\n\$user = new ZM\\User();\n");
$views = 'skins/classic/views';
file_put_contents("$dir/$views/plain.php", 'PLAIN VIEW');
file_put_contents("$dir/$views/with_part.php", 'WHOLE <?php include("_part.php"); ?>');
file_put_contents("$dir/$views/_part.php", 'PART');
file_put_contents("$dir/$views/sub/_part.php", 'PART');
file_put_contents("$dir/$views/error.php", 'ERROR VIEW');

function request($view) {
  global $dir;
  $cmd = escapeshellarg(PHP_BINARY).' -d display_errors=1 '.escapeshellarg(__FILE__).' '.escapeshellarg($view).' '.escapeshellarg($dir);
  return trim((string)shell_exec($cmd.' 2>/dev/null'));
}

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n (got ".substr(var_export($got, true), 0, 200).")\n"; }
}
check('an ordinary view is served', request('plain'), 'PLAIN VIEW');
check('a view still includes its parts', request('with_part'), 'WHOLE PART');
check('a part is not served by name', request('_part'), 'ERROR VIEW');
check('a part in a subfolder is not served', request('sub/_part'), 'ERROR VIEW');
check('nor through a dot folder', request('./_part'), 'ERROR VIEW');
check('nor with a doubled slash', request('sub//_part'), 'ERROR VIEW');

system('rm -rf '.escapeshellarg($dir));
exit($failures ? 1 : 0);
}
