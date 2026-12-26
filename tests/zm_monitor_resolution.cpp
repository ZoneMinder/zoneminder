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

#include "zm_camera.h"
#include "zm_config.h"
#include "zm_monitor.h"

#include <cstdint>
#include <string>
#include <vector>

namespace {

void EnsureConfig() {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
}

// What the sample files hold
const Vector2 kSmallSize{64, 48};
const char *kLarge = "data/mp4/video-only.mp4";
const Vector2 kLargeSize{160, 120};

// An Ffmpeg monitor reading a file, with the database and the filesystem's free
// space replaced. The cameras are real ones.
class SizeMonitor : public Monitor {
 public:
  static constexpr CameraType kLocal = LOCAL;

  SizeMonitor(const char *p_path, const Vector2 &stored, bool automatic) : Monitor() {
    EnsureConfig();
    type = FFMPEG;
    path = p_path;
    colours = ZM_COLOUR_RGB24;
    image_buffer_count = 3;
    auto_resolution = automatic;
    SetStored(stored, ROTATE_0);
    LoadCamera();
  }

  // As Load() does
  void SetStored(const Vector2 &stored, Orientation p_orientation) {
    camera_width = stored.x_;
    camera_height = stored.y_;
    orientation = p_orientation;
    const bool swap = orientation == ROTATE_90 or orientation == ROTATE_270;
    width = swap ? camera_height : camera_width;
    height = swap ? camera_width : camera_height;
  }
  void SetType(CameraType p_type) { type = p_type; }
  void SetPath(const char *p_path) {
    path = p_path;
    camera = nullptr;
    LoadCamera();
  }
  void AddZone(const std::string &name, const std::string &coords) {
    Zone::Spec spec;
    spec.name = name;
    spec.coords = coords;
    zone_specs.push_back(spec);
  }

  Vector2 Stored() const { return {camera_width, camera_height}; }
  Vector2 CameraObjectSize() const {
    return {static_cast<int>(camera->Width()), static_cast<int>(camera->Height())};
  }
  bool ReferenceDropped() const { return ref_image_reset_; }
  using Monitor::PixelZoneNames;
  using Monitor::RebuildResizedCamera;
  using Monitor::SourceSizeChanged;
  using Monitor::TakeCameraSize;

  // Primes as PrimeCapture() does, without the threads it goes on to start
  bool PrimeAndAskForResize() {
    REQUIRE(camera->PrimeCapture() == 1);
    const bool changed = SourceSizeChanged();
    camera->Close();
    return changed;
  }

  std::vector<Vector2> stores;
  bool store_fails = false;
  Vector2 store_result;  // 0x0: whatever was asked for
  uint64_t available = UINT64_MAX;

 protected:
  Vector2 StoreCameraSize(const Vector2 &detected) override {
    stores.push_back(detected);
    if (store_fails) return {};
    return store_result == Vector2() ? detected : store_result;
  }
  uint64_t ShmBytesAvailable() const override { return available; }
};

}  // namespace

TEST_CASE("An unknown size is taken from the camera", "[MonitorResolution]") {
  SizeMonitor monitor(kLarge, {}, true);
  REQUIRE(monitor.ResolveCameraSize());
  CHECK(monitor.Stored() == kLargeSize);
  CHECK(monitor.Width() == 160);
  CHECK(monitor.Height() == 120);
  CHECK(monitor.CameraObjectSize() == kLargeSize);
  CHECK(monitor.stores == std::vector<Vector2>{kLargeSize});

  // Known now, so the next connect leaves it alone
  REQUIRE(monitor.ResolveCameraSize());
  CHECK(monitor.stores.size() == 1);
  CHECK_FALSE(monitor.PrimeAndAskForResize());
}

TEST_CASE("An unreachable camera leaves the size unknown", "[MonitorResolution]") {
  SizeMonitor monitor("data/mp4/there-is-no-such-file.mp4", {}, true);
  CHECK_FALSE(monitor.ResolveCameraSize());
  CHECK(monitor.Stored() == Vector2());
  CHECK(monitor.stores.empty());
}

TEST_CASE("A camera with a known size is not opened to resolve it", "[MonitorResolution]") {
  SizeMonitor monitor("data/mp4/there-is-no-such-file.mp4", kLargeSize, true);
  CHECK(monitor.ResolveCameraSize());
  CHECK(monitor.stores.empty());
}

TEST_CASE("A rotated monitor swaps the detected size", "[MonitorResolution]") {
  SizeMonitor monitor(kLarge, {}, true);
  monitor.SetStored({}, Monitor::ROTATE_90);
  REQUIRE(monitor.ResolveCameraSize());
  CHECK(monitor.Width() == 120);
  CHECK(monitor.Height() == 160);
  // The database and the camera hold the size before rotation
  CHECK(monitor.stores == std::vector<Vector2>{kLargeSize});
  CHECK(monitor.CameraObjectSize() == kLargeSize);
}

TEST_CASE("A changed camera makes the monitor resize", "[MonitorResolution]") {
  SizeMonitor monitor(kLarge, kSmallSize, true);
  SECTION("on a reconnect") { CHECK(monitor.PrimeCapture() == -1); }
  SECTION("when an on-demand monitor resumes") { CHECK(monitor.Play() == -1); }

  CHECK(monitor.ResizePending());
  CHECK(monitor.stores.empty());

  REQUIRE(monitor.ResolveCameraSize());
  CHECK_FALSE(monitor.ResizePending());
  CHECK(monitor.stores == std::vector<Vector2>{kLargeSize});
  CHECK(monitor.Stored() == kLargeSize);
  CHECK(monitor.CameraObjectSize() == kLargeSize);
  CHECK_FALSE(monitor.PrimeAndAskForResize());
}

