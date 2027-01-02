<?php
//
// ZoneMinder auth library, $Date$, $Revision$
// Copyright (C) 2001-2008 Philip Coombes
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
// Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
//
//
require_once('session.php');
require_once('Network.php');
require_once('User.php');
require_once('Group_Permission.php');
require_once('Monitor_Permission.php');
require_once('User_Role.php');
require_once('Role_Group_Permission.php');
require_once('Role_Monitor_Permission.php');
require_once(__DIR__.'/../vendor/autoload.php');
use \Firebase\JWT\JWT;
use \Firebase\JWT\Key;

// A request parameter as a string, or null when the client did not send one it
// can be used as. Request values are whatever arrived: "?user[]=x" makes
// $_REQUEST['user'] an array, and the first string operation on an array is a
// fatal TypeError under PHP 8.
//
// Not only hostile input. The user edit form posts user[Username],
// user[Password] and the rest, so $_REQUEST['user'] is an array on every save
// from that page, which was enough to take the whole auth path down with
// "strcasecmp(): Argument #1 must be of type string, array given".
//
// An array is not a username, a password or an auth hash, so callers treat it
// the same as a parameter that was never sent.
function requestString($key) {
  if (!isset($_REQUEST[$key])) {
    return null;
  }
  return is_string($_REQUEST[$key]) ? $_REQUEST[$key] : null;
}

function password_type($password) {
  if (!$password || $password === '') {
    return 'plain';
  }
  if ($password[0] == '*') {
    return 'mysql';
  } else if (preg_match('/^\$2[ayb]\$.+$/', $password)) {
    return 'bcrypt';
  } else if (str_starts_with($password, '-ZM-')) {
  // zmupdate.pl adds a '-ZM-' prefix to overlay encrypted passwords
  // this is done so that we don't spend cycles doing two bcrypt password_verify calls
  // for every wrong password entered. This will only be invoked for passwords zmupdate.pl has
  // overlay hashed
    return 'mysql+bcrypt';
  }
  return 'plain';
}

// this function migrates mysql hashing to bcrypt, if you are using PHP >= 5.5
// will be called after a successful password login, once the global $user is set.
// Only mysql and mysql+bcrypt (zmupdate.pl) hashes are rehashed.
function migrateHash($username, $pass) {
  global $user;
  $password_type = password_type($user->Password());
  if ($password_type != 'mysql' and $password_type != 'mysql+bcrypt') return;

  ZM\Info("Migrating $username to bcrypt scheme");
  // let it generate its own salt, and ensure bcrypt as PASSWORD_DEFAULT may change later
  // we can modify this later to support argon2 etc as switch to its own password signature detection
  $bcrypt_hash = password_hash($pass, PASSWORD_BCRYPT);
  dbQuery('UPDATE Users SET Password=? WHERE Id=?', array($bcrypt_hash, $user->Id()));
  # Since password field has changed, existing auth_hash is no longer valid.
  # getAuthUser() checks it against the new hash, so build it from that one.
  $user->Password($bcrypt_hash);
  generateAuthHash(ZM_AUTH_HASH_IPS, true);
}

// The password db/zm_create.sql gives the admin account, as the user guide
// states it. Every install starts with it, so a login with it proves nothing:
// it is refused as a credential everywhere, and the web login asks for a new
// one instead (replaceDefaultPassword()). zmLoadUser() in src/zm_user.cpp does
// the same for zms, zmu and the RTSP server.
define('ZM_DEFAULT_PASSWORD', 'admin');
define('ZM_DEFAULT_PASSWORD_REFUSED', 'This account uses the password admin, which ZoneMinder does not accept. Log in to the web interface to set a new one.');

function isDefaultPassword($password) {
  return is_string($password) and hash_equals(ZM_DEFAULT_PASSWORD, $password);
}

// True when this request answers the change form replaceDefaultPassword() showed
// earlier in this session. That form follows a login that already passed
// reCAPTCHA, so its POST doesn't need to pass it again.
function isDefaultPasswordChangePost() {
  $nonce = requestString('password_change_nonce');
  $expected = $_SESSION['passwordChangeNonce'] ?? null;
  return ($nonce !== null) and is_string($expected) and hash_equals($expected, $nonce);
}

// Why $password can't be set as an account's password, as a translation key,
// or null when it can. Every way to set one checks it: the user page
// (includes/actions/user.php), the API (api/app/Model/User.php), the login
// page's change form and the first-run page, so a password one of them
// refuses can't be set through another.
function passwordProblem($password) {
  if (!is_string($password) or ($password === '')) return 'NewPasswordRequired';
  if (isDefaultPassword($password)) return 'NewPasswordIsDefault';
  // password_hash() throws on a NUL byte
  if (str_contains($password, "\0")) return 'PasswordHasNull';
  if (mb_strlen($password, 'UTF-8') < passwordMinLength()) return 'PasswordTooShort';
  return null;
}

// ZM_AUTH_HASH_TTL in hours. The Options page accepts 0, which made every auth
// hash fail here while zms and zmu (zm_user.cpp) treat 0 as 2; use 2 as they do.
function authHashTtl($ttl = null) {
  static $warned = false;
  $ttl ??= defined('ZM_AUTH_HASH_TTL') ? ZM_AUTH_HASH_TTL : 2;
  $ttl = intval($ttl);
  if ($ttl < 1) {
    if (!$warned) {
      ZM\Warning("ZM_AUTH_HASH_TTL is $ttl, using 2 hours");
      $warned = true;
    }
    return 2;
  }
  return $ttl;
}

// ZM_PASSWORD_MIN_LENGTH, or 0 on a database that doesn't have the option yet.
function passwordMinLength() {
  return defined('ZM_PASSWORD_MIN_LENGTH') ? max(0, intval(ZM_PASSWORD_MIN_LENGTH)) : 0;
}

// passwordProblem()'s answer as text. The API loads no language file, so it
// gets the English.
function passwordProblemText($problem) {
  $english = array(
    'NewPasswordRequired' => 'Enter a new password.',
    'NewPasswordIsDefault' => 'The new password must not be admin.',
    'PasswordHasNull' => 'The new password must not contain a null character.',
    'PasswordTooShort' => 'The new password must have at least %d characters.',
  );
  if (function_exists('translate')) {
    $text = translate($problem);
  } else {
    $text = $english[$problem] ?? $problem;
  }
  return ($problem === 'PasswordTooShort') ? sprintf($text, passwordMinLength()) : $text;
}

// passwordProblem() for a form that asks for the new password twice.
function newPasswordProblem($new, $confirm) {
  if (!is_string($new) or ($new === '')) return 'NewPasswordRequired';
  if (!is_string($confirm) or !hash_equals($new, $confirm)) return 'PasswordsDifferent';
  return passwordProblem($new);
}

