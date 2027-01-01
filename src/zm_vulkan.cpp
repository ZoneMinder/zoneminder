// SPDX-License-Identifier: GPL-2.0-or-later
#include "zm_vulkan.h"

#include "zm_motion_spv.inc"
#include <algorithm>
#include <array>
#include <cstdlib>
#include <cstring>
#include <stdexcept>
#include <utility>
#include <vulkan/vulkan.hpp>

namespace zmvk {
namespace {
constexpr auto storage = vk::DescriptorType::eStorageBuffer;
constexpr auto compute = vk::ShaderStageFlagBits::eCompute;
constexpr auto all = vk::PipelineStageFlagBits::eAllCommands;
using Access = vk::AccessFlagBits;
using Usage = vk::BufferUsageFlagBits;
using Mem = vk::MemoryPropertyFlagBits;
enum Pass : uint32_t { Blend, Compare, Threshold, ErodeX, ErodeY, DilateY, DilateX };
// Match Params in zm_motion.comp.
struct Params {
  uint32_t pass, stride, width, height;
  uint32_t bytes, red, green, blue, rounding, bulk;
  uint32_t blendTable, blendShift;
  uint32_t reference, delta;
  uint32_t x0, y0, x1, y1;
  uint32_t polygon, src, dst, counters;
  uint32_t low, high;
  uint32_t minDifference, maxDifference, boxX, boxY;
};
static_assert(sizeof(Params) <= 128, "Vulkan guarantees 128 bytes of push constants");
struct Counters {
  struct Bounds {
    uint32_t invertedLeft, invertedTop, right, bottom;

    Box box() const { return Box(Vector2(~invertedLeft, ~invertedTop), Vector2(right, bottom)); }
  };

  uint32_t raw, sum, filtered;
  Bounds rawBox, filteredBox;
};
static_assert(sizeof(Counters) == 11 * sizeof(uint32_t));
constexpr size_t tableBytes = 256 * 256;
constexpr uint64_t frameTimeout = 1500000000ULL;   // ns
constexpr uint64_t setupTimeout = 10000000000ULL;

struct Buffer {
  vk::UniqueDeviceMemory memory;
  vk::UniqueBuffer handle;
  void *ptr = nullptr;
  void init(vk::PhysicalDevice gpu,
            vk::Device dev,
            size_t bytes,
            vk::BufferUsageFlags usage,
            bool host,
            bool readback = false) {
    handle = dev.createBufferUnique({{}, bytes, usage});
    auto req = dev.getBufferMemoryRequirements(*handle);
    auto mem = gpu.getMemoryProperties();
    vk::MemoryPropertyFlags flags =
        host ? (Mem::eHostVisible | Mem::eHostCoherent) : vk::MemoryPropertyFlags(Mem::eDeviceLocal);
    // On NVIDIA the first coherent type may be uncached. Prefer cached
    // memory when reading masks and reference images back on the CPU.
    if (readback) {
      const auto cached = flags | Mem::eHostCached;
      for (uint32_t j = 0; j < mem.memoryTypeCount; ++j) {
        if ((req.memoryTypeBits & (1u << j)) && (mem.memoryTypes[j].propertyFlags & cached) == cached) {
          flags = cached;
          break;
        }
      }
    }
    for (uint32_t j = 0; j < mem.memoryTypeCount; ++j) {
      if (!(req.memoryTypeBits & (1u << j)) || (mem.memoryTypes[j].propertyFlags & flags) != flags) continue;
      memory = dev.allocateMemoryUnique({req.size, j});
      dev.bindBufferMemory(*handle, *memory, 0);
      if (host) ptr = dev.mapMemory(*memory, 0, bytes);
      return;
    }
    throw std::runtime_error("No compatible Vulkan memory type");
  }
};
}  // namespace

struct Stream::Impl {
  struct ZoneState {
    MotionZone zone;
    uint32_t x0 = 0, y0 = 0, x1 = 0, y1 = 0;  // the words and rows its polygon touches
    size_t polygon = 0, raw = 0, filtered = 0;
    bool boxed = false;  // has a filter that does something

    // The limits Zone::ScoreAlarmedPixels() and ScoreFilteredPixels() apply
    bool alarms(uint32_t n) const { return n && n >= zone.min_alarm && (!zone.max_alarm || n <= zone.max_alarm); }
    bool passes(uint32_t n) const { return n && n >= zone.min_filter && (!zone.max_filter || n <= zone.max_filter); }
  };

