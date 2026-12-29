// SPDX-License-Identifier: GPL-2.0-or-later
#include "zm_vulkan.h"

#include "zm_motion_spv.inc"
#include <array>
#include <cstdlib>
#include <cstring>
#include <stdexcept>
#include <vulkan/vulkan.hpp>

namespace zmvk {
namespace {
constexpr auto storage = vk::DescriptorType::eStorageBuffer;
constexpr auto compute = vk::ShaderStageFlagBits::eCompute;
constexpr auto all = vk::PipelineStageFlagBits::eAllCommands;
using Access = vk::AccessFlagBits;
using Usage = vk::BufferUsageFlagBits;
using Mem = vk::MemoryPropertyFlagBits;
enum Op { Seed, Blend, Analyze, Mask, Reference, Count };
enum Pass : uint32_t { BlendOnly, CompareAndBlend, Erode, Dilate };
struct Params {
  uint32_t stride, height, pass, low, high, threshold, ceiling;
};
// Match the std430 layout at the start of State in zm_motion.comp.
struct Counters {
  struct Bounds {
    uint32_t invertedLeft, invertedTop, right, bottom;

    Box box() const { return Box(Vector2(~invertedLeft, ~invertedTop), Vector2(right, bottom)); }
  };

  uint32_t raw, sum, filtered;
  Bounds rawBox, filteredBox;
};
constexpr size_t header = sizeof(Counters);
static_assert(header == 11 * sizeof(uint32_t));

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
  MotionConfig cfg;
  size_t n, packed;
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
  std::vector<vk::CommandBuffer> commands;
  vk::UniqueFence fence;

  explicit Impl(MotionConfig c) : cfg(c), n(size_t(c.width) * c.height), packed(n / 8) {
    if (!Stream::supportsSize(c.width, c.height) || !c.low || c.low > c.high || c.high > n)
      throw std::invalid_argument("Invalid frame geometry or zone thresholds");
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
        name = props.deviceName.data();
        init(gpu, i);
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
    // State holds the counters and bounds, the reference luma plane,
    // then the thresholded, eroded and dilated masks.
    const size_t size = header + n + 3 * packed;
    state.init(gpu, *dev, size, Usage::eStorageBuffer | Usage::eTransferDst | Usage::eTransferSrc, false);
    input.init(gpu, *dev, n, Usage::eStorageBuffer | Usage::eTransferSrc, true);
    output.init(gpu, *dev, n, Usage::eTransferDst, true, true);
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
    std::array<vk::DescriptorBufferInfo, 2> info{{{*state.handle, 0, size}, {*input.handle, 0, n}}};
    for (uint32_t i = 0; i < 2; ++i) {
      vk::WriteDescriptorSet write(set, i, 0, 1, storage, nullptr, &info[i]);
      dev->updateDescriptorSets(write, {});
    }
    commandPool = dev->createCommandPoolUnique({{}, family});
    commands = dev->allocateCommandBuffers({*commandPool, vk::CommandBufferLevel::ePrimary, Count});
    fence = dev->createFenceUnique({});
    for (int i = 0; i < Count; ++i) record(Op(i));
  }

