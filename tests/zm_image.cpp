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
#include "zm_poly.h"
#include "zm_rgb.h"

extern "C" {
#include <libavutil/imgutils.h>
#include <libavutil/pixdesc.h>
#include <jpeglib.h>
}

#include <algorithm>
#include <array>
#include <csignal>
#include <cstdlib>
#include <cstring>
#include <sys/resource.h>
#include <sys/wait.h>
#include <unistd.h>
#include <utility>

namespace {

// Image::Initialise() loads the timestamp font from the DB-backed config,
// which the test binary doesn't have; point it at the test fixture font.
void bootstrap_image_config() {
  config.font_file_location = "data/fonts/04_valid.zmfnt";
}

struct Planes {
  uint8_t *data[4] = {nullptr, nullptr, nullptr, nullptr};
  int stride[4] = {0, 0, 0, 0};
};

// View an Image's buffer with the same layout Image uses internally
// (av_image_fill_arrays, align 32).
Planes plane_view(Image &image, AVPixelFormat fmt, int w, int h) {
  Planes planes;
  REQUIRE(av_image_fill_arrays(planes.data, planes.stride, image.Buffer(),
                               fmt, w, h, 32) > 0);
  return planes;
}

}  // namespace

// Regression: Image::Rotate/Flip computed chroma plane dimensions with
// AV_CEIL_RSHIFT on unsigned operands. The macro's runtime form
// -((-(a)) >> (b)) is only valid for signed types; with unsigned width it
// yields 2^31 + width/2, sending the chroma loops billions of samples out
// of bounds (segfault on every rotated planar image - decoder thread crash
// on any monitor with a rotated orientation).
TEST_CASE("Image::Rotate YUV420P", "[image]") {
  bootstrap_image_config();
  const int w = 1280, h = 720;
  Image image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
  REQUIRE(image.Buffer() != nullptr);

  // Distinct fill per plane + a marker pixel in each
  Planes src = plane_view(image, AV_PIX_FMT_YUV420P, w, h);
  memset(src.data[0], 0x10, static_cast<size_t>(src.stride[0]) * h);
  memset(src.data[1], 0x20, static_cast<size_t>(src.stride[1]) * (h / 2));
  memset(src.data[2], 0x30, static_cast<size_t>(src.stride[2]) * (h / 2));
  src.data[0][20 * src.stride[0] + 10] = 200;        // luma (10, 20)
  src.data[1][30 * src.stride[1] + 40] = 210;        // U (40, 30)
  src.data[2][50 * src.stride[2] + 60] = 220;        // V (60, 50)

  SECTION("rotate 90") {
    image.Rotate(90);
    REQUIRE(image.Width() == static_cast<unsigned int>(h));
    REQUIRE(image.Height() == static_cast<unsigned int>(w));

    Planes dst = plane_view(image, AV_PIX_FMT_YUV420P, h, w);
    // 90deg: (sx, sy) -> (dx, dy) = (src_h-1-sy, sx)
    REQUIRE(dst.data[0][10 * dst.stride[0] + (h - 1 - 20)] == 200);
    // chroma plane is (w/2 x h/2): (40, 30) -> (h/2-1-30, 40)
    REQUIRE(dst.data[1][40 * dst.stride[1] + (h / 2 - 1 - 30)] == 210);
    REQUIRE(dst.data[2][60 * dst.stride[2] + (h / 2 - 1 - 50)] == 220);
  }

  SECTION("rotate 180") {
    image.Rotate(180);
    REQUIRE(image.Width() == static_cast<unsigned int>(w));
    REQUIRE(image.Height() == static_cast<unsigned int>(h));

    Planes dst = plane_view(image, AV_PIX_FMT_YUV420P, w, h);
    // 180deg: (sx, sy) -> (src_w-1-sx, src_h-1-sy)
    REQUIRE(dst.data[0][(h - 1 - 20) * dst.stride[0] + (w - 1 - 10)] == 200);
    REQUIRE(dst.data[1][(h / 2 - 1 - 30) * dst.stride[1] + (w / 2 - 1 - 40)] == 210);
    REQUIRE(dst.data[2][(h / 2 - 1 - 50) * dst.stride[2] + (w / 2 - 1 - 60)] == 220);
  }

  SECTION("rotate 270") {
    image.Rotate(270);
    REQUIRE(image.Width() == static_cast<unsigned int>(h));
    REQUIRE(image.Height() == static_cast<unsigned int>(w));

    Planes dst = plane_view(image, AV_PIX_FMT_YUV420P, h, w);
    // 270deg: (sx, sy) -> (dx, dy) = (sy, src_w-1-sx)
    REQUIRE(dst.data[0][(w - 1 - 10) * dst.stride[0] + 20] == 200);
    REQUIRE(dst.data[1][(w / 2 - 1 - 40) * dst.stride[1] + 30] == 210);
    REQUIRE(dst.data[2][(w / 2 - 1 - 60) * dst.stride[2] + 50] == 220);
  }
}

TEST_CASE("Image::Rotate YUV420P odd dimensions", "[image]") {
  bootstrap_image_config();
  // Odd luma dims exercise the ceiling in the chroma plane size: 101x57
  // luma -> 51x29 chroma.
  const int w = 101, h = 57;
  Image image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);

  Planes src = plane_view(image, AV_PIX_FMT_YUV420P, w, h);
  const int cw = (w + 1) / 2, ch = (h + 1) / 2;
  memset(src.data[0], 0x10, static_cast<size_t>(src.stride[0]) * h);
  memset(src.data[1], 0x20, static_cast<size_t>(src.stride[1]) * ch);
  memset(src.data[2], 0x30, static_cast<size_t>(src.stride[2]) * ch);
  // Marker in the LAST chroma column/row - the part flooring would drop
  src.data[1][(ch - 1) * src.stride[1] + (cw - 1)] = 211;

  image.Rotate(90);
  REQUIRE(image.Width() == static_cast<unsigned int>(h));
  REQUIRE(image.Height() == static_cast<unsigned int>(w));

  Planes dst = plane_view(image, AV_PIX_FMT_YUV420P, h, w);
  // (cw-1, ch-1) -> (ch-1-(ch-1), cw-1) = (0, cw-1)
  REQUIRE(dst.data[1][(cw - 1) * dst.stride[1] + 0] == 211);
}

