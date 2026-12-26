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
#include "zm_monitor.h"

// zmc and the readers lay out shared memory with the same slot size.

TEST_CASE("Shared memory slots fit an RGBA image, or the camera's if that is larger", "[Monitor]") {
  const size_t rgba = av_image_get_buffer_size(AV_PIX_FMT_RGBA, 1920, 1080, 32);
  // A YUV420P camera image is smaller than RGBA, which the decoder may hand over
  REQUIRE(Monitor::ShmSlotSize(1920, 1080, 1920 * 1080 * 3 / 2) == rgba);
  REQUIRE(Monitor::ShmSlotSize(1920, 1080, rgba + 100) == rgba + 100);
  // No size yet: nothing better to go on than the camera's
  REQUIRE(Monitor::ShmSlotSize(0, 0, 0) == 0);
}
