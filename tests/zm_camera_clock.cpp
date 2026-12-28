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

#include "zm_camera_clock.h"

#include <cstdint>

namespace {

constexpr int64_t kMs = 1000;
constexpr int64_t kSec = 1000000;
constexpr int64_t kHour = 3600 * kSec;
// Some Unix time in 2026
constexpr int64_t kNow = 1796000000 * kSec;

// A stream at 10 frames a second whose packets arrive offset_us after the
// camera time on them, plus a delay the test chooses per packet.
struct Stream {
  int64_t camera_us;
  int64_t offset_us;
  int64_t step_us = 100 * kMs;

  template<typename Add, typename Delay>
  void Send(Add add, int count, Delay delay) {
    for (int i = 0; i < count; i++) {
      add(camera_us + offset_us + delay(i), camera_us);
      camera_us += step_us;
    }
  }
  template<typename Add>
  void Send(Add add, int count) {
    Send(add, count, [](int) { return int64_t(0); });
  }
};

auto into(CameraClock &clock) {
  return [&clock](int64_t arrival, int64_t camera) { clock.Add(arrival, camera); };
}

}  // namespace

TEST_CASE("CameraClock: a steady stream is usable once it has run a while", "[camera_clock]") {
  CameraClock clock;
  Stream stream{kNow, 200 * kMs};
  REQUIRE(clock.GetState() == CameraClock::State::NoTime);
  stream.Send(into(clock), 10);
  REQUIRE(clock.GetState() == CameraClock::State::Settling);
  stream.Send(into(clock), 20);  // 30 packets over 3 s
  REQUIRE(clock.Usable());
  REQUIRE(clock.Offset() == 200 * kMs);
}

TEST_CASE("CameraClock: jitter does not move the offset", "[camera_clock]") {
  CameraClock clock;
  Stream stream{kNow, 200 * kMs};
  // Delays of 0 to 90 ms, the least of them every tenth packet
  stream.Send(into(clock), 100, [](int i) { return int64_t((i * 37) % 10) * 10 * kMs; });
  REQUIRE(clock.Usable());
  REQUIRE(clock.Offset() == 200 * kMs);
}

TEST_CASE("CameraClock: a burst after a stall keeps the offset", "[camera_clock]") {
  CameraClock clock;
  Stream stream{kNow, 200 * kMs};
  stream.Send(into(clock), 50);
  REQUIRE(clock.Usable());
  // Two seconds of nothing, then those 20 packets at once
  const int64_t burst_at = stream.camera_us + 200 * kMs + 2 * kSec;
  for (int i = 0; i < 20; i++) {
    clock.Add(burst_at + i * kMs, stream.camera_us);
    stream.camera_us += stream.step_us;
  }
  REQUIRE(clock.Usable());
  REQUIRE(clock.Offset() == 200 * kMs);
  stream.Send(into(clock), 20);
  REQUIRE(clock.Usable());
  REQUIRE(clock.Offset() == 200 * kMs);
}

TEST_CASE("CameraClock: a frozen camera time is never usable", "[camera_clock]") {
  CameraClock clock;
  int64_t arrival = kNow;
  for (int i = 0; i < 300; i++) {
    clock.Add(arrival, kNow - 5 * kSec);
    arrival += 100 * kMs;
    REQUIRE_FALSE(clock.Usable());
  }
  REQUIRE(clock.GetState() == CameraClock::State::Frozen);

  // Frozen after it was usable
  CameraClock later;
  Stream stream{kNow, 200 * kMs};
  stream.Send(into(later), 50);
  REQUIRE(later.Usable());
  stream.step_us = 0;
  stream.Send(into(later), 5, [](int i) { return int64_t(i + 1) * 100 * kMs; });
  stream.Send(into(later), 10, [](int i) { return int64_t(i + 6) * 100 * kMs; });
  REQUIRE(later.GetState() == CameraClock::State::Frozen);
}

