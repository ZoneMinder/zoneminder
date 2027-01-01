<?php
// web/includes/actions/filter.php called trim($_REQUEST['filter']['Name'])
// without checking is_string(), throwing a PHP 8 TypeError when Name is an array.
//
// Run as: php tests/php/test_filter_action_name_array.php

namespace ZM {
  class Filter {
    public function __construct($id = null) {}
    public function Id() { return 0; }
    public function Name() { return ''; }
    public function canEdit() { return true; }
  }
  function Error($m) {}
  function Warning($m) {}
  function AuditAction($a, $b, $c, $d = '') {}
}

namespace {
  function canView($p) { return true; }
  function canEdit($p) { return true; }
  function validCardinal($v) { return is_scalar($v) ? preg_replace('/\D/', '', (string)$v) : ''; }

  $tmp = sys_get_temp_dir().'/zm_filter_name_'.getmypid();
  @mkdir($tmp.'/includes', 0700, true);
  file_put_contents($tmp.'/includes/Filter.php', "<?php\n");
  set_include_path($tmp.PATH_SEPARATOR.get_include_path());

  $action = 'Save';
  $error_message = '';
  $_REQUEST = array(
    'object' => 'filter',
    'action' => 'Save',
    'filter' => array('Name' => array('test')),
  );

  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
  include $root.'/web/includes/actions/filter.php';
  exec('rm -rf '.escapeshellarg($tmp));

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  check('array Name becomes empty string without TypeError', $_REQUEST['filter']['Name'], '');
  check('error_message reports required filter name', str_contains($error_message, 'Filter name is required'), true);

  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
