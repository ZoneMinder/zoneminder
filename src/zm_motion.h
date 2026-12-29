// SPDX-License-Identifier: GPL-2.0-or-later
#pragma once

#include "zm_box.h"

#include <cstddef>
#include <cstdint>
#include <vector>

// The full-frame filter uses the same pixel limits before and after filtering.
struct MotionConfig {
  uint32_t width, height;
  uint32_t low, high;
  uint32_t threshold, ceiling;
};

struct MotionMask {
  uint32_t raw = 0, sum = 0, filtered = 0;
  Box raw_box, filtered_box;
  // One bit per pixel, starting at the low bit. Only needed for blob detection.
  std::vector<uint32_t> mask;
  bool expand(uint8_t *dst, size_t bytes) const noexcept;
};