TEST_CASE("CameraClock: a jump stops it, and it settles on the new time", "[camera_clock]") {
  for (int64_t jump : {int64_t(1) * kHour, int64_t(-13) * kHour, int64_t(3) * kSec, int64_t(-6) * kSec}) {
    CAPTURE(jump);
    CameraClock clock;
    Stream stream{kNow, 200 * kMs};
    stream.Send(into(clock), 50);
    REQUIRE(clock.Usable());

    // The camera time jumps; arrivals carry on as before
    stream.camera_us += jump;
    stream.offset_us -= jump;
    stream.Send(into(clock), 1);
    REQUIRE(clock.GetState() == CameraClock::State::Jumped);
    stream.Send(into(clock), 10);
    REQUIRE_FALSE(clock.Usable());
    stream.Send(into(clock), 30);
    REQUIRE(clock.Usable());
    REQUIRE(clock.Offset() == 200 * kMs - jump);
  }
}

TEST_CASE("CameraClock: reordered frames step back a little", "[camera_clock]") {
  CameraClock clock;
  int64_t camera = kNow;
  // Decode order of IBBP...: camera time goes back by up to two frames
  for (int i = 0; i < 60; i++) {
    int64_t shown = camera + ((i % 3 == 0) ? 200 * kMs : -100 * kMs);
    clock.Add(camera + 300 * kMs, shown);
    camera += 100 * kMs;
  }
  REQUIRE(clock.Usable());
}

TEST_CASE("CameraClock: losing camera time resets it", "[camera_clock]") {
  CameraClock clock;
  Stream stream{kNow, 200 * kMs};
  stream.Send(into(clock), 50);
  REQUIRE(clock.Usable());
  clock.Add(stream.camera_us + 200 * kMs, 0);
  REQUIRE(clock.GetState() == CameraClock::State::NoTime);
  stream.Send(into(clock), 10);
  REQUIRE_FALSE(clock.Usable());
  stream.Send(into(clock), 30);
  REQUIRE(clock.Usable());
}

namespace {

// Both streams of one camera: the same clock, each with its own delay.
struct Camera {
  FeedClockMatch match;
  int64_t camera_us = kNow;
  int64_t main_offset_us = 300 * kMs;
  int64_t secondary_offset_us = 120 * kMs;
  int64_t secondary_skew_us = 0;   // secondary clock minus main clock
  bool main_time = true;
  bool secondary_time = true;
  int changes = 0;

  explicit Camera(FeedClockMatch::Options options = FeedClockMatch::Options()) : match(options) {}

  int64_t Now() const { return camera_us + main_offset_us; }
  // count frames of 100 ms on both streams, deciding after each
  FeedClockMatch::Decision Run(int count) {
    FeedClockMatch::Decision last;
    for (int i = 0; i < count; i++) {
      match.AddMain(camera_us + main_offset_us, main_time ? camera_us : 0);
      match.AddSecondary(camera_us + secondary_offset_us,
                         secondary_time ? camera_us + secondary_skew_us : 0);
      camera_us += 100 * kMs;
      FeedClockMatch::Decision d = match.Decide(Now());
      if (d.changed)
        changes++;
      last = d;
    }
    return last;
  }
};

}  // namespace

TEST_CASE("FeedClockMatch uses camera time when both streams share a clock", "[camera_clock]") {
  Camera camera;
  FeedClockMatch::Decision d = camera.Run(5);
  REQUIRE_FALSE(d.camera_time);
  d = camera.Run(40);
  REQUIRE(d.camera_time);
  REQUIRE(d.main_offset_us == 300 * kMs);
  REQUIRE(camera.changes == 1);
}

TEST_CASE("FeedClockMatch says why camera time is or is not usable", "[camera_clock]") {
  Camera camera;
  REQUIRE(camera.match.Describe() == "main stream: no camera time");
  // A camera with RTCP off on its secondary stream never gets further
  camera.secondary_time = false;
  REQUIRE_FALSE(camera.Run(60).camera_time);
  REQUIRE(camera.changes == 0);
  REQUIRE(camera.match.Describe() == "secondary stream: no camera time");
  camera.secondary_time = true;
  REQUIRE(camera.Run(40).camera_time);
  REQUIRE(camera.match.Describe() == "both streams carry camera time on one clock");
}

