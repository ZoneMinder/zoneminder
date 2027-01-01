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

#include "zm_ffmpeg.h"
#include "zm_logger.h"

#include <string>

TEST_CASE("svtav1_framerate derives a rate SVT-AV1 will accept", "[ffmpeg]") {
  SECTION("a normal camera rate passes through unchanged") {
    const AVRational rate = svtav1_framerate(AVRational{25, 1});
    CHECK(rate.num == 25);
    CHECK(rate.den == 1);
  }
  SECTION("a fractional NTSC rate passes through unchanged") {
    const AVRational rate = svtav1_framerate(AVRational{30000, 1001});
    CHECK(rate.num == 30000);
    CHECK(rate.den == 1001);
  }
  SECTION("an unset rate falls back to 25 fps") {
    CHECK(svtav1_framerate(AVRational{0, 0}).num == 25);
    CHECK(svtav1_framerate(AVRational{0, 1}).num == 25);
    CHECK(svtav1_framerate(AVRational{25, 0}).num == 25);
  }
  SECTION("a negative rate falls back to 25 fps") {
    CHECK(svtav1_framerate(AVRational{-30, 1}).num == 25);
  }
  SECTION("a rate above the 240 fps ceiling falls back to 25 fps") {
    const AVRational rate = svtav1_framerate(AVRational{1000, 1});
    CHECK(rate.num == 25);
    CHECK(rate.den == 1);
    CHECK(svtav1_framerate(AVRational{30000, 100}).num == 25);  // 300 fps
  }
  SECTION("the 240 fps ceiling itself is kept") {
    const AVRational rate = svtav1_framerate(AVRational{240, 1});
    CHECK(rate.num == 240);
    CHECK(rate.den == 1);
  }
}

TEST_CASE("av_log_should_print", "[ffmpeg]") {
  constexpr int64_t kMinute = 60 * 1000 * 1000;
  AvLogRepeat state;
  uint64_t suppressed = 0;

  SECTION("the first message of its kind prints") {
    REQUIRE(av_log_should_print(state, "SEI type 764 truncated", Logger::WARNING, 1000, kMinute, &suppressed));
    REQUIRE(suppressed == 0);
  }

  // The case that filled 40MB of one monitor's log: libavcodec reports this
  // per frame at AV_LOG_ERROR, which ZM maps to Warning, which is a database
  // row each time.
  SECTION("repeats inside the interval are counted, not printed") {
    REQUIRE(av_log_should_print(state, "SEI truncated", Logger::WARNING, 0, kMinute, &suppressed));
    for (int i = 1; i <= 500; i++) {
      REQUIRE_FALSE(av_log_should_print(state, "SEI truncated", Logger::WARNING, i * 1000, kMinute, &suppressed));
    }
    REQUIRE(av_log_should_print(state, "SEI truncated", Logger::WARNING, kMinute, kMinute, &suppressed));
    REQUIRE(suppressed == 500);
  }

  SECTION("a different message prints immediately rather than waiting") {
    REQUIRE(av_log_should_print(state, "first", Logger::WARNING, 0, kMinute, &suppressed));
    REQUIRE(av_log_should_print(state, "second", Logger::WARNING, 1000, kMinute, &suppressed));
  }

  // The failure the first version shipped with. The camera's SEI complaints
  // cycle through three sizes, so every message differs from the one before,
  // and a scheme that only remembers the previous message suppresses nothing.
  SECTION("messages that alternate are each limited on their own") {
    const char *distinct[] = {"size 66", "size 50", "size 34"};
    for (const char *m : distinct) REQUIRE(av_log_should_print(state, m, Logger::WARNING, 0, kMinute, &suppressed));

    // Now the real traffic, which repeats some of them within a round.
    const char *cycle[] = {"size 66", "size 66", "size 50", "size 50", "size 34"};
    // Still inside the interval: every one of them is now known.
    for (int round = 1; round < 200; round++) {
      for (const char *m : cycle) {
        REQUIRE_FALSE(av_log_should_print(state, m, Logger::WARNING, round * 1000, kMinute, &suppressed));
      }
    }

    // Each reports its own count: 199 rounds, and "size 66" appears twice a round.
    REQUIRE(av_log_should_print(state, "size 66", Logger::WARNING, kMinute, kMinute, &suppressed));
    REQUIRE(suppressed == 2 * 199);
    REQUIRE(av_log_should_print(state, "size 34", Logger::WARNING, kMinute, kMinute, &suppressed));
    REQUIRE(suppressed == 199);
  }

  SECTION("an endlessly varying source costs a bounded amount") {
    for (int i = 0; i < 10 * static_cast<int>(kAvLogRepeatTracked); i++) {
      REQUIRE(av_log_should_print(state, "msg " + std::to_string(i), Logger::WARNING, i, kMinute, &suppressed));
    }
    REQUIRE(state.recent.size() == kAvLogRepeatTracked);
  }

  // An ffmpeg AV_LOG_WARNING maps to INFO and AV_LOG_ERROR to WARNING. With the
  // database at WARNING and the file at INFO, keyed by text alone the INFO copy
  // (file only) would hold back the WARNING one, which never reached the database.
  SECTION("the same text at another level is limited on its own") {
    REQUIRE(av_log_should_print(state, "x", Logger::INFO, 0, kMinute, &suppressed));
    REQUIRE(av_log_should_print(state, "x", Logger::WARNING, 1000, kMinute, &suppressed));
    REQUIRE_FALSE(av_log_should_print(state, "x", Logger::WARNING, 2000, kMinute, &suppressed));
    REQUIRE_FALSE(av_log_should_print(state, "x", Logger::INFO, 3000, kMinute, &suppressed));
  }

  // Evicting the entry printed longest ago picked the message being suppressed,
  // since it is printed once an interval however often it comes. It printed again
  // inside its interval and the count it held was lost.
  SECTION("a message still repeating is not evicted by a run of others") {
    REQUIRE(av_log_should_print(state, "hot", Logger::WARNING, 0, kMinute, &suppressed));
    int64_t now = 0;
    for (int i = 0; i < static_cast<int>(kAvLogRepeatTracked); i++) {
      now += 1000;
      REQUIRE_FALSE(av_log_should_print(state, "hot", Logger::WARNING, now, kMinute, &suppressed));
      now += 1000;
      REQUIRE(av_log_should_print(state, "other " + std::to_string(i), Logger::WARNING, now, kMinute, &suppressed));
    }
    now += 1000;
    REQUIRE_FALSE(av_log_should_print(state, "hot", Logger::WARNING, now, kMinute, &suppressed));
    REQUIRE(av_log_should_print(state, "hot", Logger::WARNING, kMinute, kMinute, &suppressed));
    REQUIRE(suppressed == kAvLogRepeatTracked + 1);
  }

  SECTION("the count resets once reported, so it is per interval not cumulative") {
    REQUIRE(av_log_should_print(state, "x", Logger::WARNING, 0, kMinute, &suppressed));
    REQUIRE_FALSE(av_log_should_print(state, "x", Logger::WARNING, 1, kMinute, &suppressed));
    REQUIRE(av_log_should_print(state, "x", Logger::WARNING, kMinute, kMinute, &suppressed));
    REQUIRE(suppressed == 1);
    REQUIRE(av_log_should_print(state, "x", Logger::WARNING, 2 * kMinute, kMinute, &suppressed));
    REQUIRE(suppressed == 0);
  }
}

