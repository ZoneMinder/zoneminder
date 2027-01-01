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
#include "zm_monitor.h"
#include "zm_packet.h"

#include <filesystem>
#include <thread>
#include <unistd.h>

// Motion detection on the secondary stream while the main stream records
// (Analysis Source = Secondary): when the feed is used, which decoding the
// main stream gets, and how a main packet is scored from the feed's frames.
namespace {

void EnsureConfig() {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
}

using FeedState = Monitor::FeedState;

// A monitor with local shared data and zones from specs, scoring from a feed
// the test fills itself.
class FeedMonitor : public Monitor {
 public:
  FeedMonitor(unsigned int w, unsigned int h, std::vector<Zone::Spec> initial_zone_specs) : Monitor() {
    width = w;
    height = h;
    camera_width = w;
    camera_height = h;
    colours = ZM_COLOUR_GRAY8;
    analysis_image = ANALYSISIMAGE_YCHANNEL;
    shared_data = &data_;
    data_.analysing = ANALYSING_ALWAYS;
    analysis_source = ANALYSIS_SECONDARY;
    zone_specs = std::move(initial_zone_specs);
    zone_specs_version = 1;
    zone_scores = scores_;
    savejpegs = 0;
  }
  ~FeedMonitor() {
    if (analysis_feed) analysis_feed->Stop();
    shared_data = nullptr;
    zone_scores = nullptr;
  }

  using Monitor::AnalyseFeedFrame;
  using Monitor::GetFeedState;
  void SetFeed(std::shared_ptr<AnalysisFeed> feed) { analysis_feed = std::move(feed); }
  void UseColour() { analysis_image = ANALYSISIMAGE_FULLCOLOUR; }
  const std::vector<Zone> &FeedZones() const { return feed_analysis.zones; }
  Zone::Dimensions FeedSize() const { return feed_analysis.size; }
  void SetAnalysing(AnalysingOption option) { data_.analysing = option; }
  void SetAnalysisSource(AnalysisSourceOption source) { analysis_source = source; }
  void SetFpsLimit(double fps) { analysis_fps_limit = fps; }
  void SetSaveJpegs(int value) { savejpegs = value; }
#ifdef ZM_VULKAN
  void UseVulkan() { motion_backend = MOTION_BACKEND_VULKAN; }
  bool OnVulkan() const { return vk_stream && vk_stream->hasReference(); }
#endif

