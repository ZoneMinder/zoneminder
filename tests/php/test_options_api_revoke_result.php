<?php
// The Options -> API tab's two token handlers printed the green success box
// even when the UPDATE Users SET TokenMinExpiry write failed. The old tokens
// stayed valid while the operator was told they had been revoked.
//
// Includes the real web/skins/classic/views/_options_api.php with the web
// helpers it calls stubbed, and makes a chosen dbQuery() call fail.
//
// Run as: php tests/php/test_options_api_revoke_result.php [originals-dir]
// The optional directory may hold a copy of _options_api.php as it was before
// the fix, so the same test can be shown failing against the original.

namespace ZM {
  $GLOBALS['warnings'] = array();
  $GLOBALS['errors'] = array();
  function Warning($s) { $GLOBALS['warnings'][] = $s; }
  function Error($s) { $GLOBALS['errors'][] = $s; }
  class User {
    public static function find($a = array(), $b = array()) { return array(new User()); }
    public function Id() { return 1; }
    public function Username() { return 'admin'; }
  }
}

namespace {
  define('ZM_OPT_USE_API', '1');

  $case = isset($argv[1]) ? json_decode($argv[1], true) : null;
  $isChild = is_array($case) and array_key_exists('post', $case);
  $root = $isChild && isset($argv[2]) ? rtrim($argv[2], '/') :
    (isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..');
  $view_file = file_exists($root.'/_options_api.php') ?
    $root.'/_options_api.php' : $root.'/web/skins/classic/views/_options_api.php';
  $GLOBALS['root'] = $root;

  $GLOBALS['perms'] = array();
  $GLOBALS['queries'] = array();
  $GLOBALS['failAt'] = array();
  function canView($area) { return in_array($GLOBALS['perms'][$area] ?? 'None', array('View', 'Edit'), true); }
  function canEdit($area) { return ($GLOBALS['perms'][$area] ?? 'None') === 'Edit'; }
  function dbQuery($sql, $params = array()) {
    $GLOBALS['queries'][] = $sql;
    return in_array(count($GLOBALS['queries']), $GLOBALS['failAt'], true) ? null : true;
  }
  function dbLastError() { return 'db down'; }
  function translate($s) { return $s; }
  function validHtmlStr($s) { return htmlspecialchars($s); }

  $failures = 0;
  $passes = 0;
  function check($name, $got, $want) {
    global $failures, $passes;
    if ($got === $want) {
      $passes++;
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
    }
  }

  // The view declares its handler functions, so each case runs in a child php
  // process that prints what it saw.
  if ($isChild) {
    $GLOBALS['perms'] = array('System' => 'Edit');
    $GLOBALS['failAt'] = $case['failAt'];
    $_POST = $case['post'];
    $_REQUEST = $case['post'];
    $view = 'options';
    $tab = 'API';
    ob_start();
    include $view_file;
    $html = ob_get_clean();
    echo json_encode(array(
      'queries' => $GLOBALS['queries'],
      'errors' => $GLOBALS['errors'],
      'html' => $html,
    ));
    exit(0);
  }

  function render(array $post, array $failAt = array()) {
    $arg = json_encode(array('post' => (object)$post, 'failAt' => $failAt));
    $out = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.
      escapeshellarg($arg).' '.escapeshellarg($GLOBALS['root'] ?? ''));
    $r = json_decode($out, true);
    if (!is_array($r)) {
      echo "child failed: $out\n";
      exit(1);
    }
    $GLOBALS['queries'] = $r['queries'];
    $GLOBALS['errors'] = $r['errors'];
    return $r['html'];
  }

  // Pass the view directory through to the child.
  echo "revoke all tokens\n";
  $html = render(array('revokeAllTokens' => ''));
  check('successful revoke reports success', strpos($html, 'timedSuccessBox') !== false, true);
  check('successful revoke reports no error', strpos($html, 'errorText') === false, true);
  check('successful revoke updates every user', count($GLOBALS['queries']), 1);
  check('successful revoke binds a new expiry', strpos($GLOBALS['queries'][0], 'UPDATE `Users` SET `TokenMinExpiry`=?') === 0, true);

  $html = render(array('revokeAllTokens' => ''), array(1));
  check('failed revoke does not claim success', strpos($html, 'timedSuccessBox') === false, true);
  check('failed revoke reports the error', strpos($html, 'errorText') !== false, true);
  check('failed revoke says the tokens were not revoked', strpos($html, 'AllTokensRevoked') === false, true);
  check('failed revoke logs the failure', count($GLOBALS['errors']) > 0, true);

  echo "\nrevoke selected tokens\n";
  $html = render(array('updateSelected' => '', 'tokenUids' => array('1', '2')));
  check('successful selected revoke reports success', strpos($html, 'timedSuccessBox') !== false, true);
  check('successful selected revoke updates each user', count($GLOBALS['queries']), 2);
  check('successful selected revoke reports no error', strpos($html, 'errorText') === false, true);

  $html = render(array('updateSelected' => '', 'tokenUids' => array('1', '2')), array(2));
  check('partly failed selected revoke does not claim success', strpos($html, 'timedSuccessBox') === false, true);
  check('partly failed selected revoke reports the error', strpos($html, 'errorText') !== false, true);
  check('partly failed selected revoke still tries the other user', count($GLOBALS['queries']), 2);
  check('partly failed selected revoke logs the failure', count($GLOBALS['errors']) > 0, true);

  $html = render(array('updateSelected' => '', 'tokenUids' => array('1')), array(1));
  check('failed selected revoke does not claim success', strpos($html, 'timedSuccessBox') === false, true);
  check('failed selected revoke reports the error', strpos($html, 'errorText') !== false, true);

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
