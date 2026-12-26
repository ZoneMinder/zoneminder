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
#include "zm_ffmpeg.h"
#include "zm_image.h"
#include "zm_monitor.h"

#include <memory>
#include <sys/mman.h>

// A monitor with Width/Height 0 in the Monitors row takes its size from the
// camera on each connect, and reconnects when the camera changes size.

namespace {

void EnsureConfig() {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
}

class CountingCamera : public Camera {
 public:
  explicit CountingCamera(const Monitor *monitor)
    : Camera(monitor, FFMPEG_SRC, 4, 2, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB, -1, -1, -1, -1, true, false) {}
  int PreCapture() override { return 0; }
  int Capture(std::shared_ptr<ZMPacket> &) override { captures++; return -1; }
  int PostCapture() override { return 0; }
  int Close() override { return 0; }
  int captures = 0;
};

class SizedMonitor : public Monitor {
 public:
  using Data = SharedData;
  explicit SizedMonitor(bool from_camera) : Monitor() {
    purpose = CAPTURE;
    size_from_camera = from_camera;
    camera_width = width = 1920;
    camera_height = height = 1080;
    decoding = DECODING_ALWAYS;
    counting_camera = std::make_shared<CountingCamera>(this);
    camera = counting_camera;
  }
  ~SizedMonitor() {
    for (Image *image : image_buffer) delete image;
    image_buffer.clear();
    shared_data = nullptr;
  }
  void UseSharedData(Data *data) {
    shared_data = data;
    image_buffer_count = 1;
    image_buffer.push_back(new Image(4, 2, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB));
  }
  bool MapAnonymous() {
    mem_size = 4096;
    mem_file = "/nonexistent/zm.mmap.camera_size_test";
    void *p = mmap(nullptr, mem_size, PROT_READ | PROT_WRITE, MAP_SHARED | MAP_ANONYMOUS, -1, 0);
    if (p == MAP_FAILED) return false;
    mem_ptr = static_cast<unsigned char *>(p);
    shared_data = reinterpret_cast<SharedData *>(mem_ptr);
    return true;
  }
  void CameraChangedSize() { source_size_changed = true; }
  int CameraWidth() const { return camera_width; }
  int CameraHeight() const { return camera_height; }
  std::shared_ptr<CountingCamera> counting_camera;
};

}  // namespace

TEST_CASE("Shared memory slots fit an RGBA image, or the camera's if that is larger", "[Monitor]") {
  const size_t rgba = av_image_get_buffer_size(AV_PIX_FMT_RGBA, 1920, 1080, 32);
  // A YUV420P camera image is smaller than RGBA, which the decoder may hand over
  REQUIRE(Monitor::ShmSlotSize(1920, 1080, 1920 * 1080 * 3 / 2) == rgba);
  REQUIRE(Monitor::ShmSlotSize(1920, 1080, rgba + 100) == rgba + 100);
  // No size yet: nothing better to go on than the camera's
  REQUIRE(Monitor::ShmSlotSize(0, 0, 0) == 0);
}

TEST_CASE("Capture fails once the decoder has seen the camera change size", "[Monitor]") {
  EnsureConfig();
  SizedMonitor::Data data = {};
  data.capturing = Monitor::CAPTURING_ALWAYS;
  SizedMonitor monitor(true);
  monitor.UseSharedData(&data);

  SECTION("the camera is asked for a frame while the size holds") {
    REQUIRE(monitor.Capture() == -1);
    REQUIRE(monitor.counting_camera->captures == 1);
  }
  SECTION("after a change it is not, so zmc reconnects at the new size") {
    monitor.CameraChangedSize();
    REQUIRE(monitor.Capture() == -1);
    REQUIRE(monitor.counting_camera->captures == 0);
  }
}

#if ZM_MEM_MAPPED
TEST_CASE("Disconnecting forgets a size taken from the camera", "[Monitor]") {
  EnsureConfig();

  SECTION("Width/Height 0 in the Monitors row: the next connect asks the camera again") {
    SizedMonitor monitor(true);
    REQUIRE(monitor.MapAnonymous());
    REQUIRE(monitor.disconnect());
    REQUIRE(monitor.CameraWidth() == 0);
    REQUIRE(monitor.CameraHeight() == 0);
    REQUIRE(monitor.Width() == 0);
    REQUIRE(monitor.Height() == 0);
    REQUIRE(monitor.getCamera() == nullptr);
  }
  SECTION("a size set in the Monitors row is kept") {
    SizedMonitor monitor(false);
    REQUIRE(monitor.MapAnonymous());
    REQUIRE(monitor.disconnect());
    REQUIRE(monitor.CameraWidth() == 1920);
    REQUIRE(monitor.Width() == 1920);
    REQUIRE(monitor.getCamera() != nullptr);
  }
}
#endif
