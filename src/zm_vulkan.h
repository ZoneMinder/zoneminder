// SPDX-License-Identifier: GPL-2.0-or-later
#pragma once
#include "zm_motion.h"

#include <memory>
#include <string>
#include <vector>

namespace zmvk {
// Holds a reference image on a Vulkan device, compares frames with it and
// counts the changed pixels of each zone. Everything throws on failure.
class Stream {
  struct Impl;
  std::unique_ptr<Impl> p;

 public:
  // tables are the normal and alarmed blends. zones is in the order of cfg.zones.
  Stream(const MotionConfig &cfg, const std::array<BlendTable, 2> &tables, const std::vector<MotionZone> &zones);
  ~Stream();
  const std::string &device() const;
  bool matches(const MotionConfig &cfg) const;
  bool hasReference() const;
  void resetReference();
  void seed(const uint8_t *data, size_t linesize);
  // Blends the frame into the reference without comparing them
  void blend(const uint8_t *data, size_t linesize, bool alarmed);
  // Compares, then blends. One result per zone. keep_masks fetches every mask, for diagnostics.
  std::vector<MotionMask> process(const uint8_t *data, size_t linesize, bool alarmed, bool keep_masks = false);
  // Without row padding: width * bytes per pixel, and width
  std::vector<uint8_t> reference();
  std::vector<uint8_t> delta();
};
}  // namespace zmvk