// Regression: SWScale::Convert guessed each buffer's row alignment from
// `width % 32 ? 1 : 32`. Image buffers are ALWAYS laid out align-32
// (av_image_fill_arrays/av_image_get_buffer_size with align=32), so for any
// width not divisible by 32 the converter read luma rows 16 bytes short and
// chroma planes from packed (wrong) offsets. Rotating a 1280x720 monitor
// yields exactly such a width (720 % 32 == 16): every Scale() of a rotated
// frame came out sheared with garbage chroma, while unrotated monitors
// (width % 32 == 0) were untouched.
TEST_CASE("Image::Scale YUV420P with non-32-multiple width", "[image]") {
  bootstrap_image_config();
  const int w = 720, h = 1280;  // rotated 1280x720, as ROTATE_90/270 produces
  Image image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
  REQUIRE(image.Buffer() != nullptr);

  // Column-banded luma (every row identical: left half 50, right half 200)
  // and uniform chroma. Any per-row drift or plane-offset error shows up as
  // rows that differ from each other or chroma that isn't the fill value.
  Planes src = plane_view(image, AV_PIX_FMT_YUV420P, w, h);
  for (int y = 0; y < h; y++) {
    uint8_t *row = src.data[0] + static_cast<size_t>(y) * src.stride[0];
    memset(row, 50, w / 2);
    memset(row + w / 2, 200, w - w / 2);
  }
  memset(src.data[1], 100, static_cast<size_t>(src.stride[1]) * (h / 2));
  memset(src.data[2], 160, static_cast<size_t>(src.stride[2]) * (h / 2));

  image.Scale(w / 2, h / 2);
  REQUIRE(image.Width() == static_cast<unsigned int>(w / 2));
  REQUIRE(image.Height() == static_cast<unsigned int>(h / 2));

  Planes dst = plane_view(image, AV_PIX_FMT_YUV420P, w / 2, h / 2);
  // Identical input rows must produce identical output rows. Sample the
  // middle of each band, away from the edge where bilinear blends.
  for (int y : {0, h / 8, h / 4, h / 2 - 1}) {
    const uint8_t *row = dst.data[0] + static_cast<size_t>(y) * dst.stride[0];
    INFO("output luma row " << y);
    CHECK(std::abs(static_cast<int>(row[w / 8]) - 50) <= 4);
    CHECK(std::abs(static_cast<int>(row[w / 4 + w / 8]) - 200) <= 4);
  }
  for (int y : {0, h / 8, h / 4 - 1}) {
    INFO("output chroma row " << y);
    CHECK(std::abs(static_cast<int>(dst.data[1][static_cast<size_t>(y) * dst.stride[1] + w / 8]) - 100) <= 4);
    CHECK(std::abs(static_cast<int>(dst.data[2][static_cast<size_t>(y) * dst.stride[2] + w / 8]) - 160) <= 4);
  }
}

// zms scales the shared memory frame into a scratch image with ScaleFrom
// instead of copying it first; the result must match copying then scaling.
TEST_CASE("Image::ScaleFrom matches Assign then Scale", "[image]") {
  bootstrap_image_config();
  struct Case { int w, h; unsigned int colours, subpix; } cases[] = {
    {1920, 1080, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA},
    {1920, 1080, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P},
    {1000, 562, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB},
  };
  for (const Case &c : cases) {
    INFO(c.w << "x" << c.h << " colours " << c.colours);
    Image src(c.w, c.h, c.colours, c.subpix);
    REQUIRE(src.Buffer() != nullptr);
    uint8_t *p = src.WriteBuffer(c.w, c.h, c.colours, c.subpix);
    for (unsigned int i = 0; i < src.Size(); i++) p[i] = static_cast<uint8_t>((i * 31 + i / 997) % 251);

    Image copied;
    copied.Assign(src);
    copied.Scale(c.w / 2, c.h / 2);

    Image scaled;
    scaled.ScaleFrom(src, c.w / 2, c.h / 2);
    REQUIRE(scaled.Width() == copied.Width());
    REQUIRE(scaled.Height() == copied.Height());
    REQUIRE(scaled.LineSize() == copied.LineSize());
    REQUIRE(scaled.Size() == copied.Size());
    REQUIRE(scaled.PixFormat() == copied.PixFormat());
    // Compare the visible bytes of each row; sws_scale leaves row padding unwritten.
    const AVPixelFormat fmt = copied.PixFormat();
    const int ow = copied.Width(), oh = copied.Height();
    Planes a = plane_view(copied, fmt, ow, oh);
    Planes b = plane_view(scaled, fmt, ow, oh);
    const AVPixFmtDescriptor *desc = av_pix_fmt_desc_get(fmt);
    for (int plane = 0; plane < 4 && a.data[plane]; plane++) {
      const int rows = plane ? AV_CEIL_RSHIFT(oh, static_cast<int>(desc->log2_chroma_h)) : oh;
      const int bytes = av_image_get_linesize(fmt, ow, plane);
      for (int y = 0; y < rows; y++) {
        REQUIRE(memcmp(a.data[plane] + static_cast<size_t>(y) * a.stride[plane],
                       b.data[plane] + static_cast<size_t>(y) * b.stride[plane], bytes) == 0);
      }
    }

    const uint8_t *buffer = scaled.Buffer();
    scaled.ScaleFrom(src, c.w / 2, c.h / 2);
    CHECK(scaled.Buffer() == buffer);
  }
}

TEST_CASE("Image::Flip YUV420P", "[image]") {
  bootstrap_image_config();
  const int w = 640, h = 480;
  Image image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);

  Planes src = plane_view(image, AV_PIX_FMT_YUV420P, w, h);
  memset(src.data[0], 0x10, static_cast<size_t>(src.stride[0]) * h);
  memset(src.data[1], 0x20, static_cast<size_t>(src.stride[1]) * (h / 2));
  memset(src.data[2], 0x30, static_cast<size_t>(src.stride[2]) * (h / 2));
  src.data[0][20 * src.stride[0] + 10] = 200;
  src.data[1][30 * src.stride[1] + 40] = 210;

  SECTION("horizontal") {
    image.Flip(true);
    Planes dst = plane_view(image, AV_PIX_FMT_YUV420P, w, h);
    REQUIRE(dst.data[0][20 * dst.stride[0] + (w - 1 - 10)] == 200);
    REQUIRE(dst.data[1][30 * dst.stride[1] + (w / 2 - 1 - 40)] == 210);
  }

  SECTION("vertical") {
    image.Flip(false);
    Planes dst = plane_view(image, AV_PIX_FMT_YUV420P, w, h);
    REQUIRE(dst.data[0][(h - 1 - 20) * dst.stride[0] + 10] == 200);
    REQUIRE(dst.data[1][(h / 2 - 1 - 30) * dst.stride[1] + 40] == 210);
  }
}