// A bcrypt hash no password matches, at the cost the accounts here use: that
// of the first enabled account with a bcrypt hash, as most installs hash every
// password at one cost. Null when no account has one: a wrong password is
// then answered without a hash, and so is an unknown name. Accounts at another
// cost (PHP 8.4 raised its default from 10 to 12), or on the MySQL or
// plain-text formats next to bcrypt ones, answer in a different time than an
// unknown name. DummyPasswordHash() in src/zm_user.cpp makes the same choice.
function dummyPasswordHash() {
  $stored = dbFetchOne('SELECT `Password` FROM `Users` WHERE `Enabled`=1'
    .' AND `Password` LIKE \'$2_$__$%\' ORDER BY `Id` LIMIT 1', 'Password');
  if (!is_string($stored)) return null;
  return substr($stored, 0, 7).'.TdkDgbHzYUj8DnjPs.8n.WdtW/UYm0Mfdz3TQ8/21YEZjNolRmPG';
}

// core function used to load a User record by username and password
//
// A correct password that is the default one is refused: the result is
// array(false, ZM_DEFAULT_PASSWORD_REFUSED, $account), the third element so
// the web login can offer to replace it.
function validateUser($username='', $password='') {
  if (ZM_CASE_INSENSITIVE_USERNAMES) {
    $sql = 'SELECT * FROM Users WHERE Enabled=1 AND LOWER(Username)=LOWER(?)';
  } else {
    $sql = 'SELECT * FROM Users WHERE Enabled=1 AND Username=?';
  }
  // local user, shouldn't affect the global user
  $user = dbFetchOne($sql, NULL, array($username)); // Not global
  if (!$user) {
    // No such account, or a disabled one: spend what a wrong password for a
    // real account costs, so how long the answer takes does not tell which
    // names exist.
    $dummy = dummyPasswordHash();
    if ($dummy !== null) password_verify($password, $dummy);
    return array(false, 'Invalid username or password');
  }

  // An API login gets here two or three times with the same password: when it logs the user
  // in, and again before it gives a refresh token. Skip the slow bcrypt for a password that
  // matched this same stored hash earlier in the request.
  static $matched = null;
  $already_matched = ($matched === array($password, $user['Password']));

  switch (password_type($user['Password'])) {
  case 'mysql' : 
    // We assume we don't need to support mysql < 4.1
    // Starting MY SQL 4.1, mysql concats a '*' in front of its password hash
    // https://blog.pythian.com/hashing-algorithm-in-mysql-password-2/
    ZM\Debug('Saved password is using MYSQL password function');
    $input_password_hash = '*'.strtoupper(sha1(sha1($password, true)));
    $password_correct = hash_equals($user['Password'], $input_password_hash);
    break;
  case 'bcrypt' :
    ZM\Debug('bcrypt signature found, assumed bcrypt password');
    $password_correct = $already_matched || password_verify($password, $user['Password']);
    break;
  case 'mysql+bcrypt' : 
    // zmupdate.pl adds a '-ZM-' prefix to overlay encrypted passwords
    // this is done so that we don't spend cycles doing two bcrypt password_verify calls
    // for every wrong password entered. This will only be invoked for passwords zmupdate.pl has
    // overlay hashed
    ZM\Debug("Detected bcrypt overlay hashing for $username");
    $bcrypt_hash = substr($user['Password'], 4);
    $mysql_encoded_password = '*'.strtoupper(sha1(sha1($password, true)));
    $password_correct = $already_matched || password_verify($mysql_encoded_password, $bcrypt_hash);
    break;
  default:
    // we really should nag the user not to use plain
    ZM\Warning('assuming plain text password as signature is not known. Please do not use plain, it is very insecure');
    $password_correct = is_string($password) && hash_equals($user['Password'], $password);
  } // switch password_type

  if ($password_correct) {
    $matched = array($password, $user['Password']);
    if (isDefaultPassword($password)) {
      return array(false, ZM_DEFAULT_PASSWORD_REFUSED, new ZM\User($user));
    }
    return array(new ZM\User($user), 'OK');
  }
  return array(false, 'Invalid username or password');
} # end function validateUser

// The web login's answer to a correct but default password. The login page
// asks for a new one; its form carries a nonce kept in the session, so another
// site can't submit it on the user's behalf. Returns true once the account's
// password was replaced. Otherwise sets the global $defaultPasswordChange for
// the login view and returns false; the account is not logged in.
function replaceDefaultPassword($account) {
  global $defaultPasswordChange;

  $new = requestString('new_password');
  $nonce = requestString('password_change_nonce');
  $expected = $_SESSION['passwordChangeNonce'] ?? null;
  unset($_SESSION['passwordChangeNonce']);

  $problem = null;
  if (($new !== null) and ($nonce !== null) and is_string($expected) and hash_equals($expected, $nonce)) {
    $problem = newPasswordProblem($new, requestString('new_password_confirm'));
    if ($problem === null) {
      $hash = password_hash($new, PASSWORD_BCRYPT);
      // As for any password change, API tokens from before it end here.
      $changed = time();
      dbQuery('UPDATE Users SET Password=?, TokenMinExpiry=? WHERE Id=?', array($hash, $changed, $account->Id()));
      $account->Password($hash);
      $account->TokenMinExpiry($changed);
      ZM\AuditAction('self_update', 'user', $account->Id(), 'Changed: Password (replaced the password admin at login)');
      ZM\Info('User "'.$account->Username().'" replaced the password admin');
      return true;
    }
  }

  ZM\Warning('Login for user "'.$account->Username().'" stopped: it uses the password admin');
  zm_session_persist(); // the nonce must survive even if the client had no cookie yet
  $_SESSION['passwordChangeNonce'] = bin2hex(random_bytes(16));
  $defaultPasswordChange = array(
    'username' => $account->Username(),
    'nonce' => $_SESSION['passwordChangeNonce'],
    'problem' => $problem,
  );
  return false;
}

// First run. A new install starts with authentication on and the admin
// account's password admin, which is refused everywhere, so nothing (web, API,
// streams) can be used yet. The login page offers whoever opens it first the
// choice instead of the login form: keep authentication on and set the admin
// password, or turn authentication off. Returns that admin account, or null
// once the first run is over: the privacy page was answered, the password was
// changed, or authentication is off.
function firstRunAccount() {
  if (!(ZM_OPT_USE_AUTH and ZM_SHOW_PRIVACY and (ZM_AUTH_TYPE == 'builtin'))) return null;
  $row = dbFetchOne('SELECT * FROM Users WHERE Enabled=1 AND Username=?', NULL, array('admin'));
  if (!$row or !password_verify(ZM_DEFAULT_PASSWORD, $row['Password'])) return null;
  return new ZM\User($row);
}