  MotionConfig cfg;
  uint32_t stride;                                       // mask words in a row
  size_t rowBytes, lineBytes, frameBytes;                // a row without and with its padding
  size_t tables = 0, referenceAt = 0, deltaAt = 0, scratch = 0, stateWords = 0;  // in words
  std::array<uint32_t, 2> shifts{{0, 0}};
  std::vector<ZoneState> zones;
  bool seeded = false;
  bool pending = false;
  std::string name;
  vk::UniqueInstance instance;
  vk::UniqueDevice dev;
  vk::Queue queue;
  Buffer state, input, output;
  vk::UniqueDescriptorSetLayout layout;
  vk::UniquePipelineLayout pipelineLayout;
  vk::UniquePipeline pipeline;
  vk::UniqueDescriptorPool pool;
  vk::DescriptorSet set;
  vk::UniqueCommandPool commandPool;
  vk::CommandBuffer cb;
  vk::UniqueFence fence;

  Impl(const MotionConfig &c, const std::array<BlendTable, 2> &blends, const std::vector<MotionZone> &motion)
      : cfg(c),
        stride(MotionMask::stride(c.width)),
        rowBytes(size_t(c.width) * c.pixels.bytes),
        lineBytes(size_t(stride) * 32 * c.pixels.bytes),
        frameBytes(lineBytes * c.height) {
    const auto bytes = cfg.pixels.bytes;
    if (!cfg.width || !cfg.height || (bytes != 1 && bytes != 3 && bytes != 4))
      throw std::invalid_argument("Invalid frame geometry");
    // Vulkan guarantees 65535 groups per dimension, of 8 words by 4 rows
    if (stride > 65535u * 8 || cfg.height > 65535u * 4) throw std::invalid_argument("Frame too large");
    const size_t maskWords = size_t(stride) * cfg.height;
    tables = motion.size() * sizeof(Counters) / 4;
    referenceAt = tables + 2 * tableBytes / 4;
    deltaAt = referenceAt + frameBytes / 4;
    scratch = deltaAt + maskWords * 8;
    stateWords = scratch + 2 * maskWords;
    for (const auto &zone : motion) {
      ZoneState z;
      z.zone = zone;
      if (zone.checked) {
        if (zone.polygon.size() != maskWords) throw std::invalid_argument("Invalid zone mask");
        z.x0 = stride;
        for (uint32_t y = 0; y < cfg.height; ++y) {
          for (uint32_t x = 0; x < stride; ++x) {
            if (!zone.polygon[size_t(y) * stride + x]) continue;
            if (z.y1 == 0) z.y0 = y;
            z.y1 = y + 1;
            z.x0 = std::min(z.x0, x);
            z.x1 = std::max(z.x1, x + 1);
          }
        }
        z.polygon = stateWords;
        z.raw = z.polygon + maskWords;
        z.boxed = zone.filter && zone.filter_x && zone.filter_y && (zone.filter_x > 1 || zone.filter_y > 1);
        z.filtered = z.boxed ? z.raw + maskWords : z.raw;
        stateWords = z.filtered + maskWords;
      }
      zones.push_back(std::move(z));
    }
    if (stateWords > UINT32_MAX) throw std::invalid_argument("Frame and zones too large");

    instance = vk::createInstanceUnique({});
    const char *deviceType = std::getenv("ZM_VK_DEVICE_TYPE");
    const bool software = deviceType && !std::strcmp(deviceType, "cpu");
    for (auto gpu : instance->enumeratePhysicalDevices()) {
      auto props = gpu.getProperties();
      const auto type = props.deviceType;
      if (software ? type != vk::PhysicalDeviceType::eCpu
                   : (type != vk::PhysicalDeviceType::eDiscreteGpu && type != vk::PhysicalDeviceType::eIntegratedGpu))
        continue;
      auto families = gpu.getQueueFamilyProperties();
      for (uint32_t i = 0; i < families.size(); ++i) {
        if (!(families[i].queueFlags & vk::QueueFlagBits::eCompute)) continue;
        if (stateWords * 4 > props.limits.maxStorageBufferRange || frameBytes > props.limits.maxStorageBufferRange)
          throw std::runtime_error("The frame and zones need a larger buffer than the device allows");
        name = props.deviceName.data();
        init(gpu, i);
        upload(blends);
        return;
      }
    }
    throw std::runtime_error("No suitable Vulkan compute device");
  }

