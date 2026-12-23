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

#include "zm_analysis_feed.h"
#include "zm_config.h"
#include "zm_image.h"
#include "zm_packet.h"

#include <filesystem>
#include <set>
#include <thread>

// The decoder for motion detection on the secondary stream. Its wiring into
// the relay is tested with SecondaryStream.
namespace {

void EnsureConfig() {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
}

std::string fixture(const std::string &name) {
  return (std::filesystem::path(ZM_SOURCE_DIR) / "tests" / "data" / "mp4" / name).string();
}

template<typename Pred>
bool eventually(Pred pred, std::chrono::milliseconds limit = std::chrono::seconds(5)) {
  auto end = std::chrono::steady_clock::now() + limit;
  while (std::chrono::steady_clock::now() < end) {
    if (pred())
      return true;
    std::this_thread::sleep_for(std::chrono::milliseconds(10));
  }
  return pred();
}

// A file reads far faster than a camera sends, so tests that relay or feed
// a whole file give the decoder room to keep up.
AnalysisFeed::Options roomy() {
  AnalysisFeed::Options options;
  options.queue_limit = 10000;
  options.queue_age = std::chrono::hours(1);
  return options;
}

// And keeps every frame, for tests that ask about the first ones
AnalysisFeed::Options keeps_all() {
  AnalysisFeed::Options options = roomy();
  options.ring_frames = 100000;
  options.ring_age = std::chrono::hours(24);
  return options;
}

AnalysisFeed::Settings vga() {
  AnalysisFeed::Settings settings;
  settings.monitor_width = 640;
  settings.monitor_height = 480;
  return settings;
}

// Demuxes the fixture's video so a test can hand packets to a feed itself.
class Demuxer {
 public:
  Demuxer() {
    REQUIRE(avformat_open_input(&context_, fixture("sidx-moof.mp4").c_str(), nullptr, nullptr) == 0);
    REQUIRE(avformat_find_stream_info(context_, nullptr) >= 0);
    index_ = av_find_best_stream(context_, AVMEDIA_TYPE_VIDEO, -1, -1, nullptr, 0);
    REQUIRE(index_ >= 0);
  }
  ~Demuxer() { avformat_close_input(&context_); }
  const AVStream *Video() const { return context_->streams[index_]; }
  // Next video packet, or false at the end
  bool Next(AVPacket *packet) {
    while (av_read_frame(context_, packet) >= 0) {
      if (packet->stream_index == index_)
        return true;
      av_packet_unref(packet);
    }
    return false;
  }

 private:
  AVFormatContext *context_ = nullptr;
  int index_ = -1;
};

}  // namespace

TEST_CASE("AnalysisFeed decodes the stream into numbered, stamped frames", "[analysis_feed]") {
  EnsureConfig();
  // Packets straight from the file: the relay opens its input unbuffered, so
  // the packets read while probing (this short clip's first keyframe among
  // them) never reach a sink.
  auto feed = std::make_shared<AnalysisFeed>(1, keeps_all());
  feed->Lease(std::chrono::steady_clock::now());
  feed->SetSettings(vga());
  Demuxer demuxer;
  feed->StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);
  av_packet_ptr packet{av_packet_alloc()};
  uint64_t sent = 0;
  while (demuxer.Next(packet.get())) {
    feed->StreamPacket(packet.get(), std::chrono::system_clock::now());
    av_packet_unref(packet.get());
    ++sent;
  }
  // All of it, so that the newest frame below stays the newest
  REQUIRE(eventually([&] { return feed->PacketsDecoded() == sent; }));
  REQUIRE(feed->FramesDecoded() >= 5);
  REQUIRE(feed->Healthy());

  auto frame = feed->Select(std::chrono::system_clock::now(), 0);
  REQUIRE(frame != nullptr);
  REQUIRE(frame->width == 160);
  REQUIRE(frame->height == 120);
  REQUIRE(frame->seq >= 1);
  // Nothing newer than the newest
  REQUIRE(feed->Select(std::chrono::system_clock::now(), frame->seq) == nullptr);
  // Nothing read before the feed started
  REQUIRE(feed->Select(SystemTimePoint(), 0) == nullptr);

  std::unique_ptr<Image> luma = feed->LumaImage(*frame);
  REQUIRE(luma != nullptr);
  REQUIRE(luma->Width() == 160);
  REQUIRE(luma->Height() == 120);
  REQUIRE(luma->Colours() == ZM_COLOUR_GRAY8);

  std::unique_ptr<Image> colour = feed->ColourImage(*frame, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA);
  REQUIRE(colour != nullptr);
  REQUIRE(colour->Width() == 160);
  REQUIRE(colour->Colours() == ZM_COLOUR_RGB32);

  feed->StreamClosed();
  REQUIRE_FALSE(feed->Healthy());   // closed: not usable any more
  feed->Stop();
}