// True when ZM_OPT_USE_AUTH is set in zm.conf or conf.d. The owner of the box
// has chosen then, so the first run doesn't offer to turn authentication off.
function authSetInConfigFile() {
  $files = array(ZM_CONFIG);
  if (is_dir(ZM_CONFIG_SUBDIR)) {
    $conf_d = glob(ZM_CONFIG_SUBDIR.'/*.conf');
    if ($conf_d) $files = array_merge($files, $conf_d);
  }
  foreach ($files as $file) {
    if (isset(process_configfile($file)['ZM_OPT_USE_AUTH'])) return true;
  }
  return false;
}

// A nonce for the first-run form, kept in the session so another site can't
// submit the form for whoever has it open.
function firstRunNonce() {
  zm_session_start();
  zm_session_persist(); // the visitor may have no cookie yet
  $_SESSION['firstRunNonce'] = bin2hex(random_bytes(16));
  $nonce = $_SESSION['firstRunNonce'];
  session_write_close();
  return $nonce;
}

// The first-run form's answer (action=setup; first_run_auth, since auth= is
// the auth hash parameter). With first_run_auth=on, sets the admin password
// and returns array(username, password) for the caller to log in with. With
// first_run_auth=off, turns authentication off in the database and returns
// null; the next request runs without it. Anything else returns null and, as
// a translation key in the global $firstRunProblem, why the form is shown
// again.
function applyFirstRunSetup() {
  global $firstRunProblem;

  $nonce = requestString('first_run_nonce');
  $expected = $_SESSION['firstRunNonce'] ?? null;
  unset($_SESSION['firstRunNonce']);
  $account = firstRunAccount();
  if (!$account or ($nonce === null) or !is_string($expected) or !hash_equals($expected, $nonce)) {
    ZM\Warning('First-run setup refused: '.($account ? 'stale or missing form nonce' : 'the first run is over'));
    return null;
  }

  $choice = requestString('first_run_auth');
  if ($choice === 'off') {
    if (authSetInConfigFile()) {
      ZM\Warning('First-run setup: not turning authentication off, ZM_OPT_USE_AUTH is set in a config file');
      return null;
    }
    dbQuery("UPDATE Config SET Value='0' WHERE Name='ZM_OPT_USE_AUTH'");
    ZM\AuditAction('update', 'config', 0, 'Changed: ZM_OPT_USE_AUTH 1 to 0 (first-run setup)');
    ZM\Warning('First-run setup: authentication turned off');
    return null;
  }
  if ($choice !== 'on') return null;

  $new = requestString('new_password');
  $firstRunProblem = newPasswordProblem($new, requestString('new_password_confirm'));
  if ($firstRunProblem !== null) return null;
  $hash = password_hash($new, PASSWORD_BCRYPT);
  dbQuery('UPDATE Users SET Password=? WHERE Id=?', array($hash, $account->Id()));
  ZM\AuditAction('update', 'user', $account->Id(), 'Changed: Password (first-run setup)');
  ZM\Info('First-run setup: password set for user "'.$account->Username().'"');
  return array($account->Username(), $new);
}

function userLogout() {
  global $user;
  ZM\Info('User "'.($user?$user->Username():'no one').'" logged out');
  $user = null;// unset only clears the local variable
  zm_setcookie('ZM_REMEMBER_ME', '', array('expires' => time() - 31536000));
  zm_session_clear();
}

// ZM_AUTH_HASH_SECRET_DEFAULT, the public shipped secret, is defined in config.php.
// The secret is the HS256 token key, and php-jwt refuses an HMAC key shorter than
// the hash (256 bits). zmupdate.pl -f extends a shorter one by repeating it.
define('ZM_AUTH_HASH_SECRET_MIN_LENGTH', 32);

function authHashSecretValid($secret) {
  return is_string($secret) and (strlen($secret) >= ZM_AUTH_HASH_SECRET_MIN_LENGTH)
    and ($secret !== ZM_AUTH_HASH_SECRET_DEFAULT);
}

// Where an unusable secret can be fixed. Options and zmupdate.pl -f only change the
// Config table, so a secret set in zm.conf or conf.d has to be changed in that file.
function authHashSecretFix($fileConfig) {
  if (isset($fileConfig['ZM_AUTH_HASH_SECRET']['File']))
    return 'It is set in '.$fileConfig['ZM_AUTH_HASH_SECRET']['File'].', which overrides Options and zmupdate.pl -f: change it there.';
  return 'Set it in Options->System or run zmupdate.pl -f.';
}

function authHashSecretIsSet() {
  return authHashSecretValid(ZM_AUTH_HASH_SECRET);
}

// The issue time for a new token of the current user. A password change or a revocation
// ends every token issued up to and including its own second. The time is the request's,
// so that a request already under way when the change comes gets a token the change ends.
// A login that follows the change within the same second waits for the next one.
// refs GHSA-5w6w-qp25-2qqh
function tokenIssueTime() {
  global $user;
  $revoked = intval($user->TokenMinExpiry());
  $issued = isset($_SERVER['REQUEST_TIME']) ? intval($_SERVER['REQUEST_TIME']) : time();
  if ($issued > $revoked) return $issued;
  // Further ahead than this, another server's clock set it: don't hold up the login.
  while (time() <= $revoked and ($revoked - time()) < 2) usleep(100000);
  $issued = time();
  if ($issued <= $revoked)
    ZM\Warning('The new token of user "'.$user->Username().'" will be refused: older tokens were ended at a time '.($revoked - $issued)
      .' seconds ahead of the clock of this server. Check that the clocks of all ZoneMinder servers agree.');
  return $issued;
}

