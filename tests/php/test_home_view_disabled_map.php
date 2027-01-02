<?php
// With geolocation off the map view is not available, so getHomeView() must not
// send users there. A home view that modern inherits from classic is kept.
//
// Run as: php tests/php/test_home_view_disabled_map.php [root]

namespace ZM {
  function Warning($m) {}
}

namespace {
  define('ZM_OPT_USE_GEOLOCATION', 0);
  define('ZM_WEB_HOMEVIEW', $argv[2] ?? 'map');
  $root = realpath(isset($argv[1]) ? $argv[1] : __DIR__.'/../..');
  $src = file_get_contents($root.'/web/includes/functions.php');
  function detaintPath($p) { return $p; }
  foreach (array('getSkinFile', 'homeViewDisabled', 'getHomeView') as $name) {
    if (preg_match('/^function '.$name.'\(.*?^\}/ms', $src, $m)) {
      eval($m[0]);
    }
  }

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) { echo "ok - $name\n"; }
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }
  class HomeUser {
    function __construct(private $view) {}
    function HomeView() { return $this->view; }
    function Username() { return 'u'; }
  }

  chdir($root.'/web');
  $user = null;
  if (isset($argv[2])) { # started below, as the constant can't change
    $skinBase = array('classic', 'modern');
    check('a system home view the skin inherits is kept', getHomeView(), $argv[2]);
    exit($failures ? 1 : 0);
  }
  $skinBase = array('classic');
  check('the system home view map falls back to the console', getHomeView(), 'console');
  $user = new HomeUser('map');
  check('a user home view map falls back to the console', getHomeView(), 'console');
  $user = new HomeUser('montage');
  check('another user home view is kept', getHomeView(), 'montage');
  $skinBase = array('classic', 'modern');
  check('a home view the skin inherits is kept', getHomeView(), 'montage');
  $user = new HomeUser('nosuchview');
  check('a view no skin has falls back', getHomeView(), 'console');
  passthru(implode(' ', array_map('escapeshellarg', array(PHP_BINARY, __FILE__, $root, 'montage'))), $status);
  if ($status) $failures++;
  exit($failures ? 1 : 0);
}