 private:
  SharedData data_ = {};
  int scores_[8] = {};
};

std::string fixture(const std::string &name) {
  return (std::filesystem::path(ZM_SOURCE_DIR) / "tests" / "data" / "mp4" / name).string();
}

Zone::Spec FullFrame(Zone::ZoneType type, unsigned int id) {
  Zone::Spec spec;
  spec.id = id;
  spec.name = type == Zone::PRIVACY ? "private" : "all";
  spec.type = type;
  spec.coords = "0.00,0.00 100.00,0.00 100.00,100.00 0.00,100.00";
  spec.check_method = Zone::ALARMED_PIXELS;
  spec.min_pixel_threshold = 1;
  spec.min_alarm_pixels = 0.01;   // percent: any change alarms
  return spec;
}

// The fixture clip's video, handed to a feed with read times 40 ms apart
// starting at `base`. Returns the number of packets.
int FillFeed(AnalysisFeed &feed, SystemTimePoint base) {
  AVFormatContext *context = nullptr;
  REQUIRE(avformat_open_input(&context, fixture("sidx-moof.mp4").c_str(), nullptr, nullptr) == 0);
  REQUIRE(avformat_find_stream_info(context, nullptr) >= 0);
  int index = av_find_best_stream(context, AVMEDIA_TYPE_VIDEO, -1, -1, nullptr, 0);
  REQUIRE(index >= 0);
  const uint64_t before = feed.FramesDecoded();
  feed.Lease(std::chrono::steady_clock::now());
  feed.StreamOpened(context->streams[index]->codecpar, context->streams[index]->time_base);
  av_packet_ptr packet{av_packet_alloc()};
  int sent = 0;
  while (av_read_frame(context, packet.get()) >= 0) {
    if (packet->stream_index == index) {
      feed.StreamPacket(packet.get(), base + std::chrono::milliseconds(40 * sent));
      ++sent;
    }
    av_packet_unref(packet.get());
  }
  avformat_close_input(&context);
  for (int i = 0; i < 500 and feed.FramesDecoded() - before + 3 < static_cast<uint64_t>(sent); ++i)
    std::this_thread::sleep_for(std::chrono::milliseconds(10));
  return sent;
}

// Zones hold their monitor, so a monitor with zones is only freed once
// disconnect() drops them, as zmc does on the way out.
struct Disconnect {
  std::shared_ptr<Monitor> monitor;
  ~Disconnect() { monitor->disconnect(); }
};

std::shared_ptr<AnalysisFeed> MakeFeed() {
  AnalysisFeed::Options options;
  options.queue_limit = 10000;
  options.ring_frames = 1000;
  options.ring_age = std::chrono::hours(1);
  auto feed = std::make_shared<AnalysisFeed>(1, options);
  AnalysisFeed::Settings settings;
  settings.monitor_width = 640;
  settings.monitor_height = 480;
  feed->SetSettings(settings);
  return feed;
}

std::shared_ptr<ZMPacket> PacketAt(SystemTimePoint ts) {
  auto packet = std::make_shared<ZMPacket>();
  packet->timestamp = ts;
  packet->codec_type = AVMEDIA_TYPE_VIDEO;
  return packet;
}

// Scores one main packet per feed frame, as Analyse() would; returns the
// highest score seen.
int ScoreClip(FeedMonitor &monitor, SystemTimePoint base, int frames) {
  int best = -1;
  for (int i = 0; i < frames; ++i) {
    auto packet = PacketAt(base + std::chrono::milliseconds(40 * i));
    Event::StringSet zones;
    best = std::max(best, monitor.AnalyseFeedFrame(packet, zones));
  }
  return best;
}

}  // namespace

TEST_CASE("Monitor::DecoderOutputWanted says when frames in the decoder are worth receiving", "[Monitor]") {
  using M = Monitor;
  const M::DecodeDemand idle;
  M::DecodeDemand viewers, no_image, next;
  viewers.viewers = true;
  no_image.no_image_yet = true;
  next.next_packet = true;

  for (const auto &demand : {idle, viewers, no_image, next}) {
    REQUIRE(M::DecoderOutputWanted(M::DECODING_ALWAYS, demand));
    REQUIRE(M::DecoderOutputWanted(M::DECODING_KEYFRAMES, demand));
    REQUIRE_FALSE(M::DecoderOutputWanted(M::DECODING_NONE, demand));
  }
  REQUIRE_FALSE(M::DecoderOutputWanted(M::DECODING_ONDEMAND, idle));
  REQUIRE(M::DecoderOutputWanted(M::DECODING_ONDEMAND, viewers));
  REQUIRE(M::DecoderOutputWanted(M::DECODING_ONDEMAND, no_image));
  REQUIRE_FALSE(M::DecoderOutputWanted(M::DECODING_ONDEMAND, next));

  REQUIRE_FALSE(M::DecoderOutputWanted(M::DECODING_KEYFRAMESONDEMAND, idle));
  REQUIRE(M::DecoderOutputWanted(M::DECODING_KEYFRAMESONDEMAND, viewers));
  REQUIRE_FALSE(M::DecoderOutputWanted(M::DECODING_KEYFRAMESONDEMAND, no_image));
  REQUIRE(M::DecoderOutputWanted(M::DECODING_KEYFRAMESONDEMAND, next));
}

