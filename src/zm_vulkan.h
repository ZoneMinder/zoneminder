// SPDX-License-Identifier: GPL-2.0-or-later
#pragma once
#include "zm_motion.h"

#include <memory>
#include <string>
#include <vector>

namespace zmvk {
class Stream {
  struct Impl;
  std::unique_ptr<Impl> p;

 public:
  static bool supportsSize(uint32_t width, uint32_t height);
  explicit Stream(MotionConfig cfg);
  ~Stream();
  const std::string &device() const;
  bool matches(MotionConfig cfg) const;
  bool hasReference() const;
  void resetReference();
  void seed(const uint8_t *data);
  MotionMask process(const uint8_t *data, bool analyze);
  std::vector<uint8_t> reference();
};
}  // namespace zmvk