// Regression: Image::Crop built a tightly packed width * colours buffer.
// AssignDirect wants 32-byte aligned rows and, for YUV420P, the chroma planes
// as well, so it refused that buffer whenever the cropped row wasn't a
// multiple of 32 bytes or the image was planar: "Attempt to directly assign
// buffer from an undersized buffer", the image stayed uncropped and the new
// buffer leaked. nph-zms crops every frame of a zoomed live stream.
TEST_CASE("Image::Crop YUV420P", "[image]") {
  bootstrap_image_config();
  const int w = 1280, h = 720;
  Image image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);

  Planes src = plane_view(image, AV_PIX_FMT_YUV420P, w, h);
  memset(src.data[0], 0x10, static_cast<size_t>(src.stride[0]) * h);
  memset(src.data[1], 0x20, static_cast<size_t>(src.stride[1]) * (h / 2));
  memset(src.data[2], 0x30, static_cast<size_t>(src.stride[2]) * (h / 2));
  src.data[0][120 * src.stride[0] + 100] = 200;  // luma (100, 120)
  src.data[1][61 * src.stride[1] + 51] = 210;    // U (51, 61)
  src.data[2][62 * src.stride[2] + 52] = 220;    // V (52, 62)

  // 1164x656 from (58, 32): the crop nph-zms makes at the first zoom step.
  const unsigned int lo_x = 58, lo_y = 32, cw = 1164, ch = 656;
  REQUIRE(image.Crop(lo_x, lo_y, lo_x + cw - 1, lo_y + ch - 1));
  REQUIRE(image.Width() == cw);
  REQUIRE(image.Height() == ch);
  REQUIRE(image.Size() == static_cast<unsigned int>(
            av_image_get_buffer_size(AV_PIX_FMT_YUV420P, cw, ch, 32)));

  Planes dst = plane_view(image, AV_PIX_FMT_YUV420P, cw, ch);
  REQUIRE(dst.data[0][(120 - lo_y) * dst.stride[0] + (100 - lo_x)] == 200);
  REQUIRE(dst.data[1][(61 - lo_y / 2) * dst.stride[1] + (51 - lo_x / 2)] == 210);
  REQUIRE(dst.data[2][(62 - lo_y / 2) * dst.stride[2] + (52 - lo_x / 2)] == 220);
  REQUIRE(dst.data[1][0] == 0x20);
  REQUIRE(dst.data[2][0] == 0x30);
}

// A YUV420P chroma sample covers 2x2 luma pixels, so a crop starting on an odd
// luma column or row can't start its chroma with it: the chroma would be half a
// pixel off. Crop moves the window to the even position instead, keeping its
// size.
TEST_CASE("Image::Crop YUV420P from an odd position keeps chroma aligned", "[image]") {
  bootstrap_image_config();
  const int w = 128, h = 64;
  Image image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);

  Planes src = plane_view(image, AV_PIX_FMT_YUV420P, w, h);
  for (int y = 0; y < h; y++)
    for (int x = 0; x < w; x++)
      src.data[0][y * src.stride[0] + x] = static_cast<uint8_t>(x + y);
  for (int y = 0; y < h / 2; y++)
    for (int x = 0; x < w / 2; x++)
      src.data[1][y * src.stride[1] + x] = static_cast<uint8_t>(x * 2 + y);

  const unsigned int lo_x = 11, lo_y = 7, cw = 40, ch = 20;
  REQUIRE(image.Crop(lo_x, lo_y, lo_x + cw - 1, lo_y + ch - 1));
  REQUIRE(image.Width() == cw);
  REQUIRE(image.Height() == ch);

  // Starts at (10, 6), whose chroma sample is (5, 3).
  Planes dst = plane_view(image, AV_PIX_FMT_YUV420P, cw, ch);
  REQUIRE(dst.data[0][0] == static_cast<uint8_t>(10 + 6));
  REQUIRE(dst.data[1][0] == static_cast<uint8_t>(5 * 2 + 3));
}

TEST_CASE("Image::Crop RGBA with a row that is not a multiple of 32 bytes", "[image]") {
  bootstrap_image_config();
  const int w = 64, h = 16;
  Image image(w, h, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA);
  for (int y = 0; y < h; y++)
    for (int x = 0; x < w; x++)
      for (int c = 0; c < 4; c++)
        image.Buffer()[y * image.LineSize() + x * 4 + c] = static_cast<uint8_t>(y * 16 + x + c);

  // 13 pixels = 52 bytes per row; AssignDirect wants 64.
  REQUIRE(image.Crop(5, 3, 17, 10));
  REQUIRE(image.Width() == 13u);
  REQUIRE(image.Height() == 8u);
  REQUIRE(image.LineSize() == 64u);
  for (int y = 0; y < 8; y++)
    for (int x = 0; x < 13; x++)
      REQUIRE(image.Buffer()[y * image.LineSize() + x * 4] == static_cast<uint8_t>((y + 3) * 16 + (x + 5)));
}

