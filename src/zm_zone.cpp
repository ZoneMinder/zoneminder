//
// ZoneMinder Zone Class Implementation, $Date$, $Revision$
// Copyright (C) 2001-2008 Philip Coombes
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
// Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
//

#include "zm_zone.h"

#include "zm_fifo.h"
#include "zm_fifo_debug.h"
#include "zm_monitor.h"
#include "zm_motion.h"

#include <atomic>
#include <climits>
#include <cmath>
#include <cstdlib>

#if defined(__SSE2__)
#include <emmintrin.h>
#endif

void Zone::Setup(
  ZoneType p_type,
  const Polygon &p_polygon,
  const Rgb p_alarm_rgb,
  CheckMethod p_check_method,
  int p_min_pixel_threshold,
  int p_max_pixel_threshold,
  int p_min_alarm_pixels,
  int p_max_alarm_pixels,
  const Vector2 &p_filter_box,
  int p_min_filter_pixels,
  int p_max_filter_pixels,
  int p_min_blob_pixels,
  int p_max_blob_pixels,
  int p_min_blobs,
  int p_max_blobs,
  int p_overload_frames,
  int p_extend_alarm_frames
) {
  static std::atomic<uint64_t> last_serial{0};
  serial = ++last_serial;
  type = p_type;
  polygon = p_polygon;
  alarm_rgb = p_alarm_rgb;
  check_method = p_check_method;
  min_pixel_threshold = p_min_pixel_threshold;
  max_pixel_threshold = p_max_pixel_threshold;
  min_alarm_pixels = p_min_alarm_pixels;
  max_alarm_pixels = p_max_alarm_pixels;
  filter_box = p_filter_box;
  min_filter_pixels = p_min_filter_pixels;
  max_filter_pixels = p_max_filter_pixels;
  min_blob_pixels = p_min_blob_pixels;
  max_blob_pixels = p_max_blob_pixels;
  min_blobs = p_min_blobs;
  max_blobs = p_max_blobs;
  overload_frames = p_overload_frames;
  extend_alarm_frames = p_extend_alarm_frames;

#if 0
  Debug( 1, "Initialised zone %d/%s - %d - %dx%d - Rgb:%06x, CM:%d, MnAT:%d, MxAT:%d, MnAP:%d, MxAP:%d, FB:%dx%d, MnFP:%d, MxFP:%d, MnBS:%d, MxBS:%d, MnB:%d, MxB:%d, OF: %d, AF: %d",
         id, label.c_str(), type, polygon.Width(), polygon.Height(), alarm_rgb, check_method, min_pixel_threshold, max_pixel_threshold, min_alarm_pixels, max_alarm_pixels, filter_box.X(), filter_box.Y(), min_filter_pixels, max_filter_pixels, min_blob_pixels, max_blob_pixels, min_blobs, max_blobs, overload_frames, extend_alarm_frames );
#endif

  ResetStats();
  image = nullptr;

  overload_count = 0;
  extend_alarm_count = 0;

  pg_image = new Image(width_, height_, 1, ZM_SUBPIX_ORDER_NONE);
  pg_image->Clear();
  pg_image->Fill(0xff, polygon);
  pg_image->Outline(0xff, polygon);

  pixel_area = 0;
  ranges = new Range[height_];
  for ( unsigned int y = 0; y < height_; y++ ) {
    ranges[y].lo_x = -1;
    ranges[y].hi_x = 0;
    ranges[y].off_x = 0;
    const uint8_t *ppoly = pg_image->Buffer( 0, y );
    for ( unsigned int x = 0; x < width_; x++, ppoly++ ) {
      if ( *ppoly ) {
        pixel_area++;
        if ( ranges[y].lo_x == -1 ) {
          ranges[y].lo_x = x;
        }
        if ( ranges[y].hi_x < (int)x ) {
          ranges[y].hi_x = x;
        }
      }
    }
  }

  if (config.record_diag_images) {
    if (config.record_diag_images_fifo) {
      diag_path = stringtf("%s/diagpipe-%d-poly.jpg",
                           staticConfig.PATH_SOCKS.c_str(), id);

      Fifo::fifo_create_if_missing(diag_path);
    } else {
      diag_path = stringtf("%s/diag-%d-poly.jpg",
                           monitor->getStorage()->Path(), id);
    }

    pg_image->WriteJpeg(diag_path, config.record_diag_images_fifo);
  }
}  // end Zone::Setup

Zone::~Zone() {
  if (image)
    delete image;
  delete pg_image;
  delete[] ranges;
}

// Counts the kBlack pixels at the start of p, eight at a time while it can.
static int leading_black(const uint8_t *p, int count) {
  int i = 0;
  for (uint64_t word; i + 8 <= count; i += 8) {
    memcpy(&word, p + i, sizeof(word));
    if (word) break;
  }
  while (i < count && p[i] == kBlack) i++;
  return i;
}

void Zone::RecordStats(const Event *event) {
  std::string sql = stringtf(
                      "INSERT INTO Stats SET MonitorId=%d, ZoneId=%d, EventId=%" PRIu64 ", FrameId=%d, "
                      "PixelDiff=%d, AlarmPixels=%d, FilterPixels=%d, BlobPixels=%d, "
                      "Blobs=%d, MinBlobSize=%d, MaxBlobSize=%d, "
                      "MinX=%d, MinY=%d, MaxX=%d, MaxY=%d, Score=%d",
                      monitor->Id(), id, event->Id(), event->Frames(),
                      stats.pixel_diff_,
                      stats.alarm_pixels_,
                      stats.alarm_filter_pixels_,
                      stats.alarm_blob_pixels_,
                      stats.alarm_blobs_,
                      stats.min_blob_size_,
                      stats.max_blob_size_,
                      stats.alarm_box_.Lo().x_,
                      stats.alarm_box_.Lo().y_,
                      stats.alarm_box_.Hi().x_,
                      stats.alarm_box_.Hi().y_,
                      stats.score_
                    );
  zmDbDo(sql);
}  // end void Zone::RecordStats( const Event *event )

bool Zone::CheckOverloadCount() {
  if ( overload_count ) {
    Debug(4, "In overload mode, %d frames of %d remaining", overload_count, overload_frames);
    overload_count--;
    return false;
  }
  return true;
}  // end bool Zone::CheckOverloadCount()

void Zone::SetScore(unsigned int nScore) {
  stats.score_ = nScore;
}  // end void Zone::SetScore(unsigned int nScore)

// Replace the GRAY8 analysis mask with a highlight in the capture's own pixel
// format, carrying this zone's alarm colour, and take ownership of it in
// `image`. Overlay() onto the analysis image is then a same-format copy.
// monitor->Colours()==1 aliases both GRAY8 and planar YUV420P, so resolve the
// real format first: a true GRAY8 monitor has no colour to carry, so upgrade
// its highlight to RGB24; YUV420P keeps its format and carries the alarm
// colour in chroma.
void Zone::BuildAlarmHighlight(Image *mask, bool edges_only) {
  AVPixelFormat capture_fmt = zm_pixformat_from_colours(monitor->Colours(), monitor->SubpixelOrder());
  if (capture_fmt == AV_PIX_FMT_GRAY8) {
    image = mask->BuildHighlight(alarm_rgb, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB, &polygon.Extent(), edges_only);
  } else {
    image = mask->BuildHighlight(alarm_rgb, monitor->Colours(), monitor->SubpixelOrder(), &polygon.Extent(), edges_only);
  }
  // 'image' is now detached from the mask we were handed, so that is ours to free.
  delete mask;
}

void Zone::SetAlarmImage(const Image* srcImage) {
  if ( image )
    delete image;
  image = new Image(*srcImage);
}  // end void Zone::SetAlarmImage( const Image* srcImage )

int Zone::GetOverloadCount() {
  return overload_count;
}  // end int Zone::GetOverloadCount()

void Zone::SetOverloadCount(int nOverCount) {
  overload_count = nOverCount;
}  // end void Zone::SetOverloadCount(int nOverCount )

int Zone::GetOverloadFrames() {
  return overload_frames;
}  // end int Zone::GetOverloadFrames

int Zone::GetExtendAlarmCount() {
  return extend_alarm_count;
}  // end int Zone::GetExtendAlarmCount()

void Zone::SetExtendAlarmCount(int nExtendAlarmCount) {
  extend_alarm_count = nExtendAlarmCount;
}  // end void Zone::SetExtendAlarmCount( int nExtendAlarmCount )

int Zone::GetExtendAlarmFrames() {
  return extend_alarm_frames;
}  // end int Zone::GetExtendAlarmFrames()

bool Zone::CheckExtendAlarmCount() {
  Info("ExtendAlarm count: %d, ExtendAlarm frames: %d", extend_alarm_count, extend_alarm_frames);
  if ( extend_alarm_count ) {
    Debug(3, "In extend mode, %d frames of %d remaining", extend_alarm_count, extend_alarm_frames);
    extend_alarm_count--;
    return true;
  }
  return false;
}  // end bool Zone::CheckExtendAlarmCount

static void and_row(uint8_t *__restrict__ dst, const uint8_t *__restrict__ src, int count) {
  for (int i = 0; i < count; i++) dst[i] &= src[i];
}

static void or_row(uint8_t *__restrict__ dst, const uint8_t *__restrict__ src, int count) {
  for (int i = 0; i < count; i++) dst[i] |= src[i];
}

