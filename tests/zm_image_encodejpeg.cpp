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

#include "zm_config.h"
#include "zm_image.h"

#include <algorithm>
#include <cstdint>
#include <vector>

// A JPEG larger than the caller's buffer, e.g. zms mode=single at a large
// scale=, was copied past the end of the buffer. EncodeJpeg now drops it and
// returns false. refs GHSA-6cvg-whpc-m9cp
TEST_CASE("Image::EncodeJpeg refuses a JPEG larger than its buffer", "[image]") {
  Image::Deinitialise();
  config.font_file_location = "data/fonts/04_valid.zmfnt";
  Image::Initialise();
  const int quality = 100;
  const JOCTET fill = 0xA5;
  const size_t guard = 64 * 1024;

  // The images wrap caller-owned noise, as Buffer() is read-only here.
  uint32_t seed = 12345;
  auto noise = [&seed](size_t n) {
    std::vector<uint8_t> v(n);
    for (size_t i = 0; i < n; i++) {
      seed = seed * 1103515245 + 12345;
      v[i] = static_cast<uint8_t>(seed >> 16);
    }
    return v;
  };
  std::vector<uint8_t> rgb_pixels = noise(256 * 256 * 3);
  std::vector<uint8_t> gray_pixels = noise(256 * 256);
  Image rgb(256, 256, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB, rgb_pixels.data());
  Image gray(256, 256, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE, gray_pixels.data());

  for (const Image *image : {&rgb, &gray}) {
    INFO((image == &rgb ? "RGB24" : "GRAY8"));
    std::vector<JOCTET> big(4 << 20);
    int full = 0;
    REQUIRE(image->EncodeJpeg(big.data(), big.size(), &full, quality));
    REQUIRE(full > 16384);
    const size_t full_bytes = static_cast<size_t>(full);

    // Too small: refused, nothing written past the end, size 0.
    std::vector<JOCTET> small(16384 + guard, fill);
    int size = 1;
    CHECK_FALSE(image->EncodeJpeg(small.data(), 16384, &size, quality));
    CHECK(size == 0);
    CHECK(std::all_of(small.begin() + 16384, small.end(), [fill](JOCTET b) { return b == fill; }));

    // One byte short of the full JPEG, which ends in the last partial block.
    std::vector<JOCTET> almost(full_bytes - 1 + guard, fill);
    size = 1;
    CHECK_FALSE(image->EncodeJpeg(almost.data(), full_bytes - 1, &size, quality));
    CHECK(size == 0);
    CHECK(std::all_of(almost.begin() + (full_bytes - 1), almost.end(), [fill](JOCTET b) { return b == fill; }));

    // Exactly the right size still encodes, and the same bytes as before: the
    // cached compressor is fine after a refused encode.
    std::vector<JOCTET> exact(full_bytes);
    size = 0;
    REQUIRE(image->EncodeJpeg(exact.data(), exact.size(), &size, quality));
    CHECK(size == full);
    CHECK(std::equal(exact.begin(), exact.end(), big.begin()));
  }
}

// libjpeg rejects a 0x0 image ("Empty JPEG image") and its error handler
// longjmps. EncodeJpeg must have set the jump buffer, or the jump lands in a
// stale frame and zms crashes.
TEST_CASE("Image::EncodeJpeg returns false for an image libjpeg rejects", "[image]") {
  if (!config.font_file_location) config.font_file_location = "";
  Image empty(0, 0, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
  std::vector<JOCTET> out(1 << 16);
  int size = 0;
  CHECK_FALSE(empty.EncodeJpeg(out.data(), out.size(), &size, 95));

  // The encoder is left usable for the next image.
  std::vector<uint8_t> pixels(64 * 32 * 3, 128);
  Image image(64, 32, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB, pixels.data());
  CHECK(image.EncodeJpeg(out.data(), out.size(), &size, 95));
  CHECK(size > 0);
}
