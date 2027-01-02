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

#include <cerrno>
#include <cstring>
#include <fcntl.h>
#include <map>
#include <string>
#include <sys/ioctl.h>
#include <sys/mman.h>
#include <sys/stat.h>
#include <unistd.h>
#include <vector>

// The tests reset LocalCamera's static bookkeeping between cameras.
#define protected public
#define private public
#include "zm_local_camera.h"
#undef protected
#undef private

#include "zm_monitor.h"

#if ZM_HAS_V4L2

#include <sys/sysmacros.h>

TEST_CASE("LocalCamera::UnmapBuffers skips unmapped slots", "[local_camera]") {
  const size_t len = 4096;
  auto *buffers = new LocalCamera::V4L2MappedBuffer[3]();

  buffers[0].start = mmap(nullptr, len, PROT_READ | PROT_WRITE, MAP_SHARED | MAP_ANONYMOUS, -1, 0);
  buffers[0].length = len;
  REQUIRE(buffers[0].start != MAP_FAILED);
  buffers[1].start = MAP_FAILED;
  buffers[1].length = len;
  void *mapped = buffers[0].start;

  LocalCamera::UnmapBuffers(buffers, 3);

  REQUIRE(buffers[0].start == nullptr);
  REQUIRE(buffers[1].start == MAP_FAILED);
  REQUIRE(buffers[2].start == nullptr);
  unsigned char vec;
  REQUIRE(mincore(mapped, len, &vec) == -1);
  REQUIRE(errno == ENOMEM);
  delete[] buffers;
}

TEST_CASE("LocalCamera::UnmapBuffers accepts null array", "[local_camera]") {
  LocalCamera::UnmapBuffers(nullptr, 8);
}


namespace {

// Fake V4L2 driver. Any ioctl on a file descriptor that refers to /dev/zero is
// answered from this state while it is active.
struct FakeV4L2 {
  bool active = false;
  int inputs = 2;
  // What VIDIOC_ENUM_FMT reports, and whether libv4l2 would mark it emulated.
  std::vector<std::pair<uint32_t, bool>> formats = {{V4L2_PIX_FMT_YUYV, false}, {V4L2_PIX_FMT_MJPEG, false}};
  std::vector<int> attached;  // descriptors handed to libv4l2
  std::vector<int> set_inputs;
  std::map<unsigned, int> controls;
  std::vector<std::pair<unsigned, int>> ctrl_sets;
  int queued = 0;
  int fail_input = -1;
  bool fail_enum_std = false;
  int last_fd = -1;  // the descriptor the driver was last asked about
  unsigned fmt_width = 64;
  std::vector<unsigned> requested_widths;  // asked for with VIDIOC_S_FMT
  unsigned bytesused = 128 * 48;
};
FakeV4L2 g_fake;

bool IsFakeFd(int fd) {
  if (!g_fake.active)
    return false;
  struct stat st;
  return fstat(fd, &st) == 0 && S_ISCHR(st.st_mode) && st.st_rdev == makedev(1, 5);
}

}  // namespace