// Keeps only the white pixels that are inside at least one all white bx by by
// box (an erosion then a dilation) and returns how many are left.
static unsigned int filter_pixels(uint8_t *diff, int stride, int width, int height,
                                  int bx, int by, std::vector<uint8_t> &buffer,
                                  int &box_lo_x, int &box_hi_x, int &box_lo_y, int &box_hi_y) {
  box_lo_x = width;
  box_hi_x = -1;
  box_lo_y = height;
  box_hi_y = -1;
  if (width <= 0 || height <= 0) return 0;
  buffer.resize(static_cast<size_t>(width) * height);
  uint8_t *boxes = buffer.data();

  // Mark the top left corner of every all white box
  for (int y = 0; y < height; y++) {
    uint8_t *row = boxes + y * width;
    const uint8_t *src = diff + y * stride;
    memcpy(row, src, width);
    for (int k = 1; k < bx && k < width; k++) and_row(row, src + k, width - k);
    const int last = std::max(width - bx + 1, 0);
    memset(row + last, 0, width - last);
  }
  for (int y = 0; y < height; y++) {
    uint8_t *row = boxes + y * width;
    if (y + by > height) {
      memset(row, 0, width);
      continue;
    }
    for (int k = 1; k < by; k++) and_row(row, row + k * width, width);
  }

  // Spread each corner back over its box
  for (int y = height - 1; y > 0; y--) {
    uint8_t *row = boxes + y * width;
    for (int k = 1; k < by && k <= y; k++) or_row(row, row - k * width, width);
  }
  unsigned int count = 0;
  for (int y = 0; y < height; y++) {
    const uint8_t *row = boxes + y * width;
    uint8_t *dst = diff + y * stride;
    memcpy(dst, row, width);
    for (int k = 1; k < bx && k < width; k++) or_row(dst + k, row, width - k);
    unsigned int row_count = 0;
    for (int x = 0; x < width; x++) {
      if (dst[x] & 1) {
        row_count++;
        if (x < box_lo_x) box_lo_x = x;
        if (x > box_hi_x) box_hi_x = x;
      }
    }
    if (row_count) {
      if (y < box_lo_y) box_lo_y = y;
      box_hi_y = y;
      count += row_count;
    }
  }
  return count;
}

bool MotionMask::expand(const std::vector<uint32_t> &bits, uint8_t *dst, uint32_t width, uint32_t height) noexcept {
  if (!dst || !width || !height || bits.size() != stride(width) * height) return false;
#if defined(__SSE2__)
  // Replicate each source byte over eight lanes and select one bit per lane.
  const auto lanes = _mm_set1_epi64x(0x8040201008040201ULL);
#endif
  auto word = bits.begin();
  for (uint32_t y = 0; y < height; ++y) {
    uint32_t left = width;
#if defined(__SSE2__)
    for (; left >= 32; left -= 32) {
      auto x = _mm_cvtsi32_si128(int(*word++));
      x = _mm_unpacklo_epi8(x, x);
      x = _mm_unpacklo_epi16(x, x);
      auto emit = [&](__m128i v) {
        _mm_storeu_si128(reinterpret_cast<__m128i *>(dst), _mm_cmpeq_epi8(_mm_and_si128(v, lanes), lanes));
        dst += 16;
      };
      emit(_mm_unpacklo_epi32(x, x));
      emit(_mm_unpackhi_epi32(x, x));
    }
#endif
    while (left) {
      const uint32_t count = std::min(left, 32u);
      for (uint32_t bit = 0; bit < count; ++bit) *dst++ = ((*word >> bit) & 1u) ? 255 : 0;
      ++word;
      left -= count;
    }
  }
  return true;
}

MotionZone Zone::GetMotionZone(const std::vector<const Zone *> &blanked) const {
  MotionZone result;
  result.checked = type >= ACTIVE && type <= PRECLUSIVE;
  if (!result.checked) return result;

  const size_t stride = MotionMask::stride(width_);
  result.polygon.resize(stride * height_);
  auto each = [&](const Zone &zone, bool inside) {
    for (unsigned int y = 0; y < height_; y++) {
      const uint8_t *row = zone.pg_image->Buffer(0, y);
      for (unsigned int x = 0; x < width_; x++) {
        if (!row[x]) continue;
        uint32_t &word = result.polygon[y * stride + x / 32];
        const uint32_t bit = 1u << (x % 32);
        word = inside ? word | bit : word & ~bit;
      }
    }
  };
  each(*this, true);
  for (const Zone *zone : blanked)
    if (zone->width_ == width_ && zone->height_ == height_) each(*zone, false);

  // As std_alarmedpixels() reads them
  result.min_difference = std::clamp(min_pixel_threshold, 0, 255);
  result.max_difference = std::clamp(max_pixel_threshold, 0, 255);
  if (!result.max_difference) result.max_difference = 255;
  result.min_alarm = min_alarm_pixels;
  result.max_alarm = max_alarm_pixels;
  result.min_filter = min_filter_pixels;
  result.max_filter = max_filter_pixels;
  result.filter = check_method >= FILTERED_PIXELS;
  result.filter_x = std::max(filter_box.x_, 0);
  result.filter_y = std::max(filter_box.y_, 0);
  // Extend Alarm Frames keeps a preclusive zone alarmed, and its mask on show, after it fails a limit
  result.keep_failed = type == PRECLUSIVE;
  return result;
}

bool Zone::RateLimitBlobWarning(TimePoint now, uint64_t *suppressed) {
  if (blob_warned_ and (now - blob_warn_last_ < kBlobWarnInterval)) {
    ++blob_warn_suppressed_;
    *suppressed = 0;
    return false;
  }
  *suppressed = blob_warn_suppressed_;
  blob_warn_suppressed_ = 0;
  blob_warn_last_ = now;
  blob_warned_ = true;
  return true;
}

