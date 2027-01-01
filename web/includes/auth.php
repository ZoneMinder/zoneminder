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
require_once(__DIR__.'/../vendor/autoload.php');
use \Firebase\JWT\JWT;

function password_type($password) {
   if ( $password[0] == '*' ) {
    return 'mysql';
  } else if ( preg_match('/^\$2[ayb]\$.+$/', $password) ) {
    return 'bcrypt';
  } else if ( substr($password, 0,4) == '-ZM-' ) {
  // zmupdate.pl adds a '-ZM-' prefix to overlay encrypted passwords
  // this is done so that we don't spend cycles doing two bcrypt password_verify calls
  // for every wrong password entered. This will only be invoked for passwords zmupdate.pl has
  // overlay hashed
    return 'mysql+bcrypt';
  }
  return 'plain';
}

// this function migrates mysql hashing to bcrypt, if you are using PHP >= 5.5
// will be called after successful login, only if mysql hashing is detected
function migrateHash($username, $password) {
  if ( function_exists('password_hash') ) {
    global $user;
    ZM\Info("Migrating $username to bcrypt scheme");
    // let it generate its own salt, and ensure bcrypt as PASSWORD_DEFAULT may change later
    // we can modify this later to support argon2 etc as switch to its own password signature detection 
    $bcrypt_hash = password_hash($password, PASSWORD_BCRYPT);
    dbQuery('UPDATE Users SET Password=? WHERE Username=?', array($bcrypt_hash, $username));
    $user['Password'] = $bcrypt_hash;
    # Since password field has changed, existing auth_hash is no longer valid
    generateAuthHash(ZM_AUTH_HASH_IPS, true);
  } else {
    ZM\Info('Cannot migrate password scheme to bcrypt, as you are using PHP < 5.3');
    return;
  }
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

// The named request parameter, or null if it is missing or an array.
function requestString($key) {
  return (isset($_REQUEST[$key]) and is_string($_REQUEST[$key])) ? $_REQUEST[$key] : null;
}

// True when this request answers the change form replaceDefaultPassword() showed
// earlier in this session. That form follows a login that already passed
// reCAPTCHA, so its POST doesn't need to pass it again.
function isDefaultPasswordChangePost() {
  $nonce = requestString('password_change_nonce');
  $expected = isset($_SESSION['passwordChangeNonce']) ? $_SESSION['passwordChangeNonce'] : null;
  return ($nonce !== null) and is_string($expected) and hash_equals($expected, $nonce);
}

// Why $new can't replace the default password, as a translation key, or null
// when it can.
function newPasswordProblem($new, $confirm) {
  if (!is_string($new) or ($new === '')) return 'NewPasswordRequired';
  if (!is_string($confirm) or !hash_equals($new, $confirm)) return 'PasswordsDifferent';
  if (isDefaultPassword($new)) return 'NewPasswordIsDefault';
  return null;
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
    return array(false, "Could not retrieve user $username details");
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
    $password_correct = ($user['Password'] == $input_password_hash);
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
    // The encoded password and the stored hash are credentials: never log them.
    $password_correct = $already_matched || password_verify($mysql_encoded_password, $bcrypt_hash);
    break;
  default:
    // we really should nag the user not to use plain
    ZM\Warning('assuming plain text password as signature is not known. Please do not use plain, it is very insecure');
    $password_correct = ($user['Password'] == $password);
  } // switch password_type

  if ($password_correct) {
    $matched = array($password, $user['Password']);
    if (isDefaultPassword($password)) {
      return array(false, ZM_DEFAULT_PASSWORD_REFUSED, $user);
    }
    return array($user, 'OK');
  }
  return array(false, "Login denied for user \"$username\"");
} # end function validateUser

