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

#include "zm_mpeg.h"

#include "zm_rgb.h"

#include <chrono>
#include <thread>
#include <vector>

namespace {

// Lets the test see which frame the stream kept for its encoder thread.
class TestVideoStream : public VideoStream {
 public:
  TestVideoStream(const char *filename, const char *format, int width, int height) :
    VideoStream(filename, format, 100000, 10.0, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA, width, height) {}
  int keptSize() const { return buffer_copy_used; }
  int keptByte() {
    pthread_mutex_lock(buffer_copy_lock);
    int byte = buffer_copy ? buffer_copy[0] : -1;
    pthread_mutex_unlock(buffer_copy_lock);
    return byte;
  }
};

// Time for the encoder thread, which runs at the stream's 10 fps, to take
// the frame it was last given.
void letTheEncoderRun() {
  std::this_thread::sleep_for(std::chrono::milliseconds(300));
}

}  // namespace

// zms in mode=mpeg opens the encoder for the size of the first frame it
// sends. A CMD_SCALE after that changes the size of the frames, and each one
// was copied whole into buffers allocated for the first: 64x48 then 128x96
// wrote 49152 bytes into 12288. Run under AddressSanitizer to see the write.
// refs GHSA-pjr7-cv5q-w945
TEST_CASE("VideoStream refuses a frame of another size than it was opened for") {
  const auto *asf = av_guess_format("asf", nullptr, nullptr);
  if (!asf or !avcodec_find_encoder(asf->video_codec)) {
    WARN("This ffmpeg has no asf encoder, nothing tested");
    return;
  }

  // One stream only: ActuallyEncodeFrame keeps its scaler in a static, set up
  // for the first stream's size.
  TestVideoStream stream("/dev/null", "asf", 64, 48);
  REQUIRE(stream.OpenStream());

  const std::vector<uint8_t> opened_size(64 * 48 * 4, 0x10);
  const std::vector<uint8_t> larger(128 * 96 * 4, 0x41);
  const std::vector<uint8_t> smaller(32 * 24 * 4, 0x42);
  const std::vector<uint8_t> opened_size_again(64 * 48 * 4, 0x20);

  stream.EncodeFrame(opened_size.data(), opened_size.size());
  REQUIRE(stream.keptSize() == 64 * 48 * 4);
  REQUIRE(stream.keptByte() == 0x10);
  letTheEncoderRun();

  // The scale went from 100 to 200.
  stream.EncodeFrame(larger.data(), larger.size());
  REQUIRE(stream.keptSize() == 64 * 48 * 4);
  REQUIRE(stream.keptByte() == 0x10);
  letTheEncoderRun();

  // Too few bytes are not a picture of this size either.
  stream.EncodeFrame(smaller.data(), smaller.size());
  REQUIRE(stream.keptSize() == 64 * 48 * 4);
  REQUIRE(stream.keptByte() == 0x10);
  letTheEncoderRun();

  // Back at the first scale the stream carries on.
  stream.EncodeFrame(opened_size_again.data(), opened_size_again.size());
  REQUIRE(stream.keptSize() == 64 * 48 * 4);
  REQUIRE(stream.keptByte() == 0x20);
  letTheEncoderRun();
}