  void init(vk::PhysicalDevice gpu, uint32_t family) {
    float priority = 1;
    vk::DeviceQueueCreateInfo qi({}, family, 1, &priority);
    dev = gpu.createDeviceUnique(vk::DeviceCreateInfo({}, qi));
    queue = dev->getQueue(family, 0);
    const size_t maskBytes = size_t(stride) * cfg.height * 4;
    const size_t stateBytes = stateWords * 4;
    const size_t inputBytes = std::max({frameBytes, tableBytes, maskBytes});
    // Either a frame, or the counters or every mask of the zones
    const size_t outputBytes = std::max({frameBytes, maskBytes * 8, zones.size() * std::max(sizeof(Counters), 2 * maskBytes)});
    state.init(gpu, *dev, stateBytes, Usage::eStorageBuffer | Usage::eTransferDst | Usage::eTransferSrc, false);
    input.init(gpu, *dev, inputBytes, Usage::eStorageBuffer | Usage::eTransferSrc, true);
    output.init(gpu, *dev, outputBytes, Usage::eTransferDst, true, true);
    std::memset(input.ptr, 0, inputBytes);  // the padding stays 0
    std::array<vk::DescriptorSetLayoutBinding, 2> bindings{{{0, storage, 1, compute}, {1, storage, 1, compute}}};
    layout = dev->createDescriptorSetLayoutUnique({{}, bindings});
    vk::PushConstantRange range(compute, 0, sizeof(Params));
    pipelineLayout = dev->createPipelineLayoutUnique({{}, *layout, range});
    auto shader = dev->createShaderModuleUnique({{}, sizeof(zmvk_spv), zmvk_spv});
    vk::PipelineShaderStageCreateInfo stage({}, compute, *shader, "main");
    pipeline = dev->createComputePipelineUnique({}, {{}, stage, *pipelineLayout}).value;
    vk::DescriptorPoolSize ps(storage, 2);
    pool = dev->createDescriptorPoolUnique({{}, 1, ps});
    set = dev->allocateDescriptorSets({*pool, *layout}).front();
    std::array<vk::DescriptorBufferInfo, 2> info{{{*state.handle, 0, stateBytes}, {*input.handle, 0, frameBytes}}};
    for (uint32_t i = 0; i < 2; ++i) {
      vk::WriteDescriptorSet write(set, i, 0, 1, storage, nullptr, &info[i]);
      dev->updateDescriptorSets(write, {});
    }
    commandPool = dev->createCommandPoolUnique({vk::CommandPoolCreateFlagBits::eResetCommandBuffer, family});
    cb = dev->allocateCommandBuffers({*commandPool, vk::CommandBufferLevel::ePrimary, 1}).front();
    fence = dev->createFenceUnique({});
  }

  void upload(const std::array<BlendTable, 2> &blends) {
    begin();
    cb.fillBuffer(*state.handle, 0, VK_WHOLE_SIZE, 0);
    execute(setupTimeout);
    auto put = [&](const void *data, size_t bytes, size_t word) {
      std::memcpy(input.ptr, data, bytes);
      begin();
      cb.copyBuffer(*input.handle, *state.handle, vk::BufferCopy(0, word * 4, bytes));
      execute(setupTimeout);
    };
    for (size_t i = 0; i < blends.size(); ++i) {
      if (blends[i].size() != tableBytes) throw std::invalid_argument("Invalid blend table");
      put(blends[i].data(), tableBytes, tables + i * tableBytes / 4);
      shifts[i] = shiftOf(blends[i]);
    }
    for (const auto &z : zones)
      if (z.zone.checked) put(z.zone.polygon.data(), z.zone.polygon.size() * 4, z.polygon);
    std::memset(input.ptr, 0, std::max(tableBytes, size_t(stride) * cfg.height * 4));
    // Some drivers only compile the shader when it first runs, which on a busy
    // machine takes longer than a frame may. There is no reference to spoil yet.
    begin();
    bind();
    dispatch(frame(Blend, false));
    execute(setupTimeout);
  }

  // The SSE2 blend works on whole words, which is quicker than a lookup per
  // byte. Returns the shift that reproduces the table, 0 if there is none.
  static uint32_t shiftOf(const BlendTable &table) {
    for (uint32_t shift = 1; shift < 8; ++shift) {
      size_t i = 0;
      while (i < tableBytes && table[i] == (i >> 8) - ((i >> 8) >> shift) + ((i & 255) >> shift)) ++i;
      if (i == tableBytes) return shift;
    }
    return 0;
  }

  void sync() {
    vk::MemoryBarrier barrier(Access::eMemoryWrite, Access::eMemoryRead | Access::eMemoryWrite);
    cb.pipelineBarrier(all, all, {}, barrier, {}, {});
  }