TEST_CASE("Monitor::PacketDecodeWanted says which packets go to the decoder", "[Monitor]") {
  using M = Monitor;
  const M::DecodeDemand idle;
  M::DecodeDemand viewers, no_image, next;
  viewers.viewers = true;
  no_image.no_image_yet = true;
  next.next_packet = true;

  for (bool keyframe : {false, true}) {
    for (const auto &demand : {idle, viewers, no_image, next}) {
      REQUIRE(M::PacketDecodeWanted(M::DECODING_ALWAYS, keyframe, demand));
      REQUIRE_FALSE(M::PacketDecodeWanted(M::DECODING_NONE, keyframe, demand));
    }
    // On demand ignores keyframes: only a viewer or an empty buffer counts
    REQUIRE_FALSE(M::PacketDecodeWanted(M::DECODING_ONDEMAND, keyframe, idle));
    REQUIRE(M::PacketDecodeWanted(M::DECODING_ONDEMAND, keyframe, viewers));
    REQUIRE(M::PacketDecodeWanted(M::DECODING_ONDEMAND, keyframe, no_image));
    REQUIRE_FALSE(M::PacketDecodeWanted(M::DECODING_ONDEMAND, keyframe, next));
  }

  // Keyframes: a keyframe, or the packet the decoder asked for after one
  REQUIRE(M::PacketDecodeWanted(M::DECODING_KEYFRAMES, true, idle));
  REQUIRE_FALSE(M::PacketDecodeWanted(M::DECODING_KEYFRAMES, false, idle));
  REQUIRE_FALSE(M::PacketDecodeWanted(M::DECODING_KEYFRAMES, false, viewers));
  REQUIRE_FALSE(M::PacketDecodeWanted(M::DECODING_KEYFRAMES, false, no_image));
  REQUIRE(M::PacketDecodeWanted(M::DECODING_KEYFRAMES, false, next));

  // Keyframes on demand: the same, and everything while someone watches
  REQUIRE(M::PacketDecodeWanted(M::DECODING_KEYFRAMESONDEMAND, true, idle));
  REQUIRE_FALSE(M::PacketDecodeWanted(M::DECODING_KEYFRAMESONDEMAND, false, idle));
  REQUIRE(M::PacketDecodeWanted(M::DECODING_KEYFRAMESONDEMAND, false, viewers));
  REQUIRE_FALSE(M::PacketDecodeWanted(M::DECODING_KEYFRAMESONDEMAND, false, no_image));
  REQUIRE(M::PacketDecodeWanted(M::DECODING_KEYFRAMESONDEMAND, false, next));
}

TEST_CASE("Monitor::EffectiveDecoding follows the analysis feed", "[Monitor][AnalysisFeed]") {
  using M = Monitor;
  // No feed configured: whatever the monitor is set to
  for (auto mode : {M::DECODING_NONE, M::DECODING_ONDEMAND, M::DECODING_KEYFRAMES,
                    M::DECODING_KEYFRAMESONDEMAND, M::DECODING_ALWAYS})
    REQUIRE(M::EffectiveDecoding(mode, FeedState::None) == mode);

  // Healthy: on demand also decodes keyframes, the rest as set
  REQUIRE(M::EffectiveDecoding(M::DECODING_ONDEMAND, FeedState::Healthy) == M::DECODING_KEYFRAMESONDEMAND);
  REQUIRE(M::EffectiveDecoding(M::DECODING_KEYFRAMESONDEMAND, FeedState::Healthy) == M::DECODING_KEYFRAMESONDEMAND);
  REQUIRE(M::EffectiveDecoding(M::DECODING_ALWAYS, FeedState::Healthy) == M::DECODING_ALWAYS);
  REQUIRE(M::EffectiveDecoding(M::DECODING_KEYFRAMES, FeedState::Healthy) == M::DECODING_KEYFRAMES);
  REQUIRE(M::EffectiveDecoding(M::DECODING_NONE, FeedState::Healthy) == M::DECODING_NONE);

  // Configured but not delivering: decode the main stream so motion carries on
  REQUIRE(M::EffectiveDecoding(M::DECODING_ONDEMAND, FeedState::Unhealthy) == M::DECODING_ALWAYS);
  REQUIRE(M::EffectiveDecoding(M::DECODING_KEYFRAMESONDEMAND, FeedState::Unhealthy) == M::DECODING_ALWAYS);
  REQUIRE(M::EffectiveDecoding(M::DECODING_KEYFRAMES, FeedState::Unhealthy) == M::DECODING_KEYFRAMES);
  REQUIRE(M::EffectiveDecoding(M::DECODING_NONE, FeedState::Unhealthy) == M::DECODING_NONE);

  // Signal checks keep running at keyframes with a healthy feed
  REQUIRE(M::DecoderChecksSignal(M::EffectiveDecoding(M::DECODING_ONDEMAND, FeedState::Healthy), 4, false));
}

