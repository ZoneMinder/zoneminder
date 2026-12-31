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

#include "zm_crypt.h"
#include "zm_login_throttle.h"
#include "zm_utils.h"

// The expected digests are what PHP's hash_hmac('sha256', ...) gives for the
// same input: tests/php/test_login_throttle.php holds the same values, so the
// web side and zms keep counting on the same rows.

TEST_CASE("HmacSHA256") {
  // RFC 4231 test cases 2 and 6
  REQUIRE(ByteArrayToHexString(zm::crypto::HmacSHA256("Jefe", "what do ya want for nothing?"))
          == "5bdcc146bf60754e6a042426089575c75a003f089d2739839dec58b964ec3843");
  REQUIRE(ByteArrayToHexString(zm::crypto::HmacSHA256(
              std::string(131, '\xaa'), "Test Using Larger Than Block-Size Key - Hash Key First"))
          == "60e431591ee0b67f0d8a26aacbf5b77f8e0bc6213728c5140546040f0ee37f54");
}

TEST_CASE("LoginThrottleAddress") {
  REQUIRE(LoginThrottleAddress("") == "");
  REQUIRE(LoginThrottleAddress("203.0.113.9") == "203.0.113.9");
  SECTION("an IPv6 client is its /64") {
    REQUIRE(LoginThrottleAddress("2001:db8:1:2::10") == "20010db800010002/64");
    REQUIRE(LoginThrottleAddress("2001:db8:1:2:ffff::99") == "20010db800010002/64");
    REQUIRE(LoginThrottleAddress("2001:db8:1:3::10") == "20010db800010003/64");
  }
  SECTION("an IPv4-mapped address is the IPv4 address") {
    REQUIRE(LoginThrottleAddress("::ffff:203.0.113.9") == "203.0.113.9");
  }
  SECTION("anything else is kept, cut to 64 characters") {
    REQUIRE(LoginThrottleAddress("rtsp") == "rtsp");
    REQUIRE(LoginThrottleAddress(std::string(100, 'x')) == std::string(64, 'x'));
  }
}

TEST_CASE("LoginThrottleKey") {
  REQUIRE(LoginThrottleKey("test-secret", "addr", "ignored", "203.0.113.9")
          == "bbf8ace5a78071fd9d289b291b1cfd3800ced7ebc167c158f4d919f68b0c660e");
  REQUIRE(LoginThrottleKey("test-secret", "name_addr", "admin", "203.0.113.9")
          == "bce401540a261021d0610d079b2f63dbbad496a9663b9297baf68f9996836ced");
  REQUIRE(LoginThrottleKey("test-secret", "addr", "", LoginThrottleAddress("2001:db8:1:2::10"))
          == "8c098095095af588e041b5c0bcc93e6611c6d4e19a4110da5d489980a0b1c898");
  SECTION("a name counts without its ASCII case") {
    REQUIRE(LoginThrottleKey("test-secret", "name_addr", "AdMiN", "203.0.113.9")
            == LoginThrottleKey("test-secret", "name_addr", "admin", "203.0.113.9"));
  }
  SECTION("nor its trailing spaces") {
    REQUIRE(LoginThrottleKey("test-secret", "name_addr", "admin  ", "203.0.113.9")
            == LoginThrottleKey("test-secret", "name_addr", "admin", "203.0.113.9"));
  }
  SECTION("name and address do not run together") {
    REQUIRE(LoginThrottleKey("s", "name_addr", "ab", "c") != LoginThrottleKey("s", "name_addr", "a", "bc"));
  }
}

TEST_CASE("LoginThrottleFailureSql") {
  std::string sql = LoginThrottleFailureSql("name_addr", "00ff", 5, 30, 900, 300);
  REQUIRE(sql.find("VALUES ('name_addr', UNHEX('00ff'), 1, UTC_TIMESTAMP(), NULL)") != std::string::npos);
  REQUIRE(sql.find("< UTC_TIMESTAMP() - INTERVAL 300 SECOND, 1, `Failures` + 1)") != std::string::npos);
  REQUIRE(sql.find("IF(`Failures` >= 5,") != std::string::npos);
  REQUIRE(sql.find("LEAST(900, 30 * POW(2, LEAST(CAST(`Failures` AS SIGNED) - 5, 20)))") != std::string::npos);
}
