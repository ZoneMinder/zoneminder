<?php
// ZM_AUTH_HASH_SECRET as shipped is public, and so is the password hash the admin
// account ships with, so anyone could make a valid auth hash for an install that
// still has both. getAuthUser() must refuse every hash while the secret is the shipped
// one or empty, as validateToken() does. refs GHSA-684w-7vr2-9h3h
//
// The functions are taken from auth.php into a file of their own, as auth.php needs a
// database. Each secret runs in its own process, as it is a constant.
//
// Run as: php tests/php/test_auth_hash_shipped_secret.php

namespace ZM {
  function Debug($s) {} function Info($s) {} function Warning($s) {}
  function Error($s) { $GLOBALS['error'] = $s; }
  function logFingerprint($s) { return ''; }
  class User extends \ArrayObject {}
}

namespace {
$shipped = '...Change me to something unique...';
if (isset($argv[1])) {
  $src = file_get_contents(__DIR__.'/../../web/includes/auth.php');
  $part = "<?php\n";
  foreach (array('requestString', 'authHashSecretIsSet', 'authHashSecretFix', 'authHashKey', 'getAuthUser') as $f) {
    if (preg_match('/^function '.$f.'\(.*?^}/ms', $src, $m)) $part .= $m[0]."\n";
  }
  if (preg_match('/^function process_configfile\(.*?^}/ms', file_get_contents(__DIR__.'/../../web/includes/config.php.in'), $m)) $part .= $m[0]."\n";
  $file = tempnam(sys_get_temp_dir(), 'zm_auth_');
  file_put_contents($file, $part);
  define('ZM_AUTH_HASH_SECRET', base64_decode($argv[1]));
  define('ZM_AUTH_HASH_SECRET_DEFAULT', $shipped);
  define('ZM_CONFIG', $argv[2].'/zm.conf');
  define('ZM_CONFIG_SUBDIR', $argv[2].'/conf.d');
  define('ZM_OPT_USE_AUTH', true);
  define('ZM_AUTH_RELAY', 'hashed');
  define('ZM_AUTH_HASH_IPS', false);
  define('ZM_AUTH_HASH_TTL', 2);
  define('ZM_CASE_INSENSITIVE_USERNAMES', false);
  $row = array('Id' => 1, 'Username' => 'admin', 'Password' => '$2b$12$shipped');
  function dbFetchAll($sql, $col = null, $args = array()) { return array($GLOBALS['row']); }
  $_SESSION = $_REQUEST = array();
  include $file;
  unlink($file);
  $t = localtime();
  // The text auth.php hashes: from its own function if it has one.
  $text = function_exists('authHashKey') ? authHashKey($row['Username'], $row['Password'], '', time())
    : ZM_AUTH_HASH_SECRET.$row['Username'].$row['Password'].$t[2].$t[3].$t[4].$t[5];
  $user = getAuthUser(md5($text));
  echo 'user='.($user ? $user['Username'] : 'none');
  if (isset($argv[3])) echo ' '.str_replace($argv[2], '/etc/zm', substr($error, strpos($error, 'default. ') + 9));
  exit(0);
}

$failures = 0;
$etc = sys_get_temp_dir().'/zm_etc_'.getmypid();
mkdir($etc.'/conf.d', 0700, true);
file_put_contents($etc.'/zm.conf', "ZM_DB_HOST=localhost\n");
register_shutdown_function(function() use ($etc) {
  foreach (array_merge(glob($etc.'/conf.d/*'), array($etc.'/zm.conf')) as $f) unlink($f);
  rmdir($etc.'/conf.d');
  rmdir($etc);
});
function check($n, $secret, $want, $error='') {
  global $failures, $etc;
  $got = shell_exec(escapeshellarg(PHP_BINARY).' -d log_errors=0 '.escapeshellarg(__FILE__).' '.escapeshellarg(base64_encode($secret).'=').' '.escapeshellarg($etc).$error);
  if ($got === $want) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n (got ".var_export($got, true).")\n"; }
}
check('a hash made with a secret of its own logs in', 'a-secret-of-this-test-0123456789abcdef', 'user=admin');
check('a hash made with the shipped secret is refused', $shipped, 'user=none');
check('a hash made with an empty secret is refused', '', 'user=none');

// Nobody can log in then, so the error has to say where to change the secret.
check('one in the Config table is changed in Options', $shipped, 'user=none Set it in Options->System or run zmupdate.pl -f.', ' error');
file_put_contents($etc.'/zm.conf', "ZM_AUTH_HASH_SECRET=$shipped\n");
check('one in zm.conf is changed there', $shipped, 'user=none It is set in /etc/zm/zm.conf, which overrides Options and zmupdate.pl -f: change it there.', ' error');
file_put_contents($etc.'/conf.d/02-mine.conf', "ZM_AUTH_HASH_SECRET=$shipped\n");
file_put_contents($etc.'/conf.d/01-other.conf', "ZM_AUTH_HASH_SECRET=other\n");
check('the last file that sets it is named', $shipped, 'user=none It is set in /etc/zm/conf.d/02-mine.conf, which overrides Options and zmupdate.pl -f: change it there.', ' error');
exit($failures ? 1 : 0);
}
