// SPDX-License-Identifier: GPL-2.0-or-later
#include "zm_catch2.h"
#include "zm_config.h"
#include "zm_monitor.h"
#include "zm_utils.h"

#include <cstdlib>
#include <cstring>
#include <optional>

namespace {
class ScopedEnv {
 public:
  ScopedEnv(const char *key, const char *value) : key(key) {
    if (auto old = std::getenv(key)) saved = old;
    setenv(key, value, 1);
  }
  ~ScopedEnv() {
    if (saved)
      setenv(key, saved->c_str(), 1);
    else
      unsetenv(key);
  }

 private:
  const char *key;
  std::optional<std::string> saved;
};

struct MotionTestConfig {
  ScopedEnv monitor{"ZM_VK_MONITOR", "81"};
  bool fast = config.fast_image_blends;
  bool extensions = config.cpu_extensions;

  MotionTestConfig() {
    if (!config.font_file_location) config.font_file_location = "";
    if (!config.event_close_mode) config.event_close_mode = "idle";
    config.fast_image_blends = config.cpu_extensions = true;
    HwCapsDetect();
    Image::Initialise();
  }
  ~MotionTestConfig() {
    config.fast_image_blends = fast;
    config.cpu_extensions = extensions;
    Image::Initialise();
  }
};

class VkTestMonitor : public Monitor {
 public:
  VkTestMonitor(unsigned w, unsigned h, unsigned number) {
    id = number;
    width = w;
    height = h;
    colours = 1;
    savejpegs = 0;
    ref_blend_perc = alarm_ref_blend_perc = 6;
  }
  void Init() {
    int w = width, h = height;
    Polygon poly(std::vector<Vector2>{{0, 0}, {w - 1, 0}, {w - 1, h - 1}, {0, h - 1}});
    zones.emplace_back(shared_from_this(),
                       1,
                       "full",
                       Zone::ACTIVE,
                       poly,
                       0,
                       Zone::BLOBS,
                       25,
                       0,
                       w * h * 3 / 100,
                       w * h * 3 / 4,
                       Vector2(3, 3),
                       w * h * 3 / 100,
                       w * h * 3 / 4,
                       1,
                       0,
                       0,
                       0);
  }
  void Skip(const Image &image) { BlendReference(image); }
  void Reset() { ResetReference(); }
  bool Failed() const { return vk_failed; }
  void Disable() { alarm_ref_blend_perc = 12; }
  bool Gpu() const { return bool(vk_stream); }
  std::vector<uint8_t> Ref() {
    if (vk_stream) return vk_stream->reference();
    return {ref_image.Buffer(), ref_image.Buffer() + width * height};
  }
};
}  // namespace

TEST_CASE("A missing Vulkan driver leaves motion detection on the CPU", "[Vulkan]") {
  MotionTestConfig settings;
  if (sse_version < 20) SKIP("Requires SSE2 fast blending");
  ScopedEnv driver("VK_DRIVER_FILES", "/nonexistent/zm-vulkan.json");
  ScopedEnv legacy("VK_ICD_FILENAMES", "/nonexistent/zm-vulkan.json");
  auto monitor = std::make_shared<VkTestMonitor>(128, 48, 81);
  monitor->Init();
  Image image(128, 48, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
  std::memset(image.Buffer(), 0, image.Size());
  Event::StringSet alarms;
  REQUIRE(monitor->AnalyseFrame(image, alarms) == 0);
  for (int y = 0; y < 48; ++y) std::memset(image.Buffer(0, y), 192, 32);
  CHECK(monitor->AnalyseFrame(image, alarms) > 0);
  CHECK(monitor->Failed());
  CHECK_FALSE(monitor->Gpu());
  CHECK(monitor->Ref().front() == 12);
}

TEST_CASE("Vulkan luma analysis matches CPU and hands reference back", "[Vulkan]") {
  if (!std::getenv("ZM_TEST_VULKAN")) SKIP("Set ZM_TEST_VULKAN to run on a Vulkan device");
  MotionTestConfig settings;
  if (sse_version < 20) SKIP("Requires SSE2 fast blending");
  for (auto size : {std::pair{128, 48}, std::pair{1920, 1080}, std::pair{2560, 1440}}) {
    int w = size.first, h = size.second;
    auto cpu = std::make_shared<VkTestMonitor>(w, h, 80);
    auto gpu = std::make_shared<VkTestMonitor>(w, h, 81);
    cpu->Init();
    gpu->Init();
    Image img(w, h, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
    unsigned positive = 0;
    for (int t = 0; t < 16; ++t) {
      CAPTURE(w, h, t);
      std::memset(img.Buffer(), 128, img.Size());
      for (int y = 0; y < h; ++y) {
        auto row = img.Buffer(0, y);
        std::memset(row, t == 1 ? 25 : 0, w);
        if (t >= 2 && t % 2 == 0) std::memset(row + 31, 190, w / 4);
        if (t == 5) std::memset(row, 255, w);
        if (t == 7)
          for (int x = 0; x < w; x += 3) row[x] = 220;
        if (t == 9) row[w - 1] = 170;
        if (t == 13 && y >= h / 4 && y < h / 2) {
          std::memset(row, 130, w / 3);
          std::memset(row + w - w / 3, 180, w / 3);
        }
      }
      if (t == 6) {
        cpu->Skip(img);
        gpu->Skip(img);
        REQUIRE(cpu->Ref() == gpu->Ref());
        continue;
      }
      if (t == 10) {
        cpu->Reset();
        gpu->Reset();
        CHECK_FALSE(gpu->Gpu());
      }
      if (t == 14) {
        cpu->Disable();
        gpu->Disable();
      }
      Event::StringSet a, b;
      unsigned expected = cpu->AnalyseFrame(img, a);
      REQUIRE(gpu->AnalyseFrame(img, b) == expected);
      REQUIRE(gpu->Gpu() == (t > 0 && t != 10 && t < 14));
      REQUIRE_FALSE(cpu->Gpu());
      REQUIRE(a == b);
      REQUIRE(cpu->Ref() == gpu->Ref());
      auto &ca = cpu->Zones()[0], &cb = gpu->Zones()[0];
      auto &x = ca.GetStats(), &y = cb.GetStats();
      CHECK(x.alarm_pixels_ == y.alarm_pixels_);
      CHECK(x.pixel_diff_ == y.pixel_diff_);
      CHECK(x.alarm_filter_pixels_ == y.alarm_filter_pixels_);
      CHECK(x.alarm_blobs_ == y.alarm_blobs_);
      CHECK(x.alarm_blob_pixels_ == y.alarm_blob_pixels_);
      for (auto member : {&ZoneDiagnostics::alarmed_box, &ZoneDiagnostics::filtered_box}) {
        auto l = ca.Diagnostics().*member, r = cb.Diagnostics().*member;
        CHECK(l.Lo() == r.Lo());
        CHECK(l.Hi() == r.Hi());
      }
      if (expected) ++positive;
    }
    REQUIRE(positive > 0);
  }
}
