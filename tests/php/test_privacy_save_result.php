<?php
// Answering the privacy prompt ran two UPDATE Config statements and ignored
// both results, then redirected to the home view as if the choice had been
// saved. On a failed write the stored settings did not match the choice and a
// failed decline could clear the prompt while telemetry stayed on.
//
// The real web/includes/actions/privacy.php is included with dbQuery() stubbed
// so either statement can be made to fail.
//
// Run as: php tests/php/test_privacy_save_result.php [originals-dir]
// The optional directory may hold a copy of privacy.php as it was before the
// fix, so the same test can be shown failing against the original.

namespace ZM {
  class Rec {
    public static $failing = array();
    public static $errors = array();
  }
  function Warning($m) {}
  function Error($m) { Rec::$errors[] = $m; }
}

namespace {
  $root = __DIR__.'/../..';
  $orig = isset($argv[1]) ? rtrim($argv[1], '/') : null;
  $action_file = ($orig and file_exists($orig.'/privacy.php')) ?
    $orig.'/privacy.php' : $root.'/web/includes/actions/privacy.php';

  $failures = 0;
  $passes = 0;
  function check($label, $got, $want) {
    global $failures, $passes;
    if ($got === $want) {
      $passes++;
      echo "ok - $label\n";
    } else {
      $failures++;
      echo "FAIL - $label (got ".var_export($got, true).', want '.var_export($want, true).")\n";
    }
  }

  function canEdit($area) { return true; }
  function validHtmlStr($s) { return htmlspecialchars((string)$s); }
  function getHomeView() { return 'console'; }
  function dbLastError() { return 'db down'; }
  function dbQuery($sql, $params = null) {
    $GLOBALS['queries'][] = $sql;
    $n = count($GLOBALS['queries']);
    if (in_array($n, ZM\Rec::$failing, true)) return null;
    return true;
  }

  // Runs the action file the way index.php does, at global scope, with fresh
  // request and result state. Returns what it left behind.
  function runPrivacy($option, $failing) {
    global $root, $action_file, $error_message, $redirect, $action;
    ZM\Rec::$failing = $failing;
    ZM\Rec::$errors = array();
    $GLOBALS['queries'] = array();
    $error_message = '';
    $redirect = null;
    $action = 'privacy';
    $_POST = array('option' => $option);
    $_REQUEST = $_POST;
    include $action_file;
    return array($error_message, $redirect, $GLOBALS['queries'], ZM\Rec::$errors);
  }

  echo "accept\n";
  list($error, $redirect, $queries, $errors) = runPrivacy('1', array());
  check('accept saves telemetry on', $queries[0] ?? null,
    "UPDATE Config SET Value = '1' WHERE Name = 'ZM_TELEMETRY_DATA'");
  check('accept clears the prompt last', $queries[1] ?? null,
    "UPDATE Config SET Value = '0' WHERE Name = 'ZM_SHOW_PRIVACY'");
  check('accept redirects home', $redirect, '?view=console');
  check('accept reports no error', $error, '');

  echo "\naccept when telemetry cannot be saved\n";
  list($error, $redirect, $queries, $errors) = runPrivacy('1', array(1));
  check('failed accept reports the error', strpos($error, 'db down') !== false, true);
  check('failed accept logs the error', count($errors) > 0, true);
  check('failed accept does not redirect', $redirect, null);
  check('failed accept leaves the prompt flag untouched', count($queries), 1);

  echo "\ndecline\n";
  list($error, $redirect, $queries, $errors) = runPrivacy('0', array());
  check('decline turns telemetry off first', $queries[0] ?? null,
    "UPDATE Config SET Value = '0' WHERE Name = 'ZM_TELEMETRY_DATA'");
  check('decline clears the prompt last', $queries[1] ?? null,
    "UPDATE Config SET Value = '0' WHERE Name = 'ZM_SHOW_PRIVACY'");
  check('decline redirects home', $redirect, '?view=console');
  check('decline reports no error', $error, '');

  echo "\ndecline when telemetry cannot be saved\n";
  list($error, $redirect, $queries, $errors) = runPrivacy('0', array(1));
  check('failed decline reports the error', strpos($error, 'db down') !== false, true);
  check('failed decline does not redirect', $redirect, null);
  check('failed decline does not clear the prompt',
    strpos(implode("\n", $queries), 'ZM_SHOW_PRIVACY') === false, true);

  echo "\ndecline when the prompt flag cannot be cleared\n";
  list($error, $redirect, $queries, $errors) = runPrivacy('0', array(2));
  check('failed prompt clear reports the error', strpos($error, 'db down') !== false, true);
  check('failed prompt clear does not redirect', $redirect, null);

  echo "\nother option\n";
  list($error, $redirect, $queries, $errors) = runPrivacy('2', array());
  check('other option sets the prompt flag', $queries[0] ?? null,
    "UPDATE Config SET Value = '1' WHERE Name = 'ZM_SHOW_PRIVACY'");
  check('other option does not redirect', $redirect, null);
  check('other option reports no error', $error, '');

  list($error, $redirect, $queries) = runPrivacy('2', array(1));
  check('failed prompt set reports the error', strpos($error, 'db down') !== false, true);

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
