<?php
// Saving a run state named after a zmpkg command (start, stop, ...) puts a
// message in $error_message, then took the normal redirect back to the console.
// index.php sends the Location header before any view renders, so the message
// was logged and thrown away. The action must stop before setting the success
// redirect and render a page that shows the message instead.
//
// Run as: php tests/php/test_state_reserved_name_error_shown.php [state.php]

namespace ZM {
  function Warning($m) {}
  function Error($m) {}
  function AuditAction() {}
}

namespace {
  $failures = 0;
  $passes = 0;

  function check($name, $got, $want) {
    global $failures, $passes;
    if ($got === $want) {
      $passes++;
      echo "  ok $name\n";
    } else {
      $failures++;
      echo "  FAIL $name\n";
      echo '    got:  '.var_export($got, true)."\n";
      echo '    want: '.var_export($want, true)."\n";
    }
  }

  $actionFile = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web/includes/actions/state.php';
  $queries = array();
  function validHtmlStr($s) { return htmlspecialchars($s); }
  function canEdit($p) { return true; }
  function getHomeView() { return 'console'; }
  function packageControl($c) {}
  function dbFetchAll($sql) { return array(); }
  function dbQuery($sql, $params = null) {
    global $queries;
    $queries[] = array($sql, $params);
    return true;
  }

  $action = 'save';
  $_REQUEST = array('newState' => 'start');
  $error_message = '';
  $info_message = '';
  $redirect = null;
  $view = null;

  include $actionFile;

  echo "a reserved run state name is refused with a visible message\n";
  check('the message names the reserved state', $error_message,
    'A run state cannot be named start<br/>');
  check('the state is not saved', count($queries), 0);
  check('no redirect throws the message away', $redirect, null);
  check('a page is rendered so the message can be shown', $view, 'console');

  foreach (array('', '   ') as $blank) {
    $queries = array();
    $_REQUEST = array('newState' => $blank, 'runState' => $blank);
    $error_message = '';
    $redirect = null;
    $view = null;

    include $actionFile;

    echo "a blank run state name is refused with a visible message\n";
    check('the message asks for a name', $error_message, 'A run state needs a name<br/>');
    check('the blank state is not saved', count($queries), 0);
    check('no redirect throws the message away', $redirect, null);
    check('a page is rendered so the message can be shown', $view, 'console');
  }

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
