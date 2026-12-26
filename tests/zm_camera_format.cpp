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
#include "zm_ffmpeg.h"
#include "zm_monitor.h"

// A monitor with Width/Height 0 takes its size from the camera once it is open.
// Camera::FinalizeFormat() decides that, and sizes the camera's image from it,
// which is what connect() sizes shared memory from.

namespace {

class OpenedCamera : public Camera {
 public:
  OpenedCamera(const Monitor *monitor, unsigned int width, unsigned int height)
    : Camera(monitor, FFMPEG_SRC, width, height, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA,
             -1, -1, -1, -1, true, false) {}
  int PreCapture() override { return 0; }
  int Capture(std::shared_ptr<ZMPacket> &) override { return 0; }
  int PostCapture() override { return 0; }
  int Close() override { return 0; }
};

}  // namespace

TEST_CASE("A camera with no size takes the size the camera sends") {
  Monitor monitor;
  OpenedCamera camera(&monitor, 0, 0);
  REQUIRE(camera.ImageSize() == 0);

  REQUIRE(camera.FinalizeFormat(1920, 1080, AV_PIX_FMT_YUV420P));
  REQUIRE(camera.Width() == 1920);
  REQUIRE(camera.Height() == 1080);
  // The monitor's colours still choose the image format, not the camera's
  REQUIRE(camera.PixelFormat() == AV_PIX_FMT_RGBA);
  REQUIRE(camera.ImageSize() == static_cast<unsigned long long>(
            av_image_get_buffer_size(AV_PIX_FMT_RGBA, 1920, 1080, 1)));
}

TEST_CASE("A camera with a size keeps it whatever the camera sends") {
  Monitor monitor;
  OpenedCamera camera(&monitor, 640, 480);
  const unsigned long long image_size = camera.ImageSize();

  REQUIRE_FALSE(camera.FinalizeFormat(1920, 1080, AV_PIX_FMT_YUV420P));
  REQUIRE(camera.Width() == 640);
  REQUIRE(camera.Height() == 480);
  REQUIRE(camera.ImageSize() == image_size);
}

TEST_CASE("A camera with no size stays unsized when the camera reports none") {
  Monitor monitor;
  OpenedCamera camera(&monitor, 0, 0);

  REQUIRE_FALSE(camera.FinalizeFormat(0, 0, AV_PIX_FMT_YUV420P));
  REQUIRE(camera.Width() == 0);
  REQUIRE(camera.ImageSize() == 0);
}
