<?php
// ZM_OPT_CONTROL off has to hide the Options Control tab and refuse the tab
// when it is opened directly. The tab list was built unconditionally and the
// view only checked the Control permission, so a System user could still add,
// edit and delete PTZ controls with control support disabled.
//
// Run as: php tests/php/test_options_control_disabled.php [repo root]

define('ZM_OPT_CONTROL', false);
define('ZM_OPT_X10', false);

$root = $argv[1] ?? dirname(__DIR__, 2);

// options.php sets a Location header on the refusal path; keep this test's
// own output buffered so the CLI has not already sent headers.
ob_start();

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) {
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

if (!function_exists('mb_ucfirst')) {
  function mb_ucfirst($s, $encoding = 'UTF-8') { return ucfirst($s); }
}
function translate($s) { return $s; }
function canView($area) { return $area === 'System' || $area === 'Control'; }
function canEdit($area) { return true; }
function getNavbarIcon() { return ''; }
function validHtmlStr($v) { return $v; }
function dbFetchAll($sql) {
  return array(array('Category' => 'groups'), array('Category' => 'control'));
}
function xhtmlHeaders($file, $title) {}
function getBodyTopHTML() {}
function getNavBarHTML() { return ''; }
function xhtmlFooter() {}

$src = file_get_contents($root.'/web/skins/classic/includes/functions.php');
if (!preg_match('/^class ZM_Menu\b.*?^}\n/ms', $src, $m)) {
  echo "FAIL - ZM_Menu is not defined in functions.php\n";
  exit(1);
}
eval($m[0]);
if (!preg_match('/^function getOptionsHTML\(.*?^}\n/ms', $src, $m)) {
  echo "FAIL - getOptionsHTML is not defined in functions.php\n";
  exit(1);
}
eval($m[0]);

$zmMenu = new ZM_Menu('', array());
getOptionsHTML(false);
check('the Control tab is not added with control off', isset($zmMenu::$submenuOptionsItems['control']), false);

// The cap editor is loaded from the include path when the tab is served.
$stub = sys_get_temp_dir().'/zm_options_control_'.getmypid();
@mkdir($stub, 0700, true);
file_put_contents($stub.'/_options_controlcaps.php', "<?php \$GLOBALS['controlcaps_included'] = true;\n");
set_include_path($stub.PATH_SEPARATOR.get_include_path());

$GLOBALS['controlcaps_included'] = false;
$view = 'options';
$redirect = null;
$_REQUEST = array('tab' => 'control');
ob_start();
include $root.'/web/skins/classic/views/options.php';
ob_end_clean();
check('the Control tab editor is not included with control off', $GLOBALS['controlcaps_included'], false);
check('opening the Control tab directly goes to the error view', $redirect, '?view=error');

@unlink($stub.'/_options_controlcaps.php');
@rmdir($stub);
echo "\n".($failures ? "FAILURES: $failures\n" : "All passed\n");
ob_end_flush();
exit($failures ? 1 : 0);