TEST_CASE("FeedClockMatch does not care if the shared clock is hours wrong", "[camera_clock]") {
  Camera camera;
  camera.camera_us = kNow - 7 * kHour;   // the camera thinks it is seven hours ago
  camera.main_offset_us += 7 * kHour;
  camera.secondary_offset_us += 7 * kHour;
  FeedClockMatch::Decision d = camera.Run(40);
  REQUIRE(d.camera_time);
  REQUIRE(d.main_offset_us == 7 * kHour + 300 * kMs);
}

TEST_CASE("FeedClockMatch keeps arrival time for two unrelated clocks", "[camera_clock]") {
  Camera camera;
  camera.secondary_skew_us = -1 * kHour;
  FeedClockMatch::Decision d = camera.Run(100);
  REQUIRE_FALSE(d.camera_time);
  REQUIRE(camera.changes == 0);

  // A skew within same_clock_us is one clock with different delays
  Camera near;
  near.secondary_skew_us = 2 * kSec;
  REQUIRE(near.Run(40).camera_time);
}

TEST_CASE("FeedClockMatch falls back when camera time goes, and returns later", "[camera_clock]") {
  FeedClockMatch::Options options;
  options.retry_us = 10 * kSec;
  Camera camera(options);
  REQUIRE(camera.Run(40).camera_time);

  // The secondary stream reconnects to a server that sends no reports
  camera.secondary_time = false;
  camera.match.ResetSecondary();
  FeedClockMatch::Decision d = camera.match.Decide(camera.Now());
  REQUIRE(d.changed);
  REQUIRE_FALSE(d.camera_time);
  REQUIRE(d.reason.find("secondary") != std::string::npos);
  camera.changes = 0;
  REQUIRE_FALSE(camera.Run(50).camera_time);

  // Back as soon as the stream has settled: a reconnect is not held back
  camera.secondary_time = true;
  REQUIRE(camera.Run(30).camera_time);   // 8 s after the fall back, under retry_us
  REQUIRE(camera.changes == 1);

  // The main stream reconnecting starts its estimate again too
  camera.match.ResetMain();
  d = camera.match.Decide(camera.Now());
  REQUIRE(d.changed);
  REQUIRE_FALSE(d.camera_time);
  REQUIRE(d.reason.find("main") != std::string::npos);
}

TEST_CASE("FeedClockMatch waits before trusting a clock that jumped", "[camera_clock]") {
  FeedClockMatch::Options options;
  options.retry_us = 10 * kSec;
  Camera camera(options);
  REQUIRE(camera.Run(40).camera_time);

  // The secondary stream's time steps an hour: no longer the main stream's clock
  camera.secondary_skew_us = 1 * kHour;
  camera.changes = 0;
  REQUIRE_FALSE(camera.Run(10).camera_time);
  REQUIRE(camera.changes == 1);

  // It steps back. Steady again within a few seconds, but held for retry_us
  camera.secondary_skew_us = 0;
  REQUIRE_FALSE(camera.Run(60).camera_time);   // 7 s after the fall back
  REQUIRE(camera.Run(40).camera_time);
  REQUIRE(camera.changes == 2);
}

TEST_CASE("FeedClockMatch does not flap on a camera that sends junk", "[camera_clock]") {
  FeedClockMatch::Options options;
  options.retry_us = 30 * kSec;
  Camera camera(options);
  // Ten minutes of a main stream clock that is steady for 4 s, then jumps
  for (int cycle = 0; cycle < 150; cycle++) {
    camera.Run(40);
    camera.camera_us += (cycle % 2) ? 20 * kSec : -20 * kSec;
    camera.main_offset_us -= (cycle % 2) ? 20 * kSec : -20 * kSec;
    camera.secondary_offset_us -= (cycle % 2) ? 20 * kSec : -20 * kSec;
  }
  // At most one change into camera time per retry interval, and one out
  REQUIRE(camera.changes <= 2 * (600 / 30) + 1);
  REQUIRE(camera.changes > 0);
}