// The web login's answer to a correct but default password. The login page
// asks for a new one; its form carries a nonce kept in the session, so another
// site can't submit it on the user's behalf. Returns true once the account's
// password was replaced, and updates $account. Otherwise sets the global
// $defaultPasswordChange for the login view and returns false; the account is
// not logged in.
function replaceDefaultPassword(&$account) {
  global $defaultPasswordChange;

  $new = requestString('new_password');
  $nonce = requestString('password_change_nonce');
  $expected = isset($_SESSION['passwordChangeNonce']) ? $_SESSION['passwordChangeNonce'] : null;
  unset($_SESSION['passwordChangeNonce']);

  $problem = null;
  if (($new !== null) and ($nonce !== null) and is_string($expected) and hash_equals($expected, $nonce)) {
    $problem = newPasswordProblem($new, requestString('new_password_confirm'));
    if ($problem === null) {
      $hash = password_hash($new, PASSWORD_BCRYPT);
      // As for any password change, API tokens from before it end here.
      $changed = time();
      dbQuery('UPDATE Users SET Password=?, TokenMinExpiry=? WHERE Id=?', array($hash, $changed, $account['Id']));
      $account['Password'] = $hash;
      $account['TokenMinExpiry'] = $changed;
      ZM\Info('User "'.$account['Username'].'" replaced the password admin');
      return true;
    }
  }

  ZM\Warning('Login for user "'.$account['Username'].'" stopped: it uses the password admin');
  $_SESSION['passwordChangeNonce'] = bin2hex(random_bytes(16));
  $defaultPasswordChange = array(
    'username' => $account['Username'],
    'nonce' => $_SESSION['passwordChangeNonce'],
    'problem' => $problem,
  );
  return false;
}

function userLogout() {
  global $user;
  ZM\Info('User "'.($user?$user['Username']:'no one').'" logged out');
  $user = null;// unset only clears the local variable
  zm_session_clear();
}

// ZM_AUTH_HASH_SECRET_DEFAULT, the public shipped secret, is defined in config.php.

function authHashSecretIsSet() {
  return (ZM_AUTH_HASH_SECRET !== '') and (ZM_AUTH_HASH_SECRET !== ZM_AUTH_HASH_SECRET_DEFAULT);
}

// Where an unusable secret can be fixed. Options and zmupdate.pl -f only change the
// Config table, so a secret set in zm.conf or conf.d has to be changed in that file.
// The last file that sets it wins.
function authHashSecretFix() {
  $files = glob(ZM_CONFIG_SUBDIR.'/*.conf');
  foreach (array_reverse(array_merge(array(ZM_CONFIG), $files ? $files : array())) as $file) {
    $values = process_configfile($file);
    if (isset($values['ZM_AUTH_HASH_SECRET']))
      return 'It is set in '.$file.', which overrides Options and zmupdate.pl -f: change it there.';
  }
  return 'Set it in Options->System or run zmupdate.pl -f.';
}

// The issue time for a new token of the current user. A password change or a revocation
// ends every token issued up to and including its own second. The time is the request's,
// so that a request already under way when the change comes gets a token the change ends.
// A login that follows the change within the same second waits for the next one.
// refs GHSA-5w6w-qp25-2qqh
function tokenIssueTime() {
  global $user;
  $revoked = intval($user['TokenMinExpiry']);
  $issued = isset($_SERVER['REQUEST_TIME']) ? intval($_SERVER['REQUEST_TIME']) : time();
  if ($issued > $revoked) return $issued;
  // Further ahead than this, another server's clock set it: don't hold up the login.
  while (time() <= $revoked and ($revoked - time()) < 2) usleep(100000);
  $issued = time();
  if ($issued <= $revoked)
    ZM\Warning('The new token of user "'.$user['Username'].'" will be refused: older tokens were ended at a time '.($revoked - $issued)
      .' seconds ahead of the clock of this server. Check that the clocks of all ZoneMinder servers agree.');
  return $issued;
}

function validateToken($token, $allowed_token_type='access') {
  global $user;
  if (!authHashSecretIsSet()) {
    ZM\Error('Refusing token authentication: ZM_AUTH_HASH_SECRET is empty or still the shipped default. '.authHashSecretFix());
    return array(false, 'AUTH_HASH_SECRET is not set');
  }
  $key = ZM_AUTH_HASH_SECRET;
  //if (ZM_AUTH_HASH_IPS) $key .= $_SERVER['REMOTE_ADDR'];
  try {
    $decoded_token = JWT::decode($token, $key, array('HS256'));
  } catch (Exception $e) {
    ZM\Error("Unable to authenticate user. error decoding JWT token:".$e->getMessage());
    return array(false, $e->getMessage());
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
    $user = $saved_user_details;
    return array($user, 'OK');
  }
  ZM\Error("Could not retrieve user $username details");
  $user = null;// unset only clears the local variable
  return array(false, 'No such user/credentials');
} // end function validateToken($token, $allowed_token_type='access')

// The text an auth hash is the MD5 of. The separators and the fixed width time give every
// hour its own text; as plain numbers, 11:xx on 1 January and 01:xx on 11 January were the
// same. authHashKey() in src/zm_user.cpp must build the same text. refs GHSA-993j-86fg-7859
function authHashKey($username, $password, $remoteAddr, $time) {
  return implode("\x1f", array(ZM_AUTH_HASH_SECRET, $username, $password, $remoteAddr, date('YmdH', $time)));
}

