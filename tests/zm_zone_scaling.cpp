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
#include "zm_monitor.h"
#include "zm_rgb.h"
#include "zm_zone.h"

#include <climits>
#include <memory>
#include <vector>

// Zones built for a smaller analysis stream (motion detection on the secondary
// stream, recording on the main one). The same zone rows must cover the same
// part of the picture and alarm on the same motion at either size.
namespace {

void EnsureConfig() {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
}

class TestMonitor : public Monitor {
 public:
  TestMonitor(unsigned int w, unsigned int h) : Monitor() {
    width = w;
    height = h;
    colours = ZM_COLOUR_GRAY8;
    savejpegs = 0;
  }
};

std::shared_ptr<Monitor> MakeMonitor(unsigned int w, unsigned int h) {
  return std::static_pointer_cast<Monitor>(std::make_shared<TestMonitor>(w, h));
}

// Exposes the converted limits, which Zone keeps protected.
class ZoneProbe : public Zone {
 public:
  explicit ZoneProbe(const Zone &zone) : Zone(zone) {}
  int MinAlarmPixels() const { return min_alarm_pixels; }
  int MaxAlarmPixels() const { return max_alarm_pixels; }
  int MinFilterPixels() const { return min_filter_pixels; }
  int MaxFilterPixels() const { return max_filter_pixels; }
  int MinBlobPixels() const { return min_blob_pixels; }
  int MaxBlobPixels() const { return max_blob_pixels; }
  Vector2 FilterBox() const { return filter_box; }
  int MinPixelThreshold() const { return min_pixel_threshold; }
  int MinBlobs() const { return min_blobs; }
};

Zone::Spec PixelSpec() {
  Zone::Spec spec;
  spec.id = 1;
  spec.name = "pixels";
  spec.type = Zone::ACTIVE;
  spec.coords = "0,0 639,0 639,479 0,479";
  spec.check_method = Zone::ALARMED_PIXELS;
  spec.min_pixel_threshold = 25;
  spec.min_alarm_pixels = 1600;
  spec.max_alarm_pixels = 160000;
  spec.filter_x = 3;
  spec.filter_y = 3;
  spec.min_filter_pixels = 800;
  spec.max_filter_pixels = 0;
  spec.min_blob_pixels = 8;
  spec.min_blobs = 1;
  return spec;
}

Zone::Spec PercentSpec() {
  Zone::Spec spec;
  spec.id = 2;
  spec.name = "percent";
  spec.type = Zone::ACTIVE;
  spec.coords = "0.00,0.00 50.00,0.00 50.00,50.00 0.00,50.00";
  spec.check_method = Zone::ALARMED_PIXELS;
  spec.min_pixel_threshold = 25;
  spec.min_alarm_pixels = 2.0;    // percent of the zone
  spec.max_alarm_pixels = 80.0;
  spec.filter_x = 3;
  spec.filter_y = 3;
  spec.min_filter_pixels = 1.0;
  spec.min_blob_pixels = 0.001;   // rounds to 0 at a small size
  return spec;
}

// A GRAY8 delta with a saturated w x h block at (x, y).
std::unique_ptr<Image> DeltaWithBlock(unsigned int width, unsigned int height,
                                      unsigned int x, unsigned int y,
                                      unsigned int w, unsigned int h) {
  auto image = std::unique_ptr<Image>(new Image(width, height, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE));
  image->Clear();
  for (unsigned int row = y; row < y + h; row++)
    for (unsigned int col = x; col < x + w; col++)
      *image->Buffer(col, row) = 255;
  return image;
}

}  // namespace

