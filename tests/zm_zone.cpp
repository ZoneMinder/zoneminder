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

#include <algorithm>
#include <cstring>
#include <memory>
#include <vector>

TEST_CASE("Zone::ParsePercentagePolygon: full-frame zone at 1920x1080", "[Zone]") {
  Polygon polygon;
  bool result = Zone::ParsePercentagePolygon(
      "0.00,0.00 100.00,0.00 100.00,100.00 0.00,100.00",
      1920, 1080, polygon);

  REQUIRE(result == true);
  REQUIRE(polygon.GetVertices().size() == 4);
  REQUIRE(polygon.GetVertices()[0] == Vector2(0, 0));
  REQUIRE(polygon.GetVertices()[1] == Vector2(1919, 0));
  REQUIRE(polygon.GetVertices()[2] == Vector2(1919, 1079));
  REQUIRE(polygon.GetVertices()[3] == Vector2(0, 1079));
}

TEST_CASE("Zone::ParsePercentagePolygon: center 50% zone", "[Zone]") {
  Polygon polygon;
  bool result = Zone::ParsePercentagePolygon(
      "25.00,25.00 75.00,25.00 75.00,75.00 25.00,75.00",
      1920, 1080, polygon);

  REQUIRE(result == true);
  REQUIRE(polygon.GetVertices().size() == 4);
  REQUIRE(polygon.GetVertices()[0] == Vector2(480, 270));
  REQUIRE(polygon.GetVertices()[1] == Vector2(1440, 270));
  REQUIRE(polygon.GetVertices()[2] == Vector2(1440, 810));
  REQUIRE(polygon.GetVertices()[3] == Vector2(480, 810));
}

TEST_CASE("Zone::ParsePercentagePolygon: fractional percentages", "[Zone]") {
  Polygon polygon;
  bool result = Zone::ParsePercentagePolygon(
      "50.25,75.50 60.00,75.50 60.00,85.00 50.25,85.00",
      1920, 1080, polygon);

  REQUIRE(result == true);
  REQUIRE(polygon.GetVertices().size() == 4);
  // 50.25% of 1920 = 964.8 -> 965
  REQUIRE(polygon.GetVertices()[0].x_ == 965);
  // 75.50% of 1080 = 815.4 -> 815
  REQUIRE(polygon.GetVertices()[0].y_ == 815);
}

TEST_CASE("Zone::ParsePercentagePolygon: different resolution", "[Zone]") {
  Polygon polygon;
  bool result = Zone::ParsePercentagePolygon(
      "0.00,0.00 100.00,0.00 100.00,100.00 0.00,100.00",
      640, 480, polygon);

  REQUIRE(result == true);
  REQUIRE(polygon.GetVertices()[1] == Vector2(639, 0));
  REQUIRE(polygon.GetVertices()[2] == Vector2(639, 479));
}

TEST_CASE("Zone::ParsePercentagePolygon: clamping beyond 100%", "[Zone]") {
  Polygon polygon;
  bool result = Zone::ParsePercentagePolygon(
      "0.00,0.00 110.00,0.00 100.00,100.00 0.00,100.00",
      1920, 1080, polygon);

  REQUIRE(result == true);
  // 110% should be clamped to max valid pixel index (width-1)
  REQUIRE(polygon.GetVertices()[1].x_ == 1919);
}

TEST_CASE("Zone::ParsePercentagePolygon: triangle", "[Zone]") {
  Polygon polygon;
  bool result = Zone::ParsePercentagePolygon(
      "50.00,10.00 90.00,90.00 10.00,90.00",
      1000, 1000, polygon);

  REQUIRE(result == true);
  REQUIRE(polygon.GetVertices().size() == 3);
  REQUIRE(polygon.GetVertices()[0] == Vector2(500, 100));
  REQUIRE(polygon.GetVertices()[1] == Vector2(900, 900));
  REQUIRE(polygon.GetVertices()[2] == Vector2(100, 900));
}

TEST_CASE("Zone::ParsePercentagePolygon: too few points", "[Zone]") {
  Polygon polygon;
  bool result = Zone::ParsePercentagePolygon(
      "0.00,0.00 100.00,0.00",
      1920, 1080, polygon);

  REQUIRE(result == false);
}

