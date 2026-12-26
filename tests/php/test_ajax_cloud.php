<?php
// web/ajax/cloud.php: the ZoneMinder+ status shown on Options > ZoneMinder+. It runs
// each request in a child process against a fake cloud served by php -S, which
// logs what it receives, so the tests also show what is and isn't sent.
//
// Run as: php tests/php/test_ajax_cloud.php [web root]

namespace ZM {
  function Debug($s) {}
  function Warning($s) {}
  function Error($s) {}
}

namespace {
  // Child: answer one request and print the outcome.
  if (isset($argv[2])) {
    class AjaxError extends Exception {}
    class AjaxDone extends Exception { public $data; }
    function ajaxError($m, $c = 0, $r = '') { throw new AjaxError($m); }
    function ajaxResponse($d = array()) { $e = new AjaxDone(); $e->data = $d; throw $e; }
    function canEdit($r) { return $GLOBALS['setup']['canEdit']; }
    function validHtmlStr($v) { return htmlspecialchars($v); }
    function translate($s) { return $s; }

    $setup = json_decode($argv[2], true);
    if ($setup['url'] !== null) define('ZM_CLOUD_URL', $setup['url']);
    if ($setup['key'] !== null) define('ZM_CLOUD_API_KEY', $setup['key']);
    define('ZM_VERSION', '1.39.99');
    $_REQUEST = $setup['request'];
    try { include $argv[1].'/ajax/cloud.php'; echo "RESULT fell-through\n"; }
    catch (AjaxError $e) { echo 'RESULT error:'.$e->getMessage()."\n"; }
    catch (AjaxDone $e) { echo "RESULT ok\n"; echo 'DATA '.json_encode($e->data)."\n"; }
    exit(0);
  }

  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web';

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  function freePort() {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($s, false);
    fclose($s);
    return intval(substr($name, strrpos($name, ':') + 1));
  }

  function key_for($name) { return 'zmp_'.str_pad($name, 32, 'A'); }

  // The fake cloud: how it answers depends on the key it is sent.
  $work = sys_get_temp_dir().'/zm_cloud_test_'.getmypid();
  mkdir($work);
  $log = $work.'/requests.log';
  $answers = [
    key_for('good') => [200, json_encode(['success' => true,
      'account' => ['name' => 'Pat Doe', 'email' => 'pat@example.com'],
      'key' => ['name' => 'home', 'prefix' => 'zmp_goodAAAA'],
      'subscription' => ['plan' => 'ZoneMinder+', 'status' => 'active', 'expires_on' => null, 'current' => true,
        'features' => ['annotations', 'training', 7]]])],
    key_for('nosub') => [200, json_encode(['success' => true, 'account' => ['name' => 'Pat', 'email' => 'p@e.com'], 'subscription' => null])],
    key_for('lapsed') => [200, json_encode(['success' => true, 'account' => ['name' => 'Pat', 'email' => 'p@e.com'],
      'subscription' => ['plan' => 'ZoneMinder+', 'status' => 'active', 'current' => false, 'features' => 'training']])],
    key_for('revoked') => [401, json_encode(['success' => false, 'error' => 'invalid_api_key', 'message' => 'The API key is not valid or has been revoked'])],
    key_for('broken') => [500, '<html>Internal Server Error</html>'],
    key_for('notjson') => [200, 'hello'],
    key_for('odd') => [200, json_encode(['success' => true, 'account' => 'pat', 'subscription' => []])],
    key_for('redirect') => [302, '', 'Location: /stolen'],
  ];
  file_put_contents($work.'/answers.json', json_encode($answers));
  file_put_contents($work.'/router.php', '<?php
    $auth = $_SERVER["HTTP_AUTHORIZATION"] ?? "";
    file_put_contents('.var_export($log, true).', $_SERVER["REQUEST_URI"]." ".$auth."\n", FILE_APPEND);
    $answers = json_decode(file_get_contents('.var_export($work.'/answers.json', true).'), true);
    $key = preg_match("/^Bearer (.*)$/", $auth, $m) ? $m[1] : "";
    $a = $answers[$key] ?? [401, "{}"];
    http_response_code($a[0]);
    if (isset($a[2])) header($a[2]);
    header("Content-Type: text/javascript");
    echo $a[1];
  ');

  $port = freePort();
  $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, $work.'/router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
  for ($i = 0; $i < 50; $i++) {
    $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    if ($c) { fclose($c); break; }
    usleep(100000);
  }
  $base = 'http://127.0.0.1:'.$port;

  function req($root, $setup) {
    $setup += ['url' => $GLOBALS['base'], 'key' => null, 'canEdit' => true, 'request' => ['action' => 'status']];
    $out = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($root).' '
      .escapeshellarg(json_encode($setup)).' 2>&1');
    $result = preg_match('/^RESULT (.*)$/m', (string)$out, $m) ? $m[1] : 'no result: '.$out;
    $data = preg_match('/^DATA (.*)$/m', (string)$out, $m) ? json_decode($m[1], true) : null;
    return [$result, $data];
  }
  function requests() {
    $log = $GLOBALS['log'];
    $lines = file_exists($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];
    @unlink($log);
    return $lines;
  }

