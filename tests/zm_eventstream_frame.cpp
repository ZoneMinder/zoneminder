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

#include "zm_config.h"
#include "zm_eventstream.h"
#include "zm_image.h"
#include "zm_monitor.h"

#include <cstdio>
#include <cstdlib>
#include <fstream>
#include <iterator>
#include <memory>
#include <string>
#include <utility>

#include <unistd.h>

namespace {

// Gives a test a loaded event, its frame files and sendFrame without a database.
class FrameEventStream : public EventStream {
 public:
  using EventStream::sendFrame;
  void load(const std::string &dir, int count) {
    event_data = new EventData();
    event_data->start_time = SystemTimePoint(Seconds(1000));
    event_data->end_time = event_data->start_time + Milliseconds(100) * count;
    event_data->duration = Milliseconds(100) * count;
    event_data->frame_count = count;
    for (int i = 0; i < count; i++) {
      event_data->frames.emplace_back(i + 1, event_data->start_time + Milliseconds(100) * i,
                                      Milliseconds(100) * i, Milliseconds(100), true);
    }
    event_data->path = dir;
    event_data->SaveJPEGs = 1;
    setStreamType(STREAM_JPEG);
    scale = 50;
  }
  void at(int id) { curr_frame_id = id; }

  // One second of video from a file, recorded at the given size by a monitor
  // whose size is now something else.
  void loadVideo(const char *file, unsigned int event_width, unsigned int event_height,
                 std::shared_ptr<Monitor> now) {
    load("", 1);
    event_data->Orientation = Monitor::ROTATE_0;
    event_data->width = event_width;
    event_data->height = event_height;
    monitor = now;
    ffmpeg_input = new FFmpeg_Input();
    REQUIRE(ffmpeg_input->Open(file) > 0);
    scale = 100;
  }
  using EventStream::loadFrameImage;