TEST_CASE("Zone::ParsePercentagePolygon: integer coords still work", "[Zone]") {
  // strtod handles integers fine
  Polygon polygon;
  bool result = Zone::ParsePercentagePolygon(
      "0,0 100,0 100,100 0,100",
      1920, 1080, polygon);

  REQUIRE(result == true);
  REQUIRE(polygon.GetVertices()[0] == Vector2(0, 0));
  REQUIRE(polygon.GetVertices()[1] == Vector2(1919, 0));
  REQUIRE(polygon.GetVertices()[2] == Vector2(1919, 1079));
  REQUIRE(polygon.GetVertices()[3] == Vector2(0, 1079));
}

TEST_CASE("Zone::ParsePolygonString: basic pixel parsing", "[Zone]") {
  Polygon polygon;

  SECTION("parses a simple rectangle") {
    bool ok = Zone::ParsePolygonString("0,0 639,0 639,479 0,479", polygon);
    REQUIRE(ok);

    auto const &verts = polygon.GetVertices();
    REQUIRE(verts.size() == 4);
    REQUIRE(verts[0] == Vector2(0, 0));
    REQUIRE(verts[1] == Vector2(639, 0));
    REQUIRE(verts[2] == Vector2(639, 479));
    REQUIRE(verts[3] == Vector2(0, 479));
  }

  SECTION("parses a triangle") {
    bool ok = Zone::ParsePolygonString("100,100 200,100 150,200", polygon);
    REQUIRE(ok);

    auto const &verts = polygon.GetVertices();
    REQUIRE(verts.size() == 3);
    REQUIRE(verts[0] == Vector2(100, 100));
    REQUIRE(verts[1] == Vector2(200, 100));
    REQUIRE(verts[2] == Vector2(150, 200));
  }

  SECTION("rejects string with fewer than 3 vertices") {
    // Two vertices — not enough for a polygon, but ParsePolygonString
    // returns true if any vertices were parsed (vertices.empty() check)
    bool ok = Zone::ParsePolygonString("10,20 30,40", polygon);
    REQUIRE(ok);
    // The polygon won't be properly formed but parsing itself doesn't fail
  }
}

TEST_CASE("Zone::ParsePercentagePolygon: percentage to pixel conversion", "[Zone]") {
  Polygon polygon;
  unsigned int width = 1920;
  unsigned int height = 1080;

  SECTION("full-frame 0-100% rectangle") {
    bool ok = Zone::ParsePercentagePolygon("0,0 100,0 100,100 0,100", width, height, polygon);
    REQUIRE(ok);

    auto const &verts = polygon.GetVertices();
    REQUIRE(verts.size() == 4);
    REQUIRE(verts[0] == Vector2(0, 0));
    REQUIRE(verts[1] == Vector2(1919, 0));
    REQUIRE(verts[2] == Vector2(1919, 1079));
    REQUIRE(verts[3] == Vector2(0, 1079));
  }

  SECTION("50% rectangle converts to half-resolution pixels") {
    bool ok = Zone::ParsePercentagePolygon("0,0 50,0 50,50 0,50", width, height, polygon);
    REQUIRE(ok);

    auto const &verts = polygon.GetVertices();
    REQUIRE(verts.size() == 4);
    REQUIRE(verts[0] == Vector2(0, 0));
    REQUIRE(verts[1] == Vector2(960, 0));
    REQUIRE(verts[2] == Vector2(960, 540));
    REQUIRE(verts[3] == Vector2(0, 540));
  }

  SECTION("values are clamped to monitor bounds") {
    // 100% should clamp to max valid pixel index (width-1, height-1)
    bool ok = Zone::ParsePercentagePolygon("0,0 100,0 100,100 0,100", width, height, polygon);
    REQUIRE(ok);

    auto const &verts = polygon.GetVertices();
    for (auto const &v : verts) {
      REQUIRE(v.x_ >= 0);
      REQUIRE(v.x_ < static_cast<int>(width));
      REQUIRE(v.y_ >= 0);
      REQUIRE(v.y_ < static_cast<int>(height));
    }
  }
}