static int FakeIoctl(int fd, unsigned long request, void *arg) {
  if (!IsFakeFd(fd)) {
    errno = ENOTTY;
    return -1;
  }
  g_fake.last_fd = fd;

  switch (static_cast<uint32_t>(request)) {
  case VIDIOC_QUERYCAP: {
    auto *cap = static_cast<v4l2_capability *>(arg);
    strcpy(reinterpret_cast<char *>(cap->driver), "fake");
    cap->capabilities = V4L2_CAP_VIDEO_CAPTURE | V4L2_CAP_STREAMING;
    return 0;
  }
  case VIDIOC_ENUMINPUT: {
    auto *in = static_cast<v4l2_input *>(arg);
    if (static_cast<int>(in->index) >= g_fake.inputs) {
      errno = EINVAL;
      return -1;
    }
    snprintf(reinterpret_cast<char *>(in->name), sizeof(in->name), "in%u", in->index);
    in->type = V4L2_INPUT_TYPE_CAMERA;
    return 0;
  }
  case VIDIOC_S_INPUT:
    if (*static_cast<int *>(arg) == g_fake.fail_input) {
      errno = EBUSY;
      return -1;
    }
    g_fake.set_inputs.push_back(*static_cast<int *>(arg));
    return 0;
  case VIDIOC_ENUMSTD:
    if (g_fake.fail_enum_std) {
      errno = EIO;
      return -1;
    }
    errno = ENOTTY;
    return -1;
  case VIDIOC_ENUM_FMT: {
    auto *f = static_cast<v4l2_fmtdesc *>(arg);
    if (f->index >= g_fake.formats.size()) {
      errno = EINVAL;
      return -1;
    }
    f->pixelformat = g_fake.formats[f->index].first;
    f->flags = g_fake.formats[f->index].second ? V4L2_FMT_FLAG_EMULATED : 0;
    snprintf(reinterpret_cast<char *>(f->description), sizeof(f->description), "fmt%u", f->index);
    return 0;
  }
  case VIDIOC_CROPCAP:
  case VIDIOC_G_CROP:
    errno = EINVAL;
    return -1;
  case VIDIOC_G_FMT:
  case VIDIOC_S_FMT: {
    auto *fmt = static_cast<v4l2_format *>(arg);
    if (static_cast<uint32_t>(request) == static_cast<uint32_t>(VIDIOC_S_FMT))
      g_fake.requested_widths.push_back(fmt->fmt.pix.width);
    fmt->type = V4L2_BUF_TYPE_VIDEO_CAPTURE;
    fmt->fmt.pix.width = g_fake.fmt_width;
    fmt->fmt.pix.height = 48;
    fmt->fmt.pix.pixelformat = V4L2_PIX_FMT_YUYV;
    fmt->fmt.pix.bytesperline = 128;
    fmt->fmt.pix.sizeimage = 128 * 48;
    return 0;
  }
  case VIDIOC_REQBUFS:
    return 0;
  case VIDIOC_QBUF:
    g_fake.queued++;
    return 0;
  case VIDIOC_DQBUF: {
    if (g_fake.queued <= 0) {
      errno = EIO;
      return -1;
    }
    g_fake.queued--;
    auto *b = static_cast<v4l2_buffer *>(arg);
    b->index = 0;
    b->bytesused = g_fake.bytesused;
    return 0;
  }
  case VIDIOC_STREAMON:
  case VIDIOC_STREAMOFF:
  case VIDIOC_S_STD:
    return 0;
  case VIDIOC_QUERYBUF: {
    auto *b = static_cast<v4l2_buffer *>(arg);
    b->length = 128 * 48;
    b->m.offset = 0;
    return 0;
  }
  case VIDIOC_G_CTRL: {
    auto *c = static_cast<v4l2_control *>(arg);
    auto it = g_fake.controls.find(c->id);
    if (it == g_fake.controls.end()) {
      errno = EINVAL;
      return -1;
    }
    c->value = it->second;
    return 0;
  }
  case VIDIOC_S_CTRL: {
    auto *c = static_cast<v4l2_control *>(arg);
    g_fake.ctrl_sets.emplace_back(c->id, c->value);
    g_fake.controls[c->id] = c->value;
    return 0;
  }
  default:
    errno = ENOTTY;
    return -1;
  }
}

namespace {

// libv4l2 would refuse /dev/zero; the fake records the handover instead.
int FakeAttach(int fd) {
  g_fake.attached.push_back(fd);
  return -1;
}

class FakeGuard {
  int (*saved_ioctl)(int, unsigned long, void *) = zm_v4l2_ioctl;
  int (*saved_attach)(int) = zm_v4l2_attach;