  void begin() {
    cb.begin(vk::CommandBufferBeginInfo(vk::CommandBufferUsageFlagBits::eOneTimeSubmit));
    sync();  // after whatever ran before
  }

  void download(size_t word, size_t bytes, size_t to = 0) {
    cb.copyBuffer(*state.handle, *output.handle, vk::BufferCopy(word * 4, to, bytes));
  }

  void execute(uint64_t timeout = frameTimeout) {
    vk::MemoryBarrier barrier(Access::eTransferWrite, Access::eHostRead);
    cb.pipelineBarrier(vk::PipelineStageFlagBits::eTransfer, vk::PipelineStageFlagBits::eHost, {}, barrier, {}, {});
    cb.end();
    vk::SubmitInfo si;
    si.setCommandBuffers(cb);
    queue.submit(si, *fence);
    pending = true;
    try {
      if (dev->waitForFences(*fence, true, timeout) != vk::Result::eSuccess)
        throw std::runtime_error("Vulkan motion fence timed out");
    } catch (const vk::DeviceLostError &) {
      pending = false;
      throw;
    }
    pending = false;
    dev->resetFences(*fence);
  }

  void load(const uint8_t *data, size_t linesize) {
    auto *to = static_cast<uint8_t *>(input.ptr);
    if (linesize == lineBytes && rowBytes == lineBytes) {
      std::memcpy(to, data, frameBytes);
      return;
    }
    for (uint32_t y = 0; y < cfg.height; ++y) std::memcpy(to + y * lineBytes, data + y * linesize, rowBytes);
  }

  void bind() {
    cb.bindPipeline(vk::PipelineBindPoint::eCompute, *pipeline);
    cb.bindDescriptorSets(vk::PipelineBindPoint::eCompute, *pipelineLayout, 0, set, {});
  }

  void dispatch(const Params &params) {
    cb.pushConstants(*pipelineLayout, compute, 0, sizeof(params), &params);
    cb.dispatch((params.x1 - params.x0 + 7) / 8, (params.y1 - params.y0 + 3) / 4, 1);
  }

  Params frame(Pass pass, bool alarmed) const {
    Params q{};
    q.pass = pass;
    q.stride = stride;
    q.width = cfg.width;
    q.height = cfg.height;
    q.bytes = cfg.pixels.bytes;
    q.red = cfg.pixels.red;
    q.green = cfg.pixels.green;
    q.blue = cfg.pixels.blue;
    q.rounding = uint32_t(cfg.pixels.rounding);
    q.bulk = cfg.pixels.bulk;
    q.blendTable = tables + alarmed * tableBytes / 4;
    q.blendShift = shifts[alarmed];
    q.reference = referenceAt;
    q.delta = deltaAt;
    q.x1 = stride;
    q.y1 = cfg.height;
    return q;
  }

  void check(size_t index) {
    const ZoneState &z = zones[index];
    if (z.x1 <= z.x0) return;  // no pixels
    Params q = frame(Threshold, false);
    q.x0 = z.x0;
    q.y0 = z.y0;
    q.x1 = z.x1;
    q.y1 = z.y1;
    q.polygon = z.polygon;
    q.dst = z.raw;
    q.counters = index * sizeof(Counters) / 4;
    q.minDifference = z.zone.min_difference;
    q.maxDifference = z.zone.max_difference;
    dispatch(q);
    if (!z.boxed) return;
    q.low = std::max(1u, z.zone.min_alarm);
    q.high = z.zone.max_alarm ? z.zone.max_alarm : UINT32_MAX;
    // A box larger than the frame keeps nothing, whatever its size
    q.boxX = std::min(z.zone.filter_x, cfg.width + 1);
    q.boxY = std::min(z.zone.filter_y, cfg.height + 1);
    const size_t other = scratch + size_t(stride) * cfg.height;
    const std::pair<Pass, std::pair<size_t, size_t>> steps[] = {
      {ErodeX, {z.raw, scratch}}, {ErodeY, {scratch, other}}, {DilateY, {other, scratch}}, {DilateX, {scratch, z.filtered}}};
    for (const auto &step : steps) {
      sync();
      q.pass = step.first;
      q.src = step.second.first;
      q.dst = step.second.second;
      dispatch(q);
    }
    sync();  // the next zone uses the scratch masks too
  }