TEST_CASE("Zone: pixel values through ParsePercentagePolygon produce wrong results", "[Zone]") {
  // This test demonstrates the bug: when pixel coordinates (>100) are fed
  // through ParsePercentagePolygon, they get treated as percentages and
  // scaled wildly, then clamped to monitor bounds.
  Polygon polygon;
  unsigned int width = 1920;
  unsigned int height = 1080;

  // These are pixel coordinates for a 640x480 region
  bool ok = Zone::ParsePercentagePolygon("0,0 639,0 639,479 0,479", width, height, polygon);
  REQUIRE(ok);

  auto const &verts = polygon.GetVertices();
  REQUIRE(verts.size() == 4);

  // 639% of 1920 = 12268.8 -> clamped to width-1
  // 479% of 1080 = 5173.2 -> clamped to height-1
  // All non-zero coords get clamped to monitor bounds — the zone is
  // degenerate (covers the full monitor instead of a sub-region)
  REQUIRE(verts[1] == Vector2(static_cast<int>(width) - 1, 0));
  REQUIRE(verts[2] == Vector2(static_cast<int>(width) - 1, static_cast<int>(height) - 1));
}

// --- Auto-detect format tests ---
// The zone loader uses strchr(Coords, '.') to decide format:
//   decimal point present -> ParsePercentagePolygon
//   no decimal point      -> ParsePolygonString (legacy pixels)
// These tests verify both parsers handle the inputs they'll receive
// under auto-detection, and document the broken case that auto-detection prevents.

TEST_CASE("Zone: ParsePolygonString truncates decimal coords via atoi", "[Zone]") {
  // This is the bug that broke motion detection: percentage coords like
  // "0.00,0.00 99.96,0.00 99.96,99.93 0.00,99.93" parsed by
  // ParsePolygonString (which uses atoi) get truncated to a 99x99 pixel zone
  Polygon polygon;
  bool ok = Zone::ParsePolygonString("0.00,0.00 99.96,0.00 99.96,99.93 0.00,99.93", polygon);
  REQUIRE(ok);

  auto const &verts = polygon.GetVertices();
  REQUIRE(verts.size() == 4);
  // atoi("99.96") = 99, atoi("99.93") = 99
  // On a 2560x1440 monitor this would be a 99x99 pixel zone — essentially no coverage
  REQUIRE(verts[1] == Vector2(99, 0));
  REQUIRE(verts[2] == Vector2(99, 99));
}

TEST_CASE("Zone: decimal coords through ParsePercentagePolygon give correct pixels", "[Zone]") {
  // Same coords as above, but correctly routed to ParsePercentagePolygon
  // by the auto-detect logic (decimal point present)
  Polygon polygon;
  unsigned int width = 2560;
  unsigned int height = 1440;

  bool ok = Zone::ParsePercentagePolygon(
      "0.00,0.00 99.96,0.00 99.96,99.93 0.00,99.93", width, height, polygon);
  REQUIRE(ok);

  auto const &verts = polygon.GetVertices();
  REQUIRE(verts.size() == 4);
  // 99.96% of 2560 = 2558.976 -> 2559
  REQUIRE(verts[1].x_ == 2559);
  REQUIRE(verts[1].y_ == 0);
  // 99.93% of 1440 = 1438.992 -> 1439
  REQUIRE(verts[2].x_ == 2559);
  REQUIRE(verts[2].y_ == 1439);
}

TEST_CASE("Zone: integer pixel coords stay as pixels", "[Zone]") {
  // Legacy integer-only coords should be parsed as raw pixel values
  // Auto-detect: no decimal point -> ParsePolygonString
  Polygon polygon;
  bool ok = Zone::ParsePolygonString("0,0 2559,0 2559,1439 0,1439", polygon);
  REQUIRE(ok);

  auto const &verts = polygon.GetVertices();
  REQUIRE(verts.size() == 4);
  REQUIRE(verts[0] == Vector2(0, 0));
  REQUIRE(verts[1] == Vector2(2559, 0));
  REQUIRE(verts[2] == Vector2(2559, 1439));
  REQUIRE(verts[3] == Vector2(0, 1439));
}

TEST_CASE("Zone: auto-detect heuristic — strchr for decimal point", "[Zone]") {
  // Verify the heuristic used by the zone loader:
  // strchr(coords, '.') distinguishes percentage from pixel coords

  // Percentage coords always have decimal points from round(..., 2)
  const char *pct_coords = "0.00,0.00 99.96,0.00 99.96,99.93 0.00,99.93";
  REQUIRE(strchr(pct_coords, '.') != nullptr);

  // Legacy pixel coords are always integers
  const char *px_coords = "0,0 2559,0 2559,1439 0,1439";
  REQUIRE(strchr(px_coords, '.') == nullptr);

  // Edge case: small pixel zone that looks like it could be percentages
  // but has no decimal points — correctly detected as pixels
  const char *small_px = "0,0 50,0 50,50 0,50";
  REQUIRE(strchr(small_px, '.') == nullptr);
}

