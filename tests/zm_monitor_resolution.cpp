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
#include "zm_utils.h"

#include <chrono>
#include <cstdint>
#include <cstdlib>
#include <filesystem>
#include <functional>
#include <map>
#include <memory>
#include <string>
#include <thread>
#include <vector>

extern std::string load_monitor_sql;

namespace {

void EnsureConfig() {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
}

// What the sample files hold
const Vector2 kSmallSize{64, 48};
const char *kLarge = "data/mp4/video-only.mp4";
const Vector2 kLargeSize{160, 120};

// A Monitors row as Load() gets it, blank apart from the columns given.
class MonitorRow {
 public:
  explicit MonitorRow(const std::map<std::string, std::string> &columns) {
    // Take the names in the order they are asked for: `Id`, `Orientation`+0, ...
    std::string names = load_monitor_sql.substr(0, load_monitor_sql.find(" FROM "));
    names.erase(0, std::string("SELECT ").size());
    size_t found = 0;
    for (const std::string &column : Split(names, ",")) {
      const size_t start = column.find('`');
      const std::string name = start == std::string::npos
          ? column : column.substr(start + 1, column.find('`', start + 1) - start - 1);
      const auto value = columns.find(name);
      if (value != columns.end()) found++;
      values_.push_back(value == columns.end() ? "" : value->second);
    }
    REQUIRE(found == columns.size());
    for (std::string &value : values_) row_.push_back(&value[0]);
  }
  MYSQL_ROW Row() { return row_.data(); }

 private:
  std::vector<std::string> values_;
  std::vector<char *> row_;
};

class LoadedMonitor : public Monitor {
 public:
  explicit LoadedMonitor(const std::map<std::string, std::string> &columns) : Monitor() {
    EnsureConfig();
    Load(MonitorRow(columns).Row(), false, QUERY);
  }
  Vector2 CameraSize() const { return {camera_width, camera_height}; }
  Vector2 PictureSize() const { return {static_cast<int>(width), static_cast<int>(height)}; }
  using Monitor::Load;
};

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
  void SetManual() { auto_resolution = false; }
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
  uint64_t available = UINT64_MAX;

 protected:
  void StoreLastSize(const Vector2 &size) override { stores.push_back(size); }
  uint64_t ShmBytesAvailable() const override { return available; }
};

}  // namespace

TEST_CASE("A monitor without a size starts from the last one seen", "[MonitorResolution]") {
  std::map<std::string, std::string> row = {
    {"Id", "7"}, {"Type", "Ffmpeg"}, {"Width", "0"}, {"Height", "0"},
    {"LastWidth", "1920"}, {"LastHeight", "1080"}, {"Colours", "4"}, {"Orientation", "1"}};

  SECTION("when the camera was seen before") {
    LoadedMonitor monitor(row);
    CHECK(monitor.AutoResolution());
    CHECK(monitor.CameraSize() == Vector2(1920, 1080));
    CHECK(monitor.PictureSize() == Vector2(1920, 1080));
    CHECK(monitor.Colours() == 4);  // the column after them
  }
  SECTION("rotated like a typed one") {
    row["Orientation"] = "2";
    LoadedMonitor monitor(row);
    CHECK(monitor.CameraSize() == Vector2(1920, 1080));
    CHECK(monitor.PictureSize() == Vector2(1080, 1920));
  }
  SECTION("which is unknown until then") {
    row["LastWidth"] = row["LastHeight"] = "0";
    LoadedMonitor monitor(row);
    CHECK(monitor.AutoResolution());
    CHECK(monitor.CameraSize() == Vector2());
  }
  SECTION("but a typed size is kept") {
    row["Width"] = "640";
    row["Height"] = "480";
    LoadedMonitor monitor(row);
    CHECK_FALSE(monitor.AutoResolution());
    CHECK(monitor.CameraSize() == Vector2(640, 480));
  }
  SECTION("and half of one is not a size") {
    row["Width"] = "640";
    LoadedMonitor monitor(row);
    CHECK(monitor.AutoResolution());
    CHECK(monitor.CameraSize() == Vector2(1920, 1080));
  }
  SECTION("as does a Local one") {
    row["Type"] = "Local";
    LoadedMonitor monitor(row);
    CHECK(monitor.AutoResolution());
    CHECK(monitor.CameraSize() == Vector2(1920, 1080));
  }
  SECTION("and other types don't report theirs") {
    row["Type"] = "Remote";
    LoadedMonitor monitor(row);
    CHECK_FALSE(monitor.AutoResolution());
    CHECK(monitor.CameraSize() == Vector2());
  }
}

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
    CHECK(monitor.CameraObjectSize() == kSmallSize);
    // Capture goes on at the old size rather than reconnecting for ever
    CHECK_FALSE(monitor.PrimeAndAskForResize());
    CHECK_FALSE(monitor.ResizePending());
    // and the next reconnect tries again
    monitor.available = UINT64_MAX;
    CHECK(monitor.PrimeAndAskForResize());
    CHECK(monitor.ResolveCameraSize());
    CHECK(monitor.Stored() == kLargeSize);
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

