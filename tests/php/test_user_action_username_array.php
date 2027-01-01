<?php
// web/includes/actions/user.php called trim($_REQUEST['user']['Username'])
// without checking is_string(), throwing a PHP 8 TypeError when Username is an array.
//
// Run as: php tests/php/test_user_action_username_array.php

namespace ZM {
  class User {
    public function __construct($id = 0) {}
    public function Id() { return 0; }
  }
  function Warning($m) {}
  function Error($m) {}
}

namespace {
  function canEdit($p) { return true; }
  function validInt($v) { return is_scalar($v) ? (int)$v : 0; }

  $tmp = sys_get_temp_dir().'/zm_user_name_'.getmypid();
  @mkdir($tmp.'/includes', 0700, true);
  file_put_contents($tmp.'/includes/User.php', "<?php\n");
  set_include_path($tmp.PATH_SEPARATOR.get_include_path());

  $action = 'Save';
  $error_message = '';
  $_REQUEST = array(
    'action' => 'Save',
    'user' => array('Username' => array('admin')),
  );

  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
  include $root.'/web/includes/actions/user.php';
  exec('rm -rf '.escapeshellarg($tmp));

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  check('error_message reports required username without TypeError',
    str_contains($error_message, 'A Username is required'), true);

  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
