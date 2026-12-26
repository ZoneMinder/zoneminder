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

#include "zm_camera_size.h"

TEST_CASE("An Auto monitor takes a usable size that differs from its own", "[CameraSize]") {
  CHECK(DecideCameraSize(true, {0, 0}, {1920, 1080}) == SizeDecision::Adopt);
  CHECK(DecideCameraSize(true, {640, 480}, {1920, 1080}) == SizeDecision::Adopt);
  CHECK(DecideCameraSize(true, {1920, 1080}, {1920, 1080}) == SizeDecision::Keep);
}

TEST_CASE("A manual monitor keeps its size whatever the camera sends", "[CameraSize]") {
  CHECK(DecideCameraSize(false, {640, 480}, {1920, 1080}) == SizeDecision::Keep);
  CHECK(DecideCameraSize(false, {0, 0}, {1920, 1080}) == SizeDecision::Keep);
}

TEST_CASE("A size the database or ffmpeg can't hold is rejected", "[CameraSize]") {
  CHECK(DecideCameraSize(true, {640, 480}, {0, 1080}) == SizeDecision::Reject);
  CHECK(DecideCameraSize(true, {640, 480}, {65536, 16}) == SizeDecision::Reject);
  CHECK_FALSE(UsableCameraSize({65535, 65535}));  // av_image_check_size refuses it
  CHECK(UsableCameraSize({7680, 4320}));
}

TEST_CASE("An image slot holds an RGBA picture with 32-byte rows", "[CameraSize]") {
  CHECK(ImageSlotBytes(3840, 2160) == 3840u * 2160u * 4u);
  CHECK(ImageSlotBytes(30, 2) == 128u * 2u);
  CHECK(ImageSlotBytes(0, 0) == 0u);
}