TEST_CASE("AnalysisFeed keeps each frame's read time through the decoder", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed feed(1, keeps_all());
  feed.Lease(std::chrono::steady_clock::now());
  feed.SetSettings(vga());

  Demuxer demuxer;
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);
  // One second apart, far enough that any mix-up shows
  const SystemTimePoint base = std::chrono::system_clock::now() - std::chrono::hours(1);
  std::set<int64_t> stamps;
  av_packet_ptr packet{av_packet_alloc()};
  int sent = 0;
  while (sent < 40 and demuxer.Next(packet.get())) {
    SystemTimePoint read = base + std::chrono::seconds(sent);
    stamps.insert(std::chrono::duration_cast<Microseconds>(read.time_since_epoch()).count());
    feed.StreamPacket(packet.get(), read);
    av_packet_unref(packet.get());
    ++sent;
  }
  REQUIRE(eventually([&] { return feed.FramesDecoded() >= 30; }));

  // Every frame carries the read time of one of the packets, and Select()
  // honours it: nothing read after `latest` comes back.
  std::shared_ptr<const AnalysisFeed::Frame> frame = feed.Select(base + std::chrono::seconds(10), 0);
  REQUIRE(frame != nullptr);
  REQUIRE(frame->ts <= base + std::chrono::seconds(10));
  REQUIRE(stamps.count(std::chrono::duration_cast<Microseconds>(frame->ts.time_since_epoch()).count()));
  REQUIRE(feed.Select(base - std::chrono::seconds(1), 0) == nullptr);
  feed.Stop();
}

TEST_CASE("PacketCameraTimeUs reads the camera time FFmpeg attaches", "[analysis_feed]") {
  av_packet_ptr packet{av_packet_alloc()};
  REQUIRE(PacketCameraTimeUs(packet.get()) == 0);
  REQUIRE(PacketCameraTimeUs(nullptr) == 0);
#if LIBAVCODEC_VERSION_CHECK(58, 66, 100, 66, 100)
  auto *prft = reinterpret_cast<AVProducerReferenceTime *>(
    av_packet_new_side_data(packet.get(), AV_PKT_DATA_PRFT, sizeof(AVProducerReferenceTime)));
  REQUIRE(prft);
  prft->wallclock = 1796000000123456;
  prft->flags = 24;
  REQUIRE(PacketCameraTimeUs(packet.get()) == 1796000000123456);
  // The packet object answers for the AVPacket it holds
  ZMPacket zm_packet;
  REQUIRE(zm_packet.camera_time_us() == 0);
  REQUIRE(av_packet_ref(zm_packet.av_packet(), packet.get()) == 0);
  REQUIRE(zm_packet.camera_time_us() == 1796000000123456);
  prft->wallclock = 0;
  REQUIRE(PacketCameraTimeUs(packet.get()) == 0);
#endif
}