bool Zone::CheckAlarms(const Image *delta_image, const MotionMask *prepared) {
  ResetStats();

  if (overload_count) {
    Info("In overload mode, %d frames of %d remaining", overload_count, overload_frames);
    overload_count--;
    return false;
  }

  // A prepared mask has the same dimensions as the zone image.
  if (prepared) delta_image = pg_image;

  // Validate delta_image dimensions
  if (!delta_image->Buffer() || delta_image->Width() == 0 || delta_image->Height() == 0) {
    Debug(1, "Zone %s: delta_image has no buffer or zero dimensions (%dx%d), skipping",
          label.c_str(), delta_image->Width(), delta_image->Height());
    return false;
  }

  // The zone's row ranges and mask cover the monitor size; a larger delta image (a camera
  // that came back at a bigger resolution) would index past them.
  if (delta_image->Width() > pg_image->Width() || delta_image->Height() > pg_image->Height()) {
    Warning("Zone %s: delta image %dx%d is larger than the zone mask %dx%d, skipping",
            label.c_str(), delta_image->Width(), delta_image->Height(), pg_image->Width(), pg_image->Height());
    return false;
  }

  // Allocate a persistent grayscale mask buffer (same dimensions as delta).
  // Unlike the old code that copied the entire delta_image, we only zero the
  // bounding-box rows and let alarmedpixels_row read from delta_image directly.
  // This replaces a full-image memcpy with a memset of just the zone bbox rows,
  // and avoids read-side cache pollution from copying delta data we never use.
  if (!image
      || image->Colours() != 1
      || image->Width() != delta_image->Width()
      || image->Height() != delta_image->Height()) {
    delete image;
    // Use the (width, linesize, height, ...) constructor to force linesize == width.
    // The filter/blob stages use Width() as the row stride for pointer arithmetic,
    // so linesize must match Width() exactly.  The default constructor uses FFALIGN
    // which can pad linesize beyond Width() for non-32-aligned widths.
    int w = delta_image->Width();
    int h = delta_image->Height();
    image = new Image(w, w, h, 1, ZM_SUBPIX_ORDER_NONE);
    // Zero the entire buffer so Overlay() sees kBlack for all pixels
    // outside the bbox.  This only runs on first allocation or after
    // HighlightEdges replaced the image with an RGB alarm image.
    memset(image->Buffer(), 0, static_cast<size_t>(w) * h);
  }
  Image *diff_image = image;
  int diff_width = diff_image->Width();
  int diff_height = diff_image->Height();
  uint8_t* diff_buff = diff_image->Buffer();
  uint8_t* pdiff;

  unsigned int pixel_diff_count = 0;

  // Score against the pixels the zone covers. The polygon's geometric area leaves out
  // its edge pixels (and is zero for a degenerate polygon that still rasterises pixels).
  const int zone_area = pixel_area > 0 ? pixel_area : 1;

  int alarm_lo_x = 0;
  int alarm_hi_x = 0;
  int alarm_lo_y = 0;
  int alarm_hi_y = 0;

  int alarm_mid_x = -1;
  int alarm_mid_y = -1;

  //int lo_x = polygon.Extent().Lo().x_;
  int lo_y = polygon.Extent().Lo().y_;
  int hi_x = polygon.Extent().Hi().x_;
  int hi_y = polygon.Extent().Hi().y_;

  // Clamp polygon extents to image dimensions to prevent buffer overflows.
  // This can happen if zone polygon coordinates exceed the actual frame size
  // (e.g., camera reconnected at a different resolution).
  if (hi_y >= diff_height) {
    Warning("Zone %s: polygon hi_y (%d) >= image height (%d), clamping",
            label.c_str(), hi_y, diff_height);
    hi_y = diff_height - 1;
  }
  if (hi_x >= diff_width) {
    Warning("Zone %s: polygon hi_x (%d) >= image width (%d), clamping",
            label.c_str(), hi_x, diff_width);
    hi_x = diff_width - 1;
  }
  if (lo_y > hi_y) {
    Debug(1, "Zone %s: lo_y (%d) > hi_y (%d) after clamping, skipping", label.c_str(), lo_y, hi_y);
    return false;
  }

  // Zero only the bbox pixels alarmedpixels_row will not overwrite, so the
  // filter/blob stages still see kBlack outside each row's polygon range.
  // A prepared mask overwrites every pixel.
  for (int y = lo_y; y <= hi_y && !prepared; y++) {
    const int lo_x = ranges[y].lo_x;
    const int hi_x = ranges[y].hi_x;
    pdiff = diff_buff + (y * diff_width);

    if (lo_x < 0 || lo_x > hi_x) {
      memset(pdiff, 0, diff_width);
      continue;
    }

    // Same clamp as std_alarmedpixels.
    const int clamped_hi_x = (hi_x >= diff_width) ? diff_width - 1 : hi_x;

    if (lo_x > 0) {
      memset(pdiff, 0, (lo_x < diff_width) ? static_cast<size_t>(lo_x) : static_cast<size_t>(diff_width));
    }
    if (clamped_hi_x < diff_width - 1) {
      memset(pdiff + clamped_hi_x + 1, 0, static_cast<size_t>(diff_width - clamped_hi_x - 1));
    }
  }

  Debug(4, "Checking alarms for zone %d/%s in lines %d -> %d", id, label.c_str(), lo_y, hi_y);

  Box alarmed_box;
  if (prepared) {
    stats.alarm_pixels_ = prepared->raw;
    pixel_diff_count = prepared->sum;
    alarmed_box = prepared->raw_box;
    if (!prepared->raw) memset(diff_buff, 0, static_cast<size_t>(diff_width) * diff_height);
    else MotionMask::expand(prepared->raw_mask, diff_buff, diff_width, diff_height);
  } else {
    std_alarmedpixels(delta_image, diff_image, pg_image, &stats.alarm_pixels_, &pixel_diff_count, &alarmed_box);
  }

  if (config.record_diag_images) {
    diff_image->WriteJpeg(diag_path, config.record_diag_images_fifo);
  }

  if (pixel_diff_count && stats.alarm_pixels_)
    stats.pixel_diff_ = pixel_diff_count/stats.alarm_pixels_;
  if (stats.alarm_pixels_) diag.alarmed_box = alarmed_box;

  Debug(5, "Got %d alarmed pixels, need %d -> %d, avg pixel diff %d",
        stats.alarm_pixels_, min_alarm_pixels, max_alarm_pixels, stats.pixel_diff_);

  if (config.record_diag_images_fifo) {
    FifoDebug(5, "{\"zone\":%d,\"type\":\"ALRM\",\"pixels\":%d,\"avg_diff\":%d}",
              id, stats.alarm_pixels_, stats.pixel_diff_);
  }

  if (stats.alarm_pixels_) {
    if (min_alarm_pixels && (stats.alarm_pixels_ < (unsigned int)min_alarm_pixels)) {
      /* Not enough pixels alarmed */
      return false;
    } else if (max_alarm_pixels && (stats.alarm_pixels_ > (unsigned int)max_alarm_pixels)) {
      /* Too many pixels alarmed */
      overload_count = overload_frames;
      return false;
    }
  } else {
    /* No alarmed pixels */
    return false;
  }

  stats.score_ = (100*stats.alarm_pixels_)/(max_alarm_pixels ? max_alarm_pixels : zone_area);
  if (stats.score_ < 1)
    stats.score_ = 1; /* Fix for score of 0 when frame meets thresholds but alarmed area is not big enough */
  Debug(5, "Current score is %d", stats.score_);

  alarm_lo_x = alarmed_box.Lo().x_;
  alarm_lo_y = alarmed_box.Lo().y_;
  alarm_hi_x = alarmed_box.Hi().x_;
  alarm_hi_y = alarmed_box.Hi().y_;
  alarm_mid_x = (alarm_hi_x+alarm_lo_x+1)/2;
  alarm_mid_y = (alarm_hi_y+alarm_lo_y+1)/2;

  // The mask of a zone that passed has to be there: blobs are counted in it
  // and the analysis image shows it.
  auto missing_mask = [&](const std::vector<uint32_t> &bits) {
    if (!prepared || bits.size() == MotionMask::stride(diff_width) * diff_height) return false;
    Error("Zone %s has an invalid motion mask for %dx%d", label.c_str(), diff_width, diff_height);
    ResetStats();
    return true;
  };
  if (check_method < FILTERED_PIXELS && prepared && missing_mask(prepared->raw_mask)) return false;

  if (check_method >= FILTERED_PIXELS) {
    int bx = filter_box.x_;
    int by = filter_box.y_;

    Debug(5, "Checking for filtered pixels");
    if (prepared) {
      stats.alarm_filter_pixels_ = prepared->filtered;
      if (prepared->filtered) {
        const auto &box = prepared->filtered_box;
        alarm_lo_x = box.Lo().x_;
        alarm_lo_y = box.Lo().y_;
        alarm_hi_x = box.Hi().x_;
        alarm_hi_y = box.Hi().y_;
        diag.filtered_box = box;
        MotionMask::expand(prepared->mask, diff_buff, diff_width, diff_height);
      } else {
        memset(diff_buff, 0, static_cast<size_t>(diff_width) * diff_height);
      }
    } else if (bx >= 1 && by >= 1 && (bx > 1 || by > 1)) {
      // Now remove any pixels smaller than our filter size
      const int lo_x = std::max(polygon.Extent().Lo().x_, 0);
      int box_lo_x, box_hi_x, box_lo_y, box_hi_y;
      stats.alarm_filter_pixels_ = filter_pixels(diff_buff + lo_y * diff_width + lo_x, diff_width,
                                                 hi_x - lo_x + 1, hi_y - lo_y + 1, bx, by, filter_buffer,
                                                 box_lo_x, box_hi_x, box_lo_y, box_hi_y);
      if (stats.alarm_filter_pixels_) {
        alarm_lo_x = lo_x + box_lo_x;
        alarm_hi_x = lo_x + box_hi_x;
        alarm_lo_y = lo_y + box_lo_y;
        alarm_hi_y = lo_y + box_hi_y;
        diag.filtered_box = Box(Vector2(alarm_lo_x, alarm_lo_y), Vector2(alarm_hi_x, alarm_hi_y));
      }
    } else {
      stats.alarm_filter_pixels_ = stats.alarm_pixels_;
      diag.filtered_box = diag.alarmed_box;
    }

    if (config.record_diag_images) {
      diff_image->WriteJpeg(diag_path, config.record_diag_images_fifo);
    }

    Debug(5, "Got %d filtered pixels, need %d -> %d",
          stats.alarm_filter_pixels_, min_filter_pixels, max_filter_pixels);

    if (config.record_diag_images_fifo)
      FifoDebug(5, "{\"zone\":%d,\"type\":\"FILT\",\"pixels\":%d}", id, stats.alarm_filter_pixels_);

    if (stats.alarm_filter_pixels_) {
      if (min_filter_pixels && (stats.alarm_filter_pixels_ < min_filter_pixels)) {
        /* Not enough pixels alarmed */
        stats.score_ = 0;
        return false;
      } else if (max_filter_pixels && (stats.alarm_filter_pixels_ > max_filter_pixels)) {
        /* Too many pixels alarmed */
        overload_count = overload_frames;
        stats.score_ = 0;
        return false;
      }
    } else {
      /* No filtered pixels */
      stats.score_ = 0;
      return false;
    }

    if (max_filter_pixels != 0)
      stats.score_ = (100*stats.alarm_filter_pixels_)/max_filter_pixels;
    else
      stats.score_ = (100*stats.alarm_filter_pixels_)/zone_area;

    if (stats.score_ < 1)
      stats.score_ = 1; /* Fix for score of 0 when frame meets thresholds but alarmed area is not big enough */
    Debug(5, "Current score is %d", stats.score_);
    if (prepared && missing_mask(prepared->mask)) return false;

    if (check_method >= BLOBS) {
      Debug(5, "Checking for blob pixels");
      // Where the old 254 tag table gave out. Kept as the point at which a
      // frame is noisy enough to be worth telling the operator about.
      constexpr int kBlobSensitivityWarning = 254;
      // One label per pixel, held apart from the mask so a label is not limited
      // to what fits in a pixel. Allocated once per zone and reused; only the
      // rows this zone covers need clearing.
      const size_t label_count = static_cast<size_t>(diff_width) * diff_height;
      if (blob_labels.size() != label_count) blob_labels.assign(label_count, 0);
      else
        memset(blob_labels.data() + (static_cast<size_t>(lo_y) * diff_width), 0,
               static_cast<size_t>(hi_y - lo_y + 1) * diff_width * sizeof(uint16_t));

      // Index 0 is "no blob", so the first real blob lands at 1.
      blob_stats.assign(1, BlobStats{});
      bool blob_cap_hit = false;
      uint16_t last_x, last_y;
      BlobStats *bsx, *bsy;
      BlobStats *bsm, *bss;
      for (int y = lo_y; y <= hi_y; y++) {
        int lo_x = ranges[y].lo_x;
        int hi_x = ranges[y].hi_x;

        // Skip rows with no polygon pixels
        if (lo_x < 0 || lo_x > hi_x) continue;

        pdiff = diff_image->Buffer(lo_x, y);
        for (int x = lo_x; x <= hi_x; x++, pdiff++) {
          const int black = leading_black(pdiff, hi_x - x + 1);
          x += black;
          pdiff += black;
          if (x > hi_x) break;
          if (*pdiff == kWhite) {
            Debug(9, "Got white pixel at %d,%d (%p)", x, y, pdiff);

            const size_t label_index = (static_cast<size_t>(y) * diff_width) + x;
            last_x = ((x > 0) && ( (x-1) >= lo_x )) ? blob_labels[label_index-1] : 0;
            last_y = 0;
            if ( y > 0 ) {
              if ( (y-1) >= lo_y && ranges[(y-1)].lo_x <= x && ranges[(y-1)].hi_x >= x ) {
                last_y = blob_labels[label_index-diff_width];
              }
            }

            if (last_x) {
              Debug(9, "Left neighbour is %d", last_x);
              bsx = &blob_stats[last_x];
              if (last_y) {
                Debug(9, "Top neighbour is %d", last_y);
                bsy = &blob_stats[last_y];
                if (last_x == last_y) {
                  Debug(9, "Matching neighbours, setting to %d", last_x);
                  // Add to the blob from the x side (either side really)
                  blob_labels[label_index] = last_x;
                  stats.alarm_blob_pixels_++;
                  bsx->count++;
                  if (x > bsx->hi_x) bsx->hi_x = x;
                  if (y > bsx->hi_y) bsx->hi_y = y;
                } else {
                  // Aggregate blobs
                  bsm = bsx->count>=bsy->count?bsx:bsy;
                  bss = bsm==bsx?bsy:bsx;

                  Debug(9,
                        "Different neighbours, setting pixels of %d to %d\n"
                        "Master blob t:%d, c:%d, lx:%d, hx:%d, ly:%d, hy:%d\n"
                        "Slave blob t:%d, c:%d, lx:%d, hx:%d, ly:%d, hy:%d\n",
                        bss->tag, bsm->tag,
                        bsm->tag, bsm->count, bsm->lo_x, bsm->hi_x, bsm->lo_y, bsm->hi_y,
                        bss->tag, bss->count, bss->lo_x, bss->hi_x, bss->lo_y, bss->hi_y
                       );
                  // Now change all those pixels to the other setting
                  int changed = 0;
                  for (int sy = bss->lo_y; sy <= bss->hi_y; sy++) {
                    int lo_sx = bss->lo_x>=ranges[sy].lo_x?bss->lo_x:ranges[sy].lo_x;
                    int hi_sx = bss->hi_x<=ranges[sy].hi_x?bss->hi_x:ranges[sy].hi_x;

                    Debug(9,
                          "Changing %d, %d->%d Range %d->%d",
                          sy, lo_sx, hi_sx, ranges[sy].lo_x, ranges[sy].hi_x
                         );
                    uint16_t *slabel = blob_labels.data() + ((static_cast<size_t>(diff_width) * sy) + lo_sx);
                    for (int sx = lo_sx; sx <= hi_sx; sx++, slabel++) {
                      if (*slabel == bss->tag) {
                        *slabel = bsm->tag;
                        changed++;
                      }
                    }
                  }  // end for sy = lo_y .. hi_y
                  blob_labels[label_index] = bsm->tag;
                  stats.alarm_blob_pixels_++;
                  if (!changed) {
                    Info(
                      "Master blob t:%d, c:%d, lx:%d, hx:%d, ly:%d, hy:%d\n"
                      "Slave blob t:%d, c:%d, lx:%d, hx:%d, ly:%d, hy:%d",
                      bsm->tag, bsm->count, bsm->lo_x, bsm->hi_x, bsm->lo_y, bsm->hi_y,
                      bss->tag, bss->count, bss->lo_x, bss->hi_x, bss->lo_y, bss->hi_y
                    );
                    Error("No pixels changed, skipping the frame");
                    return false;
                  }

                  // Merge the slave blob into the master
                  bsm->count += bss->count+1;
                  if (x > bsm->hi_x) bsm->hi_x = x;
                  if (y > bsm->hi_y) bsm->hi_y = y;
                  if (bss->lo_x < bsm->lo_x) bsm->lo_x = bss->lo_x;
                  if (bss->lo_y < bsm->lo_y) bsm->lo_y = bss->lo_y;
                  if (bss->hi_x > bsm->hi_x) bsm->hi_x = bss->hi_x;
                  if (bss->hi_y > bsm->hi_y) bsm->hi_y = bss->hi_y;

                  stats.alarm_blobs_--;

                  Debug(6, "Merging blob %d with %d at %d,%d, %d current blobs",
                        bss->tag, bsm->tag, x, y, stats.alarm_blobs_);

                  // Clear out the old blob
                  bss->tag = 0;
                  bss->count = 0;
                  bss->lo_x = 0;
                  bss->lo_y = 0;
                  bss->hi_x = 0;
                  bss->hi_y = 0;
                }
              } else {
                Debug(9, "Setting to left neighbour %d", last_x);
                // Add to the blob from the x side
                blob_labels[label_index] = last_x;
                stats.alarm_blob_pixels_++;
                bsx->count++;
                if (x > bsx->hi_x) bsx->hi_x = x;
                if (y > bsx->hi_y) bsx->hi_y = y;
              }
            } else {
              if (last_y) {
                Debug(9, "Top neighbour is %d", last_y);

                // Add to the blob from the y side
                BlobStats *bsy = &blob_stats[last_y];

                blob_labels[label_index] = last_y;
                stats.alarm_blob_pixels_++;
                bsy->count++;
                if (x > bsy->hi_x) bsy->hi_x = x;
                if (y > bsy->hi_y) bsy->hi_y = y;
              } else {
                // A new blob. Labels are their own buffer now, so one is always
                // available: the old code searched a 254 entry table, recycled
                // an entry from a blob that had finished and failed its size
                // limits, and gave up on the rest of the zone when it found
                // none. Sizing is checked once, after every blob is known.
                if (blob_stats.size() > std::numeric_limits<uint16_t>::max() - 1) {
                  // Hit the 65535-blob cap: drop the rest. Note it once for the
                  // frame and warn after the loop; warning here fires for every
                  // excess pixel, which is millions of lines on a busy frame.
                  blob_cap_hit = true;
                } else {
                  BlobStats bs = {};
                  bs.tag = static_cast<uint16_t>(blob_stats.size());
                  bs.count = 1;
                  bs.lo_x = bs.hi_x = x;
                  bs.lo_y = bs.hi_y = y;
                  blob_labels[label_index] = bs.tag;
                  blob_stats.push_back(bs);
                  stats.alarm_blob_pixels_++;
                  stats.alarm_blobs_++;

                  Debug(6, "Created blob %d at %d,%d, %d current blobs", bs.tag, x, y, stats.alarm_blobs_);
                }
              }
            }
          }
        }
      }

      if (config.record_diag_images) {
        diff_image->WriteJpeg(diag_path, config.record_diag_images_fifo);
      }

      if (!stats.alarm_blobs_) {
        stats.score_ = 0;
        return false;
      }

      Debug(5, "Got %d raw blob pixels, %d raw blobs, need %d -> %d, %d -> %d",
            stats.alarm_blob_pixels_, stats.alarm_blobs_, min_blob_pixels, max_blob_pixels, min_blobs, max_blobs);

      if (config.record_diag_images_fifo) {
        FifoDebug(5, "{\"zone\":%d,\"type\":\"RBLB\",\"pixels\":%d,\"blobs\":%d}",
                  id, stats.alarm_blob_pixels_, stats.alarm_blobs_);
      }

      // Now eliminate blobs under the threshold
      for (size_t i = 1; i < blob_stats.size(); i++) {
        BlobStats *bs = &blob_stats[i];
        if (bs->count) {
          if (bs->count > diag.largest_blob) {
            diag.largest_blob = bs->count;
            diag.largest_blob_box = Box(Vector2(bs->lo_x, bs->lo_y), Vector2(bs->hi_x, bs->hi_y));
          }
          if ((min_blob_pixels && bs->count < min_blob_pixels) || (max_blob_pixels && bs->count > max_blob_pixels)) {
            // Unconditional: this used to run only when analysis jpegs were
            // being written, which left the mask showing blobs the zone had
            // already discounted whenever they were not.
            for (int sy = bs->lo_y; sy <= bs->hi_y; sy++) {
              uint16_t *slabel = blob_labels.data() + ((static_cast<size_t>(diff_width) * sy) + bs->lo_x);
              uint8_t *smask = diff_buff + ((static_cast<size_t>(diff_width) * sy) + bs->lo_x);
              for (int sx = bs->lo_x; sx <= bs->hi_x; sx++, slabel++, smask++) {
                if (*slabel == bs->tag) {
                  *slabel = 0;
                  *smask = kBlack;
                }
              }
            }
            stats.alarm_blobs_--;
            stats.alarm_blob_pixels_ -= bs->count;

            Debug(6, "Eliminated blob %zu, %d pixels (%d,%d - %d,%d), %d current blobs",
                  i, bs->count, bs->lo_x, bs->lo_y, bs->hi_x, bs->hi_y, stats.alarm_blobs_);

            bs->tag = 0;
            bs->count = 0;
            bs->lo_x = 0;
            bs->lo_y = 0;
            bs->hi_x = 0;
            bs->hi_y = 0;
          } else {
            Debug(6, "Preserved blob %zu, %d pixels (%d,%d - %d,%d), %d current blobs",
                  i, bs->count, bs->lo_x, bs->lo_y, bs->hi_x, bs->hi_y, stats.alarm_blobs_);
            if (!stats.min_blob_size_ || bs->count < stats.min_blob_size_) stats.min_blob_size_ = bs->count;
            if (!stats.max_blob_size_ || bs->count > stats.max_blob_size_) stats.max_blob_size_ = bs->count;
          }
        } // end if bs_count
      } // end for each blob

      if (config.record_diag_images) {
        diff_image->WriteJpeg(diag_path, config.record_diag_images_fifo);
      }

      // The old labeller held 254 tags and, when it ran out, told the operator
      // the zone might be too sensitive before giving up on the frame. Nothing
      // runs out now, but that was the only warning a badly tuned zone ever
      // produced, so it still fires at the count that used to trigger it.
      // Count only blobs that pass the size limits: the old table recycled the
      // tag of a blob that had finished and failed them, so speckle below
      // MinBlobPixels never filled it, and counting raw blobs warned on nearly
      // every frame of an ordinary noisy camera. A mistuned zone can warn on
      // every frame, so the warnings are rate limited per zone and share one
      // slot; within a frame that hits both, the cap message wins as the more
      // serious case.
      if (blob_cap_hit or (stats.alarm_blobs_ > kBlobSensitivityWarning)) {
        uint64_t suppressed = 0;
        if (RateLimitBlobWarning(std::chrono::steady_clock::now(), &suppressed)) {
          std::string more = suppressed
            ? stringtf(" (%" PRIu64 " more suppressed)", suppressed) : std::string();
          if (blob_cap_hit) {
            // Index 0 is the "no blob" sentinel, so the real cap is size - 1.
            Warning("Zone %s: more than %zu blobs in one frame, ignoring the rest. "
                    "Zone settings may be too sensitive.%s",
                    label.c_str(), blob_stats.size() - 1, more.c_str());
          } else {
            Warning("Zone %s: %d blobs in one frame. Zone settings may be too sensitive.%s",
                    label.c_str(), stats.alarm_blobs_, more.c_str());
          }
        }
      }

      Debug(5, "Got %d blob pixels, %d blobs, need %d -> %d, %d -> %d",
            stats.alarm_blob_pixels_, stats.alarm_blobs_, min_blob_pixels, max_blob_pixels, min_blobs, max_blobs);

      if (config.record_diag_images_fifo) {
        FifoDebug(5, "{\"zone\":%d,\"type\":\"FBLB\",\"pixels\":%d,\"blobs\":%d}",
                  id, stats.alarm_blob_pixels_, stats.alarm_blobs_);
      }

      if (stats.alarm_blobs_) {
        if (min_blobs && (stats.alarm_blobs_ < min_blobs)) {
          /* Not enough pixels alarmed */
          stats.score_ = 0;
          return false;
        } else if (max_blobs && (stats.alarm_blobs_ > max_blobs)) {
          /* Too many pixels alarmed */
          overload_count = overload_frames;
          stats.score_ = 0;
          return false;
        }
      } else {
        /* No blobs */
        stats.score_ = 0;
        return false;
      }

      if (max_blob_pixels != 0)
        stats.score_ = (100*stats.alarm_blob_pixels_)/max_blob_pixels;
      else
        stats.score_ = (100*stats.alarm_blob_pixels_)/zone_area;

      if (stats.score_ < 1)
        stats.score_ = 1; /* Fix for score of 0 when frame meets thresholds but alarmed area is not big enough */
      Debug(5, "Current score is %d", stats.score_);

      alarm_lo_x = polygon.Extent().Hi().x_ + 1;
      alarm_hi_x = polygon.Extent().Lo().x_ - 1;
      alarm_lo_y = polygon.Extent().Hi().y_ + 1;
      alarm_hi_y = polygon.Extent().Lo().y_ - 1;

      for (size_t i = 1; i < blob_stats.size(); i++) {
        BlobStats *bs = &blob_stats[i];
        if (bs->count) {
          if (bs->count == stats.max_blob_size_) {
            if (config.weighted_alarm_centres) {
              unsigned long x_total = 0;
              unsigned long y_total = 0;

              for (int sy = bs->lo_y; sy <= bs->hi_y; sy++) {
                const uint16_t *slabel = blob_labels.data() + ((static_cast<size_t>(diff_width) * sy) + bs->lo_x);
                for (int sx = bs->lo_x; sx <= bs->hi_x; sx++, slabel++) {
                  if (*slabel == bs->tag) {
                    x_total += sx;
                    y_total += sy;
                  }
                }
              }  // end for sy = lo_y .. hi_y
              alarm_mid_x = int(round(static_cast<double>(x_total)/bs->count));
              alarm_mid_y = int(round(static_cast<double>(y_total)/bs->count));
            } else {
              alarm_mid_x = int((bs->hi_x+bs->lo_x+1)/2);
              alarm_mid_y = int((bs->hi_y+bs->lo_y+1)/2);
            }
          }

          if (alarm_lo_x > bs->lo_x) alarm_lo_x = bs->lo_x;
          if (alarm_lo_y > bs->lo_y) alarm_lo_y = bs->lo_y;
          if (alarm_hi_x < bs->hi_x) alarm_hi_x = bs->hi_x;
          if (alarm_hi_y < bs->hi_y) alarm_hi_y = bs->hi_y;
        } // end if bs->count
      } // end for i < WHITE
    } else {
      alarm_mid_x = int((alarm_hi_x+alarm_lo_x+1)/2);
      alarm_mid_y = int((alarm_hi_y+alarm_lo_y+1)/2);
    }
  }

  if (type == INCLUSIVE) {
    // score >>= 1;
    stats.score_ /= 2;
  } else if (type == EXCLUSIVE) {
    // stats.score <<= 1;
    stats.score_ *= 2;
  }
  if (stats.score_ < 1)
    stats.score_ = 1; /* An inclusive zone that met its thresholds is still alarmed */

  Debug(5, "Adjusted score is %d", stats.score_);

  // Now outline the changed region
  if (stats.score_) {
    stats.alarm_box_ = Box(Vector2(alarm_lo_x, alarm_lo_y), Vector2(alarm_hi_x, alarm_hi_y));

    //if ( monitor->followMotion() )
    if ( true ) {
      stats.alarm_centre_ = Vector2(alarm_mid_x, alarm_mid_y);
    } else {
      stats.alarm_centre_ = stats.alarm_box_.Centre();
    }

    if ((type < PRECLUSIVE) && (check_method >= BLOBS) && (monitor->GetOptSaveJPEGs() > 1)) {

      int lo_x = polygon.Extent().Lo().x_;
      // First mask out anything we don't want
      for (int y = lo_y; y <= hi_y; y++) {
        int lo_x2 = ranges[y].lo_x;
        int hi_x2 = ranges[y].hi_x;

        // Skip rows with no polygon pixels
        if (lo_x2 < 0 || lo_x2 > hi_x2) continue;

        pdiff = diff_buff + ((diff_width * y) + lo_x);

        int lo_gap = lo_x2-lo_x;
        if (lo_gap > 0) {
          if (lo_gap == 1) {
            *pdiff++ = kBlack;
          } else {
            memset(pdiff, kBlack, lo_gap);
            pdiff += lo_gap;
          }
        }

        const uint8_t* ppoly = pg_image->Buffer(lo_x2, y);
        for (int x = lo_x2; x <= hi_x2; x++, pdiff++, ppoly++) {
          if (!*ppoly) {
            *pdiff = kBlack;
          }
        }

        int hi_gap = hi_x-hi_x2;
        if (hi_gap > 0) {
          if (hi_gap == 1) {
            *pdiff = kBlack;
          } else {
            memset(pdiff, kBlack, hi_gap);
          }
        }
      }  // end for y

      // Build the alarm highlight in the capture's own pixel format so Overlay()
      // onto the analysis image is a same-format copy. monitor->Colours()==1
      // aliases both GRAY8 and planar YUV420P, so resolve the real format first:
      // a true GRAY8 monitor has no colour to carry, so upgrade its highlight to
      // RGB24; YUV420P keeps its format and carries the alarm colour in chroma.
      BuildAlarmHighlight(diff_image, true);
      diff_image = nullptr;
    } else if ((type < PRECLUSIVE) && (monitor->GetOptSaveJPEGs() > 1)) {
      // Alarmed/filtered pixels: the mask stays GRAY8 through the analysis
      // above because the scoring reads it as one byte per pixel. Overlay()
      // onto the analysis image then keys on a non-zero source pixel, so a
      // GRAY8 mask painted an undifferentiated highlight -- writing the mask
      // value into the red channel on an RGB32 monitor (hence "alarms are
      // always red"), into all three on RGB24 (white), and into luma alone on
      // YUV420 -- and the zone's configured Alarm Colour was honoured only on
      // the blob path. Build the same colour highlight the blob path builds,
      // filled rather than outlined, now that scoring is done with the mask.
      BuildAlarmHighlight(diff_image, false);
      diff_image = nullptr;
    }  // end if ( (type < PRECLUSIVE) && (check_method >= BLOBS) && (monitor->GetOptSaveJPEGs() > 1)

    Debug(1, "%s: Pixel Diff: %d, Alarm Pixels: %d, Filter Pixels: %d, Blob Pixels: %d, Blobs: %d, Score: %d",
          Label(), stats.pixel_diff_, stats.alarm_pixels_, stats.alarm_filter_pixels_, stats.alarm_blob_pixels_, stats.alarm_blobs_, stats.score_);
  }  // end if score
  return true;
}

