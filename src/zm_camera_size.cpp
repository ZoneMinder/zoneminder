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


#include "zm_camera_size.h"

#include "zm_ffmpeg.h"

#include <cstdint>

bool UsableCameraSize(CameraSize size) {
  return size.Known()
         and size.width <= UINT16_MAX and size.height <= UINT16_MAX
         and av_image_check_size(size.width, size.height, 0, nullptr) >= 0;
}

SizeDecision DecideCameraSize(bool automatic, CameraSize stored, CameraSize detected) {
  if (!automatic or detected == stored) return SizeDecision::Keep;
  return UsableCameraSize(detected) ? SizeDecision::Adopt : SizeDecision::Reject;
}

size_t ImageSlotBytes(unsigned int width, unsigned int height) {
  if (!width or !height) return 0;
  const int size = av_image_get_buffer_size(AV_PIX_FMT_RGBA, width, height, 32);
  return size > 0 ? size : 0;
}