TEST_CASE("Zone: percentage coords at various resolutions", "[Zone]") {
  Polygon polygon;

  // The same percentage zone should produce proportional pixel coords
  // regardless of monitor resolution
  const char *coords = "10.00,20.00 90.00,20.00 90.00,80.00 10.00,80.00";

  SECTION("640x480") {
    bool ok = Zone::ParsePercentagePolygon(coords, 640, 480, polygon);
    REQUIRE(ok);
    auto const &v = polygon.GetVertices();
    REQUIRE(v[0] == Vector2(64, 96));    // 10% of 640, 20% of 480
    REQUIRE(v[1] == Vector2(576, 96));   // 90% of 640
    REQUIRE(v[2] == Vector2(576, 384));  // 80% of 480
  }

  SECTION("3840x2160 (4K)") {
    bool ok = Zone::ParsePercentagePolygon(coords, 3840, 2160, polygon);
    REQUIRE(ok);
    auto const &v = polygon.GetVertices();
    REQUIRE(v[0] == Vector2(384, 432));   // 10% of 3840, 20% of 2160
    REQUIRE(v[1] == Vector2(3456, 432));  // 90% of 3840
    REQUIRE(v[2] == Vector2(3456, 1728)); // 80% of 2160
  }
}

// Pixel coordinates are used unscaled, so a zone drawn on a larger monitor
// lies partly outside a smaller one. Zone::Setup rasterises the polygon into a
// monitor-sized image, which overflowed the heap before clamping.
TEST_CASE("Zone::ClampPolygon: pixel zone larger than the monitor", "[Zone]") {
  Polygon polygon;
  REQUIRE(Zone::ParsePolygonString("0,0 1279,0 1279,719 0,719", polygon));

  REQUIRE(Zone::ClampPolygon(polygon, 640, 360) == true);
  REQUIRE(polygon.GetVertices().size() == 4);
  REQUIRE(polygon.GetVertices()[0] == Vector2(0, 0));
  REQUIRE(polygon.GetVertices()[1] == Vector2(639, 0));
  REQUIRE(polygon.GetVertices()[2] == Vector2(639, 359));
  REQUIRE(polygon.GetVertices()[3] == Vector2(0, 359));
  REQUIRE(polygon.Extent().Hi() == Vector2(639, 359));
}

TEST_CASE("Zone::ClampPolygon: negative pixel coordinates", "[Zone]") {
  Polygon polygon;
  REQUIRE(Zone::ParsePolygonString("-10,-5 100,-5 100,50", polygon));

  REQUIRE(Zone::ClampPolygon(polygon, 640, 360) == true);
  REQUIRE(polygon.GetVertices()[0] == Vector2(0, 0));
  REQUIRE(polygon.GetVertices()[1] == Vector2(100, 0));
  REQUIRE(polygon.GetVertices()[2] == Vector2(100, 50));
  REQUIRE(polygon.Extent().Lo() == Vector2(0, 0));
}

TEST_CASE("Zone::ClampPolygon: zone inside the monitor is unchanged", "[Zone]") {
  Polygon polygon;
  REQUIRE(Zone::ParsePolygonString("0,0 639,0 639,359 0,359", polygon));

  REQUIRE(Zone::ClampPolygon(polygon, 640, 360) == false);
  REQUIRE(polygon.GetVertices()[2] == Vector2(639, 359));
}