#if LIBAVCODEC_VERSION_CHECK(58, 66, 100, 66, 100)
// Each packet's camera time reaches its frame, and Select() can place frames
// by camera time instead of by when they were read.
TEST_CASE("AnalysisFeed matches frames by camera time when asked", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed::Options options;
  options.queue_limit = 10000;
  options.ring_frames = 1000;
  options.ring_age = std::chrono::hours(1);
  AnalysisFeed feed(1, options);
  feed.Lease(std::chrono::steady_clock::now());
  feed.SetSettings(vga());

  Demuxer demuxer;
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);
  // Read one second apart; the camera's clock is a day behind and says each
  // frame was captured 300 ms before it was read
  const SystemTimePoint base = std::chrono::system_clock::now() - std::chrono::hours(1);
  const int64_t base_us = std::chrono::duration_cast<Microseconds>(base.time_since_epoch()).count();
  const int64_t day_us = int64_t(86400) * 1000000;
  av_packet_ptr packet{av_packet_alloc()};
  int sent = 0;
  while (sent < 40 and demuxer.Next(packet.get())) {
    auto *prft = reinterpret_cast<AVProducerReferenceTime *>(
      av_packet_new_side_data(packet.get(), AV_PKT_DATA_PRFT, sizeof(AVProducerReferenceTime)));
    REQUIRE(prft);
    prft->wallclock = base_us + int64_t(sent) * 1000000 - 300000 - day_us;
    feed.StreamPacket(packet.get(), base + std::chrono::seconds(sent));
    av_packet_unref(packet.get());
    ++sent;
  }
  REQUIRE(eventually([&] { return feed.FramesDecoded() >= 30; }));

  const SystemTimePoint latest = base + std::chrono::seconds(10) + std::chrono::milliseconds(500);
  std::shared_ptr<const AnalysisFeed::Frame> by_arrival = feed.Select(latest, 0);
  REQUIRE(by_arrival);
  REQUIRE(by_arrival->camera_us > 0);
  REQUIRE(by_arrival->camera_us == std::chrono::duration_cast<Microseconds>(
            by_arrival->ts.time_since_epoch()).count() - 300000 - day_us);

  // A main stream whose packets arrive 1.2 s after their camera time: frames
  // count as read 0.9 s later than they were, so an earlier one is chosen
  std::shared_ptr<const AnalysisFeed::Frame> by_camera =
    feed.Select(latest, 0, Microseconds(day_us + 1200000));
  REQUIRE(by_camera);
  REQUIRE(by_camera->camera_us + day_us + 1200000 <= base_us + 10500000);
  REQUIRE(by_camera->ts < by_arrival->ts);
  feed.Stop();
}
#endif

// Analysis that is further behind than the ring is long still gets a frame:
// the oldest one kept, not nothing.
TEST_CASE("AnalysisFeed gives the oldest frame kept when the ones wanted have aged out", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed::Options options;
  options.queue_limit = 10000;
  options.ring_frames = 5;
  options.ring_age = std::chrono::hours(2);
  AnalysisFeed feed(1, options);
  feed.Lease(std::chrono::steady_clock::now());
  feed.SetSettings(vga());

  Demuxer demuxer;
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);
  const SystemTimePoint base = std::chrono::system_clock::now() - std::chrono::hours(1);
  av_packet_ptr packet{av_packet_alloc()};

  // Nothing has left the ring yet: a time before every frame matches nothing
  int sent = 0;
  while (sent < 4 and demuxer.Next(packet.get())) {
    feed.StreamPacket(packet.get(), base + std::chrono::seconds(sent));
    av_packet_unref(packet.get());
    ++sent;
  }
  REQUIRE(eventually([&] { return feed.FramesDecoded() >= 3; }));
  REQUIRE(feed.Select(base - std::chrono::seconds(1), 0) == nullptr);

  while (sent < 25 and demuxer.Next(packet.get())) {
    feed.StreamPacket(packet.get(), base + std::chrono::seconds(sent));
    av_packet_unref(packet.get());
    ++sent;
  }
  REQUIRE(eventually([&] { return feed.FramesDecoded() >= 20; }));
  std::this_thread::sleep_for(std::chrono::milliseconds(200));
  const uint64_t decoded = feed.FramesDecoded();

  // Frames 1 to decoded-5 are gone. Asked for one of those times, the feed
  // gives the oldest of the five it has.
  std::shared_ptr<const AnalysisFeed::Frame> oldest = feed.Select(base + std::chrono::seconds(2), 0);
  REQUIRE(oldest);
  REQUIRE(oldest->seq == decoded - 4);
  // The ones after it are still in the ring, so they wait for their time
  REQUIRE(feed.Select(base + std::chrono::seconds(2), oldest->seq) == nullptr);
  // until the one just scored has left the ring too
  REQUIRE(demuxer.Next(packet.get()));
  feed.StreamPacket(packet.get(), base + std::chrono::seconds(sent));
  av_packet_unref(packet.get());
  REQUIRE(eventually([&] { return feed.FramesDecoded() == decoded + 1; }));
  std::shared_ptr<const AnalysisFeed::Frame> next = feed.Select(base + std::chrono::seconds(2), oldest->seq);
  REQUIRE(next);
  REQUIRE(next->seq == oldest->seq + 1);
  // A caller that is not behind is not affected: it has scored frames newer
  // than any that left the ring
  REQUIRE(feed.Select(base - std::chrono::seconds(1), decoded - 1) == nullptr);
  // And a frame at or before the time asked for is still preferred
  std::shared_ptr<const AnalysisFeed::Frame> newest = feed.Select(base + std::chrono::hours(1), 0);
  REQUIRE(newest);
  REQUIRE(newest->seq == decoded + 1);
  feed.Stop();
}

