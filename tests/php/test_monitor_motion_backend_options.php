<?php
// The Analysis tab of views/monitor.php chooses what motion detection runs on. Vulkan is
// offered when this build has it. A monitor already set to Vulkan keeps the choice listed on a
// build without it: otherwise the form would show CPU, and saving any other setting would
// change this one as well.
//
// Run as: php tests/php/test_monitor_motion_backend_options.php [repo root]

$root = $argv[1] ?? dirname(__DIR__, 2);
$monitor_src = file_get_contents($root.'/web/skins/classic/views/monitor.php');
$class_src = file_get_contents($root.'/web/includes/Monitor.php');

$failures = 0;
function check($name, $ok) {
  global $failures;
  if ($ok) {
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name\n";
  }
}

if (!preg_match('/public static (function getMotionDetectionBackendOptions\(.*?^  })/ms', $class_src, $m)) {
  echo "FAIL - could not find getMotionDetectionBackendOptions in Monitor.php\n";
  exit(1);
}
function translate($s) { return $s; }
eval($m[1]);

check('a build without Vulkan offers the CPU only',
  array_keys(getMotionDetectionBackendOptions('CPU')) === array('CPU'));
check('a saved Vulkan stays listed on a build without it',
  array_keys(getMotionDetectionBackendOptions('Vulkan')) === array('CPU', 'Vulkan'));
define('ZM_HAVE_VULKAN', '1');
check('a build with Vulkan offers both',
  array_keys(getMotionDetectionBackendOptions('CPU')) === array('CPU', 'Vulkan'));

check('new monitors default to the CPU',
  preg_match("/'MotionDetectionBackend'\s*=>\s*'CPU',/", $class_src) === 1);
$analysis = strpos($monitor_src, "case 'analysis' :");
$select = strpos($monitor_src, "htmlSelect('newMonitor[MotionDetectionBackend]'");
check('the select is on the Analysis tab',
  $analysis !== false and $select !== false and $select > $analysis
  and strpos(substr($monitor_src, $analysis, $select - $analysis), "\n    case '") === false);
check('zm.conf says whether the build has Vulkan',
  strpos(file_get_contents($root.'/zm.conf.in'), 'ZM_HAVE_VULKAN=@HAVE_VULKAN@') !== false);
exit($failures ? 1 : 0);
