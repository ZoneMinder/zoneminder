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

#include "zm_logger.h"

namespace {
// Synthetic steady time, so the decision is exercised without waiting.
TimePoint at(Microseconds offset) {
  return TimePoint{} + offset;
}
}  // namespace

TEST_CASE("Logger::throttle rate limits per file, line and key", "[Logger]") {
  Logger *log = Logger::fetch();
  const char *file = __FILE__;
  uint64 suppressed = 0;

  SECTION("the first call is admitted with nothing suppressed") {
    REQUIRE(log->throttle(file, 1001, 1, Seconds(1), suppressed, at(Seconds(0))));
    REQUIRE(suppressed == 0);
  }

  SECTION("calls inside the interval are rejected") {
    REQUIRE(log->throttle(file, 1002, 1, Seconds(1), suppressed, at(Seconds(0))));
    for (int i = 1; i <= 20; i++) {
      REQUIRE_FALSE(log->throttle(file, 1002, 1, Seconds(1), suppressed, at(Milliseconds(i * 10))));
    }
  }

  SECTION("the next admitted call reports how many were suppressed") {
    REQUIRE(log->throttle(file, 1003, 1, Seconds(1), suppressed, at(Seconds(0))));
    for (int i = 1; i <= 7; i++) {
      REQUIRE_FALSE(log->throttle(file, 1003, 1, Seconds(1), suppressed, at(Milliseconds(i * 100))));
    }
    REQUIRE(log->throttle(file, 1003, 1, Seconds(1), suppressed, at(Seconds(1))));
    REQUIRE(suppressed == 7);
    // The count starts again for the next interval.
    REQUIRE(log->throttle(file, 1003, 1, Seconds(1), suppressed, at(Seconds(2))));
    REQUIRE(suppressed == 0);
  }

  SECTION("different keys and different lines are independent") {
    REQUIRE(log->throttle(file, 1004, 1, Seconds(1), suppressed, at(Seconds(0))));
    REQUIRE_FALSE(log->throttle(file, 1004, 1, Seconds(1), suppressed, at(Milliseconds(500))));

    // Neither of these has been seen before, so the rejection above is theirs alone.
    REQUIRE(log->throttle(file, 1004, 2, Seconds(1), suppressed, at(Milliseconds(500))));
    REQUIRE(log->throttle(file, 1005, 1, Seconds(1), suppressed, at(Milliseconds(500))));

    REQUIRE_FALSE(log->throttle(file, 1004, 2, Seconds(1), suppressed, at(Milliseconds(750))));
    REQUIRE_FALSE(log->throttle(file, 1005, 1, Seconds(1), suppressed, at(Milliseconds(750))));
  }

  SECTION("a call exactly at the interval is admitted") {
    REQUIRE(log->throttle(file, 1006, 1, Seconds(1), suppressed, at(Seconds(0))));
    REQUIRE_FALSE(log->throttle(file, 1006, 1, Seconds(1), suppressed, at(Milliseconds(999))));
    REQUIRE(log->throttle(file, 1006, 1, Seconds(1), suppressed, at(Seconds(1))));
    REQUIRE(suppressed == 1);
  }
}

TEST_CASE("LogRowSql builds the insert for one log line", "[Logger]") {
  REQUIRE(LogRowSql(1700000000, 123456, "zmc_m1", 2, 4321, Logger::WARNING, "WAR",
                    "can't open it", "zm_file.cpp", 77) ==
          "INSERT INTO `Logs` "
          "( `TimeKey`, `Component`, `ServerId`, `Pid`, `Level`, `Code`, `Message`, `File`, `Line` )"
          " VALUES "
          "( 1700000000.123456, 'zmc_m1', 2, 4321, -1, 'WAR', 'can\\'t open it', 'zm_file.cpp', 77 )");

  SECTION("valid UTF-8 is kept") {
    const std::string sql = LogRowSql(1700000000, 0, "zmc_m1", 0, 1, Logger::INFO, "INF",
                                      "Monitor \xD0\x9A\xD1\x83\xD1\x85\xD0\xBD\xD1\x8F", "x.cpp", 1);
    REQUIRE(sql.find("'Monitor \xD0\x9A\xD1\x83\xD1\x85\xD0\xBD\xD1\x8F'") != std::string::npos);
  }

  SECTION("bytes that are not UTF-8 are replaced, because the database refuses them") {
    // Text a camera sends in ISO-8859-1, and a line cut in the middle of a character
    const std::string sql = LogRowSql(1700000000, 0, "zmc_m1", 0, 1, Logger::ERROR, "ERR",
                                      "camera said: Caf\xE9, then \xE2\x82", "x.cpp", 1);
    REQUIRE(sql.find("'camera said: Caf?, then ?" "?'") != std::string::npos);
    REQUIRE(sql.find('\xE9') == std::string::npos);
  }
}
