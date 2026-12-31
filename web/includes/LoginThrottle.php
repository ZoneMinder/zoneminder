<?php
//
// This file is part of the ZoneMinder Project. See AUTHORS file for Copyright information
//
// This program is free software; you can redistribute it and/or modify it
// under the terms of the GNU General Public License as published by the
// Free Software Foundation; either version 2 of the License, or (at your
// option) any later version.
//
// This program is distributed in the hope that it will be useful, but WITHOUT
// ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
// FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
// more details.
//
// You should have received a copy of the GNU General Public License along
// with this program. If not, see <http://www.gnu.org/licenses/>.
//

// Limits password guessing. validateUser() calls these around its password
// check; zmLoadUser() in src/zm_user.cpp does the same through
// src/zm_login_throttle.cpp, on the same Auth_Failures rows, so a failure at
// zms counts here and the other way round. The key
// derivation and the SQL must stay the same in both files.
//
// Two counters per failed password, both for the client address
// (getRemoteAddr(); an IPv6 client is its /64):
//   name_addr  the name as typed, existing or not, from that address:
//              LOGIN_THROTTLE_ATTEMPTS failures, each within
//              LOGIN_THROTTLE_WINDOW seconds of the last one or of the
//              end of a delay, start a delay
//   addr       every name from that address: four times as many
// The delay starts at LOGIN_THROTTLE_FIRST_DELAY seconds and doubles with each
// further failure, up to LOGIN_THROTTLE_MAX_DELAY. It is a delay, not a lockout: another address
// can still log in to the same account. While a delay runs, logins for that
// key are refused before any user lookup or hash, and are not counted.
//
// Rows hold an HMAC of the name and address under ZM_AUTH_HASH_SECRET, not the
// text: the table has no names or addresses. The log line of a refused login
// has both.
//
// The gate is read before the password check and a failure is counted after
// it, so logins already running when the limit is reached are still checked:
// a burst gets as many guesses as the web server runs at once, then the delay.
//
// A database error here never refuses a login: the password check stands on
// its own, and a broken throttle must not lock every account out.

// The limits. zm_login_throttle.h has the same four numbers.
const LOGIN_THROTTLE_ATTEMPTS = 5;      // failures for one name from one address before a delay
const LOGIN_THROTTLE_WINDOW = 300;      // seconds without a failure or a delay after which the count starts again
const LOGIN_THROTTLE_FIRST_DELAY = 30;  // seconds
const LOGIN_THROTTLE_MAX_DELAY = 900;   // seconds

