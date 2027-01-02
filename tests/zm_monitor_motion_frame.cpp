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

// Scaled motion detection: a monitor's MotionFrameWidth sets the size of the
// frame motion detection runs on. Covered here are the sizing math, that zones
// build at that size (privacy zones excepted, since they mask the capture), and
// that what a zone reports is brought back to the capture size, and that
// AnalyseFrame scales a full-size frame itself, as zma hands it one.

#include "zm_catch2.h"

#include "zm_config.h"
#include "zm_image.h"
#include "zm_monitor.h"
#include "zm_rgb.h"
#include "zm_zone.h"

#include <memory>
#include <string>
#include <vector>

namespace {

// The Monitor constructor strcmp()s config.event_close_mode and Image reads
// config.font_file_location; both are null without a database.
void EnsureConfig() {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
}

// A capture size and a MotionFrameWidth, without a database.
class MotionMonitor : public Monitor {
 public:
  MotionMonitor(unsigned int w, unsigned int h, unsigned int motion_w) : Monitor() {
    width = w;
    height = h;
    colours = ZM_COLOUR_GRAY8;
    motion_frame_width = motion_w;
    // >1 is what has a zone keep an RGB alarm highlight for the analysis image.
    savejpegs = 2;
  }
  void SetMotionFrameWidth(unsigned int motion_w) { motion_frame_width = motion_w; }
  const Image &Reference() const { return ref_image; }
};

std::shared_ptr<Monitor> MakeMotionMonitor(unsigned int w, unsigned int h, unsigned int motion_w) {
  return std::static_pointer_cast<Monitor>(std::make_shared<MotionMonitor>(w, h, motion_w));
}

// The size ReloadZones builds a motion zone at.
Zone::Dimensions MotionSize(unsigned int w, unsigned int h, unsigned int motion_w) {
  const auto size = Monitor::MotionFrameSize(motion_w, w, h);
  return {size.first, size.second};
}

// A full-frame active zone drawn in capture pixels, checked by alarmed pixels.
Zone::Spec FullFrameSpec(unsigned int w, unsigned int h) {
  Zone::Spec spec;
  spec.id = 1;
  spec.name = "yard";
  spec.type = Zone::ACTIVE;
  spec.coords = "0,0 " + std::to_string(w - 1) + ",0 "
      + std::to_string(w - 1) + "," + std::to_string(h - 1) + " "
      + "0," + std::to_string(h - 1);
  spec.alarm_rgb = 0x0000ff;  // red, stored BGR
  spec.check_method = Zone::ALARMED_PIXELS;
  spec.min_pixel_threshold = 10;
  spec.min_alarm_pixels = 1;
  return spec;
}

}  // namespace

TEST_CASE("Monitor::MotionFrameSize follows the capture aspect ratio", "[MotionFrame]") {
  using Size = std::pair<unsigned int, unsigned int>;

  SECTION("0 means the capture size") {
    REQUIRE(Monitor::MotionFrameSize(0, 3840, 2160) == Size(3840, 2160));
  }
  SECTION("never larger than the capture") {
    REQUIRE(Monitor::MotionFrameSize(3840, 3840, 2160) == Size(3840, 2160));
    REQUIRE(Monitor::MotionFrameSize(5000, 3840, 2160) == Size(3840, 2160));
  }
  SECTION("scaled down, height by the aspect ratio") {
    REQUIRE(Monitor::MotionFrameSize(1280, 3840, 2160) == Size(1280, 720));
    REQUIRE(Monitor::MotionFrameSize(640, 1920, 1080) == Size(640, 360));
    REQUIRE(Monitor::MotionFrameSize(540, 1080, 1920) == Size(540, 960));
  }
  SECTION("rounded down to even") {
    // 1278 * 2160 / 3840 = 718.9, rounded to even 718.
    REQUIRE(Monitor::MotionFrameSize(1279, 3840, 2160) == Size(1278, 718));
    REQUIRE(Monitor::MotionFrameSize(641, 1920, 1080) == Size(640, 360));
  }
  SECTION("never smaller than 2x2") {
    REQUIRE(Monitor::MotionFrameSize(1, 3840, 2160) == Size(2, 2));
  }
}

TEST_CASE("Zones build at the monitor's motion frame size", "[MotionFrame]") {
  EnsureConfig();
  auto monitor = MakeMotionMonitor(3840, 2160, 1280);

  SECTION("an active zone is built at the motion size") {
    std::vector<Zone> zones;
    Zone::Spec spec = FullFrameSpec(3840, 2160);
    REQUIRE(Zone::Build(monitor, spec, MotionSize(3840, 2160, 1280), zones));
    REQUIRE(zones.size() == 1);
    REQUIRE(zones[0].Size().width == 1280);
    REQUIRE(zones[0].Size().height == 720);
    REQUIRE(zones[0].getPgImage()->Width() == 1280);
    REQUIRE(zones[0].getPgImage()->Height() == 720);
  }

  SECTION("a privacy zone stays at the capture size") {
    std::vector<Zone> zones;
    Zone::Spec spec = FullFrameSpec(3840, 2160);
    spec.type = Zone::PRIVACY;
    REQUIRE(Zone::Build(monitor, spec, {3840, 2160}, zones));
    REQUIRE(zones.size() == 1);
    REQUIRE(zones[0].Size().width == 3840);
    REQUIRE(zones[0].Size().height == 2160);
  }
}