// LumaImage() reads one byte a pixel, so a 10 bit stream is refused and
// motion detection stays on the main stream.
TEST_CASE("AnalysisFeed refuses a stream that is not 8 bit", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed feed(1, roomy());
  feed.Lease(std::chrono::steady_clock::now());
  feed.SetSettings(vga());
  AVFormatContext *context = nullptr;
  REQUIRE(avformat_open_input(&context, fixture("ten-bit.mp4").c_str(), nullptr, nullptr) == 0);
  REQUIRE(avformat_find_stream_info(context, nullptr) >= 0);
  const AVStream *video = context->streams[0];
  REQUIRE(av_pix_fmt_desc_get(static_cast<AVPixelFormat>(video->codecpar->format))->comp[0].depth == 10);
  feed.StreamOpened(video->codecpar, video->time_base);
  av_packet_ptr packet{av_packet_alloc()};
  int sent = 0;
  while (av_read_frame(context, packet.get()) >= 0) {
    feed.StreamPacket(packet.get(), std::chrono::system_clock::now());
    av_packet_unref(packet.get());
    ++sent;
  }
  avformat_close_input(&context);
  REQUIRE(sent >= 10);
  // Every packet has been through the decoder, and no frame was kept
  REQUIRE(eventually([&] { return feed.PacketsDecoded() == static_cast<uint64_t>(sent); }));
  REQUIRE(feed.FramesDecoded() == 0);
  REQUIRE_FALSE(feed.Healthy());
  REQUIRE(feed.Select(std::chrono::system_clock::now(), 0) == nullptr);
  feed.Stop();
}

TEST_CASE("AnalysisFeed starts decoding at a keyframe", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed feed(1, roomy());
  feed.Lease(std::chrono::steady_clock::now());
  feed.SetSettings(vga());
  Demuxer demuxer;
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);

  av_packet_ptr packet{av_packet_alloc()};
  std::vector<av_packet_ptr> packets;
  while (demuxer.Next(packet.get())) {
    packets.emplace_back(av_packet_clone(packet.get()));
    av_packet_unref(packet.get());
  }
  REQUIRE(packets.size() > 10);
  REQUIRE(packets[0]->flags & AV_PKT_FLAG_KEY);

  // Everything but the opening keyframe: each packet is dropped as it is
  // handed in, so none reaches the decoder
  uint64_t sent = 0;
  for (size_t i = 1; i < packets.size() and !(packets[i]->flags & AV_PKT_FLAG_KEY); ++i) {
    feed.StreamPacket(packets[i].get(), std::chrono::system_clock::now());
    ++sent;
  }
  REQUIRE(sent > 0);
  REQUIRE(feed.PacketsDropped() == sent);
  REQUIRE(feed.PacketsDecoded() == 0);
  REQUIRE(feed.FramesDecoded() == 0);

  for (const av_packet_ptr &p : packets)
    feed.StreamPacket(p.get(), std::chrono::system_clock::now());
  REQUIRE(eventually([&] { return feed.FramesDecoded() > 0; }));
  feed.Stop();
}