// CheckAlarms used to memset every row of the zone's bounding box before
// std_alarmedpixels overwrote the in-range pixels. It now only zeroes what
// std_alarmedpixels will not write. The diff buffer persists across frames and
// the filter/blob stages read kBlack outside each row's polygon range, so the
// resulting mask must stay byte-for-byte what the full-row memset produced.
namespace {

// No zm.conf is loaded under the test harness, so config strings are null.
// Image::Initialise() dereferences config.font_file_location and the Monitor
// constructor strcmp()s config.event_close_mode; both segfault on null.
void EnsureZoneConfig() {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
}

class ZoneTestMonitor : public Monitor {
 public:
  ZoneTestMonitor(unsigned int w, unsigned int h) : Monitor() {
    width = w;
    height = h;
    colours = ZM_COLOUR_GRAY8;
    // Keep the GRAY8 mask as the zone's alarm image: >1 replaces it with an
    // RGB highlight before CheckAlarms returns.
    savejpegs = 0;
  }
};

std::shared_ptr<Monitor> MakeZoneMonitor(unsigned int w, unsigned int h) {
  return std::static_pointer_cast<Monitor>(std::make_shared<ZoneTestMonitor>(w, h));
}

// The persistent diff buffer is protected; expose it so the test can seed it
// with junk from an "earlier frame" and read it back afterwards.
class InspectableZone : public Zone {
 public:
  using Zone::Zone;
  void SetDiffImage(Image *img) {
    delete image;
    image = img;
  }
  // Drives the per-zone blob-warning rate limiter with an injected clock.
  bool TestRateLimitBlobWarning(TimePoint now, uint64_t *suppressed) {
    return RateLimitBlobWarning(now, suppressed);
  }
};

// A delta frame where pixel values vary, so the threshold result mixes
// kWhite and kBlack instead of being uniformly alarmed.
std::unique_ptr<Image> MakeVariedDelta(unsigned int w, unsigned int h) {
  auto img = std::unique_ptr<Image>(new Image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE));
  for (unsigned int y = 0; y < h; y++)
    for (unsigned int x = 0; x < w; x++)
      *img->Buffer(x, y) = static_cast<uint8_t>((x * 37 + y * 61 + x * y) % 256);
  return img;
}

constexpr uint8_t kJunk = 0x5a;

// Independent model of the old behaviour: full bbox rows zeroed, then every
// pixel inside a row's polygon range set to the threshold result. Ranges are
// recomputed here from the zone's rasterised polygon (first/last set pixel in
// the row), not read from Zone::ranges.
std::vector<uint8_t> ExpectedMask(const Image *poly, const Image *delta,
                                  int w, int h, int min_thr, int max_thr,
                                  int bbox_lo_y, int bbox_hi_y) {
  const uint8_t calc_min = static_cast<uint8_t>(min_thr);
  const uint8_t calc_max = max_thr ? static_cast<uint8_t>(max_thr) : 255;
  std::vector<uint8_t> expected(static_cast<size_t>(w) * h, kJunk);

  for (int y = bbox_lo_y; y <= bbox_hi_y; y++) {
    const uint8_t *prow = poly->Buffer(0, y);
    int lo_x = -1, hi_x = -1;
    for (int x = 0; x < w; x++) {
      if (prow[x]) {
        if (lo_x < 0) lo_x = x;
        hi_x = x;
      }
    }

    uint8_t *erow = expected.data() + static_cast<size_t>(y) * w;
    if (lo_x < 0 || lo_x > hi_x) {
      memset(erow, kBlack, w);
      continue;
    }

    for (int x = 0; x < w; x++) {
      uint8_t value = kBlack;
      if (x >= lo_x && x <= hi_x) {
        const uint8_t p = poly->Buffer(x, y)[0];
        const uint8_t d = delta->Buffer(x, y)[0];
        const bool alarmed = (p != 0) && (d > calc_min) && (d <= calc_max);
        value = alarmed ? kWhite : kBlack;
      }
      erow[x] = value;
    }
  }
  return expected;
}

void CheckMaskMatchesFullRowMemset(const Polygon &polygon) {
  const int w = 64, h = 48;
  const int min_threshold = 5, max_threshold = 0;

  auto monitor = MakeZoneMonitor(w, h);
  InspectableZone zone(monitor, 1, "diff-memset", Zone::ACTIVE, polygon,
                       kRGBBlack, Zone::ALARMED_PIXELS,
                       /*min_pixel_threshold*/ min_threshold,
                       /*max_pixel_threshold*/ max_threshold,
                       /*min_alarm_pixels*/ 0, /*max_alarm_pixels*/ 0);

  // Seed the persistent buffer with junk, as if an earlier frame had left
  // arbitrary data in it. Anything the new code misses clearing shows up as
  // junk instead of kBlack.
  auto *seeded = new Image(w, w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
  REQUIRE(seeded->Width() == w);
  REQUIRE(seeded->LineSize() == w);  // flat comparison below relies on this
  memset(seeded->Buffer(), kJunk, static_cast<size_t>(seeded->LineSize()) * h);
  zone.SetDiffImage(seeded);

  auto delta = MakeVariedDelta(w, h);

  const int bbox_lo_y = polygon.Extent().Lo().y_;
  const int bbox_hi_y = std::min(polygon.Extent().Hi().y_, h - 1);
  std::vector<uint8_t> expected = ExpectedMask(
      zone.getPgImage(), delta.get(), w, h, min_threshold, max_threshold,
      bbox_lo_y, bbox_hi_y);

  REQUIRE(zone.CheckAlarms(delta.get()));

  const Image *got = zone.AlarmImage();
  REQUIRE(got == seeded);  // CheckAlarms reused the persistent buffer
  REQUIRE(got->Width() == w);
  REQUIRE(got->LineSize() == w);
  CHECK(memcmp(got->Buffer(), expected.data(), expected.size()) == 0);
}

}  // namespace