TEST_CASE("Zone::Build at the monitor's size matches the zone as loaded today", "[Zone][AnalysisZones]") {
  EnsureConfig();
  auto monitor = MakeMonitor(640, 480);

  std::vector<Zone> zones = Zone::Build(monitor, {PixelSpec(), PercentSpec()}, {640, 480});
  REQUIRE(zones.size() == 2);

  ZoneProbe pixels(zones[0]);
  REQUIRE(pixels.Size().width == 640);
  REQUIRE(pixels.Size().height == 480);
  REQUIRE(pixels.GetPolygon().GetVertices().size() == 4);
  REQUIRE(pixels.GetPolygon().Extent().Hi().x_ == 639);
  REQUIRE(pixels.MinAlarmPixels() == 1600);
  REQUIRE(pixels.MaxAlarmPixels() == 160000);
  REQUIRE(pixels.MinFilterPixels() == 800);
  REQUIRE(pixels.MaxFilterPixels() == 0);   // unset stays unset
  REQUIRE(pixels.FilterBox().x_ == 3);
  REQUIRE(pixels.FilterBox().y_ == 3);

  ZoneProbe percent(zones[1]);
  const int area = Zone::RasterArea(percent.GetPolygon(), 640, 480);
  REQUIRE(percent.GetPolygon().Extent().Hi().x_ == 320);
  REQUIRE(percent.MinAlarmPixels() == Zone::PercentToPixels(2.0, area));
  REQUIRE(percent.MaxAlarmPixels() == Zone::PercentToPixels(80.0, area));
  REQUIRE(percent.MinBlobPixels() == 1);   // set, so it never rounds to 0
  REQUIRE(percent.FilterBox().x_ == 3);
}

TEST_CASE("Zone::SpecFromRow reads a row as LoadRow does", "[Zone][AnalysisZones]") {
  EnsureConfig();
  auto monitor = MakeMonitor(640, 480);
  // A row in kLoadColumns order, as Zone::Load and zma read it
  std::vector<const char *> row = {"3", "Row", "1", "Pixels", "10,10 300,10 300,200 10,200",
                                   "16711680", "1", "25", "0", "1600", "0",
                                   "3", "3", "800", "0", "8", "0", "1", "0", "0", "0"};
  REQUIRE(row.size() == Zone::kLoadColumns.size());
  std::vector<Zone> from_row;
  REQUIRE(Zone::LoadRow(monitor, row.data(), from_row));
  Zone::Spec spec = Zone::SpecFromRow(row.data());
  REQUIRE(spec.id == 3);
  REQUIRE(spec.name == "Row");
  REQUIRE(spec.coords == "10,10 300,10 300,200 10,200");
  REQUIRE(spec.min_alarm_pixels == 1600);
  std::vector<Zone> built = Zone::Build(monitor, {spec}, {640, 480});
  REQUIRE(built.size() == 1);
  ZoneProbe a(from_row[0]);
  ZoneProbe b(built[0]);
  REQUIRE(a.GetPolygon().Extent().Lo() == b.GetPolygon().Extent().Lo());
  REQUIRE(a.GetPolygon().Extent().Hi() == b.GetPolygon().Extent().Hi());
  REQUIRE(a.MinAlarmPixels() == b.MinAlarmPixels());
  REQUIRE(a.MinFilterPixels() == b.MinFilterPixels());
  REQUIRE(a.MinBlobPixels() == b.MinBlobPixels());
  REQUIRE(a.FilterBox() == b.FilterBox());
  REQUIRE(a.Size().width == 640);
}