  std::vector<uint8_t> rows(size_t word, size_t line, size_t bytes) {
    begin();
    download(word, line * cfg.height);
    execute();
    std::vector<uint8_t> result(bytes * cfg.height);
    for (uint32_t y = 0; y < cfg.height; ++y)
      std::memcpy(&result[y * bytes], static_cast<const uint8_t *>(output.ptr) + y * line, bytes);
    return result;
  }
};

Stream::Stream(const MotionConfig &cfg, const std::array<BlendTable, 2> &tables, const std::vector<MotionZone> &zones)
    : p(std::make_unique<Impl>(cfg, tables, zones)) {}
Stream::~Stream() {
  // A timed-out driver can still access these resources. Quarantine the
  // single failed stream until process exit, never wait on it at teardown.
  if (p && p->pending) (void)p.release();
}

const std::string &Stream::device() const { return p->name; }

bool Stream::matches(const MotionConfig &cfg) const { return p->cfg == cfg; }

bool Stream::hasReference() const { return p->seeded; }

void Stream::resetReference() { p->seeded = false; }

void Stream::seed(const uint8_t *data, size_t linesize) {
  p->load(data, linesize);
  p->begin();
  p->cb.copyBuffer(*p->input.handle, *p->state.handle, vk::BufferCopy(0, p->referenceAt * 4, p->frameBytes));
  p->execute();
  p->seeded = true;
}

void Stream::blend(const uint8_t *data, size_t linesize, bool alarmed) {
  if (!p->seeded) throw std::logic_error("Missing reference");
  p->load(data, linesize);
  p->begin();
  p->bind();
  p->dispatch(p->frame(Blend, alarmed));
  p->execute();
}

std::vector<MotionMask> Stream::process(const uint8_t *data, size_t linesize, bool alarmed, bool keep_masks) {
  if (!p->seeded) throw std::logic_error("Missing reference");
  const size_t countBytes = p->zones.size() * sizeof(Counters);
  p->load(data, linesize);
  p->begin();
  p->bind();
  if (countBytes) p->cb.fillBuffer(*p->state.handle, 0, countBytes, 0);
  p->dispatch(p->frame(Compare, alarmed));
  p->sync();
  for (size_t i = 0; i < p->zones.size(); ++i)
    if (p->zones[i].zone.checked) p->check(i);
  p->sync();
  if (countBytes) p->download(0, countBytes);
  p->execute();

  std::vector<Counters> counts(p->zones.size());
  if (countBytes) std::memcpy(counts.data(), p->output.ptr, countBytes);

  // Most frames need no masks, so only fetch those a zone is going to read
  struct Fetch {
    std::vector<uint32_t> *bits;
    size_t mask, first, words, to;  // in words: the mask, and the rows of it to copy
  };
  std::vector<MotionMask> results(p->zones.size());
  std::vector<Fetch> fetches;
  size_t fetched = 0;
  const size_t maskWords = size_t(p->stride) * p->cfg.height;
  for (size_t i = 0; i < results.size(); ++i) {
    const auto &z = p->zones[i];
    const auto &c = counts[i];
    MotionMask &r = results[i];
    r.raw = c.raw;
    r.sum = c.sum;
    if (!c.raw) continue;
    r.raw_box = c.rawBox.box();
    const bool alarms = z.alarms(c.raw);
    if (z.zone.filter) {
      r.filtered = z.boxed ? c.filtered : c.raw;
      if (r.filtered) r.filtered_box = z.boxed ? c.filteredBox.box() : r.raw_box;
    }
    auto fetch = [&](std::vector<uint32_t> &bits, size_t mask) {
      const size_t words = size_t(z.y1 - z.y0) * p->stride;
      bits.resize(maskWords);
      fetches.push_back({&bits, mask, size_t(z.y0) * p->stride, words, fetched});
      fetched += words;
    };
    const bool all = keep_masks || z.zone.keep_failed;
    if (alarms ? keep_masks || !z.zone.filter : all) fetch(r.raw_mask, z.raw);
    if (alarms && r.filtered && (all || z.passes(r.filtered))) fetch(r.mask, z.filtered);
  }
  if (!fetches.empty()) {
    p->begin();
    for (const auto &f : fetches) p->download(f.mask + f.first, f.words * 4, f.to * 4);
    p->execute();
    for (const auto &f : fetches)
      std::memcpy(f.bits->data() + f.first, static_cast<const uint32_t *>(p->output.ptr) + f.to, f.words * 4);
  }
  return results;
}

std::vector<uint8_t> Stream::reference() {
  if (!p->seeded) throw std::logic_error("Missing reference");
  return p->rows(p->referenceAt, p->lineBytes, p->rowBytes);
}

std::vector<uint8_t> Stream::delta() { return p->rows(p->deltaAt, size_t(p->stride) * 32, p->cfg.width); }
}  // namespace zmvk