#if ZM_MEM_MAPPED
namespace {

// Holds the map files and the stream socket while a test runs.
class MapDir {
 public:
  MapDir() : saved_map_(staticConfig.PATH_MAP), saved_socks_(staticConfig.PATH_SOCKS) {
    char dir[] = "/tmp/zm_size_XXXXXX";
    REQUIRE(mkdtemp(dir) != nullptr);
    path = dir;
    staticConfig.PATH_MAP = path;
    staticConfig.PATH_SOCKS = path;
  }
  ~MapDir() {
    staticConfig.PATH_MAP = saved_map_;
    staticConfig.PATH_SOCKS = saved_socks_;
    std::error_code ignored;
    std::filesystem::remove_all(path, ignored);
  }

  std::string path;

 private:
  std::string saved_map_;
  std::string saved_socks_;
};

// The capture side, going through the steps zmc's main loop does.
class CapturingMonitor : public SizeMonitor {
 public:
  explicit CapturingMonitor(const char *p_path) : SizeMonitor(p_path, {}, true) {
    id = 7;
    purpose = CAPTURE;
    zones_loaded = true;  // rather than counting them in the database
    capturing = CAPTURING_ALWAYS;
    analysing = ANALYSING_NONE;
    recording = RECORDING_NONE;
    decoding = DECODING_ALWAYS;
    packetqueue.setMaxVideoPackets(100);
  }
  ~CapturingMonitor() override { Stop(); }

  void SetDecoding(DecodingOption option) { decoding = option; }

  // Maps shared memory and primes the camera, resizing if the camera asks for it.
  void Start() {
    for (int i = 0; i < 2; i++) {
      REQUIRE(ResolveCameraSize());
      REQUIRE(connect());
      if (PrimeCapture() == 1) return;
      REQUIRE(ResizePending());
      Stop();
    }
    FAIL("still resizing after a resize");
  }
  void Stop() {
    Close();
    disconnect();
  }

  // Captures until the camera has to be opened again. The number of packets taken.
  int CaptureUntilReconnect() {
    int count = 0;
    while (Capture() > 0) count++;
    return count;
  }
  // The same, giving the decoder time for each picture as a live camera does. It may
  // leave a picture until the next packet comes, so this doesn't wait for long.
  int CaptureAtPace() {
    int count = 0;
    while (Capture() > 0) {
      count++;
      if (decoding == DECODING_NONE) continue;
      WaitFor(std::chrono::milliseconds(100),
              [&]() { return decoded_size_changed or decoding_image_count >= count; });
    }
    return count;
  }
  int Pictures() const { return decoding_image_count; }
  bool SawDecodedChange() const { return decoded_size_changed; }

  static void WaitFor(std::chrono::milliseconds limit, const std::function<bool()> &done) {
    const auto deadline = std::chrono::steady_clock::now() + limit;
    while (!done() and std::chrono::steady_clock::now() < deadline)
      std::this_thread::sleep_for(std::chrono::milliseconds(1));
  }
};

// What zms and zma have: the monitor as it was when they read the database.
class ViewingMonitor : public SizeMonitor {
 public:
  ViewingMonitor(const Vector2 &stored, bool automatic, Orientation p_orientation = ROTATE_0)
      : SizeMonitor(kLarge, stored, automatic) {
    id = 7;
    purpose = QUERY;
    zones_loaded = true;
    SetStored(stored, p_orientation);
  }
  ~ViewingMonitor() override { disconnect(); }

  using Monitor::PublishedSize;
  // Of the pictures in the image ring
  Vector2 PictureSize() const {
    return {static_cast<int>(image_buffer[0]->Width()), static_cast<int>(image_buffer[0]->Height())};
  }
};

}  // namespace