function getAuthUser($auth) {
  if (ZM_OPT_USE_AUTH && (ZM_AUTH_RELAY == 'hashed') && !empty($auth)) {
    // Anyone can make a hash with the shipped secret. refs GHSA-684w-7vr2-9h3h
    if (!authHashSecretIsSet()) {
      ZM\Error('Refusing auth hash authentication: ZM_AUTH_HASH_SECRET is empty or still the shipped default. '.authHashSecretFix());
      return null;
    }
    $remoteAddr = '';
    if (ZM_AUTH_HASH_IPS) {
      $remoteAddr = $_SERVER['REMOTE_ADDR'];
      if ( !$remoteAddr ) {
        ZM\Error("Can't determine remote address for authentication, using empty string");
        $remoteAddr = '';
      }
    }

    $sql = 'SELECT * FROM Users WHERE Enabled = 1';
    $values = array();
    if (isset($_SESSION['username'])) {
      # Most of the time we will be logged in already and the session will have our username, so we can significantly speed up our hash testing by only looking at our user.
      # Only really important if you have a lot of users.
      $sql .= ' AND Username=?';
      array_push($values, $_SESSION['username']);
    }

    foreach (dbFetchAll($sql, NULL, $values) as $user) {
      $now = time();
      for ($i = 0; $i < ZM_AUTH_HASH_TTL; $i++, $now -= 3600) { // Try for last TTL hours
        $authKey = authHashKey($user['Username'], $user['Password'], $remoteAddr, $now);
        $authHash = md5($authKey);

        if ($auth == $authHash) {
          return $user;
        } // end if $auth == $authHash
      } // end foreach hour
    } // end foreach user

    if (isset($_SESSION['username'])) {
      # In a multi-server case, we might be logged in as another user and so the auth hash didn't work
      if (ZM_CASE_INSENSITIVE_USERNAMES) {
        $sql = 'SELECT * FROM Users WHERE Enabled = 1 AND LOWER(Username) != LOWER(?)';
      } else {
        $sql = 'SELECT * FROM Users WHERE Enabled = 1 AND Username != ?';
      }

      foreach (dbFetchAll($sql, NULL, $values) as $user) {
        $now = time();
        for ($i = 0; $i < ZM_AUTH_HASH_TTL; $i++, $now -= 3600) { // Try for last TTL hours
          $authKey = authHashKey($user['Username'], $user['Password'], $remoteAddr, $now);
          $authHash = md5($authKey);

          if ($auth == $authHash) {
            return $user;
          } // end if $auth == $authHash
        } // end foreach hour
      } // end foreach user
    } // end if 
  } // end if using auth hash

  ZM\Error('Unable to authenticate user from auth hash '.ZM\logFingerprint($auth));
  return null;
} // end getAuthUser($auth)

function calculateAuthHash($remoteAddr) {
  global $user;
  $authKey = authHashKey($user['Username'], $user['Password'], $remoteAddr, time());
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
  if (ZM_OPT_USE_AUTH and (ZM_AUTH_RELAY == 'hashed') and isset($user['Username']) and isset($user['Password']) and isset($_SESSION)) {
    $time = time();

    # We use 1800 so that we regenerate the hash at half the TTL
    $mintime = $time - (ZM_AUTH_HASH_TTL * 1800);

    $remoteAddr = ZM_AUTH_HASH_IPS ? $_SESSION['remoteAddr'] : '';
    if (!sessionIsFor($user['Username'])) return calculateAuthHash($useRemoteAddr ? $remoteAddr : '');
    # Appending the remoteAddr prevents us from using an auth hash generated for a different ip
    # An earlier version made the hash another way, and zms refuses that one: make a new one.
    $current = (isset($_SESSION['AuthHashFormat'.$remoteAddr]) and $_SESSION['AuthHashFormat'.$remoteAddr] === ZM_AUTH_HASH_FORMAT);
    if ($force or !$current or ( !isset($_SESSION['AuthHash'.$remoteAddr]) ) or ( $_SESSION['AuthHashGeneratedAt'] < $mintime )) {
      $auth = calculateAuthHash($useRemoteAddr ? $remoteAddr : '');
      # Don't both regenerating Auth Hash if an hour hasn't gone by yet
      $_SESSION['AuthHash'.$remoteAddr] = $auth;
      $_SESSION['AuthHashFormat'.$remoteAddr] = ZM_AUTH_HASH_FORMAT;
      $_SESSION['AuthHashGeneratedAt'] = $time;
      # Because we don't write out the session, it shouldn't actually get written out to disk.  However if it does, the GeneratedAt should protect us.
    } # end if AuthHash is not cached
    return $_SESSION['AuthHash'.$remoteAddr];
  } # end if using AUTH and AUTH_RELAY
  return '';
}