  void useMonitor(std::shared_ptr<Monitor> m) {
    monitor = m;
    setStreamType(STREAM_SINGLE);
    scale = 100;
  }
  using EventStream::sendTextFrame;
};

class SizedMonitor : public Monitor {
 public:
  SizedMonitor(unsigned int w, unsigned int h) : Monitor() {
    width = w;
    height = h;
    colours = ZM_COLOUR_RGB32;
    label_size = 2;
  }
};

// What a call writes to stdout, through a temporary file.
template <typename F>
std::string CaptureStdout(F f) {
  char path[] = "/tmp/zm_test_stdout_XXXXXX";
  int fd = mkstemp(path);
  REQUIRE(fd >= 0);
  fflush(stdout);
  int saved = dup(fileno(stdout));
  dup2(fd, fileno(stdout));
  f();
  fflush(stdout);
  dup2(saved, fileno(stdout));
  close(saved);
  close(fd);
  std::ifstream in(path, std::ios::binary);
  std::string out((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());
  unlink(path);
  return out;
}

}  // namespace

TEST_CASE("A frame JPEG that will not decode is not sent as the previous frame", "[EventStreamFrame]") {
  // ReadJpeg's result was ignored, so a stored frame with a bad header (a file
  // left full of zeros after a power cut) sent whatever the reused image held:
  // the frame before it, or an empty image for the first.
  config.font_file_location = "data/fonts/04_valid.zmfnt";
  staticConfig.capture_file_format = "%s/%05d-capture.jpg";

  char dir[] = "/tmp/zm_test_event_XXXXXX";
  REQUIRE(mkdtemp(dir) != nullptr);
  const std::string good = std::string(dir) + "/00001-capture.jpg";
  const std::string bad = std::string(dir) + "/00002-capture.jpg";

  Image frame(64, 48, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
  frame.Clear();
  REQUIRE(frame.WriteJpeg(good.c_str(), 90));
  {
    std::ofstream zeros(bad, std::ios::binary);
    zeros << std::string(64, '\0');
  }

  FrameEventStream stream;
  stream.load(dir, 2);

  stream.at(1);
  const std::string first = CaptureStdout([&] { stream.sendFrame(Microseconds(0)); });
  stream.at(2);
  const std::string second = CaptureStdout([&] { stream.sendFrame(Microseconds(0)); });
  unlink(good.c_str());
  unlink(bad.c_str());
  rmdir(dir);

  CHECK_FALSE(first.empty());
  CHECK(second != first);
}

TEST_CASE("A frame whose JPEG does not fit its buffer is sent as an empty part", "[EventStreamFrame]") {
  // The send buffer is sized to the raw image, and an 8x8 frame's JPEG headers
  // alone are larger. EncodeJpeg then reports 0 bytes, and fwrite of 0 bytes
  // returns 0, which sendFrame took for a dropped connection: playback ended
  // at the first such frame instead of skipping it.
  config.font_file_location = "data/fonts/04_valid.zmfnt";
  staticConfig.capture_file_format = "%s/%05d-capture.jpg";

  char dir[] = "/tmp/zm_test_event_XXXXXX";
  REQUIRE(mkdtemp(dir) != nullptr);
  const std::string tiny = std::string(dir) + "/00001-capture.jpg";
  Image frame(16, 16, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
  frame.Clear();
  REQUIRE(frame.WriteJpeg(tiny.c_str(), 90));

  FrameEventStream stream;
  stream.load(dir, 1);  // scale 50: an 8x8 frame, 192 bytes raw
  stream.at(1);
  bool sent = false;
  const std::string out = CaptureStdout([&] { sent = stream.sendFrame(Microseconds(0)); });
  unlink(tiny.c_str());
  rmdir(dir);

  CHECK(sent);
  CHECK(out.find("Content-Length: 0\r\n\r\n") != std::string::npos);
}

TEST_CASE("An event plays at the size it was recorded at", "[EventStreamFrame]") {
  using Size = std::pair<int, int>;
  CHECK(EventStream::PlaybackSize(640, 480, 1920, 1080) == Size(640, 480));
  // Events from before the size was stored fall back to the monitor's.
  CHECK(EventStream::PlaybackSize(0, 0, 1920, 1080) == Size(1920, 1080));
  CHECK(EventStream::PlaybackSize(640, 0, 1920, 1080) == Size(1920, 1080));
}

TEST_CASE("A video frame is not stretched to the monitor's new size", "[EventStreamFrame]") {
  // zms scaled every video frame to the monitor's current size, so after a
  // resolution change the older events played squashed or stretched.
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";

  FrameEventStream stream;
  stream.loadVideo("data/mp4/video-only.mp4", 160, 120, std::make_shared<SizedMonitor>(320, 180));
  stream.at(1);

  std::unique_ptr<Image> owned;
  int pre_scaled_by = 0;
  bool failed = false;
  Image *image = stream.loadFrameImage(owned, pre_scaled_by, failed);
  REQUIRE_FALSE(failed);
  REQUIRE(image != nullptr);
  CHECK(image->Width() == 160);
  CHECK(image->Height() == 120);
}

TEST_CASE("A text frame has a size when the monitor has none yet", "[EventStreamFrame]") {
  // zms sends "Not connected" for a camera that has never been seen. At 0x0 the
  // image size wrapped to 4GB, and encoding it as a JPEG crashed.
  config.font_file_location = "data/fonts/04_valid.zmfnt";

  const auto text_frame_size = [](unsigned int width, unsigned int height) {
    FrameEventStream stream;
    stream.useMonitor(std::make_shared<SizedMonitor>(width, height));
    std::string out = CaptureStdout([&] { CHECK(stream.sendTextFrame("Not connected")); });

    const size_t start = out.find("\xff\xd8");
    REQUIRE(start != std::string::npos);
    Image sent;
    REQUIRE(sent.DecodeJpeg(reinterpret_cast<const uint8_t *>(out.data()) + start, out.size() - start,
                            ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB));
    return std::make_pair(sent.Width(), sent.Height());
  };

  CHECK(text_frame_size(0, 0) == std::make_pair(640u, 480u));
  CHECK(text_frame_size(320, 240) == std::make_pair(320u, 240u));
}