 public:
  FakeGuard() {
    g_fake = FakeV4L2();
    g_fake.active = true;
    zm_v4l2_ioctl = FakeIoctl;
    zm_v4l2_attach = FakeAttach;
    LocalCamera::last_camera = nullptr;
  }
  ~FakeGuard() {
    g_fake.active = false;
    zm_v4l2_ioctl = saved_ioctl;
    zm_v4l2_attach = saved_attach;
    LocalCamera::last_camera = nullptr;
  }
};

class TestMonitor : public Monitor {
 public:
  TestMonitor() : Monitor() {}
};

std::unique_ptr<LocalCamera> MakeLocalCamera(const Monitor *monitor, int channel, int width = 64, int height = 48) {
  return std::make_unique<LocalCamera>(
           monitor, "/dev/zero", channel, V4L2_STD_UNKNOWN, false, 1, "v4l2",
           width, height, ZM_COLOUR_RGB24, V4L2_PIX_FMT_YUYV, -1, -1, -1, -1, true, false);
}

}  // namespace

TEST_CASE("LocalCamera: Initialise selects the configured input", "[local_camera]") {
  FakeGuard fake;
  TestMonitor monitor;
  auto camera = MakeLocalCamera(&monitor, 1);

  REQUIRE(camera->Initialise() == 0);
  REQUIRE(g_fake.set_inputs == std::vector<int>{1});
  camera->Close();
  camera.reset();
}

TEST_CASE("LocalCamera: Capture requeues the buffer when it fails after dequeue", "[local_camera]") {
  FakeGuard fake;
  TestMonitor monitor;
  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;
  auto camera = MakeLocalCamera(&monitor, 0);
  auto other = MakeLocalCamera(&monitor, 1);
  REQUIRE(camera->Initialise() == 0);
  REQUIRE(camera->PrimeCapture() == 1);
  const int queued_after_prime = g_fake.queued;
  REQUIRE(queued_after_prime == 1);
  auto packet = std::make_shared<ZMPacket>();

  SECTION("input switch failure") {
    g_fake.fail_input = 1;
    REQUIRE(camera->Capture(packet) == -1);
    REQUIRE(g_fake.queued == queued_after_prime);
  }
  SECTION("image larger than the monitor") {
    g_fake.fmt_width = 128;
    LocalCamera::v4l2_data.fmt.fmt.pix.width = 128;
    REQUIRE(camera->Capture(packet) == -1);
    REQUIRE(g_fake.queued == queued_after_prime);
  }
  camera->Close();
  other.reset();
  camera.reset();
  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;
}

