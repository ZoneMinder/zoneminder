<?php
// An auth hash is good for ZM_AUTH_HASH_TTL hours. Hour, day and month went into
// it as plain numbers with nothing between them, so 1 January 11:xx, 11 January
// 01:xx and 1 November 01:xx all gave 1110126, and an expired hash was accepted
// again at those hours.
//
// auth.php can't be included without a database, so the functions are lifted out
// of it into a namespace with its own clock and users.
//
// Run: php tests/php/test_auth_hash_hours.php [root]

namespace AuthHashHoursTest\ZM {
  class User {
    public $row;
    public function __construct($row) { $this->row = $row; }
    public function Username() { return $this->row['Username']; }
    public function Password() { return $this->row['Password']; }
  }
  function Debug($s) {}
  function Info($s) {}
  function Warning($s) {}
  function Error($s) {}
  function logFingerprint($v) { return 'fp:test'; }
}

namespace AuthHashHoursTest {
  const ZM_OPT_USE_AUTH = true;
  const ZM_AUTH_RELAY = 'hashed';
  const ZM_AUTH_HASH_IPS = false;
  const ZM_AUTH_HASH_TTL = 2;
  const ZM_AUTH_HASH_SECRET = 'test-secret';
  const ZM_CASE_INSENSITIVE_USERNAMES = false;

  $GLOBALS['now'] = 0;
  $GLOBALS['fallback'] = false;
  function time() { return $GLOBALS['now']; }
  function localtime($t = null) { return \localtime($t === null ? time() : $t); }
  function authHashSecretIsSet() { return true; }
  function authHashSessionAddrs() { return array(''); }
  function getRemoteAddr() { return ''; }
  function requestString($key) { return isset($_REQUEST[$key]) ? $_REQUEST[$key] : null; }
  // With fallback set, only the second query, for the other users, finds the user.
  function dbFetchAll($sql, $col = null, $values = array()) {
    return ($GLOBALS['fallback'] and strpos($sql, '!=') === false) ? array() : array($GLOBALS['alice']);
  }
}

namespace {
  date_default_timezone_set('UTC');
  $root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../..';
  $src = file_get_contents($root.'/web/includes/auth.php');
  $lifted = '';
  foreach (array('authHashKey', 'authHashTtl', 'getAuthUser', 'calculateAuthHash') as $f) {
    if (preg_match('/^function '.$f.'\(.*?^}/ms', $src, $m)) $lifted .= $m[0]."\n";
  }
  $tmp = tempnam(sys_get_temp_dir(), 'zmauthhours');
  file_put_contents($tmp, "<?php\nnamespace AuthHashHoursTest;\n".$lifted);
  include $tmp;
  unlink($tmp);

  $failures = 0;
  function check($name, $ok) {
    global $failures;
    if (!$ok) $failures++;
    echo ($ok ? 'ok   ' : 'FAIL ').$name."\n";
  }

  $alice = array('Id' => 2, 'Username' => 'alice', 'Password' => 'pwhash');
  // calculateAuthHash() takes the user as an array in 1.36 and as an object later on.
  $user = (strpos($src, "ZM_AUTH_HASH_SECRET.\$user['Username'].\$user['Password'].\$remoteAddr.\$local_time") !== false
    or strpos($src, "authHashKey(\$user['Username'], \$user['Password'], \$remoteAddr, time())") !== false)
    ? $alice : new AuthHashHoursTest\ZM\User($alice);

  $GLOBALS['now'] = gmmktime(11, 30, 0, 1, 1, 2026);
  $hash = AuthHashHoursTest\calculateAuthHash('');

  foreach (array(false, true) as $fallback) {
    $GLOBALS['fallback'] = $fallback;
    $_REQUEST = array('user' => $fallback ? 'bob' : 'alice');
    $_SESSION = array('username' => $_REQUEST['user']);
    $as = $fallback ? 'another user in the session: ' : '';
    foreach (array(
      array('the hour it was made', gmmktime(11, 59, 0, 1, 1, 2026), true),
      array('the next hour', gmmktime(12, 30, 0, 1, 1, 2026), true),
      array('past the TTL', gmmktime(13, 0, 0, 1, 1, 2026), false),
      array('11 January 01:30', gmmktime(1, 30, 0, 1, 11, 2026), false),
      array('11 January 02:30', gmmktime(2, 30, 0, 1, 11, 2026), false),
      array('1 November 01:30', gmmktime(1, 30, 0, 11, 1, 2026), false),
      array('a year later', gmmktime(11, 30, 0, 1, 1, 2027), false),
    ) as $case) {
      $GLOBALS['now'] = $case[1];
      check($as.$case[0].' is '.($case[2] ? 'accepted' : 'refused'), (AuthHashHoursTest\getAuthUser($hash) !== null) === $case[2]);
    }
  }

  // tests/zm_user_auth_hash.cpp checks zms and zmu for the same text.
  $key = 'AuthHashHoursTest\authHashKey';
  if (function_exists($key)) {
    check('the text is the one zms hashes', $key('admin', 'pwhash', '', gmmktime(11, 0, 0, 1, 1, 2026)) === "test-secret\x1fadmin\x1fpwhash\x1f\x1f2026010111");
    check('with an address too', $key('admin', 'pwhash', '10.0.0.1', gmmktime(1, 0, 0, 11, 1, 2026)) === "test-secret\x1fadmin\x1fpwhash\x1f10.0.0.1\x1f2026110101");
    $keys = array();
    for ($t = gmmktime(0, 0, 0, 1, 1, 2026); $t < gmmktime(0, 0, 0, 1, 1, 2027); $t += 3600) $keys[$key('admin', 'pwhash', '', $t)] = 1;
    check('every hour of a year has its own text', count($keys) === 365 * 24);
  } else {
    check('authHashKey() exists', false);
  }
  exit($failures ? 1 : 0);
}
