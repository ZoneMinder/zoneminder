<?php
// The auth hash cached in a session logs that session in on its next request. A
// request can carry one user's session cookie and another user's credentials (a
// cookie planted by an attacker, with the victim's API login), and the victim's hash
// was then stored in the attacker's session, which became the victim's. A session may
// only keep, hand out and count its own user's hash. refs GHSA-2pgc-q5p3-2j6m
//
// The functions are taken from auth.php into a file of their own, as auth.php needs a
// database.
//
// Run as: php tests/php/test_session_auth_hash_owner.php

namespace ZM { function Debug($s) {} function Info($s) {} function Warning($s) {} }

namespace {
$src = file_get_contents(__DIR__.'/../../web/includes/auth.php');
$part = "<?php\n";
foreach (array('sessionIsFor', 'authHashTtl', 'authHashKey', 'calculateAuthHash', 'generateAuthHash', 'userFromSession') as $f) {
  if (preg_match('/^function '.$f.'\(.*?^}$/ms', $src, $m)) $part .= $m[0]."\n";
}
$file = tempnam(sys_get_temp_dir(), 'zm_auth_');
file_put_contents($file, $part);

define('ZM_OPT_USE_AUTH', true);
define('ZM_AUTH_RELAY', 'hashed');
define('ZM_AUTH_HASH_LOGINS', true);
define('ZM_AUTH_HASH_IPS', false);
define('ZM_AUTH_HASH_TTL', 2);
if (preg_match('/^define\(.ZM_AUTH_HASH_FORMAT.*$/m', $src, $m)) eval($m[0]);
define('ZM_AUTH_HASH_SECRET', 'a-secret-of-this-test-0123456789abcdef');
define('ZM_CASE_INSENSITIVE_USERNAMES', false);

// Both a row (release-1.36) and an object.
class TestUser extends ArrayObject {
  public function Id() { return $this['Id']; }
  public function Username() { return $this['Username']; }
  public function Password() { return $this['Password']; }
}
$low = new TestUser(array('Id' => 2, 'Username' => 'low', 'Password' => 'lowhash'));
$admin = new TestUser(array('Id' => 1, 'Username' => 'admin', 'Password' => 'adminhash'));
function authHashSessionAddrs() { return array(''); }
function hashOf($account) { global $user; $was = $user; $user = $account; $h = calculateAuthHash(''); $user = $was; return $h; }
// As the real one: whoever the hash belongs to, whatever the session says.
function getAuthUser($auth) {
  foreach (array($GLOBALS['low'], $GLOBALS['admin']) as $u) if ($auth === hashOf($u)) return $u;
  return null;
}
include $file;
unlink($file);

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n (got ".var_export($got, true).")\n"; }
}
function session($account, $age) {
  $_SESSION = array('remoteAddr' => '', 'username' => $account['Username'],
    'AuthHash' => hashOf($account), 'AuthHashGeneratedAt' => time() - $age);
}

foreach (array('fresh' => 10, 'old' => 5000) as $label => $age) {
  foreach (array('cached' => false, 'forced' => true) as $how => $force) {
    session($low, $age);
    $user = $admin;
    check("$label session of low, request of admin, $how: admin gets their own hash", generateAuthHash(false, $force), hashOf($admin));
    check("$label session of low, request of admin, $how: the session keeps low's", $_SESSION['AuthHash'], hashOf($low));
  }
}
$_SESSION = array('remoteAddr' => '');
$user = $admin;
check('a session of nobody: the hash is returned', generateAuthHash(false, true), hashOf($admin));
check('a session of nobody: it is not stored', isset($_SESSION['AuthHash']), false);

$_SESSION = array('remoteAddr' => '', 'username' => 'low');
$user = $low;
check("low's own session: the hash is returned", generateAuthHash(false), hashOf($low));
check("low's own session: it is stored", $_SESSION['AuthHash'], hashOf($low));
$from = userFromSession();
check("low's own session logs low in", $from ? $from['Username'] : null, 'low');

$_SESSION['AuthHash'] = hashOf($admin);
check("a session of low holding admin's hash logs nobody in", userFromSession(), null);

// A new version can make the hash another way, or with another secret. A session kept
// through the upgrade then hands out a hash that zms refuses, until it is old enough to
// be made again.
$_SESSION = array('remoteAddr' => '', 'username' => 'low', 'AuthHash' => 'from-the-old-version',
  'AuthHashGeneratedAt' => time() - 10);
$user = $low;
check('a hash from an earlier version is not handed out', generateAuthHash(false), hashOf($low));
check('and it is replaced in the session', $_SESSION['AuthHash'], hashOf($low));
$_SESSION['AuthHash'] = 'kept';
check('one from this version is', generateAuthHash(false), 'kept');

exit($failures ? 1 : 0);
}