TEST_CASE("Zone::CheckAlarms clears only the diff pixels std_alarmedpixels leaves", "[Zone]") {
  EnsureZoneConfig();

  SECTION("triangle") {
    // Does not touch the frame edges, so every row has pixels outside the
    // polygon range that must end up kBlack.
    Polygon polygon;
    REQUIRE(Zone::ParsePolygonString("10,4 54,4 32,44", polygon));
    CheckMaskMatchesFullRowMemset(polygon);
  }

  SECTION("L shape") {
    Polygon polygon;
    REQUIRE(Zone::ParsePolygonString("8,6 40,6 40,20 56,20 56,42 8,42", polygon));
    CheckMaskMatchesFullRowMemset(polygon);
  }

  SECTION("full-frame rectangle") {
    // Every row's range covers the whole width, so nothing is cleared at all.
    Polygon polygon;
    REQUIRE(Zone::ParsePolygonString("0,0 63,0 63,47 0,47", polygon));
    CheckMaskMatchesFullRowMemset(polygon);
  }
}

TEST_CASE("Zone::RateLimitBlobWarning throttles repeated blob warnings", "[Zone]") {
  EnsureZoneConfig();

  auto monitor = MakeZoneMonitor(64, 48);
  Polygon polygon;
  REQUIRE(Zone::ParsePolygonString("0,0 63,0 63,47 0,47", polygon));
  InspectableZone zone(monitor, 1, "throttle", Zone::ACTIVE, polygon, kRGBBlack,
                       Zone::BLOBS);

  const TimePoint t0 = TimePoint(Seconds(10000));
  uint64_t suppressed = 999;

  // The first warning always fires, with nothing suppressed before it.
  CHECK(zone.TestRateLimitBlobWarning(t0, &suppressed));
  CHECK(suppressed == 0);

  // Warnings inside the interval are held back and counted.
  CHECK_FALSE(zone.TestRateLimitBlobWarning(t0 + Seconds(10), &suppressed));
  CHECK_FALSE(zone.TestRateLimitBlobWarning(t0 + Seconds(30), &suppressed));

  // The next one past the interval fires and reports the suppressed count.
  suppressed = 999;
  CHECK(zone.TestRateLimitBlobWarning(t0 + Zone::kBlobWarnInterval, &suppressed));
  CHECK(suppressed == 2);

  // The count resets after each emitted warning.
  CHECK_FALSE(zone.TestRateLimitBlobWarning(t0 + Zone::kBlobWarnInterval + Seconds(1), &suppressed));
  suppressed = 999;
  CHECK(zone.TestRateLimitBlobWarning(t0 + (Zone::kBlobWarnInterval * 2) + Seconds(1), &suppressed));
  CHECK(suppressed == 1);
}

TEST_CASE("Zone::ParseCoords: percentage coordinates", "[Zone]") {
  Polygon polygon;
  bool clamped = true;
  REQUIRE(Zone::ParseCoords("0.00,0.00 100.00,0.00 100.00,100.00 0.00,100.00", 1920, 1080, polygon, clamped));
  REQUIRE(polygon.GetVertices().size() == 4);
  REQUIRE_FALSE(clamped);
}

TEST_CASE("Zone::ParseCoords: pixel coordinates inside the monitor", "[Zone]") {
  Polygon polygon;
  bool clamped = true;
  REQUIRE(Zone::ParseCoords("0,0 99,0 99,99 0,99", 100, 100, polygon, clamped));
  REQUIRE(polygon.GetVertices().size() == 4);
  REQUIRE_FALSE(clamped);
}