// The address a counter is kept for: an IPv4 address as it is, an IPv6 address
// as its /64 (a client usually holds the whole prefix), '' when there is none.
function loginThrottleAddress($addr) {
  if (!is_string($addr) or ($addr === '')) return '';
  $packed = @inet_pton($addr);
  if ($packed === false) return substr($addr, 0, 64);
  if (strlen($packed) == 16) {
    // ::ffff:a.b.c.d is the IPv4 address a.b.c.d
    if (substr($packed, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") return inet_ntop(substr($packed, 12));
    return bin2hex(substr($packed, 0, 8)).'/64';
  }
  return inet_ntop($packed);
}

// The hex KeyHash values for a login as $username from $addr, or null when the
// throttle does not apply (off, or no client address: the command line).
// Names differing only in ASCII case share a counter: they are one account
// with ZM_CASE_INSENSITIVE_USERNAMES. So do names differing in trailing
// spaces, which the Username column ignores when it compares.
function loginThrottleKeys($username, $addr) {
  if (!defined('ZM_AUTH_THROTTLE') or !ZM_AUTH_THROTTLE) return null;
  $addr = loginThrottleAddress($addr);
  if ($addr === '') return null;
  $secret = defined('ZM_AUTH_HASH_SECRET') ? (string)ZM_AUTH_HASH_SECRET : '';
  $name = rtrim(strtr((string)$username, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), ' ');
  return array(
    'addr' => hash_hmac('sha256', "addr\0".$addr, $secret),
    'name_addr' => hash_hmac('sha256', "name_addr\0".$name."\0".$addr, $secret),
  );
}

// What to add to the log when a login fails or is refused and the request looks like
// one a reverse proxy passed on without being listed: it carries
// X-Forwarded-For, and the address counted is the connecting one. A client
// can send that header itself, so this is only said, never acted on.
function loginThrottleProxyHint() {
  $remote = $_SERVER['REMOTE_ADDR'] ?? '';
  if (empty($_SERVER['HTTP_X_FORWARDED_FOR']) or $remote === '' or getRemoteAddr() !== $remote) return '';
  return ' The request has an X-Forwarded-For header and '.$remote.' is not in ZM_AUTH_TRUSTED_PROXIES:'
    .' if that is your reverse proxy, list it there, or all its clients count as this one address';
}

// The password the functions below are being asked about, as a digest:
// validateUser() names it first. Another password for the same name in the
// same request is another attempt.
function loginThrottleAttempt($password = null) {
  static $attempt = '';
  if ($password !== null) $attempt = hash('sha256', is_string($password) ? $password : '');
  return $attempt;
}

// What this request has learned about each name and password: one request
// may reach validateUser() twice with the same credentials (the API does),
// and that is one attempt.
function &loginThrottleState($username) {
  static $state = array();
  $key = (string)$username."\0".loginThrottleAttempt();
  if (!isset($state[$key])) $state[$key] = array('wait' => null, 'counted' => false);
  return $state[$key];
}

// Seconds the last refused login of this request has to wait; 0 when none was
// refused by the throttle. The API answers 429 with it as Retry-After.
function loginThrottleRetryAfter($set = null) {
  static $retryAfter = 0;
  if ($set !== null) $retryAfter = (int)$set;
  return $retryAfter;
}

// Seconds a password login as $username must still wait; 0 lets it go on.
function loginThrottleWait($username) {
  $keys = loginThrottleKeys($username, getRemoteAddr());
  if ($keys === null) return 0;
  $state = &loginThrottleState($username);
  if ($state['wait'] === null) {
    $left = dbFetchOne(
      'SELECT MAX(TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), `BlockedUntil`)) AS `Wait` FROM `Auth_Failures`
        WHERE `BlockedUntil` > UTC_TIMESTAMP()
          AND ((`Scope`=\'addr\' AND `KeyHash`=UNHEX(?)) OR (`Scope`=\'name_addr\' AND `KeyHash`=UNHEX(?)))',
      'Wait', array($keys['addr'], $keys['name_addr']));
    $state['wait'] = ($left === false or $left === null) ? 0 : max(0, (int)$left);
  }
  if ($state['wait'] > 0) loginThrottleRetryAfter($state['wait']);
  return $state['wait'];
}

// Count a failed password for $username.
function loginThrottleFailure($username) {
  $keys = loginThrottleKeys($username, getRemoteAddr());
  if ($keys === null) return;
  $state = &loginThrottleState($username);
  if ($state['counted']) return;
  $state['counted'] = true;
  // The address it is counted under, so that an admin behind a reverse proxy
  // can see at the first failure whether that is the client's or the proxy's.
  // IPv6 is counted by /64: say so, or the line reads as one host's count.
  $addr = getRemoteAddr();
  $note = (substr(loginThrottleAddress($addr), -3) === '/64') ? ' (IPv6: its whole /64 counts as one client)' : '';
  ZM\Warning('Failed login counted for address '.$addr.$note.'.'.loginThrottleProxyHint());

  foreach (array('name_addr' => LOGIN_THROTTLE_ATTEMPTS, 'addr' => 4 * LOGIN_THROTTLE_ATTEMPTS) as $scope => $limit) {
    // Assignments run left to right: BlockedUntil sees the new Failures, and
    // Failures the old LastAt and BlockedUntil. A row whose last failure and
    // delay are both more than a window old starts again at 1.
    dbQuery(sprintf(
      'INSERT INTO `Auth_Failures` (`Scope`, `KeyHash`, `Failures`, `LastAt`, `BlockedUntil`)
        VALUES (?, UNHEX(?), 1, UTC_TIMESTAMP(), NULL)
        ON DUPLICATE KEY UPDATE
          `Failures` = IF(GREATEST(`LastAt`, COALESCE(`BlockedUntil`, `LastAt`)) < UTC_TIMESTAMP() - INTERVAL %4$d SECOND, 1, `Failures` + 1),
          `BlockedUntil` = IF(`Failures` >= %1$d,
            UTC_TIMESTAMP() + INTERVAL LEAST(%3$d, %2$d * POW(2, LEAST(CAST(`Failures` AS SIGNED) - %1$d, 20))) SECOND, NULL),
          `LastAt` = UTC_TIMESTAMP()',
      $limit, LOGIN_THROTTLE_FIRST_DELAY, LOGIN_THROTTLE_MAX_DELAY, LOGIN_THROTTLE_WINDOW),
      array($scope, $keys[$scope]));
  }
  // Rows nobody is waiting on any more: each failure adds two rows at most
  // and removes up to 100, so the table stays small without a cleanup job.
  dbQuery(sprintf(
    'DELETE FROM `Auth_Failures` WHERE `LastAt` < UTC_TIMESTAMP() - INTERVAL %d SECOND
      AND (`BlockedUntil` IS NULL OR `BlockedUntil` < UTC_TIMESTAMP()) LIMIT 100',
    4 * LOGIN_THROTTLE_WINDOW));
}

// A correct password for $username: its failures from this address are forgiven.
// The address counter stays, or one known account would reset it for guesses
// at the others.
function loginThrottleSuccess($username) {
  $keys = loginThrottleKeys($username, getRemoteAddr());
  if ($keys === null) return;
  $state = &loginThrottleState($username);
  if ($state['counted']) return;
  $state['counted'] = true;
  dbQuery('DELETE FROM `Auth_Failures` WHERE `Scope`=\'name_addr\' AND `KeyHash`=UNHEX(?)',
    array($keys['name_addr']));
}