// Regression: a zone alarm highlight (RGB) overlaid onto a planar YUV420P
// analysis image used to call Colourise() — which only handles GRAY8, so it
// bailed with "already colourised, colours: 1" (the GRAY8/YUV420P alias) and
// then walked the 1.5x planar buffer as 3x packed RGB (OOB write). Highlights
// are now built in the target's YUV420P format and Overlay() copies luma plus
// the shared chroma sample, keyed on a non-zero source luma marker.
TEST_CASE("Image::Overlay YUV420P highlight", "[image]") {
  bootstrap_image_config();
  const int w = 64, h = 48;

  Image target(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
  Planes tgt = plane_view(target, AV_PIX_FMT_YUV420P, w, h);
  memset(tgt.data[0], 16, static_cast<size_t>(tgt.stride[0]) * h);     // dim luma
  memset(tgt.data[1], 128, static_cast<size_t>(tgt.stride[1]) * (h / 2));  // neutral chroma
  memset(tgt.data[2], 128, static_cast<size_t>(tgt.stride[2]) * (h / 2));

  // Transparent (Y=0) highlight with a 2x2 luma marker fully covering chroma
  // sample (5,5), plus a single-pixel marker partially covering sample (10,10).
  Image high(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
  Planes hi = plane_view(high, AV_PIX_FMT_YUV420P, w, h);
  memset(hi.data[0], 0, static_cast<size_t>(hi.stride[0]) * h);
  memset(hi.data[1], 0, static_cast<size_t>(hi.stride[1]) * (h / 2));
  memset(hi.data[2], 0, static_cast<size_t>(hi.stride[2]) * (h / 2));
  for (int y : {10, 11}) for (int x : {10, 11}) hi.data[0][y * hi.stride[0] + x] = 200;
  hi.data[1][5 * hi.stride[1] + 5] = 84;   // red-ish chroma
  hi.data[2][5 * hi.stride[2] + 5] = 255;
  hi.data[0][20 * hi.stride[0] + 20] = 150;  // single covering pixel of sample (10,10)
  hi.data[1][10 * hi.stride[1] + 10] = 43;   // green-ish chroma
  hi.data[2][10 * hi.stride[2] + 10] = 21;

  target.Overlay(high);

  Planes out = plane_view(target, AV_PIX_FMT_YUV420P, w, h);
  // Marked luma copied; unmarked luma untouched.
  for (int y : {10, 11}) for (int x : {10, 11})
    CHECK(out.data[0][y * out.stride[0] + x] == 200);
  CHECK(out.data[0][20 * out.stride[0] + 20] == 150);
  CHECK(out.data[0][0] == 16);
  CHECK(out.data[0][5 * out.stride[0] + 5] == 16);
  // Chroma copied for any covered sample; untouched elsewhere.
  CHECK(out.data[1][5 * out.stride[1] + 5] == 84);
  CHECK(out.data[2][5 * out.stride[2] + 5] == 255);
  CHECK(out.data[1][10 * out.stride[1] + 10] == 43);
  CHECK(out.data[2][10 * out.stride[2] + 10] == 21);
  CHECK(out.data[1][0] == 128);
  CHECK(out.data[2][0] == 128);
}

// Regression: monitors whose decoder emits native YUV420P (the passthrough
// default for H.264/H.265) get an analysis image in YUV420P even when the
// configured Colours is RGB, so the zone alarm highlight arrives as
// RGB24/RGB32. Overlay() used to funnel that combination into Colourise() —
// which warns "Target image is already colourised, colours: 1" and returns —
// then walked the planar YUV buffer as packed RGB, corrupting the saved
// analysis jpegs. The marked (non-black) highlight pixels must instead be
// converted to luma + the shared chroma sample.
TEST_CASE("Image::Overlay RGB highlight onto YUV420P", "[image]") {
  bootstrap_image_config();
  const int w = 64, h = 48;

  Image target(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
  Planes tgt = plane_view(target, AV_PIX_FMT_YUV420P, w, h);
  memset(tgt.data[0], 16, static_cast<size_t>(tgt.stride[0]) * h);      // dim luma
  memset(tgt.data[1], 128, static_cast<size_t>(tgt.stride[1]) * (h / 2));  // neutral chroma
  memset(tgt.data[2], 128, static_cast<size_t>(tgt.stride[2]) * (h / 2));

  // Alarm red as it should land in the YUV target.
  const YUV red_yuv = brg_to_yuv(kRGBRed);
  const uint8_t exp_y = Y_VAL(red_yuv), exp_u = U_VAL(red_yuv), exp_v = V_VAL(red_yuv);

  auto check_target = [&]() {
    Planes out = plane_view(target, AV_PIX_FMT_YUV420P, w, h);
    // Marked pixel converted; luma elsewhere untouched.
    CHECK(out.data[0][10 * out.stride[0] + 10] == exp_y);
    CHECK(out.data[0][0] == 16);
    CHECK(out.data[0][10 * out.stride[0] + 11] == 16);
    // Shared chroma sample (5,5) carries the alarm colour; untouched elsewhere.
    CHECK(out.data[1][5 * out.stride[1] + 5] == exp_u);
    CHECK(out.data[2][5 * out.stride[2] + 5] == exp_v);
    CHECK(out.data[1][0] == 128);
    CHECK(out.data[2][0] == 128);
  };

  SECTION("RGB24 highlight") {
    Image high(w, h, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
    high.Clear();
    uint8_t *p = high.Buffer() + 10 * high.LineSize() + 10 * 3;
    p[0] = 0xff;  // R
    target.Overlay(high);
    check_target();
  }

  SECTION("RGB32 RGBA highlight") {
    Image high(w, h, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA);
    high.Clear();
    uint8_t *p = high.Buffer() + 10 * high.LineSize() + 10 * 4;
    p[0] = 0xff;  // R
    target.Overlay(high);
    check_target();
  }

  SECTION("RGB32 BGRA highlight") {
    Image high(w, h, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_BGRA);
    high.Clear();
    uint8_t *p = high.Buffer() + 10 * high.LineSize() + 10 * 4;
    p[2] = 0xff;  // R sits at byte 2 in BGRA
    target.Overlay(high);
    check_target();
  }
}

// HighlightEdges must be able to emit a YUV420P highlight (so it can be
// overlaid onto a YUV420P analysis image in the same format). A filled blob's
// border pixels become non-zero luma markers carrying the alarm chroma.
TEST_CASE("Image::HighlightEdges YUV420P output", "[image]") {
  bootstrap_image_config();
  const int w = 64, h = 48;

  Image src(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
  src.Clear();
  // Fill an interior rectangle so it has edges away from the image border.
  for (int y = 10; y < 30; y++)
    for (int x = 10; x < 40; x++)
      src.Buffer()[y * src.LineSize() + x] = 255;

  Rgb red = kRGBRed;  // alarm colour
  Image *high = src.HighlightEdges(red, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P, nullptr);
  REQUIRE(high != nullptr);
  REQUIRE(high->PixFormat() == AV_PIX_FMT_YUV420P);

  Planes hi = plane_view(*high, AV_PIX_FMT_YUV420P, w, h);
  // A border pixel of the blob must carry a non-zero luma marker; an interior
  // pixel (not an edge) and an outside pixel must stay transparent (Y=0).
  CHECK(hi.data[0][10 * hi.stride[0] + 20] != 0);  // top edge
  CHECK(hi.data[0][20 * hi.stride[0] + 25] == 0);  // interior, not an edge
  CHECK(hi.data[0][0] == 0);                        // outside the blob
  delete high;
}

// A File monitor reads its source JPEG into a monitor-sized Image on every
// capture. A file with larger dimensions must get a buffer sized for the file,
// not be decoded into the smaller existing one. refs GHSA-rpp4-xmqm-84ff
TEST_CASE("Image::ReadJpeg reallocates for a larger JPEG", "[image]") {
  bootstrap_image_config();
  const unsigned int big_w = 256, big_h = 192;
  const unsigned int small_w = 64, small_h = 48;

  Image big(big_w, big_h, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA);
  big.Clear();
  char path[] = "/tmp/zm_readjpeg_XXXXXX.jpg";
  int fd = mkstemps(path, 4);
  REQUIRE(fd >= 0);
  close(fd);
  REQUIRE(big.WriteJpeg(path, 90));

  Image small(small_w, small_h, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA);
  const unsigned int small_size = small.Size();
  REQUIRE(small.ReadJpeg(path, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA));
  unlink(path);

  CHECK(small.Width() == big_w);
  CHECK(small.Height() == big_h);
  // The buffer must hold every decoded row at the image's stride.
  CHECK(small.LineSize() >= big_w * 4);
  CHECK(small.Size() >= small.LineSize() * big_h);
  CHECK(small.Size() > small_size);
}

// A failed write (a full disk) ends in zm_jpeg_error_exit, which longjmps to
// jpg_err.setjmp_buffer; WriteJpeg set that only for fifo writes, so the jump
// went to a frame that had already returned, or to a buffer never set.
TEST_CASE("Image::WriteJpeg returns false when the file cannot be written", "[Image]") {
  bootstrap_image_config();
  Image image(64, 48, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
  image.Clear();
  char path[] = "/tmp/zm_jpeg_write_error_XXXXXX.jpg";
  int fd = mkstemps(path, 4);
  REQUIRE(fd >= 0);
  close(fd);

  pid_t child = fork();
  REQUIRE(child >= 0);
  if (child == 0) {
    alarm(10);
    // Any write to the file now fails (EFBIG), as on a full disk.
    signal(SIGXFSZ, SIG_IGN);
    struct rlimit no_size = {0, 0};
    setrlimit(RLIMIT_FSIZE, &no_size);
    _exit(image.WriteJpeg(path) ? 1 : 0);
  }
  int status = 0;
  REQUIRE(waitpid(child, &status, 0) == child);
  unlink(path);
  INFO("wait status " << status);
  CHECK(WIFEXITED(status));
  CHECK(WEXITSTATUS(status) == 0);
}


static std::vector<JOCTET> reference_encode_yuv(const Image &image, int quality) {
  const int w = static_cast<int>(image.Width());
  const int h = static_cast<int>(image.Height());
  const AVPixelFormat fmt = image.PixFormat();
  const bool is_422 = (fmt == AV_PIX_FMT_YUV422P || fmt == AV_PIX_FMT_YUVJ422P);
  const bool limited = (fmt == AV_PIX_FMT_YUV420P || fmt == AV_PIX_FMT_YUV422P);

  uint8_t *plane[4] = {nullptr, nullptr, nullptr, nullptr};
  int ls[4] = {0, 0, 0, 0};
  REQUIRE(av_image_fill_arrays(plane, ls, image.Buffer(), fmt, w, h, 32) > 0);

  jpeg_compress_struct cinfo;
  jpeg_error_mgr jerr;
  memset(&cinfo, 0, sizeof(cinfo));
  cinfo.err = jpeg_std_error(&jerr);
  jpeg_create_compress(&cinfo);

  unsigned char *outbuf = nullptr;
  unsigned long outsize = 0;
  jpeg_mem_dest(&cinfo, &outbuf, &outsize);

  cinfo.image_width = w;
  cinfo.image_height = h;
  cinfo.input_components = 3;
  cinfo.in_color_space = JCS_YCbCr;

  jpeg_set_defaults(&cinfo);
  jpeg_set_quality(&cinfo, quality, FALSE);
  cinfo.dct_method = JDCT_FASTEST;

  jpeg_start_compress(&cinfo, TRUE);

  const unsigned chroma_v_shift = is_422 ? 0u : 1u;
  std::vector<uint8_t> tmprow(static_cast<size_t>(w) * 3);
  JSAMPROW row_ptr = tmprow.data();

  while (cinfo.next_scanline < cinfo.image_height) {
    const unsigned y = cinfo.next_scanline;
    const unsigned cy = y >> chroma_v_shift;
    const uint8_t *yrow = plane[0] + static_cast<size_t>(y) * ls[0];
    const uint8_t *urow = plane[1] + static_cast<size_t>(cy) * ls[1];
    const uint8_t *vrow = plane[2] + static_cast<size_t>(cy) * ls[2];
    for (int x = 0; x < w; ++x) {
      int yy = yrow[x], uu = urow[x >> 1], vv = vrow[x >> 1];
      if (limited) {  // expand to the full range JPEG expects
        yy = ((std::clamp(yy, 16, 235) - 16) * 298 + 128) >> 8;
        uu = ((std::clamp(uu, 16, 240) - 16) * 291 + 304) >> 8;
        vv = ((std::clamp(vv, 16, 240) - 16) * 291 + 304) >> 8;
      }
      tmprow[static_cast<size_t>(x) * 3 + 0] = yy;
      tmprow[static_cast<size_t>(x) * 3 + 1] = uu;
      tmprow[static_cast<size_t>(x) * 3 + 2] = vv;
    }
    jpeg_write_scanlines(&cinfo, &row_ptr, 1);
  }

  jpeg_finish_compress(&cinfo);
  jpeg_destroy_compress(&cinfo);

  std::vector<JOCTET> result(outbuf, outbuf + outsize);
  free(outbuf);
  return result;
}

static std::vector<JOCTET> reference_encode_rgb(const Image &image, int quality) {
  const int w = static_cast<int>(image.Width());
  const int h = static_cast<int>(image.Height());

  jpeg_compress_struct cinfo;
  jpeg_error_mgr jerr;
  memset(&cinfo, 0, sizeof(cinfo));
  cinfo.err = jpeg_std_error(&jerr);
  jpeg_create_compress(&cinfo);

  unsigned char *outbuf = nullptr;
  unsigned long outsize = 0;
  jpeg_mem_dest(&cinfo, &outbuf, &outsize);

  cinfo.image_width = w;
  cinfo.image_height = h;
  cinfo.input_components = 3;
  cinfo.in_color_space = JCS_RGB;

  jpeg_set_defaults(&cinfo);
  jpeg_set_quality(&cinfo, quality, FALSE);
  cinfo.dct_method = JDCT_FASTEST;

  jpeg_start_compress(&cinfo, TRUE);

  JSAMPROW row_pointer = const_cast<JSAMPROW>(image.Buffer());
  while (cinfo.next_scanline < cinfo.image_height) {
    jpeg_write_scanlines(&cinfo, &row_pointer, 1);
    row_pointer += image.LineSize();
  }

  jpeg_finish_compress(&cinfo);
  jpeg_destroy_compress(&cinfo);

  std::vector<JOCTET> result(outbuf, outbuf + outsize);
  free(outbuf);
  return result;
}

TEST_CASE("Image::EncodeJpeg raw YUV matches legacy", "[Image]") {
  bootstrap_image_config();
  const int quality = 75;

  struct Case { int w; int h; AVPixelFormat fmt; };
  std::vector<Case> cases = {
    {64, 48, AV_PIX_FMT_YUV420P},
    {64, 37, AV_PIX_FMT_YUV420P},
    {70, 37, AV_PIX_FMT_YUV420P},
    {69, 37, AV_PIX_FMT_YUV420P},
    {72, 40, AV_PIX_FMT_YUV420P},
    {17, 9, AV_PIX_FMT_YUV420P},
    {470, 264, AV_PIX_FMT_YUV420P},
    {633, 356, AV_PIX_FMT_YUV420P},
    {64, 48, AV_PIX_FMT_YUV422P},
  };

  for (auto &c : cases) {
    const bool is_422 = (c.fmt == AV_PIX_FMT_YUV422P || c.fmt == AV_PIX_FMT_YUVJ422P);
    Image img(c.w, c.h, ZM_COLOUR_GRAY8,
              (c.fmt == AV_PIX_FMT_YUV420P || c.fmt == AV_PIX_FMT_YUVJ420P)
                  ? ZM_SUBPIX_ORDER_YUV420P
                  : ZM_SUBPIX_ORDER_YUV422P);

    uint8_t *plane[4] = {nullptr, nullptr, nullptr, nullptr};
    int ls[4] = {0, 0, 0, 0};
    REQUIRE(av_image_fill_arrays(plane, ls, img.Buffer(), c.fmt, c.w, c.h, 32) > 0);
    const int cr = is_422 ? c.h : (c.h + 1) / 2;
    const int cw = (c.w + 1) / 2;
    for (int y = 0; y < c.h; ++y)
      for (int x = 0; x < c.w; ++x)
        plane[0][static_cast<size_t>(y) * ls[0] + x] =
            static_cast<uint8_t>((x * 7 + y * 13) ^ 0x5a);
    for (int y = 0; y < cr; ++y)
      for (int x = 0; x < cw; ++x) {
        plane[1][static_cast<size_t>(y) * ls[1] + x] =
            static_cast<uint8_t>((x * 11 + y * 17) ^ 0x3c);
        plane[2][static_cast<size_t>(y) * ls[2] + x] =
            static_cast<uint8_t>((x * 19 + y * 23) ^ 0x9e);
      }

    std::vector<JOCTET> outbuf(1 << 20);
    size_t outsize = 0;
    REQUIRE(img.EncodeJpeg(outbuf.data(), outbuf.size(), &outsize, quality));
    std::vector<JOCTET> actual(outbuf.begin(), outbuf.begin() + outsize);

    std::vector<JOCTET> expected = reference_encode_yuv(img, quality);
    INFO("case " << c.w << "x" << c.h);
    REQUIRE(actual == expected);
  }
}

TEST_CASE("Image::EncodeJpeg cached struct no raw leak", "[Image]") {
  bootstrap_image_config();
  const int quality = 75;

  Image yuv(32, 24, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
  std::vector<JOCTET> buf(1 << 20);
  size_t sz = 0;
  REQUIRE(yuv.EncodeJpeg(buf.data(), buf.size(), &sz, quality));

  Image rgb(32, 24, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
  for (int y = 0; y < 24; ++y)
    for (int x = 0; x < 32; ++x) {
      uint8_t *p = rgb.Buffer() + static_cast<size_t>(y) * rgb.LineSize() + x * 3;
      p[0] = static_cast<uint8_t>(x * 3 + y);
      p[1] = static_cast<uint8_t>(x + y * 5);
      p[2] = static_cast<uint8_t>(x * 7 ^ y);
    }

  std::vector<JOCTET> outbuf(1 << 20);
  size_t outsize = 0;
  REQUIRE(rgb.EncodeJpeg(outbuf.data(), outbuf.size(), &outsize, quality));
  std::vector<JOCTET> actual(outbuf.begin(), outbuf.begin() + outsize);
  std::vector<JOCTET> expected = reference_encode_rgb(rgb, quality);
  REQUIRE(actual == expected);
}

namespace {
class JpegCacheProbe : public Image {
 public:
  static bool WriteCached(int quality) { return writejpg_ccinfo[quality] != nullptr; }
  static bool EncodeCached(int quality) { return encodejpg_ccinfo[quality] != nullptr; }
};
}  // namespace

// The quality options accept any integer, but a compressor is cached only for
// each quality 0-100; a quality outside that indexed past the cache arrays.
// A JPEG larger than the caller's buffer, e.g. zms mode=single at a large
// scale= (GHSA-6cvg-whpc-m9cp), was copied past the end of the buffer.
// EncodeJpeg now drops it and returns false.
TEST_CASE("Image::EncodeJpeg refuses a JPEG larger than its buffer", "[Image]") {
  bootstrap_image_config();
  const int quality = 100;
  const JOCTET fill = 0xA5;
  const size_t guard = 64 * 1024;

  Image rgb(256, 256, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
  Image yuv(256, 256, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
  uint32_t seed = 12345;
  auto noise = [&seed](uint8_t *p, size_t n) {
    for (size_t i = 0; i < n; i++) {
      seed = seed * 1103515245 + 12345;
      p[i] = static_cast<uint8_t>(seed >> 16);
    }
  };
  noise(rgb.Buffer(), rgb.Size());
  noise(yuv.Buffer(), yuv.Size());

  for (const Image *image : {&rgb, &yuv}) {
    INFO((image == &rgb ? "RGB24" : "YUV420P"));
    std::vector<JOCTET> big(4 << 20);
    size_t full = 0;
    REQUIRE(image->EncodeJpeg(big.data(), big.size(), &full, quality));
    REQUIRE(full > 16384);

    // Too small: refused, nothing written past the end, size 0.
    std::vector<JOCTET> small(16384 + guard, fill);
    size_t size = 1;
    CHECK_FALSE(image->EncodeJpeg(small.data(), 16384, &size, quality));
    CHECK(size == 0);
    CHECK(std::all_of(small.begin() + 16384, small.end(), [fill](JOCTET b) { return b == fill; }));

    // One byte short of the full JPEG, which ends in the last partial block.
    std::vector<JOCTET> almost(full - 1 + guard, fill);
    size = 1;
    CHECK_FALSE(image->EncodeJpeg(almost.data(), full - 1, &size, quality));
    CHECK(size == 0);
    CHECK(std::all_of(almost.begin() + (full - 1), almost.end(), [fill](JOCTET b) { return b == fill; }));

    // Exactly the right size still encodes, and the same bytes as before: the
    // cached compressor is fine after a refused encode.
    std::vector<JOCTET> exact(full);
    size = 0;
    REQUIRE(image->EncodeJpeg(exact.data(), exact.size(), &size, quality));
    CHECK(size == full);
    CHECK(std::equal(exact.begin(), exact.end(), big.begin()));
  }
}

TEST_CASE("Image::WriteJpeg and EncodeJpeg clamp an out of range quality", "[Image]") {
  Image::Deinitialise();  // empties the caches
  bootstrap_image_config();
  Image image(32, 24, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
  image.Clear();
  char path[] = "/tmp/zm_jpeg_quality_XXXXXX.jpg";
  int fd = mkstemps(path, 4);
  REQUIRE(fd >= 0);
  close(fd);
  std::vector<JOCTET> buf(1 << 20);
  size_t size = 0;

  const int file_quality = config.jpeg_file_quality;
  const int stream_quality = config.jpeg_stream_quality;
  config.jpeg_file_quality = 101;
  config.jpeg_stream_quality = 101;
  CHECK(image.WriteJpeg(path));
  CHECK(image.EncodeJpeg(buf.data(), buf.size(), &size));
  CHECK(JpegCacheProbe::WriteCached(100));
  CHECK(JpegCacheProbe::EncodeCached(100));
  config.jpeg_file_quality = file_quality;
  config.jpeg_stream_quality = stream_quality;

  CHECK(image.WriteJpeg(path, -1));
  CHECK(image.EncodeJpeg(buf.data(), buf.size(), &size, -1));
  CHECK(JpegCacheProbe::WriteCached(0));
  CHECK(JpegCacheProbe::EncodeCached(0));
  unlink(path);
}

TEST_CASE("Image::Fill polygon writes the expected pixels for each density", "[image]") {
  bootstrap_image_config();
  const int w = 16, h = 12;
  // U shape: rows 1-6 have two spans (x 1-4, 8-11), rows 7-9 one span (x 1-11).
  Polygon poly(std::vector<Vector2>{{1, 1}, {4, 1}, {4, 7}, {8, 7}, {8, 1}, {11, 1}, {11, 10}, {1, 10}});

  struct Format { int colours; int order; int bpp; };
  for (Format f : {Format{ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE, 1},
                   Format{ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB, 3},
                   Format{ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA, 4}}) {
    for (int density : {1, 2, 3}) {
      Image image(w, h, f.colours, f.order);
      memset(image.Buffer(), 0, image.Size());
      image.Fill(0xFF, density, poly);
      for (int y = 0; y < h; y++) {
        for (int x = 0; x < w; x++) {
          bool inside = y >= 1 && y <= 9 && ((x >= 1 && x <= 4) || (x >= 8 && x <= 11) || (y >= 7 && x >= 1 && x <= 11));
          bool expected = inside && x % density == 0 && y % density == 0;
          REQUIRE((image.Buffer()[y * image.LineSize() + x * f.bpp] != 0) == expected);
        }
      }
    }
  }
}

TEST_CASE("Image::Blend YUV420P blends only luma", "[image]") {
  bootstrap_image_config();
  const int w = 64, h = 16;
  Image ref(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
  Image frame(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
  Planes rp = plane_view(ref, AV_PIX_FMT_YUV420P, w, h);
  Planes fp = plane_view(frame, AV_PIX_FMT_YUV420P, w, h);
  const size_t ysize = static_cast<size_t>(rp.stride[0]) * h;
  REQUIRE(ref.LineSize() == static_cast<unsigned int>(rp.stride[0]));
  REQUIRE(rp.data[0] == ref.Buffer());

  Image gray_ref(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
  Image gray_frame(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
  REQUIRE(gray_ref.LineSize() == ref.LineSize());
  for (size_t i = 0; i < ysize; i++) {
    rp.data[0][i] = static_cast<uint8_t>(i * 3);
    fp.data[0][i] = static_cast<uint8_t>(255 - i * 5);
  }
  memcpy(gray_ref.Buffer(), rp.data[0], ysize);
  memcpy(gray_frame.Buffer(), fp.data[0], ysize);
  memset(rp.data[1], 0x11, rp.stride[1] * (h / 2));
  memset(rp.data[2], 0x22, rp.stride[2] * (h / 2));
  memset(fp.data[1], 0xE1, fp.stride[1] * (h / 2));
  memset(fp.data[2], 0xE2, fp.stride[2] * (h / 2));

  for (int pass = 0; pass < 2; pass++) {
    ref.Blend(frame, 25);
    gray_ref.Blend(gray_frame, 25);
    Planes p = plane_view(ref, AV_PIX_FMT_YUV420P, w, h);
    REQUIRE(memcmp(p.data[0], gray_ref.Buffer(), ysize) == 0);
    for (int y = 0; y < h / 2; y++)
      for (int x = 0; x < w / 2; x++) {
        REQUIRE(p.data[1][y * p.stride[1] + x] == 0x11);
        REQUIRE(p.data[2][y * p.stride[2] + x] == 0x22);
      }
  }

  // A same-sized Assign reuses the buffer; the next blend must keep its chroma.
  Image fresh(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
  Planes np = plane_view(fresh, AV_PIX_FMT_YUV420P, w, h);
  memset(np.data[0], 0x80, ysize);
  memset(np.data[1], 0x33, np.stride[1] * (h / 2));
  memset(np.data[2], 0x44, np.stride[2] * (h / 2));
  ref.Assign(fresh);
  ref.Blend(frame, 25);
  Planes p = plane_view(ref, AV_PIX_FMT_YUV420P, w, h);
  for (int y = 0; y < h / 2; y++)
    for (int x = 0; x < w / 2; x++) {
      REQUIRE(p.data[1][y * p.stride[1] + x] == 0x33);
      REQUIRE(p.data[2][y * p.stride[2] + x] == 0x44);
    }
}

// DrawBox outlines a detection in every format a monitor's image can be in.
// Coordinates come from inference, so they can be inverted or off the image.
TEST_CASE("Image::DrawBox outlines a box in each pixel format", "[image]") {
  const int w = 16, h = 12;

  SECTION("RGB24") {
    Image image(w, h, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
    image.Clear();
    image.DrawBox(2, 3, 9, 7, kRGBRed);
    const uint8_t *edge = image.Buffer(2, 5);
    CHECK(edge[0] == 0xff);  // R
    CHECK(edge[1] == 0);
    CHECK(edge[2] == 0);
    CHECK(image.Buffer(9, 3)[0] == 0xff);  // top right corner
    CHECK(image.Buffer(5, 7)[0] == 0xff);  // bottom edge
    CHECK(image.Buffer(5, 5)[0] == 0);     // inside stays clear
    CHECK(image.Buffer(10, 5)[0] == 0);    // outside stays clear
  }

  SECTION("RGB32") {
    Image image(w, h, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA);
    image.Clear();
    image.DrawBox(2, 3, 9, 7, kRGBBlue);
    const uint8_t *edge = image.Buffer(9, 5);
    CHECK(edge[0] == 0);
    CHECK(edge[2] == 0xff);  // B
    CHECK(image.Buffer(5, 5)[2] == 0);
  }

  SECTION("GRAY8 takes the colour's brightness") {
    Image image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
    image.Clear();
    image.DrawBox(2, 3, 9, 7, kRGBWhite);
    CHECK(*image.Buffer(2, 3) == 0xff);
    CHECK(*image.Buffer(5, 5) == 0);
  }

  SECTION("YUV420P colours luma and chroma") {
    Image image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
    Planes p = plane_view(image, AV_PIX_FMT_YUV420P, w, h);
    for (int y = 0; y < h; y++) memset(p.data[0] + y * p.stride[0], 16, w);
    for (int y = 0; y < h / 2; y++) {
      memset(p.data[1] + y * p.stride[1], 128, w / 2);
      memset(p.data[2] + y * p.stride[2], 128, w / 2);
    }
    image.DrawBox(2, 2, 9, 7, kRGBRed);
    CHECK(p.data[0][2 * p.stride[0] + 5] != 16);   // top edge luma
    CHECK(p.data[2][1 * p.stride[2] + 2] > 128);   // red pushes V up
    CHECK(p.data[0][5 * p.stride[0] + 5] == 16);   // inside untouched
    CHECK(p.data[2][2 * p.stride[2] + 3] == 128);
  }

  SECTION("YUVJ420P clamps full-range chroma instead of wrapping") {
    Image image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUVJ420P);
    Planes p = plane_view(image, AV_PIX_FMT_YUVJ420P, w, h);
    for (int y = 0; y < h; y++) memset(p.data[0] + y * p.stride[0], 16, w);
    for (int y = 0; y < h / 2; y++) {
      memset(p.data[1] + y * p.stride[1], 128, w / 2);
      memset(p.data[2] + y * p.stride[2], 128, w / 2);
    }
    // Pure red's full-range V rounds to 256; without the clamp the narrowing to
    // uint8_t would wrap it to 0, turning the red outline cyan.
    image.DrawBox(2, 2, 9, 7, kRGBRed);
    CHECK(p.data[2][1 * p.stride[2] + 2] == 255);  // top edge V clamped high
    CHECK(p.data[2][2 * p.stride[2] + 3] == 128);  // inside untouched
  }

  SECTION("thickness grows the outline inwards") {
    Image image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
    image.Clear();
    image.DrawBox(2, 2, 12, 10, kRGBWhite, 2);
    CHECK(*image.Buffer(3, 6) == 0xff);
    CHECK(*image.Buffer(4, 6) == 0);
  }

  SECTION("an inverted or off-image box is normalised and clamped") {
    Image image(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
    image.Clear();
    image.DrawBox(40, 30, -5, 4, kRGBWhite);
    CHECK(*image.Buffer(0, 6) == 0xff);       // left edge clamped to 0
    CHECK(*image.Buffer(w - 1, 6) == 0xff);   // right edge clamped to width-1
    CHECK(*image.Buffer(6, 4) == 0xff);       // top edge
    CHECK(*image.Buffer(6, 8) == 0);
  }
}

// A fill box that reaches past the image is cut to the image. It used to write past the end of
// the row, which with no row padding lands on the start of the next row.
TEST_CASE("Image::Fill with a box past the right edge stays inside the image", "[image]") {
  bootstrap_image_config();
  for (int density : {1, 2}) {
    Image image(8, 8, 8, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
    REQUIRE(image.LineSize() == 8u);
    memset(image.Buffer(), 0, image.Size());
    Box limits(Vector2(2, 2), Vector2(20, 3));
    if (density == 1) {
      image.Fill(0xFF, &limits);
    } else {
      image.Fill(0xFF, density, &limits);
    }
    REQUIRE(*image.Buffer(7, 2) == 0xFF);
    REQUIRE(*image.Buffer(2, 3) == 0xFF);
    // Outside the box: the left of rows 3 and 4, and the rows below the box.
    REQUIRE(*image.Buffer(0, 3) == 0);
    REQUIRE(*image.Buffer(1, 3) == 0);
    REQUIRE(*image.Buffer(0, 4) == 0);
    REQUIRE(*image.Buffer(4, 4) == 0);
  }
}

TEST_CASE("Image::Fill with a box wholly outside the image changes nothing", "[image]") {
  bootstrap_image_config();
  Image image(8, 8, 8, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
  memset(image.Buffer(), 0, image.Size());
  Box limits(Vector2(10, 2), Vector2(12, 3));
  image.Fill(0xFF, &limits);
  for (unsigned int i = 0; i < image.Size(); i++) {
    REQUIRE(image.Buffer()[i] == 0);
  }
}

TEST_CASE("Image::MaskPrivacy matches a per-pixel reference", "[image][privacy]") {
  bootstrap_image_config();
  constexpr Rgb colour = 0x814d2713;
  struct {
    AVPixelFormat format;
    unsigned int bytes_per_pixel;
    unsigned int chroma_y_divisor;
    std::array<uint8_t, 4> fill;
  } formats[] = {
    {AV_PIX_FMT_GRAY8,    1, 0, {0x13}},
    {AV_PIX_FMT_RGB24,    3, 0, {0x13, 0x27, 0x4d}},
    // Both 24-bit formats have historically written the same byte order.
    {AV_PIX_FMT_BGR24,    3, 0, {0x13, 0x27, 0x4d}},
    {AV_PIX_FMT_RGBA,     4, 0, {}},  // Native byte order of the Rgb value
    {AV_PIX_FMT_BGRA,     4, 0, {0x4d, 0x27, 0x13, 0x00}},
    {AV_PIX_FMT_ARGB,     4, 0, {0x00, 0x13, 0x27, 0x4d}},
    {AV_PIX_FMT_ABGR,     4, 0, {0x00, 0x4d, 0x27, 0x13}},
    {AV_PIX_FMT_YUV420P,  1, 2, {0x13}},
    {AV_PIX_FMT_YUVJ420P, 1, 2, {0x13}},
    {AV_PIX_FMT_YUV422P,  1, 1, {0x13}},
    {AV_PIX_FMT_YUVJ422P, 1, 1, {0x13}},
  };

  for (auto &f : formats) {
    if (f.format == AV_PIX_FMT_RGBA) {
      std::memcpy(f.fill.data(), &colour, sizeof(colour));
    }
    unsigned int bpp = 0, order = 0;
    REQUIRE(zm_colours_from_pixformat(f.format, bpp, order));
    REQUIRE(bpp == f.bytes_per_pixel);
    for (const auto &[w, h] : {std::pair{1, 1}, std::pair{1, 5}, std::pair{7, 4},
                              std::pair{8, 5}, std::pair{9, 4}, std::pair{32, 6},
                              std::pair{33, 7}, std::pair{65, 9}, std::pair{2049, 3}}) {
      CAPTURE(av_get_pix_fmt_name(f.format), w, h);
      const int image_size = av_image_get_buffer_size(f.format, w, h, 32);
      REQUIRE(image_size > 0);
      const int main_stride = FFALIGN(w * bpp, 32);
      const int tight_stride = w * bpp;
      for (int stride : {main_stride, tight_stride}) {
        CAPTURE(stride);
        // Leave guard bytes after the image and compare them along with all row padding.
        std::vector<uint8_t> frame(image_size + 32);
        std::vector<uint8_t> expected(frame.size());
        std::vector<uint8_t> mask(w * h);
        Image image(w, stride, h, bpp, order, frame.data());
        REQUIRE(image.PixFormat() == f.format);
        uint8_t *planes[4] = {};
        int plane_strides[4] = {};
        REQUIRE(av_image_fill_arrays(planes, plane_strides, expected.data(),
                                     f.format, w, h, 32) == image_size);

        // Reuse the same mask buffer with different contents.
        for (int pattern = 0; pattern < 6; ++pattern) {
          CAPTURE(pattern);
          for (int y = 0; y < h; ++y) {
            for (int x = 0; x < w; ++x) {
              // Pattern 4 exercises all 256 combinations of an eight-pixel block.
              const bool masked = (pattern == 1 && x == w - 1 && y == h - 1)
                  || (pattern == 2 && y % 2 && x >= w / 5 && x < 4 * w / 5)
                  || (pattern == 3 && (x + y) % 2)
                  || (pattern == 4 && (((x / 8 + y) >> (x % 8)) & 1))
                  || pattern == 5;
              const uint8_t values[] = {0x01, 0x80, 0xff};
              mask[y * w + x] = masked ? values[(x + y) % 3] : 0;
            }
          }
          for (size_t i = 0; i < frame.size(); ++i) {
            frame[i] = expected[i] = 0x90 + i % 97;
          }
          for (int y = 0; y < h; ++y) {
            for (int x = 0; x < w; ++x) {
              if (!mask[y * w + x]) continue;
              std::copy_n(f.fill.begin(), bpp, expected.data() + y * stride + x * bpp);
              if (f.chroma_y_divisor) {
                for (int p : {1, 2}) {
                  planes[p][(y / f.chroma_y_divisor) * plane_strides[p] + x / 2] = 128;
                }
              }
            }
          }
          image.MaskPrivacy(mask.data(), colour);
          REQUIRE(frame == expected);
        }
      }
    }
  }
}