bool Zone::ParsePolygonString(const char *poly_string, Polygon &polygon) {
  char *str = (char *)poly_string;
  int max_n_coords = strlen(str)/4;

  std::vector<Vector2> vertices;
  vertices.reserve(max_n_coords);

  while (*str != '\0') {
    char *cp = strchr(str, ',');
    if (!cp) {
      Error("Bogus coordinate %s found in polygon string", str);
      break;
    }

    int x = atoi(str);
    int y = atoi(cp + 1);
    Debug(3, "Got coordinate %d,%d from polygon string", x, y);
    vertices.emplace_back(x, y);

    char *ws = strchr(cp + 2, ' ');
    if (ws) {
      str = ws + 1;
    } else {
      break;
    }
  }

  if (vertices.size() > 2) {
    Debug(3, "Successfully parsed polygon string %s", str);
    polygon = Polygon(vertices);
  } else {
    Error("Not enough coordinates to form a polygon!");
  }

  return !vertices.empty();
}  // end bool Zone::ParsePolygonString(const char *poly_string, Polygon &polygon)

bool Zone::ParsePercentagePolygon(const char *poly_string, unsigned int width, unsigned int height, Polygon &polygon) {
  double mon_w = static_cast<double>(width);
  double mon_h = static_cast<double>(height);
  std::vector<Vector2> vertices;
  const char *str = poly_string;

  while (*str != '\0') {
    const char *cp = strchr(str, ',');
    if (!cp) {
      Error("Bogus coordinate %s found in polygon string", str);
      break;
    }

    double pct_x = strtod(str, nullptr);
    double pct_y = strtod(cp + 1, nullptr);
    int32 px_x = static_cast<int32>(std::lround(pct_x * mon_w / 100.0));
    int32 px_y = static_cast<int32>(std::lround(pct_y * mon_h / 100.0));

    // Clamp to monitor bounds. Max valid pixel index is width-1/height-1;
    // values equal to width/height cause out-of-bounds warnings in the rasterizer.
    px_x = std::clamp(px_x, static_cast<int32>(0), static_cast<int32>(width) - 1);
    px_y = std::clamp(px_y, static_cast<int32>(0), static_cast<int32>(height) - 1);

    Debug(3, "Percentage coord %.2f,%.2f -> pixel %d,%d", pct_x, pct_y, px_x, px_y);
    vertices.emplace_back(px_x, px_y);

    const char *ws = strchr(cp + 2, ' ');
    if (ws) {
      str = ws + 1;
    } else {
      break;
    }
  }

  if (vertices.size() > 2) {
    polygon = Polygon(vertices);
    return true;
  }
  Error("Not enough coordinates to form a polygon from '%s'", poly_string);
  return false;
}  // end bool Zone::ParsePercentagePolygon