TEST_CASE("A monitor follows its camera through a resolution change", "[MonitorResolution]") {
  MapDir dir;
  const std::string source = dir.path + "/source.mp4";
  const auto serve = [&source](const std::string &path) {
    std::filesystem::copy_file(path, source, std::filesystem::copy_options::overwrite_existing);
  };
  // A quarter turn gives a map file of the same length as before
  const Vector2 after = GENERATE(Vector2(320, 240), Vector2(120, 160));
  const auto decoding = GENERATE(Monitor::DECODING_ALWAYS, Monitor::DECODING_NONE);
  CAPTURE(after.x_, after.y_, decoding);

  // First seen at 160x120, it changes after ten pictures
  serve("data/size-change/change-h264.mp4");
  const auto monitor = std::make_shared<CapturingMonitor>(source.c_str());
  monitor->SetDecoding(decoding);
  monitor->Start();
  CHECK(monitor->stores == std::vector<Vector2>{kLargeSize});

  const auto viewer = std::make_shared<ViewingMonitor>(Vector2(), true);
  REQUIRE(viewer->connect());
  CHECK(viewer->PictureSize() == kLargeSize);

  const int before_change = monitor->CaptureUntilReconnect();
  CHECK((before_change == 9 or before_change == 10));  // of the 20 in the file

  // The camera answers at its new size
  serve("data/size-change/h264-" + std::to_string(after.x_) + "x" + std::to_string(after.y_) + ".mp4");
  monitor->Stop();
  monitor->Start();
  CHECK(monitor->stores == std::vector<Vector2>{kLargeSize, after});
  CHECK(monitor->Stored() == after);
  CHECK(monitor->CameraObjectSize() == after);
  const int after_change = monitor->CaptureAtPace();
  CHECK((after_change == 9 or after_change == 10));
  CHECK((monitor->Pictures() > 0) == (decoding == Monitor::DECODING_ALWAYS));

  // A viewer that was open the whole time, and still has the old size
  CHECK_FALSE(viewer->ShmValid());
  viewer->disconnect();
  REQUIRE(viewer->connect());
  CHECK(Vector2(viewer->Width(), viewer->Height()) == after);
  CHECK(viewer->PictureSize() == after);
}

TEST_CASE("A size change the camera's packets don't show is seen once decoded", "[MonitorResolution]") {
  // MJPEG has no parser that reads the size, so the camera hands all 20 pictures on.
  MapDir dir;
  const auto monitor = std::make_shared<CapturingMonitor>("data/size-change/change-mjpeg.mp4");

  SECTION("on an Auto monitor") {
    monitor->Start();
    CHECK(monitor->Stored() == kLargeSize);
    // The first picture at the new size is what shows it, before the file ends
    const int captured = monitor->CaptureAtPace();
    CHECK(monitor->SawDecodedChange());
    CHECK((captured >= 10 and captured < 19));

    // Opened again, it starts from what it is sent then
    monitor->Stop();
    monitor->Start();
    CHECK_FALSE(monitor->SawDecodedChange());
    monitor->CaptureAtPace();
    CHECK(monitor->SawDecodedChange());
  }
  SECTION("but not on a manual one") {
    monitor->SetManual();
    monitor->SetStored(kLargeSize, Monitor::ROTATE_0);
    monitor->Start();
    CHECK(monitor->CaptureAtPace() >= 19);
    CHECK(monitor->Pictures() > 11);
    CHECK_FALSE(monitor->SawDecodedChange());
  }
}

TEST_CASE("A viewer uses the size zmc is capturing at", "[MonitorResolution]") {
  MapDir dir;
  const auto none = std::make_shared<ViewingMonitor>(Vector2(640, 480), true);
  CHECK(none->PublishedSize() == Vector2());
  CHECK_FALSE(none->connect());
  CHECK(none->Stored() == Vector2(640, 480));

  const auto monitor = std::make_shared<CapturingMonitor>(kLarge);

  SECTION("rather than an old one of the same area") {
    REQUIRE(monitor->ResolveCameraSize());
    REQUIRE(monitor->connect());
    const auto viewer = std::make_shared<ViewingMonitor>(Vector2(120, 160), GENERATE(true, false));
    CHECK(viewer->PublishedSize() == kLargeSize);
    REQUIRE(viewer->connect());
    CHECK(viewer->Stored() == kLargeSize);
    CHECK(viewer->PictureSize() == kLargeSize);
  }
  SECTION("which is the size after rotation") {
    monitor->SetStored({}, Monitor::ROTATE_90);
    REQUIRE(monitor->ResolveCameraSize());
    REQUIRE(monitor->connect());
    const auto viewer = std::make_shared<ViewingMonitor>(Vector2(64, 48), true, Monitor::ROTATE_90);
    CHECK(viewer->PublishedSize() == Vector2(120, 160));
    REQUIRE(viewer->connect());
    CHECK(viewer->Stored() == kLargeSize);
    CHECK(viewer->PictureSize() == Vector2(120, 160));
  }
  monitor->Stop();
}
#endif  // ZM_MEM_MAPPED