function validateToken($token, $allowed_token_type='access') {
  global $user;
  if (!is_string($token)) {
    return array(false, 'Invalid token');
  }
  if (!authHashSecretIsSet()) {
    ZM\Error('Refusing token authentication: ZM_AUTH_HASH_SECRET is empty, shorter than '.ZM_AUTH_HASH_SECRET_MIN_LENGTH.' characters or still the shipped default. '.authHashSecretFix(loadConfigFiles()));
    return array(false, 'AUTH_HASH_SECRET is not set');
  }
  $key = ZM_AUTH_HASH_SECRET;
  //if (ZM_AUTH_HASH_IPS) $key .= $_SERVER['REMOTE_ADDR'];
  try {
    $decoded_token = JWT::decode($token, new Key($key, 'HS256'));
  } catch (Throwable $e) {
    // Throwable, not Exception: php-jwt throws TypeError on a malformed header (a non-string kid).
    ZM\Error("Unable to authenticate user. error decoding JWT token:".$e->getMessage());
    // The caller gets php-jwt's own reason (Expired token, Signature verification failed).
    // An Error's text names a source file and line, which is for the log only.
    return array(false, ($e instanceof Exception) ? $e->getMessage() : 'Invalid token');
  }

  // convert from stdclass to array
  $jwt_payload = json_decode(json_encode($decoded_token), true);
  // A zmu token is on zmu's command line, where every local user can read it. Taken
  // here, it could be traded for a session or an auth hash. refs GHSA-3qq8-fq8j-rx7j
  if (($jwt_payload['type'] ?? '') === 'zmu') {
    ZM\Error('Refusing a token made for zmu');
    return array(false, 'Incorrect token type');
  }
  if ($allowed_token_type != 'any') {
    $type = $jwt_payload['type'];
    if ( $type != $allowed_token_type ) {
      ZM\Error("Token type mismatch. Expected $allowed_token_type but got $type");
      return array(false, 'Incorrect token type');
    }
  } else {
    ZM\Debug('Not comparing token types as [any] was passed');
  }
  
  $username = $jwt_payload['user'];
  if (ZM_CASE_INSENSITIVE_USERNAMES) {
    $sql = 'SELECT * FROM Users WHERE Enabled=1 AND LOWER(Username)=LOWER(?)';
  } else {
    $sql = 'SELECT * FROM Users WHERE Enabled=1 AND Username=?';
  }
  $saved_user_details = dbFetchOne($sql, NULL, array($username));

  if ($saved_user_details) {
    $issuedAt =  $jwt_payload['iat'];
    $minIssuedAt = $saved_user_details['TokenMinExpiry'];

    // <= as a token from the same second may be from before the change: see tokenIssueTime().
    if ($issuedAt <= $minIssuedAt) {
      ZM\Error("Token revoked for $username. Please generate a new token");
      $user = null;// unset only clears the local variable
      return array(false, 'Token revoked. Please re-generate');
    }
    $user = new ZM\User($saved_user_details);
    return array($user, 'OK');
  }
  ZM\Error("Could not retrieve user $username details");
  $user = null;// unset only clears the local variable
  return array(false, 'No such user/credentials');
} // end function validateToken($token, $allowed_token_type='access')

// Build the list of addresses an IP-bound auth hash may be validated against.
//
// A hash is generated from the address seen when it was issued. If the client's
// address then changes - a phone moving between cellular and wifi is the common
// case - the hash it is still holding no longer matches the address we now see,
// and the user gets bounced to the login page. Accepting the immediately
// previous address as well lets that in-flight hash validate once, after which
// generateAuthHash() reissues against the new address and the old one falls out.
//
// $prevAt bounds this: the previous address is only accepted for as long as a
// hash issued to it would itself still be valid, so this widens *which* address
// is accepted without extending *how long* any hash lives. Addresses are matched
// exactly - there is deliberately no netmask here, because accepting a whole
// subnet would let any other host on the client's network replay a stolen hash.
//
// Kept free of session and config access so it can be exercised directly.
function authHashCandidateAddrs($liveAddr, $prevAddr, $prevAt, $now, $ttlHours) {
  $candidates = array($liveAddr);
  if ($prevAddr !== '' and $prevAddr !== null and $prevAddr !== $liveAddr) {
    if ($prevAt and ($now - $prevAt) < ($ttlHours * 3600)) {
      $candidates[] = $prevAddr;
    }
  }
  return $candidates;
}

// The addresses an IP-bound auth hash may be validated against for this request,
// applying authHashCandidateAddrs() to the session state that session.php
// maintains. Returns array('') when hashes are not IP-bound.
function authHashSessionAddrs() {
  if (!ZM_AUTH_HASH_IPS) {
    return array('');
  }
  return authHashCandidateAddrs(
    getRemoteAddr(),
    $_SESSION['prevRemoteAddr'] ?? '',
    $_SESSION['prevRemoteAddrAt'] ?? 0,
    time(),
    authHashTtl()
  );
}

// The text an auth hash is the MD5 of. The separators and the fixed width time give every
// hour its own text; as plain numbers, 11:xx on 1 January and 01:xx on 11 January were the
// same. authHashKey() in src/zm_user.cpp must build the same text. refs GHSA-993j-86fg-7859
function authHashKey($username, $password, $remoteAddr, $time) {
  return implode("\x1f", array(ZM_AUTH_HASH_SECRET, $username, $password, $remoteAddr, date('YmdH', $time)));
}

function getAuthUser($auth) {
  if (ZM_OPT_USE_AUTH && (ZM_AUTH_RELAY == 'hashed') && !empty($auth)) {
    if (!authHashSecretIsSet()) {
      ZM\Error('Refusing auth hash authentication: ZM_AUTH_HASH_SECRET is empty, shorter than '.ZM_AUTH_HASH_SECRET_MIN_LENGTH.' characters or still the shipped default. '.authHashSecretFix(loadConfigFiles()));
      return null;
    }
    $liveAddr = getRemoteAddr();
    if (ZM_AUTH_HASH_IPS and ($liveAddr === '')) {
      ZM\Error("Can't determine remote address for authentication, using empty string");
    }
    // Accept the address the request arrives from, plus the one it arrived from
    // immediately before if it has only just changed, so a hash already in
    // flight validates once instead of bouncing the user to login. Addresses
    // are compared exactly; see authHashCandidateAddrs() above.
    $candidateAddrs = authHashSessionAddrs();

    // Prefer the username from the URL (matches what zms uses) so PHP and the
    // C++ side query the same row. Fall back to the session username for
    // page-internal calls that don't carry user= on the URL.
    $requestedUser = requestString('user');
    if ($requestedUser === '') $requestedUser = null;
    $sessionUser = $_SESSION['username'] ?? null;
    $filterUser = $requestedUser ?? $sessionUser;

    // The hash is a credential: log its fingerprint (zms logs the same tag).
    ZM\Debug("getAuthUser: validating auth ".ZM\logFingerprint($auth)." filterUser='".($filterUser ?? '')."' liveAddr='$liveAddr' candidateAddrs='".implode(',', $candidateAddrs)."' session_username='".($sessionUser ?? '')."'");

    $sql = 'SELECT * FROM Users WHERE Enabled = 1';
    $values = array();
    if ($filterUser !== null) {
      # Most of the time we will be logged in already and the session will have our username, so we can significantly speed up our hash testing by only looking at our user.
      # Only really important if you have a lot of users.
      if (ZM_CASE_INSENSITIVE_USERNAMES) {
        $sql .= ' AND LOWER(Username)=LOWER(?)';
      } else {
        $sql .= ' AND Username=?';
      }
      array_push($values, $filterUser);
    }

    $rows = dbFetchAll($sql, NULL, $values);
    $rowsTried = count($rows);
    foreach ($rows as $user) {
      $now = time();
      for ($i = 0; $i < authHashTtl(); $i++, $now -= 3600) { // Try for last TTL hours
        foreach ($candidateAddrs as $remoteAddr) {
          $authKey = authHashKey($user['Username'], $user['Password'], $remoteAddr, $now);
          if (hash_equals(md5($authKey), $auth)) {
            return new ZM\User($user);
          } // end if the hash matches
        } // end foreach candidate address
      } // end foreach hour
    } // end foreach user

    if ($filterUser !== null) {
      # In a multi-server case, we might be logged in as another user and so the auth hash didn't work
      if (ZM_CASE_INSENSITIVE_USERNAMES) {
        $sql = 'SELECT * FROM Users WHERE Enabled = 1 AND LOWER(Username) != LOWER(?)';
      } else {
        $sql = 'SELECT * FROM Users WHERE Enabled = 1 AND Username != ?';
      }

      $altRows = dbFetchAll($sql, NULL, array($filterUser));
      $rowsTried += count($altRows);
      foreach ($altRows as $user) {
        $now = time();
        for ($i = 0; $i < authHashTtl(); $i++, $now -= 3600) { // Try for last TTL hours
          foreach ($candidateAddrs as $remoteAddr) {
            $authKey = authHashKey($user['Username'], $user['Password'], $remoteAddr, $now);
            if (hash_equals(md5($authKey), $auth)) {
              ZM\Debug("getAuthUser: matched user '".$user['Username']."' from fallback (filter was '$filterUser')");
              return new ZM\User($user);
            } // end if the hash matches
          } // end foreach candidate address
        } // end foreach hour
      } // end foreach user
    } // end if

    ZM\Info('Unable to authenticate user from auth hash '.ZM\logFingerprint($auth)." (filterUser='".($filterUser ?? '')."' sessionUser='".($sessionUser ?? '')."' liveAddr='$liveAddr' candidateAddrs='".implode(',', $candidateAddrs)."' rowsTried=$rowsTried ttl=".authHashTtl().'h)');
    return null;
  } // end if using auth hash

  ZM\Info('Unable to authenticate user from auth hash '.ZM\logFingerprint($auth));
  return null;
} // end getAuthUser($auth)