// Clamp every vertex to [0, width-1] x [0, height-1], as ParsePercentagePolygon
// does for percentage coordinates. Returns true if any vertex was moved.
bool Zone::ClampPolygon(Polygon &polygon, unsigned int width, unsigned int height) {
  bool clamped = false;
  std::vector<Vector2> vertices = polygon.GetVertices();
  for (Vector2 &vertex : vertices) {
    int32 x = std::clamp(vertex.x_, static_cast<int32>(0), static_cast<int32>(width) - 1);
    int32 y = std::clamp(vertex.y_, static_cast<int32>(0), static_cast<int32>(height) - 1);
    if (x != vertex.x_ || y != vertex.y_) {
      vertex = Vector2(x, y);
      clamped = true;
    }
  }
  if (clamped) polygon = Polygon(vertices);
  return clamped;
}  // end bool Zone::ClampPolygon

bool Zone::ParseZoneString(const char *zone_string, unsigned int &zone_id, int &colour, Polygon &polygon) {
  Debug(3, "Parsing zone string '%s'", zone_string);

  char *str_ptr = new char[strlen(zone_string)+1];
  char *str = str_ptr;
  strcpy(str, zone_string);

  zone_id = strtol(str, 0, 10);
  Debug(3, "Got zone %d from zone string", zone_id);

  char *ws = strchr(str, ' ');
  if ( !ws ) {
    Debug(3, "No initial whitespace found in zone string '%s', finishing", str);
    delete[] str_ptr;
    return true;
  }

  *ws = '\0';
  str = ws+1;

  colour = strtol(str, 0, 16);
  Debug(3, "Got colour %06x from zone string", colour);
  ws = strchr(str, ' ');
  if ( !ws ) {
    Debug(3, "No secondary whitespace found in zone string '%s', finishing", zone_string);
    delete[] str_ptr;
    return true;
  }
  *ws = '\0';
  str = ws+1;

  bool result = ParsePolygonString(str, polygon);
  delete[] str_ptr;

  return result;
}  // end bool Zone::ParseZoneString(const char *zone_string, int &zone_id, int &colour, Polygon &polygon)