TEST_CASE("Monitor::GetFeedState", "[Monitor][AnalysisFeed]") {
  EnsureConfig();
  auto monitor = std::make_shared<FeedMonitor>(640, 480, std::vector<Zone::Spec>{});
  // No feed, as with Analysis Source = Primary: the main stream as set
  REQUIRE(monitor->GetFeedState() == FeedState::None);
  for (auto mode : {Monitor::DECODING_ONDEMAND, Monitor::DECODING_KEYFRAMESONDEMAND})
    REQUIRE(Monitor::EffectiveDecoding(mode, monitor->GetFeedState()) == mode);

  auto feed = std::make_shared<AnalysisFeed>(1);
  monitor->SetFeed(feed);
  REQUIRE(monitor->GetFeedState() == FeedState::Unhealthy);   // no frames yet
  monitor->SetAnalysing(Monitor::ANALYSING_NONE);
  REQUIRE(monitor->GetFeedState() == FeedState::None);   // analysis off
  monitor->SetAnalysing(Monitor::ANALYSING_ALWAYS);
  // A reload that sets Analysis Source back to Primary stops using the feed
  monitor->SetAnalysisSource(Monitor::ANALYSIS_PRIMARY);
  REQUIRE(monitor->GetFeedState() == FeedState::None);
}

TEST_CASE("Only Analysis Source = Secondary with a relayed SecondPath uses the secondary stream",
          "[Monitor][AnalysisFeed]") {
  using M = Monitor;
  const std::string path = "rtsp://camera/sub";
  REQUIRE(M::AnalysesSecondaryStream(M::FFMPEG, M::ANALYSIS_SECONDARY, path));
  // Primary, the default, never does
  REQUIRE_FALSE(M::AnalysesSecondaryStream(M::FFMPEG, M::ANALYSIS_PRIMARY, path));
  REQUIRE_FALSE(M::AnalysesSecondaryStream(M::FFMPEG, M::ANALYSIS_PRIMARY, ""));
  // Nothing to analyse, or no relay for this kind of camera
  REQUIRE_FALSE(M::AnalysesSecondaryStream(M::FFMPEG, M::ANALYSIS_SECONDARY, ""));
  REQUIRE_FALSE(M::AnalysesSecondaryStream(M::LOCAL, M::ANALYSIS_SECONDARY, path));
  REQUIRE_FALSE(M::AnalysesSecondaryStream(M::REMOTE, M::ANALYSIS_SECONDARY, path));
}

namespace {

// zmc's view of a monitor with a SecondPath, for StartSecondaryStream.
class CaptureMonitor : public Monitor {
 public:
  CaptureMonitor(AnalysisSourceOption source) : Monitor() {
    id = 987001;
    width = camera_width = 640;
    height = camera_height = 480;
    purpose = CAPTURE;
    type = FFMPEG;
    second_path = "rtsp://127.0.0.1:1/sub";
    analysis_source = source;
  }
  using Monitor::StartSecondaryStream;
  bool HasFeed() const { return analysis_feed != nullptr; }
  bool HasRelay() const { return secondary_stream != nullptr; }
  bool RelayFeedsAnalysis() const { return secondary_stream and secondary_stream->HasSink(); }
  const StreamSocket *Socket() const { return secondary_stream_socket.get(); }
  bool WarnedOfSource() const { return analysis_source_warned; }
  // What saving the monitor in the web UI and reloading zmc changes
  void SetAnalysisSource(AnalysisSourceOption source) { analysis_source = source; }
  void SetSecondPath(const std::string &path) { second_path = path; }
  void SetType(CameraType camera_type) { type = camera_type; }
};

}  // namespace

