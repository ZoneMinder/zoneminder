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

#include "zm_catch2.h"

#include "zm_config.h"
#include "zm_user.h"
#include <ctime>
#include <set>
#include <string>

namespace {

tm Hour(int year, int month, int day, int hour) {
  tm t = {};
  t.tm_year = year - 1900;
  t.tm_mon = month - 1;
  t.tm_mday = day;
  t.tm_hour = hour;
  return t;
}

// config is shared by the whole suite
class SecretForTest {
 public:
  SecretForTest() : saved_(config.auth_hash_secret) { config.auth_hash_secret = "test-secret"; }
  ~SecretForTest() { config.auth_hash_secret = saved_; }
 private:
  decltype(config.auth_hash_secret) saved_;
};

}  // namespace

// tests/php/test_auth_hash_hours.php checks the web side for the same text.
TEST_CASE("authHashKey is the text the web side hashes") {
  SecretForTest secret;
  REQUIRE(authHashKey("admin", "pwhash", "", Hour(2026, 1, 1, 11)) == "test-secret\x1f" "admin\x1f" "pwhash\x1f" "\x1f" "2026010111");
  REQUIRE(authHashKey("admin", "pwhash", "10.0.0.1", Hour(2026, 11, 1, 1)) == "test-secret\x1f" "admin\x1f" "pwhash\x1f" "10.0.0.1\x1f" "2026110101");
}

// Hour, day and month were joined as plain numbers, so 1 January 11:xx, 11 January 01:xx
// and 1 November 01:xx all gave 1110126, and a hash from one was accepted in the others.
TEST_CASE("authHashKey differs for every hour of a year") {
  SecretForTest secret;
  static const int days[] = {31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31};
  std::set<std::string> keys;
  for (int month = 1; month <= 12; month++)
    for (int day = 1; day <= days[month - 1]; day++)
      for (int hour = 0; hour < 24; hour++)
        keys.insert(authHashKey("admin", "pwhash", "", Hour(2026, month, day, hour)));
  REQUIRE(keys.size() == 365 * 24);
}

TEST_CASE("authHashKey keeps the address apart from the hour and the name from the password") {
  SecretForTest secret;
  REQUIRE(authHashKey("admin", "pwhash", "10.0.0.12", Hour(2026, 1, 1, 1)) != authHashKey("admin", "pwhash", "10.0.0.1", Hour(2026, 1, 1, 21)));
  REQUIRE(authHashKey("ab", "c", "", Hour(2026, 1, 1, 1)) != authHashKey("a", "bc", "", Hour(2026, 1, 1, 1)));
}