// TODO: MD5 is cryptographically weak. Consider migrating to hash('sha256', ...)
// However, changing this would invalidate all existing auth hashes and require
// a coordinated update of all components that generate/validate auth hashes.
function calculateAuthHash($remoteAddr='') {
  global $user;
  $authKey = authHashKey($user->Username(), $user->Password(), $remoteAddr, time());
  return md5($authKey);
}

// True when the session is logged in as $username. The auth hash kept in a session is
// what logs it in on the next request, so only its own user's may be stored in it, be
// served from it or count for it: a request can carry one user's session cookie and
// another's credentials. refs GHSA-2pgc-q5p3-2j6m
function sessionIsFor($username) {
  if (!isset($_SESSION['username'])) return false;
  return ZM_CASE_INSENSITIVE_USERNAMES
    ? (strcasecmp($_SESSION['username'], $username) === 0)
    : ($_SESSION['username'] === $username);
}

// Raise this when calculateAuthHash() changes, so that hashes kept in sessions are made again.
define('ZM_AUTH_HASH_FORMAT', 2);

function generateAuthHash($useRemoteAddr, $force=false) {
  global $user;
  if (!isset($_SESSION['remoteAddr'])) $_SESSION['remoteAddr'] = '';
  if (ZM_OPT_USE_AUTH and (ZM_AUTH_RELAY == 'hashed') and $user and $user->Username()) {
    $time = time();
    # We use 1800 so that we regenerate the hash at half the TTL
    $mintime = $time - (authHashTtl() * 1800);
    # The address baked into the hash, and the cache slot key, must agree. A
    # caller that asks for an IP-less hash ($useRemoteAddr false, e.g.
    # getZmuCommand) must not overwrite the IP-bound slot used by the browser,
    # otherwise the next status poll serves an IP-less hash that the IP-bound
    # validator rejects, bouncing the user to login (issue #4921).
    $remoteAddr = ($useRemoteAddr and ZM_AUTH_HASH_IPS) ? $_SESSION['remoteAddr'] : '';
    if (!sessionIsFor($user->Username())) return calculateAuthHash($remoteAddr);
    # The timestamp is per slot: regenerating one slot must not refresh another
    # slot's age, or a slot older than the TTL keeps being served from cache.
    # An earlier version made the hash another way, and zms refuses that one: make a new one.
    $current = (isset($_SESSION['AuthHashFormat'.$remoteAddr]) and $_SESSION['AuthHashFormat'.$remoteAddr] === ZM_AUTH_HASH_FORMAT);
    if ($force or !$current or (!isset($_SESSION['AuthHash'.$remoteAddr])) or (!isset($_SESSION['AuthHashGeneratedAt'.$remoteAddr]) or $_SESSION['AuthHashGeneratedAt'.$remoteAddr] < $mintime)) {
      $auth = calculateAuthHash($remoteAddr);
      # Don't both regenerating Auth Hash if an hour hasn't gone by yet
      $_SESSION['AuthHash'.$remoteAddr] = $auth;
      $_SESSION['AuthHashFormat'.$remoteAddr] = ZM_AUTH_HASH_FORMAT;
      $_SESSION['AuthHashGeneratedAt'.$remoteAddr] = $time;
      # Because we don't write out the session, it shouldn't actually get written out to disk.  However if it does, the GeneratedAt should protect us.
    } # end if AuthHash is not cached
    return $_SESSION['AuthHash'.$remoteAddr];
  } # end if using AUTH and AUTH_RELAY
  return '';
}

$group_permissions = null;
$monitor_permissions = null; # hash indexed by MonitorId
$role_group_permissions = null;
$role_monitor_permissions = null;