TEST_CASE("AnalysisFeed drops a backlog it cannot decode in time", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed::Options options;
  options.queue_limit = 1;
  AnalysisFeed feed(1, options);
  feed.Lease(std::chrono::steady_clock::now());
  feed.SetSettings(vga());
  Demuxer demuxer;
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);

  // The whole clip at once, much faster than it decodes. The fixture has a
  // single keyframe, so once the queue overflows nothing more decodes.
  av_packet_ptr packet{av_packet_alloc()};
  uint64_t sent = 0;
  while (demuxer.Next(packet.get())) {
    feed.StreamPacket(packet.get(), std::chrono::system_clock::now());
    av_packet_unref(packet.get());
    ++sent;
  }
  REQUIRE(sent > 10);
  // Every packet is accounted for: decoded, or dropped with the backlog
  REQUIRE(eventually([&] { return feed.PacketsDecoded() + feed.PacketsDropped() == sent; }));
  REQUIRE(feed.PacketsDropped() > 0);
  REQUIRE(feed.FramesDecoded() <= feed.PacketsDecoded());
  REQUIRE(feed.FramesDecoded() < sent);
  feed.Stop();
}

// After a stall the network hands over what it held all at once. Dropping that
// would leave motion detection blind until the next keyframe.
TEST_CASE("AnalysisFeed decodes a burst instead of dropping it", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed feed(1);
  feed.Lease(std::chrono::steady_clock::now());
  feed.SetSettings(vga());
  Demuxer demuxer;
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);

  av_packet_ptr packet{av_packet_alloc()};
  uint64_t sent = 0;
  while (demuxer.Next(packet.get())) {
    feed.StreamPacket(packet.get(), std::chrono::system_clock::now());
    av_packet_unref(packet.get());
    ++sent;
  }
  REQUIRE(sent >= 25);
  REQUIRE(eventually([&] { return feed.PacketsDecoded() + feed.PacketsDropped() == sent; }));
  REQUIRE(feed.PacketsDropped() == 0);
  feed.Stop();
}

TEST_CASE("AnalysisFeed drops a backlog that has waited too long", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed::Options options = roomy();
  options.queue_age = std::chrono::milliseconds(0);
  AnalysisFeed feed(1, options);
  feed.Lease(std::chrono::steady_clock::now());
  feed.SetSettings(vga());
  Demuxer demuxer;
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);

  // Much faster than it decodes, so packets are found waiting
  av_packet_ptr packet{av_packet_alloc()};
  uint64_t sent = 0;
  while (demuxer.Next(packet.get())) {
    feed.StreamPacket(packet.get(), std::chrono::system_clock::now());
    av_packet_unref(packet.get());
    ++sent;
  }
  REQUIRE(eventually([&] { return feed.PacketsDecoded() + feed.PacketsDropped() == sent; }));
  REQUIRE(feed.PacketsDropped() > 0);
  feed.Stop();
}

