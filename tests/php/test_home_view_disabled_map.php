<?php
// With geolocation off the map view is not available, so getHomeView() must not
// send users there.
//
// Run as: php tests/php/test_home_view_disabled_map.php [root]

namespace ZM {
  function Warning($m) {}
}

namespace {
  define('ZM_OPT_USE_GEOLOCATION', 0);
  define('ZM_WEB_HOMEVIEW', 'map');
  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
  $src = file_get_contents($root.'/web/includes/functions.php');
  function detaintPath($p) { return $p; }
  foreach (array('homeViewDisabled', 'getHomeView') as $name) {
    if (preg_match('/^function '.$name.'\(.*?^\}/ms', $src, $m)) {
      // The function finds the skin's views relative to its own file.
      eval(str_replace('dirname(__FILE__, 2)', var_export($root.'/web', true), $m[0]));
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

  $skin = 'classic';
  $user = null;
  check('the system home view map falls back to the console', getHomeView(), 'console');
  $user = new HomeUser('map');
  check('a user home view map falls back to the console', getHomeView(), 'console');
  $user = new HomeUser('montage');
  check('another user home view is kept', getHomeView(), 'montage');
  exit($failures ? 1 : 0);
}
