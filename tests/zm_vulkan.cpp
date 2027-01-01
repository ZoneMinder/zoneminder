// SPDX-License-Identifier: GPL-2.0-or-later
#include "zm_catch2.h"
#include "zm_config.h"
#include "zm_logger.h"
#include "zm_monitor.h"
#include "zm_utils.h"

#include <unistd.h>

#include <cstdlib>
#include <cstring>
#include <fstream>
#include <optional>
#include <random>
#include <sstream>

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
    // 81 is the monitor set to Vulkan, any other number stays on the default.
    if (number == 81) motion_backend = MOTION_BACKEND_VULKAN;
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
  void UseCpu() { motion_backend = MOTION_BACKEND_CPU; }
  void Shrink() { width /= 2; }
  bool Failed() const { return vk_failed; }
  void BlendRates(int normal, int alarm) {
    ref_blend_perc = normal;
    alarm_ref_blend_perc = alarm;
  }
  const zmvk::Stream *Stream() const { return vk_stream.get(); }
  bool Gpu() const { return vk_stream && vk_stream->hasReference(); }
  std::vector<uint8_t> Ref() {
    if (Gpu()) return vk_stream->reference();
    return {ref_image.Buffer(), ref_image.Buffer() + width * height};
  }
};
}  // namespace

TEST_CASE("Only selected monitors log why Vulkan was skipped, once per reason", "[Vulkan]") {
  MotionTestConfig settings;
  auto selected = std::make_shared<VkTestMonitor>(128, 48, 81);
  auto other = std::make_shared<VkTestMonitor>(128, 48, 80);
  // Zones set up for a frame of half the width
  for (auto &monitor : {selected, other}) {
    monitor->Shrink();
    monitor->Init();
  }
  Image image(128, 48, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
  std::memset(image.Buffer(), 0, image.Size());
  Event::StringSet alarms;

  // The setting decides, not the variable that used to.
  ScopedEnv ignored("ZM_VK_MONITOR", "80");
  char path[] = "/tmp/zm_vulkan_log_XXXXXX";
  int fd = mkstemp(path);
  REQUIRE(fd >= 0);
  close(fd);
  logInit("zm_vulkan", Logger::Options(Logger::NOLOG, Logger::NOLOG, Logger::INFO, Logger::NOLOG, ".", path));
  for (int i = 0; i < 4; ++i) {
    selected->AnalyseFrame(image, alarms);
    other->AnalyseFrame(image, alarms);
  }
  // A frame that does not fit the reference, then the first reason again
  Image other_format(128, 48, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
  std::memset(other_format.Buffer(), 0, other_format.Size());
  selected->Skip(other_format);
  logTerm();

  std::ifstream in(path);
  unlink(path);
  std::stringstream buffer;
  buffer << in.rdbuf();
  const auto log = buffer.str();
  INFO(log);
  for (const std::string reason : {"a zone is set up for another frame size",
                                   "the frame and reference image differ in size or pixel format"}) {
    const auto message = "Skipping Vulkan for monitor 81: " + reason;
    REQUIRE(log.find(message) != std::string::npos);
    CHECK(log.find(message) == log.rfind(message));
  }
  CHECK(log.find("Skipping Vulkan for monitor 80") == std::string::npos);
  CHECK_FALSE(selected->Failed());
  CHECK_FALSE(selected->Gpu());
}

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
    cpu->BlendRates(5, 9);
    gpu->BlendRates(5, 9);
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
        auto stream = gpu->Stream();
        REQUIRE(stream);
        cpu->Reset();
        gpu->Reset();
        CHECK(gpu->Stream() == stream);
        CHECK_FALSE(gpu->Gpu());
      }
      if (t == 14) {
        cpu->BlendRates(6, 10);
        gpu->BlendRates(6, 10);
      }
      Event::StringSet a, b;
      unsigned expected = cpu->AnalyseFrame(img, a);
      REQUIRE(gpu->AnalyseFrame(img, b) == expected);
      REQUIRE(gpu->Gpu() == (t > 0 && t != 10));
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

TEST_CASE("CPU fallback after a Vulkan reset uses the new reference", "[Vulkan]") {
  if (!std::getenv("ZM_TEST_VULKAN")) SKIP("Set ZM_TEST_VULKAN to run on a Vulkan device");
  MotionTestConfig settings;
  if (sse_version < 20) SKIP("Requires SSE2 fast blending");
  auto monitor = std::make_shared<VkTestMonitor>(128, 48, 81);
  monitor->Init();
  Image image(128, 48, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P);
  std::memset(image.Buffer(), 0, image.Size());
  Event::StringSet alarms;
  monitor->AnalyseFrame(image, alarms);
  for (int rate = 5; rate <= 9; ++rate) {
    monitor->BlendRates(rate, 6);
    monitor->AnalyseFrame(image, alarms);
    REQUIRE(monitor->Gpu());
  }

  monitor->Reset();
  std::memset(image.Buffer(), 160, image.Size());
  monitor->AnalyseFrame(image, alarms);
  monitor->UseCpu();
  monitor->Skip(image);
  CHECK_FALSE(monitor->Gpu());
  CHECK(monitor->Ref().front() == 160);
}

namespace {
struct Scene {
  int width, height;
  unsigned colours, order;
};

// Everything a monitor can be set to that changes what motion detection does.
class VkParityMonitor : public Monitor {
 public:
  VkParityMonitor(const Scene &scene, bool vulkan) {
    id = vulkan ? 81 : 80;
    if (vulkan) motion_backend = MOTION_BACKEND_VULKAN;
    width = camera_width = scene.width;
    height = camera_height = scene.height;
    colours = scene.colours;
    savejpegs = 3;  // builds the highlight, so the masks get compared too
  }
  void Rates(int normal, int alarm) {
    ref_blend_perc = normal;
    alarm_ref_blend_perc = alarm;
  }
  void InAlarm(bool alarm) { state = alarm ? ALARM : IDLE; }
  void Skip(const Image &image) { BlendReference(image); }
  void ClearZones() { zones.clear(); }
  std::vector<Zone> &MutableZones() { return zones; }
  bool Gpu() const { return vk_stream && vk_stream->hasReference(); }
  bool Failed() const { return vk_failed; }
  const std::string &SkipReason() const { return vk_skip_reason; }
  const Image &Delta() const { return delta_image; }
  std::vector<uint8_t> Ref() const {
    if (Gpu()) return vk_stream->reference();
    const size_t row = size_t(width) * zm_bytes_per_pixel(ref_image.PixFormat());
    std::vector<uint8_t> bytes;
    for (unsigned y = 0; y < height; ++y) {
      const uint8_t *line = ref_image.Buffer() + size_t(y) * ref_image.LineSize();
      bytes.insert(bytes.end(), line, line + row);
    }
    return bytes;
  }
};

struct Pair {
  std::shared_ptr<VkParityMonitor> cpu, gpu;
  explicit Pair(const Scene &scene)
      : cpu(std::make_shared<VkParityMonitor>(scene, false)), gpu(std::make_shared<VkParityMonitor>(scene, true)) {}
  // Zones hold a shared pointer to their monitor
  ~Pair() {
    cpu->ClearZones();
    gpu->ClearZones();
  }
  template <typename... Args>
  void AddZone(int id, Args &&...args) {
    for (auto &m : {cpu, gpu}) m->MutableZones().emplace_back(m, id, stringtf("zone%d", id).c_str(), args...);
  }
  void Rates(int normal, int alarm) {
    cpu->Rates(normal, alarm);
    gpu->Rates(normal, alarm);
  }
};

void SameImage(const Image *a, const Image *b) {
  REQUIRE((a != nullptr) == (b != nullptr));
  if (!a) return;
  REQUIRE(a->Width() == b->Width());
  REQUIRE(a->Height() == b->Height());
  REQUIRE(a->PixFormat() == b->PixFormat());
  REQUIRE(a->Size() == b->Size());
  const unsigned bytes = a->Width() * zm_bytes_per_pixel(a->PixFormat());
  bool same = true;
  for (unsigned y = 0; same && y < a->Height(); ++y)
    same = !std::memcmp(a->Buffer() + size_t(y) * a->LineSize(), b->Buffer() + size_t(y) * b->LineSize(), bytes);
  CHECK(same);
}

void SameZones(std::vector<Zone> &cpu, std::vector<Zone> &gpu) {
  REQUIRE(cpu.size() == gpu.size());
  for (size_t i = 0; i < cpu.size(); ++i) {
    INFO("zone " << cpu[i].Id() << " type " << cpu[i].Type() << " method " << cpu[i].GetCheckMethod());
    const ZoneStats &x = cpu[i].GetStats(), &y = gpu[i].GetStats();
    CHECK(cpu[i].Alarmed() == gpu[i].Alarmed());
    CHECK(x.pixel_diff_ == y.pixel_diff_);
    CHECK(x.alarm_pixels_ == y.alarm_pixels_);
    CHECK(x.alarm_filter_pixels_ == y.alarm_filter_pixels_);
    CHECK(x.alarm_blob_pixels_ == y.alarm_blob_pixels_);
    CHECK(x.alarm_blobs_ == y.alarm_blobs_);
    CHECK(x.min_blob_size_ == y.min_blob_size_);
    CHECK(x.max_blob_size_ == y.max_blob_size_);
    CHECK(x.score_ == y.score_);
    CHECK(x.alarm_box_.Lo() == y.alarm_box_.Lo());
    CHECK(x.alarm_box_.Hi() == y.alarm_box_.Hi());
    CHECK(x.alarm_centre_ == y.alarm_centre_);
    CHECK(cpu[i].GetOverloadCount() == gpu[i].GetOverloadCount());
    CHECK(cpu[i].GetExtendAlarmCount() == gpu[i].GetExtendAlarmCount());
    for (auto member : {&ZoneDiagnostics::alarmed_box, &ZoneDiagnostics::filtered_box, &ZoneDiagnostics::largest_blob_box}) {
      const Box l = cpu[i].Diagnostics().*member, r = gpu[i].Diagnostics().*member;
      CHECK(l.Lo() == r.Lo());
      CHECK(l.Hi() == r.Hi());
    }
    if (cpu[i].Alarmed()) SameImage(cpu[i].AlarmImage(), gpu[i].AlarmImage());
  }
}

// Noise, a moving block and a few loose pixels: enough to fail each limit.
void Draw(Image &image, int t, std::mt19937 &random) {
  const int bpp = zm_bytes_per_pixel(image.PixFormat());
  const int w = image.Width(), h = image.Height();
  std::memset(image.Buffer(), 90, image.Size());
  const int noise = t % 5 == 3 ? 120 : 14;
  const int bx = (t * w / 9) % w, by = (t * h / 11) % h;
  for (int y = 0; y < h; ++y) {
    uint8_t *row = image.Buffer() + size_t(y) * image.LineSize();
    for (int x = 0; x < w; ++x) {
      const bool block = t % 4 && x >= bx && x < bx + w / 4 && y >= by && y < by + h / 3;
      const bool speck = random() % 97 == 0;
      for (int c = 0; c < bpp; ++c)
        row[x * bpp + c] = uint8_t((block ? 190 - 30 * c : 70 + 10 * c) + random() % noise + (speck ? 60 : 0));
    }
  }
}

void Compare(Pair &pair, const Image &image, int t) {
  CAPTURE(t);
  Event::StringSet a, b;
  const unsigned expected = pair.cpu->AnalyseFrame(image, a);
  REQUIRE(pair.gpu->AnalyseFrame(image, b) == expected);
  INFO("skip reason: " << pair.gpu->SkipReason());
  REQUIRE_FALSE(pair.gpu->Failed());
  REQUIRE(pair.gpu->Gpu() == (t > 0));
  REQUIRE(a == b);
  REQUIRE(pair.cpu->Ref() == pair.gpu->Ref());
  SameZones(pair.cpu->MutableZones(), pair.gpu->MutableZones());
}

const Scene kScenes[] = {
  {160, 96, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE},
  {160, 96, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P},
  {131, 77, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE},      // odd, so the plain functions run
  {150, 82, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P},   // a part word at the end of each row
  {31, 9, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE},        // less than one word wide
  {150, 82, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB},
  {150, 82, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_BGR},
  {150, 82, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA},
  {150, 82, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_BGRA},
  {160, 96, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_ARGB},
  {131, 77, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_ABGR},
};

bool NoVulkanDevice() { return !std::getenv("ZM_TEST_VULKAN"); }
}  // namespace

TEST_CASE("Vulkan scores random zones as the CPU does", "[Vulkan]") {
  if (NoVulkanDevice()) SKIP("Set ZM_TEST_VULKAN to run on a Vulkan device");
  MotionTestConfig settings;
  const size_t which = GENERATE(range(size_t(0), std::size(kScenes)));
  const unsigned seed = GENERATE(1u, 2u, 3u, 4u);
  CAPTURE(which, seed);
  const Scene &scene = kScenes[which];
  std::mt19937 random(seed * 1000 + which);
  auto pick = [&](int lo, int hi) { return lo + int(random() % unsigned(hi - lo + 1)); };
  const int w = scene.width, h = scene.height, area = w * h;

  Pair pair(scene);
  pair.Rates(pick(1, 100), pick(1, 100));
  const Zone::ZoneType types[] = {Zone::ACTIVE, Zone::ACTIVE, Zone::INCLUSIVE, Zone::EXCLUSIVE,
                                  Zone::PRECLUSIVE, Zone::INACTIVE, Zone::PRIVACY};
  const int count = pick(1, 7);
  for (int id = 1; id <= count; ++id) {
    const auto type = types[id == 1 ? 0 : random() % std::size(types)];
    std::vector<Vector2> corners;
    for (int c = pick(3, 6); c > 0; --c) corners.emplace_back(pick(0, w - 1), pick(0, h - 1));
    // Half the limits off, the rest tight enough that some frames fail them
    auto low = [&] { return random() % 2 ? 0 : pick(1, area / 60 + 1); };
    auto high = [&] { return random() % 2 ? 0 : pick(area / 12, area); };
    pair.AddZone(id, type, Polygon(corners), Rgb(0x2040ff), Zone::CheckMethod(pick(1, 3)), pick(0, 60),
                 random() % 3 ? 0 : pick(60, 255), low(), high(), Vector2(pick(1, 9), pick(1, 9)), low(), high(),
                 low() / 4, high(), pick(0, 2), random() % 3 ? 0 : pick(2, 30), pick(0, 2), pick(0, 2));
  }

  Image image(w, h, scene.colours, scene.order);
  for (int t = 0; t < 14; ++t) {
    Draw(image, t, random);
    pair.cpu->InAlarm(t % 3 == 1);
    pair.gpu->InAlarm(t % 3 == 1);
    if (t == 6) {
      pair.cpu->Skip(image);
      pair.gpu->Skip(image);
      REQUIRE(pair.cpu->Ref() == pair.gpu->Ref());
      continue;
    }
    Compare(pair, image, t);
  }
}

TEST_CASE("Vulkan blends the reference as the CPU does at every rate", "[Vulkan]") {
  if (NoVulkanDevice()) SKIP("Set ZM_TEST_VULKAN to run on a Vulkan device");
  MotionTestConfig settings;
  config.fast_image_blends = GENERATE(true, false);
  config.cpu_extensions = GENERATE(true, false);
  Image::Initialise();
  const Scene scene = GENERATE(Scene{256, 64, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE},
                               Scene{128, 64, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA});
  CAPTURE(config.fast_image_blends, config.cpu_extensions, scene.colours);
  Pair pair(scene);
  pair.AddZone(1, Zone::ACTIVE, Polygon({{0, 0}, {scene.width - 1, 0}, {scene.width - 1, 63}, {0, 63}}), Rgb(0),
               Zone::BLOBS);
  std::mt19937 random(7);
  Image image(scene.width, scene.height, scene.colours, scene.order);
  int t = 0;
  for (int rate : {0, 1, 2, 3, 4, 5, 9, 10, 12, 18, 19, 25, 37, 38, 50, 75, 100}) {
    CAPTURE(rate);
    pair.Rates(rate, 100 - rate);
    for (bool alarm : {false, true}) {
      pair.cpu->InAlarm(alarm);
      pair.gpu->InAlarm(alarm);
      for (unsigned i = 0; i < image.Size(); ++i) image.Buffer()[i] = uint8_t(random());
      Compare(pair, image, t++);
    }
  }
}

TEST_CASE("Vulkan filters with boxes wider than a mask word", "[Vulkan]") {
  if (NoVulkanDevice()) SKIP("Set ZM_TEST_VULKAN to run on a Vulkan device");
  MotionTestConfig settings;
  const Scene scene{200, 90, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE};
  const Vector2 box = GENERATE(Vector2(32, 2), Vector2(33, 3), Vector2(65, 1), Vector2(1, 40), Vector2(0, 5),
                               Vector2(201, 3), Vector2(3, 91));
  CAPTURE(box.x_, box.y_);
  Pair pair(scene);
  pair.Rates(6, 6);
  pair.AddZone(1, Zone::ACTIVE, Polygon({{5, 3}, {190, 0}, {199, 85}, {40, 89}}), Rgb(0xff), Zone::BLOBS, 20, 0, 1, 0,
               box, 1, 0, 1, 0, 1, 0, 0, 0);
  Image image(scene.width, scene.height, scene.colours, scene.order);
  for (int t = 0; t < 5; ++t) {
    std::memset(image.Buffer(), 40, image.Size());
    if (t)
      for (int y = 10; y < 70; ++y) std::memset(image.Buffer() + size_t(y) * image.LineSize() + 20 + t * 7, 200, 90 + t);
    Compare(pair, image, t);
  }
}

TEST_CASE("Vulkan follows a zone reload and hands the reference on", "[Vulkan]") {
  if (NoVulkanDevice()) SKIP("Set ZM_TEST_VULKAN to run on a Vulkan device");
  MotionTestConfig settings;
  const Scene scene{160, 96, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_BGRA};
  Pair pair(scene);
  pair.Rates(12, 3);
  std::mt19937 random(3);
  Image image(scene.width, scene.height, scene.colours, scene.order);
  for (int t = 0; t < 12; ++t) {
    if (t % 3 == 0) {
      pair.cpu->ClearZones();
      pair.gpu->ClearZones();
      pair.AddZone(1, Zone::ACTIVE, Polygon({{t, t}, {150, 5}, {120, 90 - t}}), Rgb(0xff00), Zone::FILTERED_PIXELS, 15);
    }
    Draw(image, t, random);
    Compare(pair, image, t);
  }
}

TEST_CASE("Vulkan supplies the diagnostic delta and reference images", "[Vulkan]") {
  if (NoVulkanDevice()) SKIP("Set ZM_TEST_VULKAN to run on a Vulkan device");
  MotionTestConfig settings;
  struct Diag {
    bool saved = config.record_diag_images;
    Diag() { config.record_diag_images = true; }
    ~Diag() { config.record_diag_images = saved; }
  };
  const Scene scene{150, 82, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_YUV420P};
  Pair pair(scene);
  pair.Rates(6, 6);
  pair.AddZone(1, Zone::ACTIVE, Polygon({{5, 3}, {140, 0}, {149, 80}}), Rgb(0xff), Zone::BLOBS, 20);
  Diag diag;
  std::mt19937 random(5);
  Image image(scene.width, scene.height, scene.colours, scene.order);
  for (int t = 0; t < 6; ++t) {
    Draw(image, t, random);
    Compare(pair, image, t);
    if (t) SameImage(&pair.cpu->Delta(), &pair.gpu->Delta());
  }
}