TEST_CASE("AnalysisFeed is healthy only while frames keep coming", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed::Options options = roomy();
  options.stale_after = std::chrono::milliseconds(300);
  options.healthy_after = 5;
  AnalysisFeed feed(1, options);
  feed.Lease(std::chrono::steady_clock::now());
  feed.SetSettings(vga());
  Demuxer demuxer;
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);

  av_packet_ptr packet{av_packet_alloc()};
  auto send = [&](int count) {
    for (int i = 0; i < count and demuxer.Next(packet.get()); ++i) {
      feed.StreamPacket(packet.get(), std::chrono::system_clock::now());
      av_packet_unref(packet.get());
      std::this_thread::sleep_for(std::chrono::milliseconds(5));
    }
  };

  send(3);
  REQUIRE(eventually([&] { return feed.FramesDecoded() >= 1; }));
  REQUIRE_FALSE(feed.Healthy());           // fewer than healthy_after frames

  send(10);
  REQUIRE(eventually([&] { return feed.Healthy(); }));

  // Silence: stale after stale_after
  REQUIRE(feed.StoppedWarnings() == 0);
  std::this_thread::sleep_for(std::chrono::milliseconds(400));
  REQUIRE_FALSE(feed.Healthy());
  REQUIRE(feed.StoppedWarnings() == 1);

  // A few frames after the silence are not a stream that is back: it takes
  // healthy_after of them again
  const uint64_t before = feed.FramesDecoded();
  send(2);
  REQUIRE(eventually([&] { return feed.FramesDecoded() >= before + 2; }));
  REQUIRE_FALSE(feed.Healthy());

  // Back, but only after healthy_after more frames
  feed.StreamClosed();
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);
  REQUIRE_FALSE(feed.Healthy());
  feed.Stop();
}

// The "no frames yet" warning is for a secondary stream that never delivered.
// One that was healthy and then stopped has already logged that it stopped.
// On a live stream the wrong warning followed the first loss of the stream,
// once zmc had been running 30 s.
TEST_CASE("AnalysisFeed warns of no frames only when none ever came", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed::Options options = roomy();
  options.stale_after = std::chrono::milliseconds(300);
  options.healthy_after = 5;
  options.never_healthy_warning = std::chrono::milliseconds(200);

  SECTION("never delivered") {
    AnalysisFeed feed(1, options);
    feed.Lease(std::chrono::steady_clock::now());
    std::this_thread::sleep_for(std::chrono::milliseconds(300));
    REQUIRE_FALSE(feed.Healthy());
    REQUIRE(feed.NoFramesWarnings() == 1);
    REQUIRE_FALSE(feed.Healthy());
    REQUIRE(feed.NoFramesWarnings() == 1);  // once
  }

  SECTION("delivered, then stopped") {
    AnalysisFeed feed(1, options);
    feed.SetSettings(vga());
    feed.Lease(std::chrono::steady_clock::now());
    Demuxer demuxer;
    feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);
    av_packet_ptr packet{av_packet_alloc()};
    for (int i = 0; i < 10 and demuxer.Next(packet.get()); ++i) {
      feed.StreamPacket(packet.get(), std::chrono::system_clock::now());
      av_packet_unref(packet.get());
    }
    REQUIRE(eventually([&] { return feed.Healthy(); }));
    feed.StreamClosed();
    feed.Lease(std::chrono::steady_clock::now());
    std::this_thread::sleep_for(std::chrono::milliseconds(300));
    REQUIRE_FALSE(feed.Healthy());  // logs that it stopped
    REQUIRE_FALSE(feed.Healthy());
    REQUIRE(feed.NoFramesWarnings() == 0);
    feed.Stop();
  }
}

TEST_CASE("AnalysisFeed turns frames to the monitor's orientation", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed feed(1, roomy());
  feed.Lease(std::chrono::steady_clock::now());
  AnalysisFeed::Settings settings;
  settings.monitor_width = 480;     // a 640x480 camera turned on its side
  settings.monitor_height = 640;
  settings.orientation = AnalysisFeed::Orientation::Rotate90;
  feed.SetSettings(settings);
  Demuxer demuxer;
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);
  av_packet_ptr packet{av_packet_alloc()};
  for (int i = 0; i < 10 and demuxer.Next(packet.get()); ++i) {
    feed.StreamPacket(packet.get(), std::chrono::system_clock::now());
    av_packet_unref(packet.get());
  }
  REQUIRE(eventually([&] { return feed.FramesDecoded() > 0; }));
  auto frame = feed.Select(std::chrono::system_clock::now(), 0);
  REQUIRE(frame != nullptr);
  REQUIRE(frame->width == 120);
  REQUIRE(frame->height == 160);
  std::unique_ptr<Image> luma = feed.LumaImage(*frame);
  REQUIRE(luma->Width() == 120);
  REQUIRE(luma->Height() == 160);
  feed.Stop();
}