TEST_CASE("Zone::ParseCoords: pixel coordinates outside the monitor are clamped", "[Zone]") {
  Polygon polygon;
  bool clamped = false;
  REQUIRE(Zone::ParseCoords("0,0 500,0 500,500 0,500", 100, 100, polygon, clamped));
  REQUIRE(clamped);
}

TEST_CASE("Zone::ParseCoords: unparsable coordinates are rejected", "[Zone]") {
  Polygon polygon;
  bool clamped = false;
  REQUIRE_FALSE(Zone::ParseCoords("", 100, 100, polygon, clamped));
  REQUIRE_FALSE(Zone::ParseCoords("garbage", 100, 100, polygon, clamped));
  REQUIRE_FALSE(Zone::ParseCoords("1.5,abc 2.5,3.5", 100, 100, polygon, clamped));
}

TEST_CASE("Zone::CheckAlarms counts and sums alarmed pixels like the scalar loop", "[Zone]") {
  EnsureZoneConfig();

  // 77 is not a multiple of 16, so every row also runs the scalar tail.
  const int w = 77, h = 40;
  Polygon polygon;
  REQUIRE(Zone::ParsePolygonString("3,1 70,2 76,39 0,30", polygon));

  auto delta = std::unique_ptr<Image>(new Image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE));
  uint32_t seed = 12345;
  for (int y = 0; y < h; y++)
    for (int x = 0; x < w; x++) {
      seed = seed * 1103515245 + 12345;
      *delta->Buffer(x, y) = static_cast<uint8_t>(seed >> 16);
    }

  const std::pair<int, int> thresholds[] = {{0, 0}, {5, 0}, {20, 200}, {127, 128}, {0, 1}, {254, 0}};
  for (const auto &[min_threshold, max_threshold] : thresholds) {
    CAPTURE(min_threshold, max_threshold);
    auto monitor = MakeZoneMonitor(w, h);
    Zone zone(monitor, 1, "sums", Zone::ACTIVE, polygon, kRGBBlack, Zone::ALARMED_PIXELS,
              min_threshold, max_threshold, 0, 0);

    const uint8_t calc_max = max_threshold ? max_threshold : 255;
    unsigned int expected_count = 0, expected_sum = 0;
    for (int y = 0; y < h; y++)
      for (int x = 0; x < w; x++) {
        const uint8_t d = *delta->Buffer(x, y);
        if (*zone.getPgImage()->Buffer(x, y) && d > min_threshold && d <= calc_max) {
          expected_count++;
          expected_sum += d;
        }
      }
    REQUIRE(expected_count > 0);

    std::vector<uint8_t> expected = ExpectedMask(zone.getPgImage(), delta.get(), w, h,
                                                 min_threshold, max_threshold,
                                                 polygon.Extent().Lo().y_, polygon.Extent().Hi().y_);
    REQUIRE(zone.CheckAlarms(delta.get()));
    CHECK(zone.GetStats().alarm_pixels_ == expected_count);
    CHECK(zone.GetStats().pixel_diff_ == static_cast<int>(expected_sum / expected_count));
    const Image *mask = zone.AlarmImage();
    for (int y = polygon.Extent().Lo().y_; y <= polygon.Extent().Hi().y_; y++)
      CHECK(memcmp(mask->Buffer(0, y), expected.data() + static_cast<size_t>(y) * w, w) == 0);
  }
}

namespace {

// The filter loop CheckAlarms used before, kept as the reference: a white pixel
// stays only if some all white bx by by box within the zone's rows and the
// pixel's own row range covers it.
unsigned int ReferenceFilter(std::vector<uint8_t> &mask, const Image *poly, int w,
                             int lo_y, int hi_y, int bx, int by) {
  std::vector<int> lo(hi_y + 1, -1), hi(hi_y + 1, -1);
  for (int y = lo_y; y <= hi_y; y++)
    for (int x = 0; x < w; x++)
      if (poly->Buffer(x, y)[0]) {
        if (lo[y] < 0) lo[y] = x;
        hi[y] = x;
      }

  unsigned int count = 0;
  for (int y = lo_y; y <= hi_y; y++) {
    if (lo[y] < 0) continue;
    for (int x = lo[y]; x <= hi[y]; x++) {
      uint8_t &pixel = mask[static_cast<size_t>(y) * w + x];
      if (pixel != kWhite) continue;
      const int ldx = (x >= lo[y] + bx - 1) ? -(bx - 1) : lo[y] - x;
      const int hdx = (x <= hi[y] - (bx - 1)) ? 0 : (hi[y] - x) - (bx - 1);
      const int ldy = (y >= lo_y + by - 1) ? -(by - 1) : lo_y - y;
      const int hdy = (y <= hi_y - (by - 1)) ? 0 : (hi_y - y) - (by - 1);
      bool block = false;
      for (int dy = ldy; !block && dy <= hdy; dy++)
        for (int dx = ldx; !block && dx <= hdx; dx++) {
          block = true;
          for (int dy2 = 0; block && dy2 < by; dy2++)
            for (int dx2 = 0; block && dx2 < bx; dx2++)
              if (!mask[static_cast<size_t>(y + dy + dy2) * w + x + dx + dx2]) block = false;
        }
      if (block) {
        count++;
      } else {
        pixel = kBlack;
      }
    }
  }
  return count;
}

}  // namespace

