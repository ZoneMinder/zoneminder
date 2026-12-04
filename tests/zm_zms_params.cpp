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

// zms_split_param lives in zms.cpp; build it here with its main() renamed.
#define main zms_main
#include "zms.cpp"
#undef main
#include <cstring>

TEST_CASE("zms: query parameter split", "[zms]") {
  SECTION("name and value") {
    char param[] = "user=admin";
    const char *value = nullptr;
    char *name = zms_split_param(param, value);
    REQUIRE(name != nullptr);
    REQUIRE(std::string(name) == "user");
    REQUIRE(std::string(value) == "admin");
  }

  SECTION("a later = belongs to the value") {
    char param[] = "pass=a=b==";
    const char *value = nullptr;
    char *name = zms_split_param(param, value);
    REQUIRE(name != nullptr);
    REQUIRE(std::string(name) == "pass");
    REQUIRE(std::string(value) == "a=b==");
  }

  SECTION("no = gives an empty value") {
    char param[] = "paused";
    const char *value = nullptr;
    char *name = zms_split_param(param, value);
    REQUIRE(name != nullptr);
    REQUIRE(std::string(name) == "paused");
    REQUIRE(std::string(value).empty());
  }

  SECTION("empty name is skipped") {
    char param[] = "=x";
    const char *value = nullptr;
    REQUIRE(zms_split_param(param, value) == nullptr);
  }
}

TEST_CASE("zms: bounded unsigned query parameter", "[zms]") {
  constexpr unsigned int kMax = 1000000;
  unsigned int parsed = 7;

  SECTION("accepts a value in range") {
    REQUIRE(zms_parse_uint("42", kMax, parsed));
    REQUIRE(parsed == 42);
  }

  SECTION("accepts zero") {
    REQUIRE(zms_parse_uint("0", kMax, parsed));
    REQUIRE(parsed == 0);
  }

  SECTION("accepts the maximum") {
    REQUIRE(zms_parse_uint("1000000", kMax, parsed));
    REQUIRE(parsed == kMax);
  }

  SECTION("rejects the maximum plus one and keeps the default") {
    REQUIRE_FALSE(zms_parse_uint("1000001", kMax, parsed));
    REQUIRE(parsed == 7);
  }

  SECTION("rejects a negative value") {
    REQUIRE_FALSE(zms_parse_uint("-1", kMax, parsed));
    REQUIRE(parsed == 7);
  }

  SECTION("rejects text") {
    REQUIRE_FALSE(zms_parse_uint("abc", kMax, parsed));
    REQUIRE(parsed == 7);
  }

  SECTION("rejects trailing text") {
    REQUIRE_FALSE(zms_parse_uint("42x", kMax, parsed));
    REQUIRE(parsed == 7);
  }

  SECTION("rejects an empty value") {
    REQUIRE_FALSE(zms_parse_uint("", kMax, parsed));
    REQUIRE(parsed == 7);
  }

  SECTION("rejects an overflowing value") {
    REQUIRE_FALSE(zms_parse_uint("99999999999", kMax, parsed));
    REQUIRE(parsed == 7);
  }
}