// Sub streams are often 720 or 360 wide, which the decoder pads to a longer
// row. Each pixel must still come from its own place in the frame.
TEST_CASE("AnalysisFeed reads frames whose rows are longer than their width", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed feed(1);
  AnalysisFeed::Frame frame;
  frame.width = 200;
  frame.height = 120;
  frame.frame = av_frame_ptr{av_frame_alloc()};
  AVFrame *f = frame.frame.get();
  f->format = AV_PIX_FMT_YUVJ420P;   // full range, as cameras send: grey is the luma as it is
  f->width = 200;
  f->height = 120;
  REQUIRE(av_frame_get_buffer(f, 64) == 0);
  REQUIRE(f->linesize[0] > 200);
  auto value = [](int x, int y) { return static_cast<uint8_t>((x * 3 + y * 7) & 0xff); };
  for (int y = 0; y < 120; ++y) {
    memset(f->data[0] + y * f->linesize[0], 0xee, f->linesize[0]);   // padding differs from the picture
    for (int x = 0; x < 200; ++x)
      f->data[0][y * f->linesize[0] + x] = value(x, y);
  }
  for (int y = 0; y < 60; ++y) {
    memset(f->data[1] + y * f->linesize[1], 128, f->linesize[1]);
    memset(f->data[2] + y * f->linesize[2], 128, f->linesize[2]);
  }

  SECTION("as luma") {
    std::unique_ptr<Image> image = feed.LumaImage(frame);
    REQUIRE(image);
    REQUIRE(image->Width() == 200);
    REQUIRE(image->Height() == 120);
    for (int y : {0, 1, 59, 119})
      for (int x : {0, 1, 99, 199})
        REQUIRE(*image->Buffer(x, y) == value(x, y));
  }
  SECTION("as luma, turned a quarter") {
    frame.orientation = AnalysisFeed::Orientation::Rotate90;
    frame.width = 120;
    frame.height = 200;
    std::unique_ptr<Image> image = feed.LumaImage(frame);
    REQUIRE(image);
    REQUIRE(image->Width() == 120);
    REQUIRE(image->Height() == 200);
    // Turned clockwise: the source's left column is the top row, read right to left
    REQUIRE(*image->Buffer(119, 0) == value(0, 0));
    REQUIRE(*image->Buffer(0, 0) == value(0, 119));
    REQUIRE(*image->Buffer(119, 199) == value(199, 0));
  }
  SECTION("in grey through the colour path") {
    std::unique_ptr<Image> image = feed.ColourImage(frame, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
    REQUIRE(image);
    REQUIRE(image->Width() == 200);
    for (int y : {0, 59, 119})
      for (int x : {0, 99, 199})
        REQUIRE(*image->Buffer(x, y) == value(x, y));
  }
}

TEST_CASE("AnalysisFeed refuses frames it cannot analyse", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed::Options options = roomy();
  AnalysisFeed::Settings settings = vga();

  SECTION("larger than the monitor") {
    settings.monitor_width = 128;
    settings.monitor_height = 96;
  }
  SECTION("too small") {
    options.min_size = 200;
  }

  AnalysisFeed feed(1, options);
  feed.Lease(std::chrono::steady_clock::now());
  feed.SetSettings(settings);
  Demuxer demuxer;
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);
  av_packet_ptr packet{av_packet_alloc()};
  uint64_t sent = 0;
  for (int i = 0; i < 20 and demuxer.Next(packet.get()); ++i) {
    feed.StreamPacket(packet.get(), std::chrono::system_clock::now());
    av_packet_unref(packet.get());
    ++sent;
  }
  // Every packet has been through the decoder, and no frame was kept
  REQUIRE(eventually([&] { return feed.PacketsDecoded() == sent; }));
  REQUIRE(feed.FramesDecoded() == 0);
  REQUIRE_FALSE(feed.Healthy());
  feed.Stop();
}

