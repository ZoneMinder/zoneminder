/*
 * This file is part of the ZoneMinder Project. See AUTHORS file for Copyright information
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation; either version 2 of the License, or (at your
 * option) any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program. If not, see <http://www.gnu.org/licenses/>.
 */

#ifndef ZM_LOGIN_THROTTLE_H
#define ZM_LOGIN_THROTTLE_H

#include <string>

// Limits password guessing at zmLoadUser(), on the same Auth_Failures rows as
// the web side (web/includes/LoginThrottle.php, which describes the counters
// and delays). The key derivation and the SQL must stay the same in both
// files, so a failure counted here blocks a web or API login and the other
// way round.

// The limits. web/includes/LoginThrottle.php has the same four numbers.
constexpr int kLoginThrottleAttempts = 5;     // failures for one name from one address before a delay
constexpr int kLoginThrottleWindow = 300;     // seconds without a failure or a delay after which the count starts again
constexpr int kLoginThrottleFirstDelay = 30;  // seconds
constexpr int kLoginThrottleMaxDelay = 900;   // seconds

// The address a counter is kept for: an IPv4 address as it is, an IPv6 address
// as its /64, "" when there is none.
std::string LoginThrottleAddress(const std::string &addr);

// HMAC-SHA256(secret, scope "\0" [name "\0"] address) in hex: the KeyHash of an
// Auth_Failures row. `address` is LoginThrottleAddress()'s result. Scope "addr"
// leaves the name out; the name counts without its ASCII case.
std::string LoginThrottleKey(const std::string &secret, const std::string &scope,
                             const std::string &username, const std::string &address);

// The INSERT that counts one failure against a key. `limit` failures inside
// `window` seconds start a delay of `first_delay` seconds that doubles with
// each further failure up to `max_delay`.
std::string LoginThrottleFailureSql(const std::string &scope, const std::string &key_hex,
                                    int limit, int first_delay, int max_delay, int window);

// One password login as `username` from `client_addr`. Does nothing when the
// throttle is off (ZM_AUTH_THROTTLE) or there is no client address (zmu).
class LoginThrottle {
 public:
  LoginThrottle(const std::string &username, const std::string &client_addr);

  // Seconds this login must still wait; 0 lets it go on. A database error
  // reads as 0: the password check stands on its own.
  int Wait() const;
  void Failure() const;
  // False when the option is off or the request has no address: nothing is counted.
  bool Active() const { return active_; }
  // A correct password: the name's failures from this address are forgiven.
  void Success() const;

 private:
  bool active_;
  std::string addr_key_;
  std::string name_addr_key_;
};

#endif  // ZM_LOGIN_THROTTLE_H
