/*
 * This file is part of the ZoneMinder Project. See AUTHORS file for contributors.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

#include "zm_catch2.h"

#include "zm_stream.h"

#include "zm_config.h"
#include "zm_image.h"
#include "zm_swscale.h"

#include <sys/stat.h>
#include <unistd.h>

#include <cstdlib>
#include <string>
#include <vector>

namespace {

// Minimal concrete StreamBase so the base constructor, openComms() and the
// destructor can be exercised without a monitor, a database or shared memory.
class TestStream : public StreamBase {
 public:
  void runStream() override {}
  int currentScale() const { return scale; }

 protected:
  void processCommand(const CmdMsg *) override {}
};

}  // namespace

TEST_CASE("StreamBase comms are named after the stream's owner") {
  // ajax/stream.php reaches a zms only through these names
  // (zmsSocketPath() in web/includes/functions.php builds the same ones), so
  // a request from another user, who gets another owner id, finds no socket.
  char dir_template[] = "/tmp/zm.stream_owner.XXXXXX";
  REQUIRE(mkdtemp(dir_template) != nullptr);
  const std::string dir(dir_template);
  const std::string saved_socks = staticConfig.PATH_SOCKS;
  staticConfig.PATH_SOCKS = dir;

  auto exists = [](const std::string &path) {
    struct stat st;
    return stat(path.c_str(), &st) == 0;
  };

  {
    TestStream stream;
    stream.setStreamQueue(4242);
    stream.setStreamOwner(7);
    stream.openComms();
    REQUIRE(exists(dir + "/zms-004242-7s.sock"));
    REQUIRE(exists(dir + "/zms-004242-7.lock"));
    REQUIRE_FALSE(exists(dir + "/zms-004242s.sock"));

    // Another owner on the same connkey gets its own lock and socket instead
    // of waiting on this stream's lock and then taking over its socket.
    TestStream other;
    other.setStreamQueue(4242);
    other.setStreamOwner(8);
    other.openComms();
    REQUIRE(exists(dir + "/zms-004242-8s.sock"));
    REQUIRE(exists(dir + "/zms-004242-7s.sock"));
  }

  {
    TestStream stream;
    stream.setStreamQueue(4242);
    stream.openComms();
    REQUIRE(exists(dir + "/zms-004242-0s.sock"));
  }

  staticConfig.PATH_SOCKS = saved_socks;
  for (const char *name : {"zms-004242-7.lock", "zms-004242-8.lock", "zms-004242-0.lock",
                           "zms-004242-7s.sock", "zms-004242-8s.sock", "zms-004242-0s.sock"}) {
    unlink((dir + "/" + name).c_str());
  }
  rmdir(dir.c_str());
}

// A CMD_SCALE command carries a 16-bit scale straight from ajax/stream.php,
// and zms passed it to Image::Scale() unbounded: 65535 on a 640x480 monitor
// asked for a 419430x314572 image and corrupted the heap.
// refs GHSA-pjr7-cv5q-w945
TEST_CASE("StreamBase::clampScale bounds the scale a client can ask for") {
  REQUIRE(StreamBase::clampScale(0) == ZM_SCALE_BASE);
  REQUIRE(StreamBase::clampScale(-5) == ZM_SCALE_BASE);
  REQUIRE(StreamBase::clampScale(1) == 1);
  REQUIRE(StreamBase::clampScale(50) == 50);
  REQUIRE(StreamBase::clampScale(1600) == 1600);
  REQUIRE(StreamBase::clampScale(1601) == 1600);
  REQUIRE(StreamBase::clampScale(19608) == 1600);
  REQUIRE(StreamBase::clampScale(65535) == 1600);
}

TEST_CASE("StreamBase::setStreamScale clamps the scale") {
  TestStream stream;
  stream.setStreamScale(65535);
  REQUIRE(stream.currentScale() == 1600);
  stream.setStreamScale(0);
  REQUIRE(stream.currentScale() == ZM_SCALE_BASE);
  stream.setStreamScale(-1);
  REQUIRE(stream.currentScale() == ZM_SCALE_BASE);
  stream.setStreamScale(200);
  REQUIRE(stream.currentScale() == 200);
}

TEST_CASE("Image::Scale refuses a factor that gives an invalid size", "[Image]") {
  // Image::Initialise() dereferences config.font_file_location, which is null
  // without a zm.conf.
  if (!config.font_file_location) config.font_file_location = "";

  SECTION("a factor too large for ffmpeg leaves the image as it was") {
    // 64x48 at 65535 would be 41942x31456, past av_image_check_size().
    Image image(64, 48, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA);
    image.Scale(65535u);
    REQUIRE(image.Width() == 64);
    REQUIRE(image.Height() == 48);
  }

  SECTION("a factor that shrinks the image to nothing leaves it as it was") {
    Image image(64, 48, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA);
    image.Scale(1u);
    REQUIRE(image.Width() == 64);
    REQUIRE(image.Height() == 48);
  }

  SECTION("the largest scale a client can ask for still scales") {
    Image image(64, 48, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA);
    image.Scale(1600u);  // 16x, the clamp
    REQUIRE(image.Width() == 64 * 16);
    REQUIRE(image.Height() == 48 * 16);
  }

  SECTION("a normal factor still scales") {
    Image image(64, 48, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA);
    image.Scale(50u);
    REQUIRE(image.Width() == 32);
    REQUIRE(image.Height() == 24);
  }
}

// prepareImage() takes the scaled size times the zoom to Scale(w, h), which
// allocated and converted whatever it was given: a 3840x2160 frame at scale
// 1600 with one CMD_ZOOMIN asked for 61440x34560. refs GHSA-pjr7-cv5q-w945
TEST_CASE("Image::Scale to a width and height refuses an invalid size", "[Image]") {
  if (!config.font_file_location) config.font_file_location = "";

  SECTION("a size too large for ffmpeg leaves the image as it was") {
    Image image(64, 48, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA);
    image.Scale(61440u, 34560u);
    REQUIRE(image.Width() == 64);
    REQUIRE(image.Height() == 48);
    REQUIRE(image.Size() == 64 * 48 * 4);
  }

  SECTION("a size of nothing leaves the image as it was") {
    Image image(64, 48, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA);
    image.Scale(0u, 48u);
    REQUIRE(image.Width() == 64);
    REQUIRE(image.Height() == 48);
    image.Scale(64u, 0u);
    REQUIRE(image.Width() == 64);
    REQUIRE(image.Height() == 48);
  }

  SECTION("a normal size still scales") {
    Image image(64, 48, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA);
    image.Scale(128u, 96u);
    REQUIRE(image.Width() == 128);
    REQUIRE(image.Height() == 96);
    REQUIRE(image.Size() == 128 * 96 * 4);
  }
}

TEST_CASE("SWScale::Convert keeps a narrower output inside its buffer", "[Image]") {
  // What a zoomed stream at scale 1 asks for: 1280x720 down to 12x7. The input
  // width is a multiple of 32 and the output width is not.
  const unsigned int width = 1280, height = 720, new_width = 12, new_height = 7, colours = 4;
  const size_t out_size = static_cast<size_t>(new_width) * new_height * colours;
  const size_t guard_size = 256;
  std::vector<uint8_t> in(static_cast<size_t>(width) * height * colours, 0x40);
  std::vector<uint8_t> out(out_size + guard_size, 0xAA);

  SWScale swscale;
  REQUIRE(swscale.init());
  REQUIRE(swscale.Convert(in.data(), in.size(), out.data(), out_size,
        AV_PIX_FMT_RGBA, AV_PIX_FMT_RGBA, width, height, new_width, new_height) == 0);

  size_t overwritten = 0;
  for (size_t i = out_size; i < out.size(); i++) {
    if (out[i] != 0xAA) overwritten++;
  }
  REQUIRE(overwritten == 0);
}