// A socket consumer can hold the relay open while nothing analyses the
// stream: Analysis Source set back to Primary on a running monitor, or motion
// detection turned off. The feed then decodes nothing.
TEST_CASE("AnalysisFeed decodes only while analysis holds the lease", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed feed(1, roomy());
  feed.SetSettings(vga());
  Demuxer demuxer;
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);

  av_packet_ptr packet{av_packet_alloc()};
  std::vector<av_packet_ptr> packets;
  while (demuxer.Next(packet.get())) {
    packets.emplace_back(av_packet_clone(packet.get()));
    av_packet_unref(packet.get());
  }
  REQUIRE(packets.size() > 10);

  for (const av_packet_ptr &p : packets)
    feed.StreamPacket(p.get(), std::chrono::system_clock::now());
  REQUIRE(feed.PacketsDropped() == packets.size());
  REQUIRE(feed.PacketsDecoded() == 0);
  REQUIRE(feed.FramesDecoded() == 0);

  feed.Lease(std::chrono::steady_clock::now());
  for (const av_packet_ptr &p : packets)
    feed.StreamPacket(p.get(), std::chrono::system_clock::now());
  REQUIRE(eventually([&] { return feed.PacketsDecoded() == packets.size(); }));
  REQUIRE(feed.FramesDecoded() > 0);
  REQUIRE(feed.PacketsDropped() == packets.size());
  feed.Stop();
}

// Analysis that stops asking (Analysis Source set to Primary and back on a
// reload, or the main stream reconnecting) comes back to frames that went
// stale meanwhile. That is not the stream stopping, so it is not warned of.
TEST_CASE("AnalysisFeed does not report a stopped stream after a gap in the lease", "[analysis_feed]") {
  EnsureConfig();
  AnalysisFeed::Options options = roomy();
  options.lease = std::chrono::milliseconds(100);
  options.stale_after = std::chrono::milliseconds(200);
  AnalysisFeed feed(1, options);
  feed.SetSettings(vga());
  feed.Lease(std::chrono::steady_clock::now());
  Demuxer demuxer;
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);
  av_packet_ptr packet{av_packet_alloc()};
  for (int i = 0; i < 20 and demuxer.Next(packet.get()); ++i) {
    feed.Lease(std::chrono::steady_clock::now());
    feed.StreamPacket(packet.get(), std::chrono::system_clock::now());
    av_packet_unref(packet.get());
  }
  REQUIRE(eventually([&] { return feed.Healthy(); }));

  // Nobody asks for longer than the lease and the stale window. The decode
  // thread may then check the feed before analysis takes the lease again.
  std::this_thread::sleep_for(std::chrono::milliseconds(400));
  REQUIRE_FALSE(feed.Healthy());
  REQUIRE(feed.StoppedWarnings() == 0);
  feed.Lease(std::chrono::steady_clock::now());
  REQUIRE_FALSE(feed.Healthy());
  REQUIRE(feed.StoppedWarnings() == 0);
  feed.Stop();
}

TEST_CASE("AnalysisFeed's lease lapses", "[analysis_feed]") {
  AnalysisFeed::Options options;
  options.lease = std::chrono::seconds(10);
  AnalysisFeed feed(1, options);
  auto now = std::chrono::steady_clock::now();
  REQUIRE_FALSE(feed.Wanted(now));
  feed.Lease(now);
  REQUIRE(feed.Wanted(now + std::chrono::seconds(9)));
  REQUIRE_FALSE(feed.Wanted(now + std::chrono::seconds(11)));
}

TEST_CASE("AnalysisFeed ignores the relay once stopped", "[analysis_feed]") {
  AnalysisFeed feed(1);
  feed.Stop();
  Demuxer demuxer;
  feed.StreamOpened(demuxer.Video()->codecpar, demuxer.Video()->time_base);
  av_packet_ptr packet{av_packet_alloc()};
  REQUIRE(demuxer.Next(packet.get()));
  feed.StreamPacket(packet.get(), std::chrono::system_clock::now());
  feed.StreamClosed();
  REQUIRE(feed.FramesDecoded() == 0);
}