TEST_CASE("Zone::Build scales pixel zones to a smaller analysis frame", "[Zone][AnalysisZones]") {
  EnsureConfig();
  auto monitor = MakeMonitor(640, 480);

  SECTION("half size") {
    std::vector<Zone> zones = Zone::Build(monitor, {PixelSpec()}, {320, 240});
    REQUIRE(zones.size() == 1);
    ZoneProbe zone(zones[0]);
    REQUIRE(zone.Size().width == 320);
    REQUIRE(zone.GetPolygon().Extent().Hi().x_ == 319);
    REQUIRE(zone.GetPolygon().Extent().Hi().y_ == 239);
    REQUIRE(zone.MinAlarmPixels() == 400);       // 1600 / 4
    REQUIRE(zone.MaxAlarmPixels() == 40000);
    REQUIRE(zone.MinFilterPixels() == 200);
    REQUIRE(zone.MaxFilterPixels() == 0);
    REQUIRE(zone.FilterBox().x_ == 2);           // 1.5 rounds to 2
    REQUIRE(zone.FilterBox().y_ == 2);
    REQUIRE(zone.MinBlobPixels() == 2);
    // Intensity and counts do not depend on size
    REQUIRE(zone.MinPixelThreshold() == 25);
    REQUIRE(zone.MinBlobs() == 1);
  }

  SECTION("quarter size: a limit that would round to 0 stays at 1") {
    std::vector<Zone> zones = Zone::Build(monitor, {PixelSpec()}, {160, 120});
    ZoneProbe zone(zones[0]);
    REQUIRE(zone.GetPolygon().Extent().Hi().x_ == 159);
    REQUIRE(zone.MinAlarmPixels() == 100);       // 1600 / 16
    REQUIRE(zone.MinBlobPixels() == 1);          // 8 / 16 = 0.5, kept at 1
    REQUIRE(zone.FilterBox().x_ == 1);           // 0.75 rounds to 1, never 0
    REQUIRE(zone.FilterBox().y_ == 1);
  }

  SECTION("the pixel ranges fit the smaller frame") {
    std::vector<Zone> zones = Zone::Build(monitor, {PixelSpec()}, {160, 120});
    const Image *pg = zones[0].getPgImage();
    REQUIRE(pg->Width() == 160);
    REQUIRE(pg->Height() == 120);
    // A copy must copy 120 rows of ranges, not the monitor's 480
    Zone copy(zones[0]);
    REQUIRE(copy.getRanges()[119].hi_x == 159);
    REQUIRE(copy.getRanges()[0].lo_x == 0);
  }
}

TEST_CASE("Zone::ScaleLimit keeps a limit set and within an int", "[Zone][AnalysisZones]") {
  REQUIRE(Zone::ScaleLimit(0, 0.25) == 0);
  REQUIRE(Zone::ScaleLimit(-5, 0.25) == 0);
  REQUIRE(Zone::ScaleLimit(100, 0.25) == 25);
  REQUIRE(Zone::ScaleLimit(10, 0.25) == 3);
  REQUIRE(Zone::ScaleLimit(1, 0.0625) == 1);
  REQUIRE(Zone::ScaleLimit(INT_MAX, 1.0) == INT_MAX);
  REQUIRE(Zone::ScaleLimit(INT_MAX - 0.4, 1.0) == INT_MAX);
  // Too big for std::lround to round
  REQUIRE(Zone::ScaleLimit(1e300, 0.25) == INT_MAX);
}

TEST_CASE("Zone::Build redraws percent zones at the analysis size", "[Zone][AnalysisZones]") {
  EnsureConfig();
  auto monitor = MakeMonitor(640, 480);

  std::vector<Zone> zones = Zone::Build(monitor, {PercentSpec()}, {160, 120});
  ZoneProbe zone(zones[0]);
  REQUIRE(zone.GetPolygon().Extent().Hi().x_ == 80);
  REQUIRE(zone.GetPolygon().Extent().Hi().y_ == 60);
  const int area = Zone::RasterArea(zone.GetPolygon(), 160, 120);
  // Percent of the zone already fits; no extra area factor on top
  REQUIRE(zone.MinAlarmPixels() == Zone::PercentToPixels(2.0, area));
  REQUIRE(zone.MaxAlarmPixels() == Zone::PercentToPixels(80.0, area));
  REQUIRE(zone.MinBlobPixels() == 1);    // set, so not allowed to round to 0
  REQUIRE(zone.FilterBox().x_ == 1);
}

// A small percent zone can cover less than a pixel of a small frame. Its
// limits are still percentages of its area, not pixel counts.
TEST_CASE("Zone::Build keeps a percent zone's limits as percentages when it covers no pixel",
          "[Zone][AnalysisZones]") {
  EnsureConfig();
  auto monitor = MakeMonitor(640, 480);
  Zone::Spec spec = PercentSpec();
  spec.coords = "0.00,0.00 0.20,0.00 0.20,0.20 0.00,0.20";
  spec.min_alarm_pixels = 50.0;
  spec.max_alarm_pixels = 80.0;
  std::vector<Zone> zones = Zone::Build(monitor, {spec}, {160, 120});
  REQUIRE(zones.size() == 1);
  ZoneProbe probe(zones[0]);
  REQUIRE(probe.MinAlarmPixels() <= 1);
  REQUIRE(probe.MaxAlarmPixels() <= 1);
}

