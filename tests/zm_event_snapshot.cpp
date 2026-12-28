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
#include "zm_event.h"
#include "zm_image.h"
#include "zm_monitor.h"
#include "zm_packet.h"
#include "zm_signal.h"

#include <cstdlib>
#include <string>
#include <sys/stat.h>
#include <vector>

namespace {

// Events write their pictures under a directory of their own. There is no
// database here: with zm_terminate set the event is given a fallback id at
// once, and its thread stops after making the directory.
class Settings {
 public:
  Settings() : dir_events_(staticConfig.DIR_EVENTS), config_(config), terminate_(zm_terminate) {
    char dir[] = "/tmp/zm_event_snapshot_XXXXXX";
    REQUIRE(mkdtemp(dir) != nullptr);
    dir_ = dir;
    staticConfig.DIR_EVENTS = dir_;
    if (!config.font_file_location) config.font_file_location = "";
    if (!config.event_close_mode) config.event_close_mode = "idle";
    config.jpeg_file_quality = 70;
    config.jpeg_alarm_file_quality = 75;
    config.timestamp_on_capture = true;
    zm_terminate = true;
  }
  ~Settings() {
    staticConfig.DIR_EVENTS = dir_events_;
    config = config_;
    zm_terminate = terminate_;
    if (system(("rm -rf " + dir_).c_str())) {}
  }

 private:
  std::string dir_;
  std::string dir_events_;
  Config config_;
  bool terminate_;
};

class SnapshotMonitor : public Monitor {
 public:
  using Data = SharedData;
  explicit SnapshotMonitor(SharedData *data) : Monitor() {
    shared_data = data;
    savejpegs = 0;
    videowriter = DISABLED;
  }
  ~SnapshotMonitor() { shared_data = nullptr; }
};

SystemTimePoint At(int frame) {
  return SystemTimePoint(Seconds(1700000000)) + Milliseconds(100 * frame);
}

class SnapshotEvent : public Event {
 public:
  SnapshotEvent(Monitor *monitor, SystemTimePoint counting_boundary = SystemTimePoint())
      : Event(monitor, monitor->GetPacketQueue()->get_video_it(false), At(0), "Motion", {}, counting_boundary) {
    thread_.join();
  }
  // Width of the picture in the file, 0 when there is no file
  int SnapshotWidth() const { return Width(snapshot_file); }
  int AlarmWidth() const { return Width(alarm_file); }

 private:
  static int Width(const std::string &file) {
    struct stat st = {};
    if (stat(file.c_str(), &st) != 0) return 0;
    Image image;
    REQUIRE(image.ReadJpeg(file, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB));
    return image.Width();
  }
};

constexpr int kFull = 640;
constexpr int kSub = 160;

Image *Picture(int width) {
  Image *image = new Image(width, width * 3 / 4, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
  image->Clear();
  return image;
}

// A main stream packet: with its own picture when it was decoded, and with an
// analysis image when motion was found on the secondary stream.
std::shared_ptr<ZMPacket> Packet(int frame, int score, bool decoded, bool analysis_image) {
  auto packet = std::make_shared<ZMPacket>();
  packet->timestamp = At(frame);
  packet->score = score;
  if (decoded) packet->image = Picture(kFull);
  if (analysis_image) packet->analysis_image = Picture(kSub);
  return packet;
}

}  // namespace

// With Analysis Source Secondary and Decoding On Demand an event that starts
// between two main stream keyframes has no full picture yet, and anything that
// asked for its snapshot got a 404 until the next keyframe.
TEST_CASE("Event snapshot comes from the analysis image until there is a full picture", "[Event][snapshot]") {
  Settings settings;
  SnapshotMonitor::Data data = {};
  SnapshotMonitor monitor(&data);

  SECTION("the first motion frame writes it, the next full picture replaces it") {
    SnapshotEvent event(&monitor);
    event.AddFrame(Packet(1, 0, false, false));
    REQUIRE(event.SnapshotWidth() == 0);

    event.AddFrame(Packet(2, 50, false, true));
    REQUIRE(event.SnapshotWidth() == kSub);
    REQUIRE(event.AlarmWidth() == kSub);

    // A lower score than the frame before, which a full picture has to beat
    // only when it replaces another full picture
    event.AddFrame(Packet(3, 10, true, false));
    REQUIRE(event.SnapshotWidth() == kFull);
    REQUIRE(event.AlarmWidth() == kFull);
  }

  SECTION("an analysis image does not replace a full picture") {
    SnapshotEvent event(&monitor);
    event.AddFrame(Packet(1, 0, true, false));
    REQUIRE(event.SnapshotWidth() == kFull);
    event.AddFrame(Packet(2, 50, false, true));
    REQUIRE(event.SnapshotWidth() == kFull);
  }

  SECTION("frames shared with the event before it count too") {
    // They score 0 here, so there is no alarm image, but they do show motion
    SnapshotEvent event(&monitor, At(5));
    event.AddFrame(Packet(2, 50, false, true));
    REQUIRE(event.SnapshotWidth() == kSub);
    REQUIRE(event.AlarmWidth() == 0);
  }
}
