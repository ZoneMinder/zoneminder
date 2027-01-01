<?php
// web/includes/actions/monitors.php passed $_REQUEST['newMonitor'] directly to
// array_filter() and $_REQUEST['mids'] directly to foreach without checking
// isset()/is_array(), causing a PHP 8 TypeError or warning.
//
// Run as: php tests/php/test_monitors_action_request_types.php

namespace ZM {
  function Warning($m) {}
  function Error($m) {}
}

namespace {
  function canEdit($p, $id = null) { return true; }

  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
  $cases = array(
    array('newMonitor omitted', array('action' => 'save', 'mids' => array(1))),
    array('newMonitor string', array('action' => 'save', 'newMonitor' => 'foo', 'mids' => array(1))),
    array('mids omitted', array('action' => 'save', 'newMonitor' => array('Enabled' => '1'))),
    array('mids string', array('action' => 'save', 'newMonitor' => array('Enabled' => '1'), 'mids' => '1')),
  );

  $failures = 0;
  foreach ($cases as [$label, $req]) {
    $action = 'save';
    $error_message = '';
    $_REQUEST = $req;
    include $root.'/web/includes/actions/monitors.php';
    echo "ok - $label returned cleanly without TypeError\n";
  }

  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
