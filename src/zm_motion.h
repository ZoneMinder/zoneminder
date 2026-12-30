// SPDX-License-Identifier: GPL-2.0-or-later
#pragma once

#include "zm_box.h"

#include <array>
#include <cstddef>
#include <cstdint>
#include <vector>

// How the CPU's delta function for a frame rounds colour differences. Each
// SIMD version has its own way, and motion must score the same on a GPU.
enum class DeltaRounding : uint32_t {
  Exact,      // (2|r| + 5|g| + |b|) / 8, and |y| for single channel frames
  Truncated,  // SSE: the samples lose 3 bits before they are compared
  Rounded     // Neon: each difference is divided by 8 and rounded
};

// How Image::Delta() and Image::Blend() treat a frame's pixels
struct MotionPixels {
  uint32_t bytes = 1;                     // per pixel: 1, 3 or 4
  uint32_t red = 0, green = 0, blue = 0;  // byte offsets, unused for 1
  DeltaRounding rounding = DeltaRounding::Exact;
  uint32_t bulk = 0;  // leading pixels of a row that rounding applies to, the rest are Exact

  bool operator==(const MotionPixels &o) const {
    return bytes == o.bytes && red == o.red && green == o.green && blue == o.blue && rounding == o.rounding &&
           bulk == o.bulk;
  }
};

// What a blend makes of every reference and frame byte: table[reference * 256 + frame]
using BlendTable = std::vector<uint8_t>;

// One zone, as far as counting its pixels goes. Scoring stays in Zone.
struct MotionZone {
  bool checked = false;           // false for inactive and privacy zones, which have no result
  std::vector<uint32_t> polygon;  // a bit per pixel, see MotionMask
  uint32_t min_difference = 0, max_difference = 255;
  uint32_t min_alarm = 0, max_alarm = 0, min_filter = 0, max_filter = 0;  // 0 for no limit
  bool filter = false;                                                    // counts filtered pixels
  uint32_t filter_x = 1, filter_y = 1;
  bool keep_failed = false;  // the zone may show the mask of a frame that failed a limit
};

struct MotionConfig {
  uint32_t width = 0, height = 0;
  MotionPixels pixels;
  // Identify the blends, normal and alarmed, and the zones without comparing their contents
  void (*blend)(const uint8_t *, const uint8_t *, uint8_t *, unsigned long, double) = nullptr;
  std::array<int, 2> blend_percent{{0, 0}};
  std::vector<uint64_t> zones;

  bool operator==(const MotionConfig &o) const {
    return width == o.width && height == o.height && pixels == o.pixels && blend == o.blend &&
           blend_percent == o.blend_percent && zones == o.zones;
  }
};

// What one zone saw in one frame
struct MotionMask {
  uint32_t raw = 0, sum = 0, filtered = 0;
  Box raw_box, filtered_box;
  // One bit per pixel, starting at the low bit. Each row starts a new word.
  // Only filled in for a frame whose mask is needed.
  std::vector<uint32_t> raw_mask;  // the alarmed pixels
  std::vector<uint32_t> mask;      // those the filter left

  static size_t stride(uint32_t width) { return (size_t(width) + 31) / 32; }
  // To a byte per pixel, 255 for a set bit. False when bits is not a width by height mask.
  static bool expand(const std::vector<uint32_t> &bits, uint8_t *dst, uint32_t width, uint32_t height) noexcept;
};