function visibleMonitor($mid) {
  global $user;
  if (!$user) return false;
  if (!is_scalar($mid)) return false;
  # "01" is not the key 1 in the permission maps, so a deny on monitor 1 was skipped.
  if (is_string($mid)) {
    if (!ctype_digit($mid)) return false;
    $mid = (int)$mid;
  }

  global $monitor_permissions;

  # First check for direct monitor permission
  $monitor_permissions ??= array_to_hash_by_key('MonitorId', $user->Monitor_Permissions());

  if (isset($monitor_permissions[$mid])) {
    $permission = $monitor_permissions[$mid]->Permission();
    if ($permission != 'Inherit') {
      ZM\Debug('Returning '.($permission == 'None' ? false : true)." for monitor $mid from user monitor permission");
      return ($permission == 'None' ? false : true);
    }
  }

  global $group_permissions;
  $group_permissions ??= $user->Group_Permissions();

  # Check user's group permissions
  $group_permission_value = 'Inherit';
  foreach ($group_permissions as $permission) {
    $value = $permission->MonitorPermission($mid);
    if ($value == 'None') {
      ZM\Debug("Can't view monitor $mid because of user group ".$permission->Group()->Name().' '.$permission->Permission());
      return false;
    } else if ($value == 'View' or $value == 'Edit') {
      $group_permission_value = $value;
    }
  }
  if ($group_permission_value != 'Inherit') return true;

  # Check role permissions if user has a role
  $role = $user->Role();
  if ($role) {
    global $role_monitor_permissions;
    $role_monitor_permissions ??= array_to_hash_by_key('MonitorId', $role->Monitor_Permissions());

    if (isset($role_monitor_permissions[$mid])) {
      $permission = $role_monitor_permissions[$mid]->Permission();
      if ($permission != 'Inherit') {
        ZM\Debug('Returning '.($permission == 'None' ? false : true)." for monitor $mid from role monitor permission");
        return ($permission == 'None' ? false : true);
      }
    }

    global $role_group_permissions;
    $role_group_permissions ??= $role->Group_Permissions();

    # Check role's group permissions
    $role_group_permission_value = 'Inherit';
    foreach ($role_group_permissions as $permission) {
      $value = $permission->MonitorPermission($mid);
      if ($value == 'None') {
        ZM\Debug("Can't view monitor $mid because of role group ".$permission->Group()->Name().' '.$permission->Permission());
        return false;
      } else if ($value == 'View' or $value == 'Edit') {
        $role_group_permission_value = $value;
      }
    }
    if ($role_group_permission_value != 'Inherit') return true;

    # Check role's base Monitors permission if user's is 'None'
    if ($user->Monitors() == 'None' and $role->Monitors() != 'None') {
      ZM\Debug("Using role Monitors permission ".$role->Monitors()." for monitor $mid");
      return true;
    }
  }

  return ($user->Monitors() != 'None');
}

function canView($area, $mid=false) {
  global $user;
  if (!$user) return false;
  // With a monitor the user needs both the area permission and that monitor. Monitors is the
  // area visibleMonitor() already decides; any other area (Control) used to be ignored, so
  // canView('Control', $mid) passed for anyone who could see the monitor.
  // refs GHSA-qcm7-vq92-f86f
  if ($mid) return visibleMonitor($mid) and (($area == 'Monitors') or canView($area));

  # Check user's direct permission first
  if ($user->$area() && ($user->$area() != 'None')) {
    return true;
  }

  # If user's permission is 'None', check role permission
  $role = $user->Role();
  if ($role && $role->$area() && ($role->$area() != 'None')) {
    return true;
  }

  return false;
}

function editableMonitor($mid) {
  global $user;
  if (!$user) {
    ZM\Debug("Not logged in");
    return false;
  }
  if (is_string($mid)) {
    if (!ctype_digit($mid)) return false;
    $mid = (int)$mid;
  }

  # A monitor the user can't see can't be edited either. The checks below only
  # look for an Edit grant, so a None deny on a group (the user's or the role's)
  # used to fall through to the global Monitors permission.
  if (!visibleMonitor($mid)) {
    ZM\Debug("Can't edit monitor $mid because it isn't visible");
    return false;
  }

  global $monitor_permissions;

  # First check for direct monitor permission
  $monitor_permissions ??= array_to_hash_by_key('MonitorId', ZM\Monitor_Permission::find(array('UserId'=>$user->Id())));
  if (isset($monitor_permissions[$mid])) {
    $permission = $monitor_permissions[$mid]->Permission();
    if ($permission == 'None' or $permission == 'View') {
      return false;
    } else if ($permission == 'Edit') {
      return true;
    }
  }

  global $group_permissions;
  $group_permissions ??= ZM\Group_Permission::find(array('UserId'=>$user->Id()));

  # Check user's group permissions
  foreach ($group_permissions as $permission) {
    $perm_value = $permission->MonitorPermission($mid);
    if ($perm_value == 'Edit') {
      return true;
    }
  }

  # Check role permissions if user has a role
  $role = $user->Role();
  if ($role) {
    global $role_monitor_permissions;
    $role_monitor_permissions ??= array_to_hash_by_key('MonitorId', $role->Monitor_Permissions());

    if (isset($role_monitor_permissions[$mid])) {
      $permission = $role_monitor_permissions[$mid]->Permission();
      if ($permission == 'None' or $permission == 'View') {
        return false;
      } else if ($permission == 'Edit') {
        return true;
      }
    }

    global $role_group_permissions;
    $role_group_permissions ??= $role->Group_Permissions();

    # Check role's group permissions
    foreach ($role_group_permissions as $permission) {
      $perm_value = $permission->MonitorPermission($mid);
      if ($perm_value == 'Edit') {
        return true;
      }
    }

    # Check role's base Monitors permission if user's doesn't allow edit
    $user_monitors = $user->Monitors();
    if ($user_monitors != 'Edit' && $user_monitors != 'Create') {
      $role_monitors = $role->Monitors();
      if ($role_monitors == 'Edit' || $role_monitors == 'Create') {
        return true;
      }
    }
  }

  return (($user->Monitors() == 'Edit') || ($user->Monitors() == 'Create'));
}

function canEdit($area, $mid=false) {
  global $user;

  if (!$user) return false;
  if ($mid) return editableMonitor($mid) and (($area == 'Monitors') or canEdit($area));

  # Check user's direct permission first
  if ($user->$area() == 'Edit' or $user->$area() == 'Create') {
    return true;
  }

  # If user's permission doesn't allow edit, check role permission
  $role = $user->Role();
  if ($role && ($role->$area() == 'Edit' or $role->$area() == 'Create')) {
    return true;
  }

  return false;
}

function canCreate($area) {
  global $user;
  if (!$user) return false;

  # Check user's direct permission first
  if ($user->$area() == 'Create') {
    return true;
  }

  # If user's permission doesn't allow create, check role permission
  $role = $user->Role();
  if ($role && $role->$area() == 'Create') {
    return true;
  }

  return false;
}