TEST_CASE("av_log_level_rate_limited", "[ffmpeg]") {
  // The callback maps ffmpeg AV_LOG_ERROR to WARNING and AV_LOG_WARNING to INFO,
  // and the database level defaults to INFO.
  const int db = Logger::INFO;
  const int file = Logger::INFO;

  SECTION("fatal and panic are never limited, even when a sink would record them") {
    REQUIRE_FALSE(av_log_level_rate_limited(Logger::FATAL, db, file));
    REQUIRE_FALSE(av_log_level_rate_limited(Logger::PANIC, db, file));
  }
  SECTION("warning and info are limited at the default database level") {
    REQUIRE(av_log_level_rate_limited(Logger::ERROR, db, file));
    REQUIRE(av_log_level_rate_limited(Logger::WARNING, db, file));
    REQUIRE(av_log_level_rate_limited(Logger::INFO, db, file));
  }
  SECTION("debug is never limited, so trace sequences stay intact") {
    REQUIRE_FALSE(av_log_level_rate_limited(Logger::DEBUG1, Logger::DEBUG3, Logger::DEBUG3));
    REQUIRE_FALSE(av_log_level_rate_limited(Logger::DEBUG9, Logger::DEBUG9, Logger::DEBUG9));
  }
  SECTION("a level no sink would record is left alone") {
    REQUIRE_FALSE(av_log_level_rate_limited(Logger::INFO, Logger::WARNING, Logger::WARNING));
  }
  SECTION("file logging alone still limits with the database off") {
    REQUIRE(av_log_level_rate_limited(Logger::INFO, Logger::NOLOG, Logger::INFO));
    REQUIRE_FALSE(av_log_level_rate_limited(Logger::INFO, Logger::NOLOG, Logger::WARNING));
  }
}
