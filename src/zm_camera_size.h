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


#ifndef ZM_CAMERA_SIZE_H
#define ZM_CAMERA_SIZE_H

#include <cstddef>

// The size of a camera's picture, before the monitor rotates it.
struct CameraSize {
  unsigned int width = 0;
  unsigned int height = 0;

  bool Known() const { return width and height; }
  bool operator==(const CameraSize &o) const { return width == o.width and height == o.height; }
  bool operator!=(const CameraSize &o) const { return !(*this == o); }
};

enum class SizeDecision {
  Keep,    // carry on at the stored size
  Adopt,   // take the camera's size
  Reject,  // the camera reports a size that can't be used
};

// The camera chooses these numbers, so check them against what the Width and
// Height columns can hold and what ffmpeg can allocate.
bool UsableCameraSize(CameraSize size);

SizeDecision DecideCameraSize(bool automatic, CameraSize stored, CameraSize detected);

// Bytes for one picture in shared memory: RGBA, the largest format carried, with
// 32-byte aligned rows. 0 when the size is not valid.
size_t ImageSlotBytes(unsigned int width, unsigned int height);

#endif  // ZM_CAMERA_SIZE_H