  void record(Op op) {
    auto cb = commands[op];
    auto sync = [&] {
      vk::MemoryBarrier barrier(Access::eMemoryWrite, Access::eMemoryRead | Access::eMemoryWrite);
      cb.pipelineBarrier(all, all, {}, barrier, {}, {});
    };
    auto download = [&](size_t offset, size_t bytes) {
      cb.copyBuffer(*state.handle, *output.handle, vk::BufferCopy(offset, 0, bytes));
      vk::MemoryBarrier barrier(Access::eTransferWrite, Access::eHostRead);
      cb.pipelineBarrier(vk::PipelineStageFlagBits::eTransfer, vk::PipelineStageFlagBits::eHost, {}, barrier, {}, {});
    };
    cb.begin(vk::CommandBufferBeginInfo{});
    sync();  // Order previous frame, reference seeding and on-demand copies.
    if (op == Seed) {
      cb.copyBuffer(*input.handle, *state.handle, vk::BufferCopy(0, header, n));
    } else if (op == Reference) {
      download(header, n);
    } else if (op == Mask) {
      download(header + n + 2 * packed, packed);
    } else {
      cb.bindPipeline(vk::PipelineBindPoint::eCompute, *pipeline);
      cb.bindDescriptorSets(vk::PipelineBindPoint::eCompute, *pipelineLayout, 0, set, {});
      auto dispatch = [&](uint32_t pass, size_t items) {
        Params params{cfg.width / 32, cfg.height, pass, cfg.low, cfg.high, cfg.threshold, cfg.ceiling};
        cb.pushConstants(*pipelineLayout, compute, 0, sizeof(params), &params);
        cb.dispatch((items + 31) / 32, 1, 1);
      };
      if (op == Blend) {
        dispatch(BlendOnly, n / 4);
      } else {
        cb.fillBuffer(*state.handle, 0, header, 0);
        sync();
        dispatch(CompareAndBlend, n / 4);
        sync();
        dispatch(Erode, n / 32);
        sync();
        dispatch(Dilate, n / 32);
        sync();
        download(0, header);
      }
    }
    cb.end();
  }

  void execute(Op op) {
    vk::SubmitInfo si;
    si.setCommandBuffers(commands[op]);
    queue.submit(si, *fence);
    pending = true;
    try {
      if (dev->waitForFences(*fence, true, 1500000000ULL) != vk::Result::eSuccess)
        throw std::runtime_error("Vulkan motion fence timed out");
    } catch (const vk::DeviceLostError &) {
      pending = false;
      throw;
    }
    pending = false;
    dev->resetFences(*fence);
  }
};

bool Stream::supportsSize(uint32_t width, uint32_t height) {
  // Each workgroup compares 128 pixels. Vulkan guarantees 65535 groups per dimension.
  const uint64_t pixels = uint64_t(width) * height;
  return pixels && width % 32 == 0 && pixels % 128 == 0 && pixels <= 65535u * 128u;
}

Stream::Stream(MotionConfig cfg) : p(std::make_unique<Impl>(cfg)) {}
Stream::~Stream() {
  // A timed-out driver can still access these resources. Quarantine the
  // single failed stream until process exit, never wait on it at teardown.
  if (p && p->pending) (void)p.release();
}

const std::string &Stream::device() const { return p->name; }

bool Stream::matches(MotionConfig cfg) const {
  auto &c = p->cfg;
  return c.width == cfg.width && c.height == cfg.height && c.low == cfg.low && c.high == cfg.high &&
         c.threshold == cfg.threshold && c.ceiling == cfg.ceiling;
}

bool Stream::hasReference() const { return p->seeded; }

void Stream::resetReference() { p->seeded = false; }

void Stream::seed(const uint8_t *data) {
  std::memcpy(p->input.ptr, data, p->n);
  p->execute(Seed);
  p->seeded = true;
}

MotionMask Stream::process(const uint8_t *data, bool analyze) {
  if (!p->seeded) throw std::logic_error("Missing reference");
  std::memcpy(p->input.ptr, data, p->n);
  p->execute(analyze ? Analyze : Blend);
  MotionMask r;
  if (analyze) {
    Counters counts;
    std::memcpy(&counts, p->output.ptr, header);
    r.raw = counts.raw;
    r.sum = counts.sum;
    r.filtered = counts.filtered;
    if (r.raw) r.raw_box = counts.rawBox.box();
    if (r.filtered) r.filtered_box = counts.filteredBox.box();
    if (r.filtered >= p->cfg.low && r.filtered <= p->cfg.high) {
      r.mask.resize(p->n / 32);
      p->execute(Mask);
      std::memcpy(r.mask.data(), p->output.ptr, p->packed);
    }
  }
  return r;
}

std::vector<uint8_t> Stream::reference() {
  if (!p->seeded) throw std::logic_error("Missing reference");
  std::vector<uint8_t> bytes(p->n);
  p->execute(Reference);
  std::memcpy(bytes.data(), p->output.ptr, p->n);
  return bytes;
}
}  // namespace zmvk
