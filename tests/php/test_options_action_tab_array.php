<?php
// web/includes/actions/options.php checked isset($_REQUEST['tab']) without
// is_string(), passing an array to dbQuery() and htmlspecialchars() (PHP 8 TypeError).
//
// Run as: php tests/php/test_options_action_tab_array.php

namespace ZM {
  function Warning($m) {}
  function Error($m) {}
  function Info($m) {}
  function Debug($m) {}
}

namespace {
  $queried = false;
  function canEdit($p) { return true; }
  function dbQuery($sql, $params = array()) { $GLOBALS['queried'] = true; return false; }
  function dbLastError() { return 'error'; }

  $tmp = sys_get_temp_dir().'/zm_options_tab_'.getmypid();
  @mkdir($tmp.'/includes', 0700, true);
  file_put_contents($tmp.'/includes/config_values.php', "<?php\n");
  set_include_path($tmp.PATH_SEPARATOR.get_include_path());

  $action = 'options';
  $error_message = '';
  $_REQUEST = array(
    'action' => 'options',
    'tab' => array('system'),
  );

  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
  include $root.'/web/includes/actions/options.php';
  exec('rm -rf '.escapeshellarg($tmp));

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  check('array tab does not query DB or throw TypeError', $queried, false);
  check('error_message stays clean', $error_message, '');

  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