TEST_CASE("StartSecondaryStream feeds analysis only for Analysis Source = Secondary",
          "[Monitor][AnalysisFeed]") {
  EnsureConfig();
  char dir[] = "/tmp/zm_monitor_feed_XXXXXX";
  REQUIRE(mkdtemp(dir) != nullptr);
  const std::string saved_socks = staticConfig.PATH_SOCKS;
  staticConfig.PATH_SOCKS = dir;

  {
    CaptureMonitor primary(Monitor::ANALYSIS_PRIMARY);
    primary.StartSecondaryStream();
    REQUIRE(primary.HasRelay());
    REQUIRE_FALSE(primary.HasFeed());
  }
  {
    CaptureMonitor secondary(Monitor::ANALYSIS_SECONDARY);
    secondary.StartSecondaryStream();
    REQUIRE(secondary.HasRelay());
    REQUIRE(secondary.HasFeed());
  }

  staticConfig.PATH_SOCKS = saved_socks;
  std::filesystem::remove_all(dir);
}

// Saving a monitor reloads zmc, it does not restart it. zmc calls
// StartSecondaryStream again after each reload.
TEST_CASE("A reload that sets Analysis Source to Secondary gives the running relay a feed",
          "[Monitor][AnalysisFeed]") {
  EnsureConfig();
  char dir[] = "/tmp/zm_monitor_feed_XXXXXX";
  REQUIRE(mkdtemp(dir) != nullptr);
  const std::string saved_socks = staticConfig.PATH_SOCKS;
  staticConfig.PATH_SOCKS = dir;

  {
    CaptureMonitor monitor(Monitor::ANALYSIS_PRIMARY);
    monitor.StartSecondaryStream();
    REQUIRE(monitor.HasRelay());
    REQUIRE_FALSE(monitor.RelayFeedsAnalysis());
    const StreamSocket *socket = monitor.Socket();
    REQUIRE(socket != nullptr);

    monitor.SetAnalysisSource(Monitor::ANALYSIS_SECONDARY);
    monitor.StartSecondaryStream();
    REQUIRE(monitor.HasFeed());
    REQUIRE(monitor.RelayFeedsAnalysis());
    // The socket is kept, so its consumers stay connected
    REQUIRE(monitor.Socket() == socket);

    // And back: the relay keeps its feed, which decodes nothing without a lease
    monitor.SetAnalysisSource(Monitor::ANALYSIS_PRIMARY);
    monitor.StartSecondaryStream();
    REQUIRE(monitor.RelayFeedsAnalysis());
    REQUIRE(monitor.Socket() == socket);
  }

  staticConfig.PATH_SOCKS = saved_socks;
  std::filesystem::remove_all(dir);
}

TEST_CASE("Analysis Source = Secondary that cannot be used is warned of once",
          "[Monitor][AnalysisFeed]") {
  EnsureConfig();
  char dir[] = "/tmp/zm_monitor_feed_XXXXXX";
  REQUIRE(mkdtemp(dir) != nullptr);
  const std::string saved_socks = staticConfig.PATH_SOCKS;
  staticConfig.PATH_SOCKS = dir;

  {
    CaptureMonitor monitor(Monitor::ANALYSIS_SECONDARY);
    monitor.SetSecondPath("");
    monitor.StartSecondaryStream();
    REQUIRE(monitor.WarnedOfSource());
    REQUIRE_FALSE(monitor.HasFeed());
    REQUIRE_FALSE(monitor.HasRelay());

    // Put right on a reload: the warning is armed again
    monitor.SetSecondPath("rtsp://127.0.0.1:1/sub");
    monitor.StartSecondaryStream();
    REQUIRE_FALSE(monitor.WarnedOfSource());
    REQUIRE(monitor.RelayFeedsAnalysis());
  }
  {
    CaptureMonitor monitor(Monitor::ANALYSIS_SECONDARY);
    monitor.SetType(Monitor::LOCAL);
    monitor.StartSecondaryStream();
    REQUIRE(monitor.WarnedOfSource());
    REQUIRE_FALSE(monitor.HasFeed());
  }
  {
    CaptureMonitor monitor(Monitor::ANALYSIS_PRIMARY);
    monitor.SetSecondPath("");
    monitor.StartSecondaryStream();
    REQUIRE_FALSE(monitor.WarnedOfSource());
  }

  staticConfig.PATH_SOCKS = saved_socks;
  std::filesystem::remove_all(dir);
}