TEST_CASE("Zone::Build keeps inactive and privacy zones as plain polygons", "[Zone][AnalysisZones]") {
  EnsureConfig();
  auto monitor = MakeMonitor(640, 480);
  Zone::Spec privacy = PixelSpec();
  privacy.type = Zone::PRIVACY;
  privacy.coords = "320,0 639,0 639,479 320,479";
  std::vector<Zone> zones = Zone::Build(monitor, {privacy}, {320, 240});
  REQUIRE(zones.size() == 1);
  REQUIRE(zones[0].IsPrivacy());
  REQUIRE(zones[0].GetPolygon().Extent().Lo().x_ == 160);
  REQUIRE(zones[0].GetPolygon().Extent().Hi().x_ == 319);
}

TEST_CASE("The same motion alarms a zone at full and quarter size", "[Zone][AnalysisZones]") {
  EnsureConfig();
  auto monitor = MakeMonitor(640, 480);
  Zone::Spec spec = PixelSpec();
  spec.min_alarm_pixels = 4000;
  spec.max_alarm_pixels = 0;

  // A 100x80 block is 8000 pixels at full size, 500 at quarter size against
  // a limit of 250; a 40x40 block (1600 / 100) is under the limit at both.
  struct Case { unsigned int w, h; bool alarm; };
  for (const Case &c : {Case{100, 80, true}, Case{40, 40, false}}) {
    std::vector<Zone> full = Zone::Build(monitor, {spec}, {640, 480});
    std::vector<Zone> small = Zone::Build(monitor, {spec}, {160, 120});
    auto full_delta = DeltaWithBlock(640, 480, 200, 200, c.w, c.h);
    auto small_delta = DeltaWithBlock(160, 120, 50, 50, c.w / 4, c.h / 4);
    INFO("block " << c.w << "x" << c.h);
    REQUIRE(full[0].CheckAlarms(full_delta.get()) == c.alarm);
    REQUIRE(small[0].CheckAlarms(small_delta.get()) == c.alarm);
  }
}

TEST_CASE("Zone::ScaleStats restates analysis stats at the monitor's size", "[Zone][AnalysisZones]") {
  ZoneStats stats(7);
  stats.pixel_diff_ = 40;
  stats.alarm_pixels_ = 500;
  stats.alarm_filter_pixels_ = 400;
  stats.alarm_blob_pixels_ = 300;
  stats.alarm_blobs_ = 2;
  stats.min_blob_size_ = 100;
  stats.max_blob_size_ = 200;
  stats.alarm_box_ = Box(Vector2(10, 20), Vector2(30, 40));
  stats.alarm_centre_ = Vector2(20, 30);
  stats.score_ = 12;

  ZoneStats scaled = Zone::ScaleStats(stats, {160, 120}, {640, 480});
  REQUIRE(scaled.zone_id_ == 7);
  REQUIRE(scaled.alarm_pixels_ == 8000);
  REQUIRE(scaled.alarm_filter_pixels_ == 6400);
  REQUIRE(scaled.alarm_blob_pixels_ == 4800);
  REQUIRE(scaled.min_blob_size_ == 1600);
  REQUIRE(scaled.max_blob_size_ == 3200);
  REQUIRE(scaled.alarm_box_.Lo().x_ == 40);
  REQUIRE(scaled.alarm_box_.Hi().y_ == 160);
  REQUIRE(scaled.alarm_centre_.x_ == 80);
  REQUIRE(scaled.alarm_centre_.y_ == 120);
  // Not size dependent
  REQUIRE(scaled.pixel_diff_ == 40);
  REQUIRE(scaled.alarm_blobs_ == 2);
  REQUIRE(scaled.score_ == 12);

  ZoneStats same = Zone::ScaleStats(stats, {640, 480}, {640, 480});
  REQUIRE(same.alarm_pixels_ == 500);
  REQUIRE(same.alarm_box_.Hi().x_ == 30);
}