bool Zone::ParseCoords(const char *Coords, unsigned int width, unsigned int height, Polygon &polygon, bool &clamped) {
  clamped = false;
  // Auto-detect coordinate format: decimal points mean percentages,
  // integer-only means legacy pixel values. Units field is not trusted.
  if (strchr(Coords, '.')) {
    return ParsePercentagePolygon(Coords, width, height, polygon);
  }
  if (!ParsePolygonString(Coords, polygon)) return false;
  // Pixel coordinates are not scaled to the monitor, so they can lie outside
  // it (zone drawn at a larger size, or written through the API). Setup()
  // rasterises the polygon into a monitor-sized image.
  clamped = ClampPolygon(polygon, width, height);
  return true;
}

// Pixels a polygon covers once rasterised into a width x height image, the same
// way Setup() builds the zone mask.
int Zone::RasterArea(const Polygon &polygon, unsigned int width, unsigned int height) {
  Image mask(width, height, 1, ZM_SUBPIX_ORDER_NONE);
  mask.Clear();
  mask.Fill(0xff, polygon);
  mask.Outline(0xff, polygon);
  int area = 0;
  for (unsigned int y = 0; y < height; y++) {
    const uint8_t *row = mask.Buffer(0, y);
    for (unsigned int x = 0; x < width; x++) {
      if (row[x]) area++;
    }
  }
  return area;
}

// A threshold stored as a percentage of the zone area, as a pixel count. 0 means
// unset, so a percentage that was set never rounds down to it.
int Zone::PercentToPixels(double percent, int area) {
  if (percent <= 0) return 0;
  const double pixels = percent * area / 100.0 + 0.5;
  if (pixels >= static_cast<double>(INT_MAX)) return INT_MAX;
  return std::max(static_cast<int>(pixels), 1);
}

// A pixel count or length scaled to a smaller frame. A limit that was set stays
// set: rounding it to 0 would switch the check off. The clamp comes before the
// rounding, which can't represent a value past the integer range.
int Zone::ScaleLimit(double value, double factor) {
  if (value <= 0) return 0;
  const double scaled = value * factor;
  if (scaled >= static_cast<double>(INT_MAX)) return INT_MAX;
  return std::max(1, static_cast<int>(std::lround(scaled)));
}

// Number of zones Load() would produce, without constructing them.
size_t Zone::Count(const std::shared_ptr<Monitor> &monitor) {
  std::string sql = stringtf("SELECT Id,Name,Coords FROM Zones WHERE MonitorId = %d", monitor->Id());

  MYSQL_RES *result = zmDbFetch(sql);
  if (!result) {
    return 0;
  }

  size_t count = 0;
  for (MYSQL_ROW dbrow = mysql_fetch_row(result); dbrow; dbrow = mysql_fetch_row(result)) {
    const char *Coords = dbrow[2];
    Polygon polygon;
    bool clamped;
    if (!ParseCoords(Coords, monitor->Width(), monitor->Height(), polygon, clamped)) {
      Error("Unable to parse polygon string '%s' for zone %d/%s for monitor %s, ignoring",
            Coords, atoi(dbrow[0]), dbrow[1], monitor->Name());
      continue;
    }
    count++;
  }
  mysql_free_result(result);
  return count;
}

// Order matters: LoadRow reads the row by position.
const StringVector Zone::kLoadColumns = {
  "Id", "Name", "Type+0", "Units", "Coords", "AlarmRGB", "CheckMethod+0",
  "MinPixelThreshold", "MaxPixelThreshold", "MinAlarmPixels", "MaxAlarmPixels",
  "FilterX", "FilterY", "MinFilterPixels", "MaxFilterPixels",
  "MinBlobPixels", "MaxBlobPixels", "MinBlobs", "MaxBlobs",
  "OverloadFrames", "ExtendAlarmFrames",
};

std::vector<Zone::Spec> Zone::LoadSpecs(const std::shared_ptr<Monitor> &monitor) {
  std::string sql = stringtf("SELECT %s FROM Zones WHERE MonitorId = %d ORDER BY Type, Id",
                             LoadColumnsSql().c_str(), monitor->Id());

  MYSQL_RES *result = zmDbFetch(sql);
  if (!result) {
    return {};
  }

  uint32 n_zones = mysql_num_rows(result);
  Debug(1, "Got %d zones for monitor %s", n_zones, monitor->Name());

  std::vector<Spec> zone_specs;
  zone_specs.reserve(n_zones);

  for (MYSQL_ROW dbrow = mysql_fetch_row(result); dbrow; dbrow = mysql_fetch_row(result)) {
    zone_specs.push_back(SpecFromRow(dbrow));
  }
  mysql_free_result(result);
  return zone_specs;
} // end std::vector<Zone::Spec> Zone::LoadSpecs(Monitor *monitor)

std::vector<Zone> Zone::Load(const std::shared_ptr<Monitor> &monitor) {
  return Build(monitor, LoadSpecs(monitor), MonitorDimensions(monitor));
}

Zone::Dimensions Zone::MonitorDimensions(const std::shared_ptr<Monitor> &monitor) {
  return {monitor->Width(), monitor->Height()};
}

// One row in kLoadColumns order, as Load fetches it. Appends the zone to zones;
// false when the polygon cannot be parsed and the row is skipped.
bool Zone::LoadRow(const std::shared_ptr<Monitor> &monitor, const char *const *dbrow,
                   std::vector<Zone> &zones) {
  return Build(monitor, SpecFromRow(dbrow), MonitorDimensions(monitor), zones);
}