function userFromSession() {
  $user = null; // Not global
  if (isset($_SESSION['username'])) {
    if (ZM_AUTH_HASH_LOGINS and (ZM_AUTH_RELAY == 'hashed')) {
      # Extra validation, if logged in, then the auth hash will be set in the session, so we can validate it.
      # This prevent session modification to switch users
      # The cache slot is keyed by the address the hash was issued against, so
      # after the client's address changes the live slot does not exist yet.
      # Fall back to the slot for the address we saw immediately before, on the
      # same terms getAuthUser() accepts it, rather than treating a changed
      # address as "not logged in".
      $authHash = null;
      foreach (authHashSessionAddrs() as $remoteAddr) {
        if (isset($_SESSION['AuthHash'.$remoteAddr])) {
          $authHash = $_SESSION['AuthHash'.$remoteAddr];
          break;
        }
      }
      if ($authHash !== null) {
        $user = getAuthUser($authHash);
        if ($user and !sessionIsFor($user->Username())) {
          ZM\Warning('Ignoring an auth hash of another user in the session of '.$_SESSION['username']);
          $user = null;
        }
      } else
        ZM\Debug('No auth hash in session, there should have been');
    } else {
      # Need to refresh permissions and validate that the user still exists
      if (ZM_CASE_INSENSITIVE_USERNAMES) {
        $sql = 'SELECT * FROM Users WHERE Enabled=1 AND LOWER(Username)=LOWER(?)';
      } else {
        $sql = 'SELECT * FROM Users WHERE Enabled=1 AND Username=?';
      }
      $user = new ZM\User(dbFetchOne($sql, NULL, array($_SESSION['username'])));
      # A session whose user row is gone (deleted or disabled) is over: an empty
      # User object is valid, but validateUser() refuses that same row.
      if (!$user->Id()) $user = null;
      # A password reset ends the sessions that logged in with the old password.
      if ($user and isset($_SESSION['passwordHash']) and !hash_equals((string)$_SESSION['passwordHash'], (string)$user->Password())) {
        ZM\Info('The password of '.$_SESSION['username'].' changed since this session logged in, ending it');
        $user = null;
      }
    }
  }
  return $user;
}

// Decide from Google's siteverify answer (already JSON-decoded) whether a
// password login that passed may go ahead. Only an explicit success lets it
// through: an answer that can't be read, or has no success field, is a
// failure, not a pass.
//
// The one exception is kept from before: when Google says the secret key
// itself is wrong, the admin mistyped it, and refusing would lock everyone
// out, so the login goes ahead with an Error asking for the key to be fixed.
// There is no such check for a wrong site key: Google answers that the same
// way as a challenge nobody solved.
// credit: https://github.com/google/recaptcha/blob/master/src/ReCaptcha/Response.php
function recaptchaAllowsLogin($responseData) {
  if (is_array($responseData) && isset($responseData['success']) && $responseData['success'] === true) {
    return true;
  }
  $errors = (is_array($responseData) && isset($responseData['error-codes']) && is_array($responseData['error-codes']))
    ? $responseData['error-codes'] : array();
  if (in_array('invalid-input-secret', $errors, true)) {
    ZM\Error('Invalid recaptcha secret detected');
    return true;
  }
  ZM\Error('reCaptcha authentication failed. response was: '.(is_array($responseData) ? json_encode($responseData) : 'not JSON'));
  return false;
}

function get_auth_relay() {
  if (ZM_OPT_USE_AUTH) {
    if (ZM_AUTH_RELAY == 'hashed') {
      $relay = 'auth='.generateAuthHash(ZM_AUTH_HASH_IPS);
      // Include username so zms can filter by indexed Username column
      // instead of iterating all users to validate the auth hash
      if (!empty($_SESSION['username'])) {
        $relay .= '&user='.urlencode($_SESSION['username']);
      }
      return $relay;
    } else if (ZM_AUTH_RELAY == 'plain') {
      return 'username='.urlencode($_SESSION['username'] ?? '').'&password='.urlencode($_SESSION['password'] ?? '');
    } else if (ZM_AUTH_RELAY == 'none') {
      if (isset($_SESSION['username'])) {
        return 'username='.urlencode($_SESSION['username']);
      } else {
        ZM\Warning("ZM_AUTH_RELAY==none but there is no username in session.");
      }
    } else {
      ZM\Error('Unknown value for ZM_AUTH_RELAY ' . ZM_AUTH_RELAY);
    }
  }
  return '';
} // end function get_auth_relay

// Credentials for zmu, as arguments to append to its command line, for the
// current user. A command line is visible to every local user (ps), so with a
// usable ZM_AUTH_HASH_SECRET this is a token minted for the call, never the
// password or an auth hash, which logs in for ZM_AUTH_HASH_TTL hours. It lives a
// minute and only zmu accepts it (type zmu, see validateToken()). Without the
// secret zmu refuses tokens: then what zmu got before, an auth hash, or with ZM_AUTH_RELAY=plain the password: $password
// when the caller has it (an API request's own pass=), else the session's.
function zmuCredentials($password = null) {
  global $user;
  if (!ZM_OPT_USE_AUTH) return '';
  if (authHashSecretIsSet()) {
    $token = \Firebase\JWT\JWT::encode(array('iss' => 'ZoneMinder', 'iat' => tokenIssueTime(), 'exp' => time() + 60,
      'user' => $user->Username(), 'type' => 'zmu'), ZM_AUTH_HASH_SECRET, 'HS256');
    return ' -T '.escapeshellarg($token);
  }
  $credentials = ' -U '.escapeshellarg($user->Username());
  if (ZM_AUTH_RELAY == 'hashed') {
    $credentials .= ' -A '.generateAuthHash(false, true);
  } else if (ZM_AUTH_RELAY == 'plain') {
    if ($password === null or $password === '') $password = $_SESSION['password'] ?? '';
    $credentials .= ' -P '.escapeshellarg($password);
  }
  return $credentials;
}