TEST_CASE("Zone::CheckAlarms filters pixels like the box scan it replaced", "[Zone]") {
  EnsureZoneConfig();
  const int w = 61, h = 47;
  const char *shapes[] = {"5,3 55,1 60,40 30,46 0,25", "0,0 60,0 60,46 0,46", "20,10 24,10 24,30 20,30"};
  const std::pair<int, int> boxes[] = {{3, 3}, {2, 1}, {1, 4}, {5, 2}, {7, 7}, {9, 9}};
  const int densities[] = {200, 128, 40};

  uint32_t seed = 7;
  for (const char *shape : shapes) {
    Polygon polygon;
    REQUIRE(Zone::ParsePolygonString(shape, polygon));
    const int lo_y = polygon.Extent().Lo().y_;
    const int hi_y = std::min(polygon.Extent().Hi().y_, h - 1);
    for (const int density : densities) {
      auto delta = std::unique_ptr<Image>(new Image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE));
      for (int y = 0; y < h; y++)
        for (int x = 0; x < w; x++) {
          seed = seed * 1103515245 + 12345;
          // Clumps, so some boxes survive at every density
          const bool clump = ((x / 6 + y / 5) % 3) == 0;
          *delta->Buffer(x, y) = (clump || static_cast<int>((seed >> 16) & 0xff) < density) ? 100 : 0;
        }
      for (const auto &[bx, by] : boxes) {
        CAPTURE(shape, density, bx, by);
        auto monitor = MakeZoneMonitor(w, h);
        Zone zone(monitor, 1, "filter", Zone::ACTIVE, polygon, kRGBBlack, Zone::FILTERED_PIXELS,
                  50, 0, 1, 0, Vector2(bx, by), 0, 0);

        std::vector<uint8_t> expected = ExpectedMask(zone.getPgImage(), delta.get(), w, h, 50, 0, lo_y, hi_y);
        const unsigned int expected_count = ReferenceFilter(expected, zone.getPgImage(), w, lo_y, hi_y, bx, by);

        zone.CheckAlarms(delta.get());
        CHECK(static_cast<unsigned int>(zone.GetStats().alarm_filter_pixels_) == expected_count);
        const Image *mask = zone.AlarmImage();
        REQUIRE(mask->Colours() == ZM_COLOUR_GRAY8);
        for (int y = lo_y; y <= hi_y; y++)
          CHECK(memcmp(mask->Buffer(0, y), expected.data() + static_cast<size_t>(y) * w, w) == 0);

        if (expected_count) {
          int box_lo_x = w, box_hi_x = -1, box_lo_y = h, box_hi_y = -1;
          for (int y = lo_y; y <= hi_y; y++)
            for (int x = 0; x < w; x++)
              if (expected[static_cast<size_t>(y) * w + x]) {
                box_lo_x = std::min(box_lo_x, x);
                box_hi_x = std::max(box_hi_x, x);
                box_lo_y = std::min(box_lo_y, y);
                box_hi_y = std::max(box_hi_y, y);
              }
          const Box &alarm_box = zone.GetStats().alarm_box_;
          CHECK(alarm_box.Lo().x_ == box_lo_x);
          CHECK(alarm_box.Hi().x_ == box_hi_x);
          CHECK(alarm_box.Lo().y_ == box_lo_y);
          CHECK(alarm_box.Hi().y_ == box_hi_y);
        }
      }
    }
  }
}