Zone::Spec Zone::SpecFromRow(const char *const *dbrow) {
  int col = 0;
  Spec spec;

  spec.id = atoi(dbrow[col++]);
  spec.name = dbrow[col] ? dbrow[col] : "";
  col++;
  spec.type = static_cast<ZoneType>(atoi(dbrow[col++]));
  const char *Units = dbrow[col++];
  spec.coords = dbrow[col] ? dbrow[col] : "";
  col++;
  spec.alarm_rgb = dbrow[col]?atoi(dbrow[col]):0;
  col++;
  spec.check_method = static_cast<Zone::CheckMethod>(atoi(dbrow[col++]));
  spec.min_pixel_threshold = dbrow[col]?atoi(dbrow[col]):0;
  col++;
  spec.max_pixel_threshold = dbrow[col]?atoi(dbrow[col]):0;
  col++;
  spec.min_alarm_pixels = dbrow[col] ? atof(dbrow[col]) : 0;
  col++;
  spec.max_alarm_pixels = dbrow[col] ? atof(dbrow[col]) : 0;
  col++;
  spec.filter_x = dbrow[col]?atoi(dbrow[col]):0;
  col++;
  spec.filter_y = dbrow[col]?atoi(dbrow[col]):0;
  col++;
  spec.min_filter_pixels = dbrow[col] ? atof(dbrow[col]) : 0;
  col++;
  spec.max_filter_pixels = dbrow[col] ? atof(dbrow[col]) : 0;
  col++;
  spec.min_blob_pixels = dbrow[col] ? atof(dbrow[col]) : 0;
  col++;
  spec.max_blob_pixels = dbrow[col] ? atof(dbrow[col]) : 0;
  col++;
  spec.min_blobs = dbrow[col]?atoi(dbrow[col]):0;
  col++;
  spec.max_blobs = dbrow[col]?atoi(dbrow[col]):0;
  col++;
  spec.overload_frames = dbrow[col]?atoi(dbrow[col]):0;
  col++;
  spec.extend_alarm_frames = dbrow[col]?atoi(dbrow[col]):0;
  col++;

  Debug(5, "Zone %u polygon %s (Units=%s)", spec.id, spec.coords.c_str(), Units ? Units : "");
  return spec;
}

bool Zone::Build(const std::shared_ptr<Monitor> &monitor, const Spec &spec, Dimensions size,
                 std::vector<Zone> &zones) {
  const Dimensions full = MonitorDimensions(monitor);
  const bool scaled = size.width != full.width or size.height != full.height;
  const double sx = full.width ? static_cast<double>(size.width) / full.width : 1.0;
  const double sy = full.height ? static_cast<double>(size.height) / full.height : 1.0;
  const char *Coords = spec.coords.c_str();
  const char *Name = spec.name.c_str();
  const unsigned int Id = spec.id;

  /* HTML colour code is actually BGR in memory, we want RGB */
  const int AlarmRGB = rgb_convert(spec.alarm_rgb, ZM_SUBPIX_ORDER_BGR);

  // Percentages are drawn straight at the frame size. Pixel coordinates are
  // the monitor's, clamped to it, then scaled to the frame.
  const bool percent = strchr(Coords, '.') != nullptr;
  const Dimensions parse_size = percent ? size : full;
  Polygon polygon;
  bool clamped = false;
  if (!ParseCoords(Coords, parse_size.width, parse_size.height, polygon, clamped)) {
    Error("Unable to parse polygon string '%s' for zone %d/%s for monitor %s, ignoring",
          Coords, Id, Name, monitor->Name());
    return false;
  }
  if (clamped and !scaled) {
    Warning("Zone %d/%s for monitor %s has coordinates '%s' outside %ux%u, clamping",
            Id, Name, monitor->Name(), Coords, full.width, full.height);
  }
  if (scaled and !percent) {
    std::vector<Vector2> vertices = polygon.GetVertices();
    for (Vector2 &vertex : vertices)
      vertex = Vector2(static_cast<int32>(std::lround(vertex.x_ * sx)),
                       static_cast<int32>(std::lround(vertex.y_ * sy)));
    polygon = Polygon(vertices);
    ClampPolygon(polygon, size.width, size.height);
  }

  // Convert threshold values from DB format to pixel counts for runtime use.
  // Percentage coordinates: thresholds are stored as % of zone area, convert to pixels.
  // Legacy pixel coordinates: thresholds are already pixel counts, which shrink
  // with the area on a smaller frame.
  int MinAlarmPixels, MaxAlarmPixels, MinFilterPixels, MaxFilterPixels, MinBlobPixels, MaxBlobPixels;
  int zpa = percent ? RasterArea(polygon, size.width, size.height) : 0;
  if (percent and scaled and zpa <= 0) {
    // Its limits are percentages; without an area they would be taken as
    // pixel counts below
    Warning("Zone %d/%s covers less than a pixel of a %ux%u frame", Id, Name, size.width, size.height);
    zpa = 1;
  }
  if (zpa > 0) {
    MinAlarmPixels = PercentToPixels(spec.min_alarm_pixels, zpa);
    MaxAlarmPixels = PercentToPixels(spec.max_alarm_pixels, zpa);
    MinFilterPixels = PercentToPixels(spec.min_filter_pixels, zpa);
    MaxFilterPixels = PercentToPixels(spec.max_filter_pixels, zpa);
    MinBlobPixels = PercentToPixels(spec.min_blob_pixels, zpa);
    MaxBlobPixels = PercentToPixels(spec.max_blob_pixels, zpa);
  } else if (!scaled or percent) {
    MinAlarmPixels = static_cast<int>(spec.min_alarm_pixels);
    MaxAlarmPixels = static_cast<int>(spec.max_alarm_pixels);
    MinFilterPixels = static_cast<int>(spec.min_filter_pixels);
    MaxFilterPixels = static_cast<int>(spec.max_filter_pixels);
    MinBlobPixels = static_cast<int>(spec.min_blob_pixels);
    MaxBlobPixels = static_cast<int>(spec.max_blob_pixels);
  } else {
    const double area = sx * sy;
    MinAlarmPixels = ScaleLimit(spec.min_alarm_pixels, area);
    MaxAlarmPixels = ScaleLimit(spec.max_alarm_pixels, area);
    MinFilterPixels = ScaleLimit(spec.min_filter_pixels, area);
    MaxFilterPixels = ScaleLimit(spec.max_filter_pixels, area);
    MinBlobPixels = ScaleLimit(spec.min_blob_pixels, area);
    MaxBlobPixels = ScaleLimit(spec.max_blob_pixels, area);
  }
  // The filter box is in pixels whatever the coordinates are
  Vector2 filter_box(spec.filter_x, spec.filter_y);
  if (scaled) {
    filter_box = Vector2(ScaleLimit(spec.filter_x, sx), ScaleLimit(spec.filter_y, sy));
    if ((spec.filter_x > 1 or spec.filter_y > 1) and filter_box.x_ <= 1 and filter_box.y_ <= 1)
      Debug(1, "Zone %d/%s: filter %dx%d is 1x1 at %ux%u, so it no longer filters",
            Id, Name, spec.filter_x, spec.filter_y, size.width, size.height);
  }

  if (spec.type == Zone::INACTIVE or spec.type == Zone::PRIVACY) {
    zones.emplace_back(monitor, size, Id, Name, spec.type, polygon);
  } else {
    zones.emplace_back(
      monitor, size, Id, Name, spec.type, polygon, AlarmRGB,
      spec.check_method, spec.min_pixel_threshold, spec.max_pixel_threshold,
      MinAlarmPixels, MaxAlarmPixels, filter_box,
      MinFilterPixels, MaxFilterPixels,
      MinBlobPixels, MaxBlobPixels, spec.min_blobs, spec.max_blobs,
      spec.overload_frames, spec.extend_alarm_frames);
  }
  return true;
} // end Zone::Build

std::vector<Zone> Zone::Build(const std::shared_ptr<Monitor> &monitor,
                              const std::vector<Spec> &zone_specs, Dimensions size) {
  std::vector<Zone> zones;
  zones.reserve(zone_specs.size());
  for (const Spec &spec : zone_specs)
    Build(monitor, spec, size, zones);
  return zones;
}

ZoneStats Zone::ScaleStats(const ZoneStats &stats, Dimensions from, Dimensions to) {
  if (!from.width or !from.height or (from.width == to.width and from.height == to.height))
    return stats;
  const double sx = static_cast<double>(to.width) / from.width;
  const double sy = static_cast<double>(to.height) / from.height;
  const double area = sx * sy;
  auto pixels = [area](double value) { return static_cast<int>(std::lround(value * area)); };
  auto point = [sx, sy](const Vector2 &p) {
    return Vector2(static_cast<int32>(std::lround(p.x_ * sx)), static_cast<int32>(std::lround(p.y_ * sy)));
  };

  ZoneStats scaled = stats;
  scaled.alarm_pixels_ = static_cast<unsigned int>(pixels(stats.alarm_pixels_));
  scaled.alarm_filter_pixels_ = pixels(stats.alarm_filter_pixels_);
  scaled.alarm_blob_pixels_ = pixels(stats.alarm_blob_pixels_);
  scaled.min_blob_size_ = pixels(stats.min_blob_size_);
  scaled.max_blob_size_ = pixels(stats.max_blob_size_);
  scaled.alarm_box_ = Box(point(stats.alarm_box_.Lo()), point(stats.alarm_box_.Hi()));
  scaled.alarm_centre_ = point(stats.alarm_centre_);
  return scaled;
}

