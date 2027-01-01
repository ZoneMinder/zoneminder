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

#include "zm_login_throttle.h"

#include "zm_config.h"
#include "zm_crypt.h"
#include "zm_db.h"
#include "zm_logger.h"
#include "zm_utils.h"

#include <algorithm>
#include <arpa/inet.h>
#include <cstdlib>
#include <cstring>

namespace {

// The first column of a query's first row; false when there is no row, the
// value is NULL or the query failed.
bool FetchValue(const std::string &sql, std::string &value) {
  MYSQL_RES *result = zmDbFetch(sql);
  if (!result) return false;
  MYSQL_ROW row = mysql_fetch_row(result);
  bool found = row and row[0];
  if (found) value = row[0];
  mysql_free_result(result);
  return found;
}

}  // namespace

std::string LoginThrottleAddress(const std::string &addr) {
  if (addr.empty()) return "";
  unsigned char packed[sizeof(struct in6_addr)];
  char text[INET6_ADDRSTRLEN];
  if (inet_pton(AF_INET, addr.c_str(), packed) == 1) {
    return inet_ntop(AF_INET, packed, text, sizeof(text)) ? text : addr.substr(0, 64);
  }
  if (inet_pton(AF_INET6, addr.c_str(), packed) == 1) {
    static const unsigned char mapped[12] = {0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0xff, 0xff};
    if (memcmp(packed, mapped, sizeof(mapped)) == 0) {
      // ::ffff:a.b.c.d is the IPv4 address a.b.c.d
      return inet_ntop(AF_INET, packed + 12, text, sizeof(text)) ? text : addr.substr(0, 64);
    }
    return ByteArrayToHexString(nonstd::span<const uint8>(packed, 8)) + "/64";
  }
  return addr.substr(0, 64);
}

std::string LoginThrottleKey(const std::string &secret, const std::string &scope,
                             const std::string &username, const std::string &address) {
  std::string data = scope;
  data.push_back('\0');
  if (scope != "addr") {
    // Without ASCII case and trailing spaces, as loginThrottleKeys() in
    // web/includes/LoginThrottle.php: the account lookup ignores the spaces.
    const size_t end = username.find_last_not_of(' ');
    const size_t length = (end == std::string::npos) ? 0 : end + 1;
    for (size_t i = 0; i < length; i++) {
      const char c = username[i];
      data.push_back((c >= 'A' and c <= 'Z') ? static_cast<char>(c - 'A' + 'a') : c);
    }
    data.push_back('\0');
  }
  data += address;
  return ByteArrayToHexString(zm::crypto::HmacSHA256(secret, data));
}

std::string LoginThrottleFailureSql(const std::string &scope, const std::string &key_hex,
                                    int limit, int first_delay, int max_delay, int window) {
  // Assignments run left to right: BlockedUntil sees the new Failures, and
  // Failures the old LastAt and BlockedUntil. A row whose last failure and
  // delay are both more than a window old starts again at 1.
  return stringtf(
      "INSERT INTO `Auth_Failures` (`Scope`, `KeyHash`, `Failures`, `LastAt`, `BlockedUntil`)"
      " VALUES ('%s', UNHEX('%s'), 1, UTC_TIMESTAMP(), NULL)"
      " ON DUPLICATE KEY UPDATE"
      " `Failures` = IF(GREATEST(`LastAt`, COALESCE(`BlockedUntil`, `LastAt`)) < UTC_TIMESTAMP() - INTERVAL %d SECOND, 1, `Failures` + 1),"
      " `BlockedUntil` = IF(`Failures` >= %d,"
      " UTC_TIMESTAMP() + INTERVAL LEAST(%d, %d * POW(2, LEAST(CAST(`Failures` AS SIGNED) - %d, 20))) SECOND, NULL),"
      " `LastAt` = UTC_TIMESTAMP()",
      scope.c_str(), key_hex.c_str(),
      window,
      limit,
      max_delay, first_delay, limit);
}

LoginThrottle::LoginThrottle(const std::string &username, const std::string &client_addr) :
  active_(false) {
  if (!config.auth_throttle) return;
  std::string address = LoginThrottleAddress(client_addr);
  if (address.empty()) return;
  std::string secret = config.auth_hash_secret ? config.auth_hash_secret : "";
  addr_key_ = LoginThrottleKey(secret, "addr", "", address);
  name_addr_key_ = LoginThrottleKey(secret, "name_addr", username, address);
  active_ = true;
}

int LoginThrottle::Wait() const {
  if (!active_) return 0;
  // The keys are hex digests: nothing a client typed reaches the statement.
  std::string left;
  if (!FetchValue(stringtf(
          "SELECT MAX(TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), `BlockedUntil`)) FROM `Auth_Failures`"
          " WHERE `BlockedUntil` > UTC_TIMESTAMP()"
          " AND ((`Scope`='addr' AND `KeyHash`=UNHEX('%s')) OR (`Scope`='name_addr' AND `KeyHash`=UNHEX('%s')))",
          addr_key_.c_str(), name_addr_key_.c_str()), left))
    return 0;
  return std::max(0, atoi(left.c_str()));
}

void LoginThrottle::Failure() const {
  if (!active_) return;
  zmDbDo(LoginThrottleFailureSql("name_addr", name_addr_key_, kLoginThrottleAttempts,
                                 kLoginThrottleFirstDelay, kLoginThrottleMaxDelay, kLoginThrottleWindow));
  zmDbDo(LoginThrottleFailureSql("addr", addr_key_, 4 * kLoginThrottleAttempts,
                                 kLoginThrottleFirstDelay, kLoginThrottleMaxDelay, kLoginThrottleWindow));
  zmDbDo(stringtf(
      "DELETE FROM `Auth_Failures` WHERE `LastAt` < UTC_TIMESTAMP() - INTERVAL %d SECOND"
      " AND (`BlockedUntil` IS NULL OR `BlockedUntil` < UTC_TIMESTAMP()) LIMIT 100",
      4 * kLoginThrottleWindow));
}

void LoginThrottle::Success() const {
  if (!active_) return;
  // The address counter stays, or one known account would reset it for guesses
  // at the others.
  zmDbDo(stringtf(
      "DELETE FROM `Auth_Failures` WHERE `Scope`='name_addr' AND `KeyHash`=UNHEX('%s')",
      name_addr_key_.c_str()));
}
