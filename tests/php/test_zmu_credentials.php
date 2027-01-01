<?php
// Tests zmuCredentials() in web/includes/auth.php: what the web UI and the API
// put on zmu's command line to authenticate it.
//
// A command line is visible to every local user (ps, /proc/<pid>/cmdline) and
// lands in debug logs. zmu used to get the user's plaintext password there with
// ZM_AUTH_RELAY=plain, and with the default hashed relay an auth hash, which
// logs in to the web UI as auth= for ZM_AUTH_HASH_TTL hours. With a usable
// ZM_AUTH_HASH_SECRET it now gets a token that lives a minute
// and that only zmu accepts: read off the command line, an access token could be
// traded for an auth hash within that minute. refs GHSA-3qq8-fq8j-rx7j
//
// Run: php tests/php/test_zmu_credentials.php
//
// auth.php can't be included without a database (see
// test_auth_no_include_side_effects.php), so the function is lifted out of the
// file and evaluated with stand-ins for what it calls.

require_once __DIR__.'/../../web/vendor/autoload.php';

$failures = 0;
$passes = 0;

function check($name, $got, $expected) {
  global $failures, $passes;
  if ($got === $expected) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "not ok - $name\n     got:      ".var_export($got, true)."\n     expected: ".var_export($expected, true)."\n";
  }
}

$auth_src = file_get_contents(__DIR__.'/../../web/includes/auth.php');
if (!preg_match('/^function zmuCredentials\(.*?^}$/ms', $auth_src, $matches)) {
  echo "not ok - zmuCredentials() not found in auth.php\n";
  exit(1);
}

define('ZM_OPT_USE_AUTH', true);
define('ZM_AUTH_RELAY', 'plain');
// php-jwt 7 refuses an HS256 key shorter than 32 bytes.
define('ZM_AUTH_HASH_SECRET', 'zmu-credentials-test-secret-32-bytes-long');

$secretIsSet = true;
function tokenIssueTime() { return time(); }
function authHashSecretIsSet() { global $secretIsSet; return $secretIsSet; }
function generateAuthHash($useRemoteAddr, $force = false) { return 'authhash'; }

class FakeUser {
  public function Username() { return 'admin'; }
}
$user = new FakeUser();
$password = 'correct horse';
$_SESSION = array('username' => 'admin', 'password' => $password);

eval($matches[0]);

$args = zmuCredentials();
check('with a secret: a token and nothing else', preg_match("/^ -T '[^']+'$/", $args), 1);
check('with a secret: not the password, though the session has it', strpos($args, $password), false);
preg_match("/^ -T '([^']+)'$/", $args, $m);
$claims = (array)\Firebase\JWT\JWT::decode($m[1], new \Firebase\JWT\Key(ZM_AUTH_HASH_SECRET, 'HS256'));
check('a zmu token for the user', array($claims['user'], $claims['type']), array('admin', 'zmu'));
check('that lives a minute', $claims['exp'] - $claims['iat'], 60);

// zmu refuses tokens without a usable secret, so then it gets what it did before.
$secretIsSet = false;
check('without a secret, plain relay: user and password from the session', zmuCredentials(),
  " -U 'admin' -P 'correct horse'");
check('without a secret, plain relay: the password the caller passes comes first', zmuCredentials('from request'),
  " -U 'admin' -P 'from request'");
$secretIsSet = true;
check('with a secret, a password the caller passes is still not used', strpos(zmuCredentials('from request'), 'from request'), false);

// The web UI and the API refuse that token, whichever types they ask for.
eval('namespace ZM; function Error($s) {} function Debug($s) {}
  class User { public function __construct($row) {} }');
define('ZM_CASE_INSENSITIVE_USERNAMES', false);
define('ZM_AUTH_HASH_SECRET_MIN_LENGTH', 32);
function dbFetchOne($sql, $col = null, $args = array()) {
  return array('Id' => 1, 'Username' => 'admin', 'Enabled' => 1, 'TokenMinExpiry' => 0);
}
preg_match('/^function validateToken\(.*?^}/ms', $auth_src, $matches);
$file = tempnam(sys_get_temp_dir(), 'zm_token_');
file_put_contents($file, "<?php\nuse \\Firebase\\JWT\\JWT;\nuse \\Firebase\\JWT\\Key;\n".$matches[0]);
include $file;
unlink($file);
foreach (array('any', 'access', 'refresh') as $type) {
  $ret = validateToken($m[1], $type);
  check("the web side asking for $type refuses the zmu token", $ret[0], false);
}
$access = \Firebase\JWT\JWT::encode(array('type' => 'access') + $claims, ZM_AUTH_HASH_SECRET, 'HS256');
$ret = validateToken($access, 'access');
check('an access token is still accepted', (bool)$ret[0], true);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