TEST_CASE("Monitor scores main packets from the analysis feed's frames", "[Monitor][AnalysisFeed]") {
  EnsureConfig();
  auto monitor = std::make_shared<FeedMonitor>(640, 480,
                                               std::vector<Zone::Spec>{FullFrame(Zone::ACTIVE, 1)});
  Disconnect disconnect{monitor};
  auto feed = MakeFeed();
  monitor->SetFeed(feed);
  const SystemTimePoint base = std::chrono::system_clock::now() - std::chrono::hours(1);
  int frames = FillFeed(*feed, base);
  REQUIRE(frames > 10);
  REQUIRE(monitor->GetFeedState() == FeedState::Healthy);

  SECTION("zones are built at the feed's size") {
    auto packet = PacketAt(base);
    Event::StringSet zones;
    REQUIRE(monitor->AnalyseFeedFrame(packet, zones) == -1);   // seeds the reference
    REQUIRE(monitor->FeedSize().width == 160);
    REQUIRE(monitor->FeedSize().height == 120);
    REQUIRE(monitor->FeedZones().size() == 1);
    REQUIRE(monitor->FeedZones()[0].Size().width == 160);
  }

  SECTION("a packet read before any frame gets no score") {
    auto packet = PacketAt(base - std::chrono::seconds(10));
    Event::StringSet zones;
    REQUIRE(monitor->AnalyseFeedFrame(packet, zones) == -1);
  }

  SECTION("each frame is scored once") {
    REQUIRE(ScoreClip(*monitor, base, frames) >= 0);
    // Every frame up to the end has been scored: a repeat gets nothing new
    auto packet = PacketAt(base + std::chrono::milliseconds(40 * frames));
    Event::StringSet zones;
    REQUIRE(monitor->AnalyseFeedFrame(packet, zones) == -1);
  }

  SECTION("the clip's motion alarms, with stats in monitor coordinates") {
    bool alarmed = false;
    for (int i = 0; i < frames and !alarmed; ++i) {
      auto packet = PacketAt(base + std::chrono::milliseconds(40 * i));
      Event::StringSet zones;
      if (monitor->AnalyseFeedFrame(packet, zones) > 0) {
        alarmed = true;
        REQUIRE(packet->zone_stats.size() == 1);
        const ZoneStats &stats = packet->zone_stats[0];
        // Measured on 160x120, stated for 640x480
        REQUIRE(stats.alarm_box_.Hi().x_ <= 640);
        REQUIRE(stats.alarm_pixels_ % 16 == 0);
        REQUIRE(packet->alarm_cause == "all");
        REQUIRE(packet->analysis_image != nullptr);
        REQUIRE(packet->analysis_image->Width() == 160);
      }
    }
    REQUIRE(alarmed);
  }

  SECTION("a packet with a decoded main frame gets an analysis image only when one is saved") {
    for (int save : {0, 2}) {
      monitor->SetSaveJpegs(save);
      bool alarmed = false;
      for (int i = 0; i < frames and !alarmed; ++i) {
        auto packet = PacketAt(base + std::chrono::milliseconds(40 * i));
        packet->image = new Image(640, 480, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
        Event::StringSet zones;
        if (monitor->AnalyseFeedFrame(packet, zones) > 0) {
          alarmed = true;
          REQUIRE((packet->analysis_image != nullptr) == (save == 2));
        }
      }
      INFO("SaveJPEGs " << save);
      REQUIRE(alarmed);
    }
  }

  SECTION("in full colour too") {
    monitor->UseColour();
    REQUIRE(ScoreClip(*monitor, base, frames) > 0);
  }

  SECTION("AnalysisFPSLimit thins the frames scored") {
    monitor->SetFpsLimit(5);    // every 200 ms of a 25 fps clip
    int scored = 0;
    for (int i = 0; i < frames; ++i) {
      auto packet = PacketAt(base + std::chrono::milliseconds(40 * i));
      Event::StringSet zones;
      if (monitor->AnalyseFeedFrame(packet, zones) >= 0) ++scored;
    }
    REQUIRE(scored > 0);
    REQUIRE(scored <= frames / 5 + 1);
  }

  SECTION("AnalysisFPSLimit keeps scoring when the clock steps back") {
    monitor->SetFpsLimit(5);
    const SystemTimePoint later = base + std::chrono::minutes(30);
    FillFeed(*feed, later);
    REQUIRE(ScoreClip(*monitor, later, frames) >= 0);
    // The same clip read again, a minute earlier by the clock
    const SystemTimePoint earlier = later - std::chrono::minutes(1);
    FillFeed(*feed, earlier);
    REQUIRE(ScoreClip(*monitor, earlier, frames) >= 0);
  }
}

#ifdef ZM_VULKAN
TEST_CASE("Vulkan scores the analysis feed as the CPU does", "[Vulkan][AnalysisFeed]") {
  if (!std::getenv("ZM_TEST_VULKAN")) SKIP("Set ZM_TEST_VULKAN to run on a Vulkan device");
  EnsureConfig();
  // An inclusive zone, and a privacy zone over the left of the picture
  std::vector<Zone::Spec> specs{FullFrame(Zone::ACTIVE, 1), FullFrame(Zone::INCLUSIVE, 2), FullFrame(Zone::PRIVACY, 3)};
  specs[1].coords = "20.00,10.00 95.00,25.00 60.00,90.00";
  specs[1].check_method = Zone::BLOBS;
  specs[1].filter_x = specs[1].filter_y = 3;
  specs[2].coords = "0.00,0.00 15.00,0.00 15.00,100.00 0.00,100.00";
  const bool colour = GENERATE(false, true);
  const SystemTimePoint base = std::chrono::system_clock::now() - std::chrono::hours(1);
  int frames = 0;
  std::vector<std::shared_ptr<FeedMonitor>> monitors;
  std::vector<std::unique_ptr<Disconnect>> disconnects;
  for (int i = 0; i < 2; ++i) {
    monitors.push_back(std::make_shared<FeedMonitor>(640, 480, specs));
    disconnects.push_back(zm::make_unique<Disconnect>(Disconnect{monitors[i]}));
    if (colour) monitors[i]->UseColour();
    auto feed = MakeFeed();
    monitors[i]->SetFeed(feed);
    frames = FillFeed(*feed, base);
  }
  monitors[1]->UseVulkan();
  int alarms = 0;
  for (int i = 0; i < frames; ++i) {
    CAPTURE(colour, i);
    const auto ts = base + std::chrono::milliseconds(40 * i);
    auto expected = PacketAt(ts), actual = PacketAt(ts);
    Event::StringSet a, b;
    const int score = monitors[0]->AnalyseFeedFrame(expected, a);
    REQUIRE(monitors[1]->AnalyseFeedFrame(actual, b) == score);
    REQUIRE(a == b);
    REQUIRE(expected->alarm_cause == actual->alarm_cause);
    REQUIRE(expected->zone_stats.size() == actual->zone_stats.size());
    for (size_t z = 0; z < expected->zone_stats.size(); ++z) {
      CHECK(expected->zone_stats[z].alarm_pixels_ == actual->zone_stats[z].alarm_pixels_);
      CHECK(expected->zone_stats[z].alarm_blobs_ == actual->zone_stats[z].alarm_blobs_);
      CHECK(expected->zone_stats[z].score_ == actual->zone_stats[z].score_);
    }
    if (score >= 0) CHECK(monitors[1]->OnVulkan());
    if (score > 0) ++alarms;
  }
  CHECK(alarms > 0);
}
#endif

TEST_CASE("A privacy zone keeps its area out of feed analysis", "[Monitor][AnalysisFeed]") {
  EnsureConfig();
  auto monitor = std::make_shared<FeedMonitor>(
      640, 480, std::vector<Zone::Spec>{FullFrame(Zone::ACTIVE, 1), FullFrame(Zone::PRIVACY, 2)});
  Disconnect disconnect{monitor};
  auto feed = MakeFeed();
  monitor->SetFeed(feed);
  const SystemTimePoint base = std::chrono::system_clock::now() - std::chrono::hours(1);
  int frames = FillFeed(*feed, base);
  REQUIRE(ScoreClip(*monitor, base, frames) == 0);
}