// Stats rows and PTZ tracking work in capture coordinates, so what a zone
// measured on a smaller motion frame is scaled back without changing the zone.
// This is the Zone::ScaleStats step both the primary and the feed path use.
TEST_CASE("A scaled zone's stats scale back to the capture size", "[MotionFrame]") {
  EnsureConfig();
  auto monitor = MakeMotionMonitor(3840, 2160, 1280);

  std::vector<Zone> zones;
  Zone::Spec spec = FullFrameSpec(3840, 2160);
  REQUIRE(Zone::Build(monitor, spec, MotionSize(3840, 2160, 1280), zones));
  REQUIRE(zones.size() == 1);
  Zone &zone = zones[0];
  REQUIRE(zone.Size().width == 1280);
  REQUIRE(zone.Size().height == 720);

  // Every pixel of a motion-sized delta differs, so the whole zone alarms.
  Image delta(1280, 720, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
  memset(delta.Buffer(), 255, delta.Size());

  REQUIRE(zone.CheckAlarms(&delta));
  // The zone measured on its own 1280x720 frame.
  REQUIRE(zone.GetStats().alarm_pixels_ == 1280u * 720u);
  REQUIRE(zone.AlarmImage() != nullptr);
  REQUIRE(zone.AlarmImage()->Width() == 1280);
  REQUIRE(zone.AlarmImage()->Height() == 720);

  // The 1280x720 frame is a ninth of the 3840x2160 capture, so the count scales
  // up by nine. The zone itself is left measuring on the motion frame.
  const ZoneStats scaled = Zone::ScaleStats(zone.GetStats(), zone.Size(), {3840, 2160});
  REQUIRE(scaled.alarm_pixels_ == 3840u * 2160u);
  REQUIRE(zone.GetStats().alarm_pixels_ == 1280u * 720u);
}

// zma and the live path both hand AnalyseFrame the decoded frame at the capture
// size, while the zones are built at the motion size. AnalyseFrame scales the
// frame down itself; without that every zone skips the larger delta and the
// frame scores 0, which zma then writes back over the event's scores.
TEST_CASE("AnalyseFrame scales a capture-size frame to the motion size", "[MotionFrame]") {
  EnsureConfig();
  auto owner = std::make_shared<MotionMonitor>(640, 360, 320);
  auto monitor = std::static_pointer_cast<Monitor>(owner);

  std::vector<Zone> zones;
  REQUIRE(Zone::Build(monitor, FullFrameSpec(640, 360), MotionSize(640, 360, 320), zones));
  REQUIRE(zones[0].Size().width == 320);
  monitor->SetZones(std::move(zones));

  Image frame(640, 360, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
  memset(frame.Buffer(), 0, frame.Size());
  Event::StringSet zone_set;

  // The first frame seeds the reference, at the motion size.
  REQUIRE(monitor->AnalyseFrame(frame, zone_set) == 0);
  REQUIRE(owner->Reference().Width() == 320);
  REQUIRE(owner->Reference().Height() == 180);

  // A 200x100 lit block at capture size is 100x50 on the motion frame.
  for (unsigned int y = 100; y < 200; y++)
    memset(frame.Buffer(0, y) + 200, 255, 200);
  REQUIRE(monitor->AnalyseFrame(frame, zone_set) > 0);
  REQUIRE(zone_set.count("yard") == 1);
  const Zone &zone = monitor->Zones()[0];
  REQUIRE(zone.GetStats().alarm_pixels_ >= 90 * 45);
  REQUIRE(zone.GetStats().alarm_pixels_ <= 110 * 55);

  SECTION("the alarmed zone's highlight is laid over a capture-size image") {
    Image analysis(640, 360, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
    memset(analysis.Buffer(), 0, analysis.Size());
    monitor->OverlayZoneHighlights(analysis);
    // The highlight is the zone's alarm colour inside the block, nothing far outside it.
    const uint8_t *inside = analysis.Buffer(300, 150);
    REQUIRE((inside[0] or inside[1] or inside[2]));
    const uint8_t *outside = analysis.Buffer(20, 20);
    REQUIRE((!outside[0] and !outside[1] and !outside[2]));
  }

  SECTION("a changed MotionFrameWidth re-seeds the reference at the new size") {
    owner->SetMotionFrameWidth(160);
    REQUIRE(monitor->AnalyseFrame(frame, zone_set) == 0);
    REQUIRE(owner->Reference().Width() == 160);
    REQUIRE(owner->Reference().Height() == 90);
  }
}