std::string Zone::DumpSettings(bool /*verbose*/) const {
  std::string result;
  result.reserve(1024);

  result += stringtf("  Id : %u\n", id);
  result += stringtf("  Label : %s\n", label.c_str());
  result += stringtf("  Type: %d - %s\n", type,
          type==ACTIVE?"Active":(
            type==INCLUSIVE?"Inclusive":(
              type==EXCLUSIVE?"Exclusive":(
                type==PRECLUSIVE?"Preclusive":(
                  type==INACTIVE?"Inactive":(
                    type==PRIVACY?"Privacy":"Unknown"
                  ))))));
  result += stringtf("  Shape : %zu points\n", polygon.GetVertices().size());
  for (size_t i = 0; i < polygon.GetVertices().size(); i++) {
    result += stringtf("  %zu: %d,%d\n", i, polygon.GetVertices()[i].x_, polygon.GetVertices()[i].y_);
  }
  result += stringtf("  Alarm RGB : %06x\n", alarm_rgb);
  result += stringtf("  Check Method: %d - %s\n", check_method,
           check_method==ALARMED_PIXELS?"Alarmed Pixels":(
             check_method==FILTERED_PIXELS?"FilteredPixels":(
               check_method==BLOBS?"Blobs":"Unknown"
             )));
  result += stringtf("  Min Pixel Threshold : %d\n", min_pixel_threshold);
  result += stringtf("  Max Pixel Threshold : %d\n", max_pixel_threshold);
  result += stringtf("  Min Alarm Pixels : %d\n", min_alarm_pixels);
  result += stringtf("  Max Alarm Pixels : %d\n", max_alarm_pixels);
  result += stringtf("  Filter Box : %d,%d\n", filter_box.x_, filter_box.y_);
  result += stringtf("  Min Filter Pixels : %d\n", min_filter_pixels);
  result += stringtf("  Max Filter Pixels : %d\n", max_filter_pixels);
  result += stringtf("  Min Blob Pixels : %d\n", min_blob_pixels);
  result += stringtf("  Max Blob Pixels : %d\n", max_blob_pixels);
  result += stringtf("  Min Blobs : %d\n", min_blobs);
  result += stringtf("  Max Blobs : %d\n", max_blobs);
  return result;
}

// Scan one row of pixels, thresholding against the polygon mask.
// Reads from pdelta (the frame-difference image) and writes the binary
// result to pmask (a separate per-zone mask buffer), so the caller
// never needs to copy the full delta image.
// Separated into its own function so the compiler sees __restrict__ on
// function parameters (where GCC fully trusts it) and no calls that
// clobber memory, allowing auto-vectorization at -O2/-O3.
static void alarmedpixels_row(
    const uint8_t *__restrict__ pdelta,
    uint8_t *__restrict__ pmask,
    const uint8_t *__restrict__ ppoly,
    unsigned int count,
    uint8_t calc_min,
    uint8_t calc_max,
    uint32_t &pixelsalarmed,
    uint32_t &pixelsdifference) {
  unsigned int i = 0;
#if defined(__SSE2__)
  static_assert(kWhite == 0xff, "the compare mask is stored as the alarm value");
  const __m128i zero = _mm_setzero_si128();
  const __m128i one = _mm_set1_epi8(1);
  const __m128i vmin = _mm_set1_epi8(static_cast<char>(calc_min));
  const __m128i vmax = _mm_set1_epi8(static_cast<char>(calc_max));
  __m128i alarmed_count = zero;
  __m128i alarmed_sum = zero;
  for (; i + 16 <= count; i += 16) {
    const __m128i d = _mm_loadu_si128(reinterpret_cast<const __m128i *>(pdelta + i));
    const __m128i p = _mm_loadu_si128(reinterpret_cast<const __m128i *>(ppoly + i));
    // Unsigned d <= x is (d -sat x) == 0
    const __m128i rejected = _mm_or_si128(_mm_cmpeq_epi8(p, zero), _mm_cmpeq_epi8(_mm_subs_epu8(d, vmin), zero));
    const __m128i alarmed = _mm_andnot_si128(rejected, _mm_cmpeq_epi8(_mm_subs_epu8(d, vmax), zero));
    _mm_storeu_si128(reinterpret_cast<__m128i *>(pmask + i), alarmed);
    alarmed_count = _mm_add_epi64(alarmed_count, _mm_sad_epu8(_mm_and_si128(alarmed, one), zero));
    alarmed_sum = _mm_add_epi64(alarmed_sum, _mm_sad_epu8(_mm_and_si128(alarmed, d), zero));
  }
  pixelsalarmed += _mm_cvtsi128_si32(alarmed_count) + _mm_cvtsi128_si32(_mm_srli_si128(alarmed_count, 8));
  pixelsdifference += _mm_cvtsi128_si32(alarmed_sum) + _mm_cvtsi128_si32(_mm_srli_si128(alarmed_sum, 8));
#endif
  for (; i < count; i++) {
    const uint8_t d = pdelta[i];
    const uint8_t p = ppoly[i];
    // Bitwise AND avoids short-circuit branches that block vectorization
    const bool alarmed = (p != 0) & (d > calc_min) & (d <= calc_max);

    pixelsalarmed += alarmed;
    pixelsdifference += alarmed ? d : 0;
    pmask[i] = alarmed ? kWhite : kBlack;
  }
}

void Zone::std_alarmedpixels(
  const Image* pdelta_image,
  Image* pmask_image,
  const Image* ppoly_image,
  unsigned int* pixel_count,
  unsigned int* pixel_sum,
  Box* alarmed_box) {
  uint32_t pixelsalarmed = 0;
  uint32_t pixelsdifference = 0;

  // Cache member variables locally so the compiler can prove loop-invariance
  const int max_clamped = std::clamp(max_pixel_threshold, 0, 255);
  const uint8_t calc_max = max_clamped ? max_clamped : 255;
  const uint8_t calc_min = static_cast<uint8_t>(std::clamp(min_pixel_threshold, 0, 255));

  const int img_width = static_cast<int>(pdelta_image->Width());
  const int img_height = static_cast<int>(pdelta_image->Height());

  int lo_y = polygon.Extent().Lo().y_;
  int hi_y = polygon.Extent().Hi().y_;

  // Clamp to image bounds
  if (hi_y >= img_height) hi_y = img_height - 1;
  if (lo_y > hi_y) { *pixel_count = 0; *pixel_sum = 0; return; }

  int box_lo_x = img_width, box_hi_x = -1, box_lo_y = img_height, box_hi_y = -1;

  for (int y = lo_y; y <= hi_y; y++) {
    const int lo_x = ranges[y].lo_x;
    const int hi_x = ranges[y].hi_x;

    if (lo_x < 0 || lo_x > hi_x) continue;

    // Clamp hi_x to image width
    const int clamped_hi_x = (hi_x >= img_width) ? img_width - 1 : hi_x;

    const uint32_t alarmed_before = pixelsalarmed;
    const int count = clamped_hi_x - lo_x + 1;
    const uint8_t *pmask = pmask_image->Buffer(lo_x, y);
    alarmedpixels_row(
        pdelta_image->Buffer(lo_x, y),
        pmask_image->Buffer(lo_x, y),
        ppoly_image->Buffer(lo_x, y),
        count,
        calc_min, calc_max,
        pixelsalarmed, pixelsdifference);

    if (pixelsalarmed != alarmed_before) {
      int last = count - 1;
      while (pmask[last] == kBlack) last--;
      const int first = leading_black(pmask, count);
      if (lo_x + first < box_lo_x) box_lo_x = lo_x + first;
      if (lo_x + last > box_hi_x) box_hi_x = lo_x + last;
      if (y < box_lo_y) box_lo_y = y;
      box_hi_y = y;
    }
  }  // end for y = lo_y to hi_y

  /* Store the results */
  *pixel_count = pixelsalarmed;
  *pixel_sum = pixelsdifference;
  if (pixelsalarmed) *alarmed_box = Box(Vector2(box_lo_x, box_lo_y), Vector2(box_hi_x, box_hi_y));
  Debug(7, "STORED pixelsalarmed(%d), pixelsdifference(%d)", pixelsalarmed, pixelsdifference);
}  // end void Zone::std_alarmedpixels

Zone::Zone(const Zone &z) :
  monitor(z.monitor),
  id(z.id),
  label(z.label),
  type(z.type),
  polygon(z.polygon),
  alarm_rgb(z.alarm_rgb),
  check_method(z.check_method),
  min_pixel_threshold(z.min_pixel_threshold),
  max_pixel_threshold(z.max_pixel_threshold),
  min_alarm_pixels(z.min_alarm_pixels),
  max_alarm_pixels(z.max_alarm_pixels),
  filter_box(z.filter_box),
  min_filter_pixels(z.min_filter_pixels),
  max_filter_pixels(z.max_filter_pixels),
  min_blob_pixels(z.min_blob_pixels),
  max_blob_pixels(z.max_blob_pixels),
  min_blobs(z.min_blobs),
  max_blobs(z.max_blobs),
  overload_frames(z.overload_frames),
  extend_alarm_frames(z.extend_alarm_frames),
  alarmed(z.alarmed),
  was_alarmed(z.was_alarmed),
  stats(z.stats),
  diag(z.diag),
  overload_count(z.overload_count),
  extend_alarm_count(z.extend_alarm_count),
  width_(z.width_),
  height_(z.height_),
  diag_path(z.diag_path),
  serial(z.serial) {
  pixel_area = z.pixel_area;
  blob_stats = z.blob_stats;
  blob_labels = z.blob_labels;
  pg_image = z.pg_image ? new Image(*z.pg_image) : nullptr;
  ranges = new Range[height_];
  std::copy(z.ranges, z.ranges+height_, ranges);
  image = z.image ? new Image(*z.image) : nullptr;
  //z.stats.debug("Copy Source");
  stats.DumpToLog("Copy dest");
}