function visibleMonitor($mid) {
  global $user;

  return ( $user && empty($user['MonitorIds']) || in_array($mid, explode(',', $user['MonitorIds'])) );
}

function canView($area, $mid=false) {
  global $user;

  return ( $user && ($user[$area] == 'View' || $user[$area] == 'Edit') && ( !$mid || visibleMonitor($mid) ) );
}

function canEdit($area, $mid=false) {
  global $user;

  return ( $user && ($user[$area] == 'Edit') && ( !$mid || visibleMonitor($mid) ));
}

function userFromSession() {
  $user = null; // Not global
  if (isset($_SESSION['username'])) {
    $remoteAddr = ZM_AUTH_HASH_IPS ? $_SESSION['remoteAddr'] : '';
    if (ZM_AUTH_HASH_LOGINS and (ZM_AUTH_RELAY == 'hashed')) {
      # Extra validation, if logged in, then the auth hash will be set in the session, so we can validate it.
      # This prevent session modification to switch users
      if (isset($_SESSION['AuthHash'.$remoteAddr])) {
        $user = getAuthUser($_SESSION['AuthHash'.$remoteAddr]);
        if ($user and !sessionIsFor($user['Username'])) {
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
      $user = dbFetchOne($sql, NULL, array($_SESSION['username']));
    }
  }
  return $user;
}

function get_auth_relay() {
  if (ZM_OPT_USE_AUTH) {
    if (ZM_AUTH_RELAY == 'hashed') {
      return 'auth='.generateAuthHash(ZM_AUTH_HASH_IPS);
    } else if (ZM_AUTH_RELAY == 'plain') {
      // password probably needs to be escaped
      return 'username='.(isset($_SESSION['username'])?$_SESSION['username']:'').'&password='.urlencode(isset($_SESSION['password']) ? $_SESSION['password'] : '');
    } else if (ZM_AUTH_RELAY == 'none') {
      return 'username='.$_SESSION['username'];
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
  $username = is_object($user) ? $user->Username()
    : (isset($user['Username']) ? $user['Username'] : (isset($_SESSION['username']) ? $_SESSION['username'] : ''));
  if (!ZM_OPT_USE_AUTH) return '';
  if (authHashSecretIsSet()) {
    $token = \Firebase\JWT\JWT::encode(array('iss' => 'ZoneMinder', 'iat' => tokenIssueTime(), 'exp' => time() + 60,
      'user' => $username, 'type' => 'zmu'), ZM_AUTH_HASH_SECRET, 'HS256');
    return ' -T '.escapeshellarg($token);
  }
  $credentials = ' -U '.escapeshellarg($username);
  if (ZM_AUTH_RELAY == 'hashed') {
    $credentials .= ' -A '.generateAuthHash(false, true);
  } else if (ZM_AUTH_RELAY == 'plain') {
    if ($password === null or $password === '') $password = isset($_SESSION['password']) ? $_SESSION['password'] : '';
    $credentials .= ' -P '.escapeshellarg($password);
  }
  return $credentials;
}

if (ZM_OPT_USE_AUTH) {
  if (!empty($_REQUEST['token'])) {
    // we only need to get the username here
    // don't know the token type. That will
    // be checked later 
    $ret = validateToken($_REQUEST['token'], 'any');
    if (!$ret[0]) {
      // validateToken() returns array(false, $error) for a bad token. Assigning false to
      // $user would leave isset($user) true and get past the ZM_OPT_USE_AUTH gate in
      // index.php. null, not unset(): the API includes this file inside a method, where
      // unset() only drops that method's binding to the global.
      ZM\Warning($ret[1]);
      $user = null;
    } else {
      $user = $ret[0];
    }
  } else {
    // Non token based auth

    if (ZM_AUTH_HASH_LOGINS && empty($user) && !empty($_REQUEST['auth'])) {
      $user = getAuthUser($_REQUEST['auth']);
    } else if (!(empty($_REQUEST['username']) or empty($_REQUEST['password']))) {
      $ret = validateUser($_REQUEST['username'], $_REQUEST['password']);
      # The right password, but the default one: on the login page the account
      # replaces it first; anywhere else it is refused like a wrong one.
      $mustReplaceDefault = (!$ret[0] and isset($ret[2]) and (requestString('action') === 'login'));
      if (!$ret[0] and !$mustReplaceDefault) {
        ZM\Error($ret[1]);
        $user = null; // null, not unset(): see the token branch above
        return;
      }
      $user = $mustReplaceDefault ? $ret[2] : $ret[0];

      if (
        defined('ZM_OPT_USE_GOOG_RECAPTCHA') && ZM_OPT_USE_GOOG_RECAPTCHA
        && !($mustReplaceDefault and isDefaultPasswordChangePost())
        && defined('ZM_OPT_GOOG_RECAPTCHA_SECRETKEY') && ZM_OPT_GOOG_RECAPTCHA_SECRETKEY
        && defined('ZM_OPT_GOOG_RECAPTCHA_SITEKEY') && ZM_OPT_GOOG_RECAPTCHA_SITEKEY
      ) {
        if ( !isset($_REQUEST['g-recaptcha-response']) ) {
          ZM\Error('reCaptcha authentication failed. No g-recpatcha-response in REQUEST: ');
          $user = null; // null, not unset(): see the token branch above
          return;
        }
        $url = 'https://www.google.com/recaptcha/api/siteverify';
        $fields = array (
          'secret'    => ZM_OPT_GOOG_RECAPTCHA_SECRETKEY,
          'response'  => $_REQUEST['g-recaptcha-response'],
          'remoteip'  => $_SERVER['REMOTE_ADDR']
        );
        $res = do_post_request($url, http_build_query($fields));
        $responseData = json_decode($res, true);
        // credit: https://github.com/google/recaptcha/blob/master/src/ReCaptcha/Response.php
        // if recaptcha resulted in error, we might have to deny login
        if ( isset($responseData['success']) && ($responseData['success'] == false) ) {
          // PP - before we deny auth, let's make sure the error was not 'invalid secret'
          // because that means the user did not configure the secret key correctly
          // in this case, we prefer to let him login in and display a message to correct
          // the key. Unfortunately, there is no way to check for invalid site key in code
          // as it produces the same error as when you don't answer a recaptcha
          if ( isset($responseData['error-codes']) && is_array($responseData['error-codes']) ) {
            if ( !in_array('invalid-input-secret', $responseData['error-codes']) ) {
              ZM\Error('reCaptcha authentication failed. response was: ' . print_r($responseData['error-codes'],true));
              $user = null; // null, not unset(): see the token branch above
              return;
            } else {
              ZM\Error('Invalid recaptcha secret detected');
            }
          }
        } // end if success==false
      } // end if using reCaptcha

      $username = $_REQUEST['username'];
      $password = $_REQUEST['password'];
      if ($mustReplaceDefault) {
        if (!replaceDefaultPassword($user)) {
          $user = null; // null, not unset(): see the token branch above
          return;
        }
        $password = requestString('new_password');
      }

      zm_session_clear(); # Closes session
      zm_session_regenerate_id(); # starts session

      ZM\Info("Login successful for user \"$username\"");
      $password_type = password_type($user['Password']);

      if ( $password_type == 'mysql' or $password_type == 'mysql+bcrypt' ) {
        ZM\Info('Migrating password, if possible for future logins');
        migrateHash($username, $password);
      }

      if (ZM_AUTH_TYPE == 'builtin') {
        $_SESSION['passwordHash'] = $user['Password'];
      }

      $_SESSION['username'] = $user['Username'];
      if (ZM_AUTH_RELAY == 'plain') {
        // Need to save this in session, can't use the value in User because it is hashed
        $_SESSION['password'] = $password;
      }
    } else if ((ZM_AUTH_TYPE == 'remote') and !empty($_SERVER['REMOTE_USER'])) {
      if (ZM_CASE_INSENSITIVE_USERNAMES) {
        $sql = 'SELECT * FROM Users WHERE Enabled=1 AND LOWER(Username)=LOWER(?)';
      } else {
        $sql = 'SELECT * FROM Users WHERE Enabled=1 AND Username=?';
      }
      // local user, shouldn't affect the global user
      $user = dbFetchOne($sql, NULL, array($_SERVER['REMOTE_USER']));
    } else {
      $user = userFromSession();
    }

    if (!empty($user)) {
      // generate it once here, while session is open.  Value will be cached in session and return when called later on
      generateAuthHash(ZM_AUTH_HASH_IPS);
    }
  } # end if token based auth
} else {
  $user = $defaultUser;
} # end if ZM_OPT_USE_AUTH
?>