  // Permissions and actions
  list($r) = req($root, ['key' => key_for('good'), 'canEdit' => false]);
  check('without System edit the status is refused', $r, 'error:Insufficient permissions');
  check('a refused status sends nothing', requests(), []);
  list($r) = req($root, ['key' => key_for('good'), 'request' => ['action' => 'nonesuch']]);
  check('an unknown action is an error', $r, 'error:Unknown action nonesuch');
  list($r) = req($root, ['key' => key_for('good'), 'request' => ['action' => ['status']]]);
  check('an action that is a list is an unknown action', strpos($r, 'error:Unknown action') === 0, true);

  // Checked before asking the cloud
  list($r, $d) = req($root, ['key' => '']);
  check('no key is not_configured', $d['state'], 'not_configured');
  list($r, $d) = req($root, ['key' => null]);
  check('an undefined key is not_configured', $d['state'], 'not_configured');
  foreach (['ftp://127.0.0.1/', 'file:///etc/passwd', 'cloud.zoneminder.com', '', 'https://',
    'https://cloud.zoneminder.com@127.0.0.1/', 'https://user:pass@cloud.zoneminder.com',
    'https://cloud.zoneminder.com/?next=1', 'https://cloud.zoneminder.com/#x'] as $url) {
    list($r, $d) = req($root, ['url' => $url, 'key' => key_for('good')]);
    check("base address '$url' is invalid_url", $d['state'], 'invalid_url');
  }
  list($r, $d) = req($root, ['key' => 'zmp_short']);
  check('a short key is malformed_key', $d['state'], 'malformed_key');
  list($r, $d) = req($root, ['key' => "zmp_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA\r\nX-Evil: 1"]);
  check('a key with a header after it is malformed_key', $d['state'], 'malformed_key');
  check('nothing is sent for an unusable address or key', requests(), []);

  // What the cloud answers
  list($r, $d) = req($root, ['key' => key_for('good')]);
  check('a good key answers ok', $r, 'ok');
  check('a good key is connected', $d['state'], 'connected');
  check('connected with a subscription says so', $d['message'], 'CloudConnected');
  check('gives the account name', $d['account']['name'], 'Pat Doe');
  check('gives the account email', $d['account']['email'], 'pat@example.com');
  check('gives the plan', $d['subscription']['plan'], 'ZoneMinder+');
  check('gives the features, strings only', $d['subscription']['features'], ['annotations', 'training']);
  check('a never-expiring subscription has a null expiry', $d['subscription']['expires_on'], null);
  check('the key goes to the account endpoint as a Bearer token', requests(), ['/api/v1/account.json Bearer '.key_for('good')]);

  list($r, $d) = req($root, ['url' => $base.'/', 'key' => key_for('good')]);
  check('a trailing slash on the address is not doubled', requests(), ['/api/v1/account.json Bearer '.key_for('good')]);

  list($r, $d) = req($root, ['key' => '  '.key_for('good').' ']);
  check('spaces around a pasted key are ignored', $d['state'], 'connected');
  requests();

  list($r, $d) = req($root, ['key' => key_for('nosub')]);
  check('an account without a subscription is connected', $d['state'], 'connected');
  check('and says it has no subscription', $d['message'], 'CloudConnectedNoSubscription');
  check('and its subscription is null', $d['subscription'], null);

  list($r, $d) = req($root, ['key' => key_for('lapsed')]);
  check('a subscription not in effect says no subscription', $d['message'], 'CloudConnectedNoSubscription');
  check('features that are not a list are none', $d['subscription']['features'], []);

  list($r, $d) = req($root, ['key' => key_for('revoked')]);
  check('a refused key is unauthorized', $d['state'], 'unauthorized');
  check('unauthorized passes on the cloud\'s reason', $d['message'], 'CloudKeyRefused (The API key is not valid or has been revoked)');

  list($r, $d) = req($root, ['key' => key_for('broken')]);
  check('a server error is error', $d['state'], 'error');
  check('a server error is not passed through as html', strpos($d['message'], '<html>'), false);
  list($r, $d) = req($root, ['key' => key_for('notjson')]);
  check('a body that is not JSON is error', $d['state'], 'error');
  list($r, $d) = req($root, ['key' => key_for('odd')]);
  check('an account that is not an object is error', $d['state'], 'error');
  requests();

  list($r, $d) = req($root, ['key' => key_for('redirect')]);
  check('a redirect is not followed', $d['state'], 'error');
  check('so the key is sent only to the account endpoint', requests(), ['/api/v1/account.json Bearer '.key_for('redirect')]);

  list($r, $d) = req($root, ['url' => 'http://127.0.0.1:'.freePort(), 'key' => key_for('good')]);
  check('no server listening is unreachable', $d['state'], 'unreachable');

  proc_terminate($server);
  proc_close($server);
  array_map('unlink', glob($work.'/*'));
  rmdir($work);

  echo $failures ? "$failures FAILED\n" : "All passed\n";
  exit($failures ? 1 : 0);
}