TEST_CASE("LocalCamera: a JPEG frame that does not decode is dropped", "[local_camera]") {
  FakeGuard fake;
  TestMonitor monitor;
  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;
  auto camera = std::make_unique<LocalCamera>(
                  &monitor, "/dev/zero", 0, V4L2_STD_UNKNOWN, false, 1, "v4l2",
                  64, 48, ZM_COLOUR_RGB24, V4L2_PIX_FMT_MJPEG, -1, -1, -1, -1, true, false);
  REQUIRE(camera->conversion_type == 3);
  REQUIRE(camera->Initialise() == 0);
  REQUIRE(camera->PrimeCapture() == 1);
  const int queued_after_prime = g_fake.queued;

  // The fake driver's buffer is all zero bytes, which is not a JPEG.
  auto bad = std::make_shared<ZMPacket>();
  REQUIRE(camera->Capture(bad) == 0);
  REQUIRE(g_fake.queued == queued_after_prime);

  // The next frame is a good JPEG, so the camera is still usable.
  Image source(64, 48, ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
  source.Fill(0x00406080);
  std::vector<JOCTET> jpeg(1 << 16);
  size_t jpeg_size = 0;
  REQUIRE(source.EncodeJpeg(jpeg.data(), jpeg.size(), &jpeg_size, 75));
  REQUIRE(jpeg_size > 0);
  REQUIRE(jpeg_size <= 128 * 48);
  memcpy(LocalCamera::v4l2_data.buffers[0].start, jpeg.data(), jpeg_size);
  g_fake.bytesused = jpeg_size;

  auto good = std::make_shared<ZMPacket>();
  REQUIRE(camera->Capture(good) == 1);
  REQUIRE(good->image->Width() == 64);
  REQUIRE(good->image->Height() == 48);

  camera->Close();
  camera.reset();
  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;
}

TEST_CASE("LocalCamera: a second camera on the same channel converts the shared capture", "[local_camera]") {
  FakeGuard fake;
  TestMonitor monitor;
  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;
  auto camera = MakeLocalCamera(&monitor, 0);
  auto shared = MakeLocalCamera(&monitor, 0);
  REQUIRE(camera->channel_prime);
  REQUIRE_FALSE(shared->channel_prime);
  REQUIRE(camera->conversion_type == 1);
  REQUIRE(camera->Initialise() == 0);
  REQUIRE(camera->PrimeCapture() == 1);

  auto packet = std::make_shared<ZMPacket>();
  auto shared_packet = std::make_shared<ZMPacket>();
  REQUIRE(camera->Capture(packet) == 1);
  REQUIRE(shared->Capture(shared_packet) == 1);
  REQUIRE(shared_packet->image != nullptr);

  camera->Close();
  shared.reset();
  camera.reset();
  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;
}

TEST_CASE("LocalCamera: a destroyed camera is not kept as last_camera", "[local_camera]") {
  // The next camera's constructor reads last_camera, so it must not dangle.
  FakeGuard fake;
  TestMonitor monitor;
  auto camera = MakeLocalCamera(&monitor, 1);
  REQUIRE(LocalCamera::last_camera == camera.get());
  camera.reset();
  REQUIRE(LocalCamera::last_camera == nullptr);
}

TEST_CASE("LocalCamera: control values below -1 are applied", "[local_camera]") {
  FakeGuard fake;
  TestMonitor monitor;
  auto camera = MakeLocalCamera(&monitor, 0);
  LocalCamera::vid_fd = open("/dev/zero", O_RDONLY);
  REQUIRE(LocalCamera::vid_fd >= 0);
  g_fake.controls[V4L2_CID_BRIGHTNESS] = 5;
  g_fake.controls[V4L2_CID_HUE] = 0;

  SECTION("negative brightness is written to the device") {
    REQUIRE(camera->Brightness(-10) == -10);
    REQUIRE(g_fake.ctrl_sets.size() == 1);
    REQUIRE(g_fake.controls[V4L2_CID_BRIGHTNESS] == -10);
  }
  SECTION("negative hue is written to the device") {
    REQUIRE(camera->Hue(-64) == -64);
    REQUIRE(g_fake.controls[V4L2_CID_HUE] == -64);
  }
  SECTION("default argument only reads") {
    REQUIRE(camera->Brightness() == 5);
    REQUIRE(g_fake.ctrl_sets.empty());
  }
  SECTION("zero is written") {
    REQUIRE(camera->Brightness(0) == 0);
    REQUIRE(g_fake.ctrl_sets.size() == 1);
  }

  close(LocalCamera::vid_fd);
  LocalCamera::vid_fd = -1;
  camera.reset();
}

TEST_CASE("LocalCamera::GetCurrentSettings verbose output keeps earlier sections", "[local_camera]") {
  FakeGuard fake;
  static char out[0x10000];
  REQUIRE(LocalCamera::GetCurrentSettings("/dev/zero", out, 2, true));
  std::string text(out);
  REQUIRE(text.find("Video Device: /dev/zero") == 0);
  REQUIRE(text.find("General Capabilities") != std::string::npos);
  REQUIRE(text.find("Input 0") != std::string::npos);
  REQUIRE(text.find("Input 1") != std::string::npos);
}

TEST_CASE("LocalCamera::GetCurrentSettings lists formats separated by slash", "[local_camera]") {
  FakeGuard fake;
  static char out[0x10000];
  REQUIRE(LocalCamera::GetCurrentSettings("/dev/zero", out, 2, false));
  std::string text(out);
  REQUIRE(text.find("F:0x56595559/0x47504a4d|") != std::string::npos);
}

TEST_CASE("LocalCamera::GetCurrentSettings closes the device when a query fails", "[local_camera]") {
  FakeGuard fake;
  g_fake.fail_enum_std = true;
  static char out[0x10000];

  REQUIRE_FALSE(LocalCamera::GetCurrentSettings("/dev/zero", out, 2, true));

  // The device was opened and is closed again, and the static does not keep its number
  const int fd = g_fake.last_fd;
  REQUIRE(fd >= 0);
  errno = 0;
  REQUIRE(fcntl(fd, F_GETFD) == -1);
  REQUIRE(errno == EBADF);
  REQUIRE(LocalCamera::vid_fd == -1);
}

TEST_CASE("LocalCamera: an opened device is handed to libv4l2 when built with it", "[local_camera]") {
  FakeGuard fake;
  static char out[0x10000];
  REQUIRE(LocalCamera::GetCurrentSettings("/dev/zero", out, 2, false));
#if HAVE_LIBV4L2
  REQUIRE(g_fake.attached.size() == 1);
  REQUIRE(g_fake.attached[0] == g_fake.last_fd);
#else
  REQUIRE(g_fake.attached.empty());
#endif
}

TEST_CASE("LocalCamera::AutoSelectFormat prefers the camera's own formats to libv4l2's conversions",
          "[local_camera]") {
  FakeGuard fake;
  TestMonitor monitor;
  auto camera = MakeLocalCamera(&monitor, 0);

  SECTION("a converted BGR24 does not win over the MJPEG the camera sends") {
    g_fake.formats = {{V4L2_PIX_FMT_YUYV, false}, {V4L2_PIX_FMT_MJPEG, false},
                      {V4L2_PIX_FMT_BGR24, true}, {V4L2_PIX_FMT_RGB24, true}};
    REQUIRE(camera->AutoSelectFormat(ZM_COLOUR_RGB24) == V4L2_PIX_FMT_MJPEG);
  }
  SECTION("a camera that sends BGR24 itself still gets it first") {
    g_fake.formats = {{V4L2_PIX_FMT_MJPEG, false}, {V4L2_PIX_FMT_BGR24, false}};
    REQUIRE(camera->AutoSelectFormat(ZM_COLOUR_RGB24) == V4L2_PIX_FMT_BGR24);
  }
  SECTION("a camera with no usable format of its own gets a converted one") {
    // A gspca webcam's compressed bayer, which only libv4l2 can decode.
    g_fake.formats = {{V4L2_PIX_FMT_SN9C10X, false}, {V4L2_PIX_FMT_BGR24, true}, {V4L2_PIX_FMT_YUV420, true}};
    REQUIRE(camera->AutoSelectFormat(ZM_COLOUR_RGB24) == V4L2_PIX_FMT_BGR24);
  }
  SECTION("nothing usable at all") {
    g_fake.formats = {{V4L2_PIX_FMT_SN9C10X, false}};
    REQUIRE(camera->AutoSelectFormat(ZM_COLOUR_RGB24) == 0);
  }
}

TEST_CASE("getFfPixFormatFromV4lPalette maps palettes to matching pixel layouts", "[local_camera]") {
  REQUIRE(getFfPixFormatFromV4lPalette(2, V4L2_PIX_FMT_YUYV) == AV_PIX_FMT_YUYV422);
  REQUIRE(getFfPixFormatFromV4lPalette(2, V4L2_PIX_FMT_RGB24) == AV_PIX_FMT_RGB24);
  REQUIRE(getFfPixFormatFromV4lPalette(2, V4L2_PIX_FMT_BGR24) == AV_PIX_FMT_BGR24);
  REQUIRE(getFfPixFormatFromV4lPalette(2, V4L2_PIX_FMT_YUV420) == AV_PIX_FMT_YUV420P);
#ifdef V4L2_PIX_FMT_YUV444
  // V4L2 YUV444 is a packed 16 bit format, planar 24 bit YUV444P would read past the buffer
  REQUIRE(getFfPixFormatFromV4lPalette(2, V4L2_PIX_FMT_YUV444) == AV_PIX_FMT_NONE);
#endif
}

// A monitor with no size (Width/Height 0) keeps the size the device is already set to.
TEST_CASE("LocalCamera: a camera with no size takes the device's", "[local_camera]") {
  FakeGuard fake;
  TestMonitor monitor;
  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;
  auto camera = MakeLocalCamera(&monitor, 0, 0, 0);
  auto shared = MakeLocalCamera(&monitor, 0, 0, 0);
  REQUIRE(camera->SourceSize() == Vector2());
  REQUIRE(camera->conversion_type == 1);

  REQUIRE(camera->PrimeCapture() == 1);
  // The driver is not asked for 0x0
  for (unsigned width : g_fake.requested_widths) CHECK(width == 64);
  CHECK(camera->SourceSize() == Vector2(64, 48));
  CHECK(camera->ImageSize() == 64 * 48 * 3);

  auto packet = std::make_shared<ZMPacket>();
  REQUIRE(camera->Capture(packet) == 1);
  REQUIRE(packet->image != nullptr);
  CHECK(packet->image->Width() == 64);
  CHECK(packet->image->Height() == 48);

  // Another channel camera on the device does not set it up, and takes its size too
  REQUIRE(shared->PrimeCapture() == 1);
  CHECK(shared->SourceSize() == Vector2(64, 48));

  camera->Close();
  shared.reset();
  camera.reset();
  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;
}

// A monitor that detects its size starts from the last one seen. When the device
// can't do that size any more, the camera reports the one the driver gave, so the
// monitor takes it rather than reconnecting at the old size for ever.
TEST_CASE("LocalCamera: a camera reports the size the driver set, not the one it asked for", "[local_camera]") {
  FakeGuard fake;
  TestMonitor monitor;
  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;
  g_fake.fmt_width = 128;
  auto camera = MakeLocalCamera(&monitor, 0, 64, 48);

  REQUIRE(camera->PrimeCapture() == 1);
  REQUIRE(!g_fake.requested_widths.empty());
  CHECK(g_fake.requested_widths.front() == 64);
  CHECK(camera->SourceSize() == Vector2(128, 48));

  camera->Close();
  camera.reset();
  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;
}

// When a running monitor's size changes, RebuildResizedCamera() calls SetSize()
// with the new size instead of rebuilding the object (V4L2 channels share static
// state). Without it the camera keeps its old size, and every Capture() overruns
// the buffer and returns -1 until zmc restarts.
TEST_CASE("LocalCamera::SetSize lets a camera follow the driver after a resize", "[local_camera]") {
  FakeGuard fake;
  TestMonitor monitor;
  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;
  g_fake.fmt_width = 128;
  auto camera = MakeLocalCamera(&monitor, 0, 64, 48);

  REQUIRE(camera->PrimeCapture() == 1);
  // Stored at 64 while the driver set 128: the camera still captures at its old
  // size, so a capture overruns the buffer.
  CHECK(camera->Width() == 64);
  CHECK(camera->SourceSize() == Vector2(128, 48));
  auto packet = std::make_shared<ZMPacket>();
  CHECK(camera->Capture(packet) == -1);

  // The monitor took the driver's size from SourceSize() and hands it back here.
  camera->SetSize(128, 48);
  CHECK(camera->Width() == 128);
  CHECK(camera->Height() == 48);
  CHECK(camera->ImageSize() == 128 * 48 * 3);

  auto packet2 = std::make_shared<ZMPacket>();
  REQUIRE(camera->Capture(packet2) == 1);
  REQUIRE(packet2->image != nullptr);
  CHECK(packet2->image->Width() == 128);
  CHECK(packet2->image->Height() == 48);

  // An invalid size is ignored, keeping the current one.
  camera->SetSize(0, 0);
  CHECK(camera->Width() == 128);
  CHECK(camera->Height() == 48);

  camera->Close();
  camera.reset();
  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;
}

// A Local monitor on the fake device, sized the way zmc sizes it. The database
// and the free space check are replaced.
class LocalSizeMonitor : public Monitor {
 public:
  explicit LocalSizeMonitor(const Vector2 &stored) : Monitor() {
    if (!config.font_file_location) config.font_file_location = "";
    if (!config.event_close_mode) config.event_close_mode = "idle";
    type = LOCAL;
    purpose = CAPTURE;
    device = "/dev/zero";
    channel = 0;
    format = V4L2_STD_UNKNOWN;
    v4l_multi_buffer = false;
    v4l_captures_per_frame = 1;
    method = "v4l2";
    palette = V4L2_PIX_FMT_YUYV;
    brightness = contrast = hue = colour = -1;
    colours = ZM_COLOUR_RGB24;
    deinterlacing = 0;
    record_audio = false;
    image_buffer_count = 3;
    auto_resolution = true;
    camera_width = width = stored.x_;
    camera_height = height = stored.y_;
    LoadCamera();
  }

  Vector2 Stored() const { return {camera_width, camera_height}; }
  using Monitor::SourceSizeChanged;

 protected:
  void StoreLastSize(const Vector2 &) override {}
  uint64_t ShmBytesAvailable() const override { return UINT64_MAX; }
};

// The same as above, through the monitor as zmc drives it: prime, find the
// driver's size, close, ResolveCameraSize(), prime again and capture. Without
// the resize in RebuildResizedCamera() the camera object keeps the stored size.
TEST_CASE("A Local monitor follows the driver's size without a restart", "[local_camera]") {
  FakeGuard fake;
  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;

  SECTION("when the driver gives a larger size") {
    g_fake.fmt_width = 128;
    LocalSizeMonitor monitor({64, 48});
    std::shared_ptr<Camera> camera = monitor.getCamera();

    REQUIRE(camera->PrimeCapture() == 1);
    CHECK(monitor.SourceSizeChanged());
    camera->Close();
    REQUIRE(monitor.ResolveCameraSize());

    CHECK(monitor.Stored() == Vector2(128, 48));
    CHECK(monitor.getCamera() == camera);  // resized in place, not rebuilt
    CHECK(camera->Width() == 128);
    CHECK(camera->Height() == 48);

    REQUIRE(camera->PrimeCapture() == 1);
    CHECK_FALSE(monitor.SourceSizeChanged());
    CHECK(camera->getVideoStream()->codecpar->width == 128);
    CHECK(camera->getVideoStream()->codecpar->height == 48);
    auto packet = std::make_shared<ZMPacket>();
    REQUIRE(camera->Capture(packet) == 1);
    REQUIRE(packet->image != nullptr);
    CHECK(packet->image->Width() == 128);
    camera->Close();
  }

  SECTION("when the driver gives a smaller size") {
    g_fake.fmt_width = 64;
    LocalSizeMonitor monitor({128, 48});
    std::shared_ptr<Camera> camera = monitor.getCamera();

    REQUIRE(camera->PrimeCapture() == 1);
    CHECK(monitor.SourceSizeChanged());
    camera->Close();
    REQUIRE(monitor.ResolveCameraSize());

    CHECK(monitor.Stored() == Vector2(64, 48));
    CHECK(camera->Width() == 64);

    REQUIRE(camera->PrimeCapture() == 1);
    CHECK_FALSE(monitor.SourceSizeChanged());
    CHECK(camera->getVideoStream()->codecpar->width == 64);
    auto packet = std::make_shared<ZMPacket>();
    REQUIRE(camera->Capture(packet) == 1);
    REQUIRE(packet->image != nullptr);
    CHECK(packet->image->Width() == 64);
    camera->Close();
  }

  LocalCamera::camera_count = 0;
  LocalCamera::channel_count = 0;
}

#endif