TEST_CASE("Motion detection starts again from a new reference after a resize", "[MonitorResolution]") {
  // Frames can't be compared with a reference of another size, so an old one
  // would keep motion detection from ever working again.
  SizeMonitor monitor(kLarge, kSmallSize, true);
  REQUIRE_FALSE(monitor.ReferenceDropped());
  REQUIRE(monitor.PrimeAndAskForResize());
  REQUIRE(monitor.ResolveCameraSize());
  CHECK(monitor.ReferenceDropped());
}

TEST_CASE("A manual monitor keeps its size", "[MonitorResolution]") {
  SizeMonitor monitor(kLarge, kSmallSize, false);
  CHECK_FALSE(monitor.PrimeAndAskForResize());
  CHECK_FALSE(monitor.ResizePending());
  CHECK(monitor.ResolveCameraSize());
  CHECK(monitor.stores.empty());
  CHECK(monitor.Stored() == kSmallSize);
}

TEST_CASE("A failed store keeps capturing at the old size", "[MonitorResolution]") {
  SizeMonitor monitor(kLarge, kSmallSize, true);
  monitor.store_fails = true;
  REQUIRE(monitor.PrimeAndAskForResize());
  CHECK(monitor.ResolveCameraSize());
  CHECK(monitor.Stored() == kSmallSize);
  CHECK(monitor.CameraObjectSize() == kSmallSize);
  CHECK(monitor.stores.size() == 1);

  // Capture goes on at the old size rather than reconnecting forever
  CHECK_FALSE(monitor.PrimeAndAskForResize());
  CHECK_FALSE(monitor.ResizePending());

  // and the next reconnect tries again
  monitor.store_fails = false;
  CHECK(monitor.PrimeAndAskForResize());
  CHECK(monitor.ResolveCameraSize());
  CHECK(monitor.Stored() == kLargeSize);
}

TEST_CASE("A size the database or ffmpeg can't hold is refused", "[MonitorResolution]") {
  SizeMonitor monitor(kLarge, kSmallSize, true);
  const Vector2 size = GENERATE(Vector2(0, 1080), Vector2(65536, 16), Vector2(16, 65536), Vector2(65535, 65535));
  CAPTURE(size.x_, size.y_);
  CHECK_FALSE(monitor.TakeCameraSize(size));
  CHECK(monitor.stores.empty());
  CHECK(monitor.Stored() == kSmallSize);
}

TEST_CASE("A size that does not fit in shared memory is refused", "[MonitorResolution]") {
  // Two rings of three RGBA pictures
  const uint64_t needed = 2 * 3 * 160 * 120 * 4;

  SECTION("a known size is kept") {
    SizeMonitor monitor(kLarge, kSmallSize, true);
    monitor.available = needed - 1;
    REQUIRE(monitor.PrimeAndAskForResize());
    CHECK(monitor.ResolveCameraSize());
    CHECK(monitor.stores.empty());
    CHECK(monitor.Stored() == kSmallSize);
    CHECK_FALSE(monitor.PrimeAndAskForResize());
  }
  SECTION("an unknown size stays unknown, to be tried again") {
    SizeMonitor monitor(kLarge, {}, true);
    monitor.available = needed - 1;
    CHECK_FALSE(monitor.ResolveCameraSize());
    CHECK(monitor.stores.empty());
    monitor.available = UINT64_MAX;
    CHECK(monitor.ResolveCameraSize());
    CHECK(monitor.Stored() == kLargeSize);
  }
}

TEST_CASE("A manual size saved meanwhile wins", "[MonitorResolution]") {
  SizeMonitor monitor(kLarge, kSmallSize, true);
  monitor.store_result = {80, 60};
  REQUIRE(monitor.PrimeAndAskForResize());
  REQUIRE(monitor.ResolveCameraSize());
  CHECK(monitor.Stored() == Vector2(80, 60));
  CHECK(monitor.CameraObjectSize() == Vector2(80, 60));
}

TEST_CASE("A reload with a new size rebuilds the camera", "[MonitorResolution]") {
  SizeMonitor monitor(kLarge, kSmallSize, false);
  const Camera *before = monitor.getCamera().get();

  monitor.RebuildResizedCamera();
  CHECK(monitor.getCamera().get() == before);

  SECTION("for an Ffmpeg monitor") {
    monitor.SetStored(kLargeSize, Monitor::ROTATE_0);
    monitor.RebuildResizedCamera();
    CHECK(monitor.CameraObjectSize() == kLargeSize);
    CHECK(monitor.ReferenceDropped());
  }
  SECTION("but not for V4L2, whose channels share a device") {
    monitor.SetType(SizeMonitor::kLocal);
    monitor.SetStored(kLargeSize, Monitor::ROTATE_0);
    monitor.RebuildResizedCamera();
    CHECK(monitor.getCamera().get() == before);
  }
}

TEST_CASE("Zones kept in pixels are named when the size changes", "[MonitorResolution]") {
  SizeMonitor monitor(kLarge, kSmallSize, true);
  monitor.AddZone("Percent", "0.00,0.00 100.00,0.00 100.00,100.00 0.00,100.00");
  monitor.AddZone("Old", "0,0 639,0 639,479 0,479");
  CHECK(monitor.PixelZoneNames() == std::vector<std::string>{"Old"});
}