// Authenticate the current request and populate the global $user.
//
// This used to run at file scope, so merely including auth.php authenticated
// the request: it read $_REQUEST, opened a session, queried the database, could
// log a user in and rewrite their stored password hash, all as a side effect of
// wanting one of the functions above. Callers now ask for it explicitly.
//
// Returns the ZM\User on success, or null when the request is unauthenticated;
// the global is set either way for the callers that read it directly.
function zm_authenticate_request() {
  global $user;

  if (ZM_OPT_USE_AUTH) {
    if (!empty($_REQUEST['token'])) {
      // Only an access token logs in to the web UI; a refresh token is for
      // minting access tokens at host/login.
      $ret = validateToken($_REQUEST['token'], 'access');
      if (!$ret[0]) {
        // validateToken returns array(false, $errorMessage) on failure.
        // Assigning false to $user would leave isset($user) true, bypassing
        // the ZM_OPT_USE_AUTH gate in index.php. null keeps isset() false.
        ZM\Warning($ret[1]);
        $user = null; // null, not unset: in a function unset() drops only the local binding
      } else {
        $user = $ret[0];
      }
    } else {
      // Non token based auth - session required for $_SESSION access
      if (!is_session_started()) {
        zm_session_start();
      }

      $requestAuth = requestString('auth');
      $requestUser = requestString('user');
      $requestPass = requestString('pass');
      $requestUsername = requestString('username');
      $requestPassword = requestString('password');
      # The first-run form: when it sets the admin password, log in with it.
      $firstRunLogin = false;
      if ((requestString('action') === 'setup') and ($_SERVER['REQUEST_METHOD'] === 'POST')) {
        $setup = applyFirstRunSetup();
        if ($setup) {
          [$requestUsername, $requestPassword] = $setup;
          $firstRunLogin = true;
        }
      }
      if (ZM_AUTH_HASH_LOGINS && empty($user) && !empty($requestAuth)) {
        $user = getAuthUser($requestAuth);
        if ($user) {
          $remoteAddr = ZM_AUTH_HASH_IPS ? $_SESSION['remoteAddr'] : '';
          if (isset($_SESSION['AuthHash'.$remoteAddr]) and ($_SESSION['AuthHash'.$remoteAddr] != $requestAuth)) {
            unset($_SESSION['AuthHashGeneratedAt'.$remoteAddr]);
            unset($_SESSION['AuthHash'.$remoteAddr]);
          }
          if (!empty($_COOKIE[session_name()]) and (!isset($_SESSION['username']) or ($_SESSION['username'] !== $user->Username()))) {
            // The client's session becomes this user's: give it a new id first, so
            // an id planted in the client beforehand doesn't become a logged-in
            // session (session fixation). Without our cookie the session isn't
            // stored, so there is nothing to take over.
            zm_session_regenerate_id_login();
          }
          $_SESSION['username'] = $user->Username();
          // Remember the password hash so a password change ends this session
          // even after hash logins are turned off (userFromSession()).
          if (ZM_AUTH_TYPE == 'builtin') $_SESSION['passwordHash'] = $user->Password();
        }
      } else if (($requestUser !== null) and ($requestUser !== '') and ($requestPass !== null) and ($requestPass !== '')) {
        # The shortened versions are used in auth_relay = PLAIN
        $ret = validateUser($requestUser, $requestPass);
        if (!$ret[0]) {
          ZM\Warning($ret[1]);
          $user = null; // null, not unset: in a function unset() drops only the local binding
          return;
        }
        $user = $ret[0];
        migrateHash($requestUser, $requestPass);
      } else if (($requestUsername !== null) and ($requestUsername !== '') and ($requestPassword !== null) and ($requestPassword !== '')) {
        # Longer versions are used on login page
        $ret = validateUser($requestUsername, $requestPassword);
        # The right password, but the default one: on the login page the account
        # replaces it first; anywhere else it is refused like a wrong one.
        $mustReplaceDefault = (!$ret[0] and isset($ret[2]) and (requestString('action') === 'login'));
        if (!$ret[0] and !$mustReplaceDefault) {
          ZM\Warning($ret[1]);
          $user = null; // null, not unset: in a function unset() drops only the local binding
          return;
        }
        $user = $mustReplaceDefault ? $ret[2] : $ret[0];

        if (
          defined('ZM_OPT_USE_GOOG_RECAPTCHA') && ZM_OPT_USE_GOOG_RECAPTCHA
          && !($mustReplaceDefault and isDefaultPasswordChangePost())
          && !$firstRunLogin // the first-run form has no reCAPTCHA widget
          && defined('ZM_OPT_GOOG_RECAPTCHA_SECRETKEY') && ZM_OPT_GOOG_RECAPTCHA_SECRETKEY
          && defined('ZM_OPT_GOOG_RECAPTCHA_SITEKEY') && ZM_OPT_GOOG_RECAPTCHA_SITEKEY
        ) {
          if ( !isset($_REQUEST['g-recaptcha-response']) ) {
            ZM\Error('reCaptcha authentication failed. No g-recpatcha-response in REQUEST: ');
            $user = null; // null, not unset: in a function unset() drops only the local binding
            return;
          }
          $url = 'https://www.google.com/recaptcha/api/siteverify';
          $fields = array (
            'secret'    => ZM_OPT_GOOG_RECAPTCHA_SECRETKEY,
            'response'  => $_REQUEST['g-recaptcha-response'],
            'remoteip'  => $_SERVER['REMOTE_ADDR']
          );
          try {
            $res = do_post_request($url, http_build_query($fields));
          } catch (Exception $e) {
            // do_post_request() throws when siteverify can't be reached or
            // answers with an HTTP error. Uncaught, that was a 500 page.
            ZM\Error('reCaptcha authentication failed. Could not reach '.$url);
            $user = null; // null, not unset: in a function unset() drops only the local binding
            return;
          }
          if (!recaptchaAllowsLogin(json_decode($res, true))) {
            $user = null; // null, not unset: in a function unset() drops only the local binding
            return;
          }
        } // end if using reCaptcha

        if ($mustReplaceDefault) {
          if (!replaceDefaultPassword($user)) {
            $user = null; // null, not unset: in a function unset() drops only the local binding
            return;
          }
          $requestPassword = requestString('new_password');
        }

        # Drop the pre-auth session and issue a fresh id in a single Set-Cookie
        zm_session_regenerate_id_login();

        $username = $requestUsername;
        $password = $requestPassword;

        ZM\Info("Login successful for user \"$username\"");
        #ZM\Audit("user=$username action=login id=".$user->Id()." from=".($_SERVER['REMOTE_ADDR'] ?? 'local'));
        $password_type = password_type($user->Password());

        if ( $password_type == 'mysql' or $password_type == 'mysql+bcrypt' ) {
          ZM\Info('Migrating password, if possible for future logins');
          migrateHash($username, $password);
        }

        if (ZM_AUTH_TYPE == 'builtin') {
          $_SESSION['passwordHash'] = $user->Password();
        }

        $_SESSION['username'] = $user->Username();
        if (ZM_AUTH_RELAY == 'plain') {
          // Need to save this in session, can't use the value in User because it is hashed
          $_SESSION['password'] = $requestPassword;
        }
      } else if ((ZM_AUTH_TYPE == 'remote') and !empty($_SERVER['REMOTE_USER'])) {
        if (ZM_CASE_INSENSITIVE_USERNAMES) {
          $sql = 'SELECT * FROM Users WHERE Enabled=1 AND LOWER(Username)=LOWER(?)';
        } else {
          $sql = 'SELECT * FROM Users WHERE Enabled=1 AND Username=?';
        }
        // local user, shouldn't affect the global user
        $user = new ZM\User(dbFetchOne($sql, NULL, array($_SERVER['REMOTE_USER'])));
        # A REMOTE_USER that is not an enabled Users row is not a login, as
        # validateUser() would refuse it.
        if (!$user->Id()) $user = null;
      } else {
        $user = userFromSession();
      }

      if (!empty($user)) {
        // generate it once here, while session is open.  Value will be cached in session and return when called later on
        generateAuthHash(ZM_AUTH_HASH_IPS);
      }
    } # end if token based auth
  } else {
    global $defaultUser;
    $user = new ZM\User($defaultUser);
  } # end if ZM_OPT_USE_AUTH

  return $user;
} // end function zm_authenticate_request()
?>
