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

#include "zm_monitor.h"
#include "zm_packet.h"
#include "zm_videostore.h"

#include <cerrno>
#include <csignal>
#include <cstdlib>
#include <filesystem>
#include <fstream>
#include <iterator>
#include <memory>
#include <vector>

#include <sys/resource.h>

// VideoStore passthrough/transcode writing, checked by reading the file back.

namespace {

void EnsureConfig() {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
}

class PassthroughMonitor : public Monitor {
 public:
  PassthroughMonitor() : Monitor() {
    videowriter = PASSTHROUGH;
    wallclock_timestamps = false;
  }
};

struct TempDir {
  std::filesystem::path path;
  TempDir() {
    std::string tmpl = (std::filesystem::temp_directory_path() / "zm_vs_XXXXXX").string();
    REQUIRE(mkdtemp(tmpl.data()) != nullptr);
    path = tmpl;
  }
  ~TempDir() {
    std::error_code ec;
    std::filesystem::remove_all(path, ec);
  }
};

struct InputFormat {
  AVFormatContext *ctx = nullptr;
  InputFormat() { ctx = avformat_alloc_context(); }
  ~InputFormat() { avformat_free_context(ctx); }
  AVStream *NewVideo(AVRational tb) {
    AVStream *s = avformat_new_stream(ctx, nullptr);
    s->codecpar->codec_type = AVMEDIA_TYPE_VIDEO;
    s->codecpar->codec_id = AV_CODEC_ID_MJPEG;
    s->codecpar->width = 64;
    s->codecpar->height = 48;
    s->codecpar->format = AV_PIX_FMT_YUVJ420P;
    s->time_base = tb;
    return s;
  }
  AVStream *NewMuLaw() {
    AVStream *s = avformat_new_stream(ctx, nullptr);
    s->codecpar->codec_type = AVMEDIA_TYPE_AUDIO;
    s->codecpar->codec_id = AV_CODEC_ID_PCM_MULAW;
    s->codecpar->sample_rate = 8000;
    s->codecpar->bit_rate = 64000;
    s->codecpar->format = AV_SAMPLE_FMT_S16;
#if LIBAVUTIL_VERSION_CHECK(57, 28, 100, 28, 0)
    av_channel_layout_default(&s->codecpar->ch_layout, 1);
#else
    s->codecpar->channels = 1;
    s->codecpar->channel_layout = AV_CH_LAYOUT_MONO;
#endif
    s->time_base = {1, 8000};
    return s;
  }
};

std::shared_ptr<ZMPacket> MakePacket(AVStream *stream, AVMediaType type, int64_t pts, int64_t dts,
                                     int64_t duration, bool key = true, int size = 100) {
  auto zp = std::make_shared<ZMPacket>();
  zp->codec_type = type;
  zp->stream = stream;
  zp->keyframe = key;
  av_new_packet(zp->packet.get(), size);
  memset(zp->packet->data, 0, size);
  zp->packet->pts = pts;
  zp->packet->dts = dts;
  zp->packet->duration = duration;
  zp->packet->stream_index = stream->index;
  if (key) zp->packet->flags |= AV_PKT_FLAG_KEY;
  return zp;
}

struct OutPkt {
  int stream;
  int64_t pts, dts, duration;
  AVRational tb;
};

std::vector<OutPkt> ReadBack(const std::string &file) {
  std::vector<OutPkt> out;
  AVFormatContext *ic = nullptr;
  REQUIRE(avformat_open_input(&ic, file.c_str(), nullptr, nullptr) == 0);
  REQUIRE(avformat_find_stream_info(ic, nullptr) >= 0);
  av_packet_ptr pkt{av_packet_alloc()};
  while (av_read_frame(ic, pkt.get()) >= 0) {
    out.push_back({pkt->stream_index, pkt->pts, pkt->dts, pkt->duration, ic->streams[pkt->stream_index]->time_base});
    av_packet_unref(pkt.get());
  }
  avformat_close_input(&ic);
  return out;
}

}  // namespace

TEST_CASE("VideoStore passthrough: dts that steps back is not lost when packets carry no duration",
          "[VideoStore][write]") {
  EnsureConfig();
  TempDir dir;
  const std::string file = (dir.path / "out.mp4").string();
  PassthroughMonitor mon;
  InputFormat in;
  AVStream *vs = in.NewVideo({1, 90000});
  {
    VideoStore store(file.c_str(), "mp4", vs, nullptr, nullptr, &mon);
    REQUIRE(store.open());
    // A camera clock that jumps back once; the packets carry no duration.
    const int64_t ts[] = {0, 3000, 6000, 9000, 7000, 12000, 15000};
    for (int64_t t : ts) store.writePacket(MakePacket(vs, AVMEDIA_TYPE_VIDEO, t, t, 0));
    store.finalize();
  }
  auto pkts = ReadBack(file);
  CHECK(pkts.size() == 7);
}

TEST_CASE("VideoStore passthrough: a sub-frame dts blip does not cascade into a one-frame-behind drift",
          "[VideoStore][write]") {
  EnsureConfig();
  TempDir dir;
  const std::string file = (dir.path / "out.mp4").string();
  PassthroughMonitor mon;
  InputFormat in;
  AVStream *vs = in.NewVideo({1, 90000});
  // 20fps: one frame is 4500 ticks (0.05s). One packet carries an oversized
  // duration (a hardware encoder derives duration from pts gaps, so it varies),
  // then a later packet's dts steps back by 90 ticks (1ms, well under a frame).
  // That blip must cost one minimal correction, not drag every following,
  // correctly-ordered packet forward a whole frame.
  struct In { int64_t dts, dur; };
  const In frames[] = {
    {0, 4500}, {4500, 4500}, {9000, 9000},  // 9000: oversized duration
    {8910, 4500},                            // 1ms backward blip
    {13500, 4500}, {18000, 4500}, {22500, 4500},
    {27000, 4500}, {31500, 4500}, {36000, 4500},
  };
  {
    VideoStore store(file.c_str(), "mp4", vs, nullptr, nullptr, &mon);
    REQUIRE(store.open());
    bool first = true;
    for (const In &f : frames) {
      store.writePacket(MakePacket(vs, AVMEDIA_TYPE_VIDEO, f.dts, f.dts, f.dur, first));
      first = false;
    }
    store.finalize();
  }
  auto pkts = ReadBack(file);
  REQUIRE(pkts.size() == 10);
  // dts stays strictly increasing (the muxer requires it)...
  for (size_t i = 1; i < pkts.size(); i++) {
    INFO("packet " << i);
    CHECK(pkts[i].dts > pkts[i - 1].dts);
  }
  // ...and the span matches the 0.4s of input. A whole-frame bump would push
  // last_dts past the next real packet and cascade, inflating the span.
  double span = (pkts.back().dts - pkts.front().dts) * av_q2d(pkts.front().tb);
  CHECK(span == Catch::Approx(0.4).margin(0.01));
}

TEST_CASE("VideoStore passthrough: packets with dts but no pts keep their duration in the output time base",
          "[VideoStore][write]") {
  EnsureConfig();
  TempDir dir;
  const std::string file = (dir.path / "out.mp4").string();
  PassthroughMonitor mon;
  InputFormat in;
  // Millisecond time base: the mp4 muxer picks a larger track time scale.
  AVStream *vs = in.NewVideo({1, 1000});
  {
    VideoStore store(file.c_str(), "mp4", vs, nullptr, nullptr, &mon);
    REQUIRE(store.open());
    for (int i = 0; i < 6; i++)
      store.writePacket(MakePacket(vs, AVMEDIA_TYPE_VIDEO, AV_NOPTS_VALUE, 1000 + i * 100, 100));
    store.finalize();
  }
  auto pkts = ReadBack(file);
  REQUIRE(pkts.size() == 6);
  // 5 frame intervals of 100ms
  double span = (pkts.back().dts - pkts.front().dts) * av_q2d(pkts.front().tb);
  CHECK(span == Catch::Approx(0.5).margin(0.01));
}

TEST_CASE("VideoStore passthrough: packets with pts but no dts keep their time base",
          "[VideoStore][write]") {
  EnsureConfig();
  TempDir dir;
  const std::string file = (dir.path / "out.mp4").string();
  PassthroughMonitor mon;
  InputFormat in;
  AVStream *vs = in.NewVideo({1, 1000});
  {
    VideoStore store(file.c_str(), "mp4", vs, nullptr, nullptr, &mon);
    REQUIRE(store.open());
    for (int i = 0; i < 6; i++)
      store.writePacket(MakePacket(vs, AVMEDIA_TYPE_VIDEO, 1000 + i * 100, AV_NOPTS_VALUE, 100));
    store.finalize();
  }
  auto pkts = ReadBack(file);
  REQUIRE(pkts.size() == 6);
  double span = (pkts.back().pts - pkts.front().pts) * av_q2d(pkts.front().tb);
  CHECK(span == Catch::Approx(0.5).margin(0.01));
}

TEST_CASE("VideoStore audio transcode: flushed audio keeps real timestamps",
          "[VideoStore][write]") {
  EnsureConfig();
  TempDir dir;
  const std::string file = (dir.path / "out.mp4").string();
  PassthroughMonitor mon;
  InputFormat in;
  AVStream *vs = in.NewVideo({1, 90000});
  AVStream *as = in.NewMuLaw();
  const int kPackets = 100;  // 160 samples of 8kHz each: 2 seconds
  {
    VideoStore store(file.c_str(), "mp4", vs, nullptr, as, &mon);
    REQUIRE(store.open());
    for (int i = 0; i < kPackets; i++) {
      store.writePacket(MakePacket(vs, AVMEDIA_TYPE_VIDEO, i * 3000, i * 3000, 3000, i == 0));
      auto a = MakePacket(as, AVMEDIA_TYPE_AUDIO, i * 160, i * 160, 160, true, 160);
      store.writePacket(a);
    }
    store.finalize();
  }
  auto pkts = ReadBack(file);
  std::vector<OutPkt> audio;
  for (const auto &p : pkts)
    if (p.stream == 1) audio.push_back(p);
  REQUIRE(audio.size() > 8);
  // 16000 samples went in, so at least that many have to come out.
  CHECK(audio.size() * 1024 >= 16000);
  // Every AAC frame is 1024 samples long, so consecutive dts are 1024 apart
  // right up to the last one, the one written when the encoder is flushed.
  for (size_t i = 1; i < audio.size(); i++) {
    INFO("audio packet " << i << " of " << audio.size());
    CHECK(audio[i].dts - audio[i - 1].dts == 1024);
  }
}

TEST_CASE("VideoStore audio transcode: packets longer than one AAC frame lose no samples",
          "[VideoStore][write]") {
  EnsureConfig();
  TempDir dir;
  const std::string file = (dir.path / "out.mp4").string();
  PassthroughMonitor mon;
  InputFormat in;
  AVStream *vs = in.NewVideo({1, 90000});
  AVStream *as = in.NewMuLaw();
  {
    VideoStore store(file.c_str(), "mp4", vs, nullptr, as, &mon);
    REQUIRE(store.open());
    for (int i = 0; i < 10; i++) {  // 2000 samples each: 2.5 seconds
      store.writePacket(MakePacket(vs, AVMEDIA_TYPE_VIDEO, i * 9000, i * 9000, 9000, i == 0));
      auto a = MakePacket(as, AVMEDIA_TYPE_AUDIO, i * 2000, i * 2000, 2000, true, 2000);
      store.writePacket(a);
    }
    store.finalize();
  }
  size_t audio = 0;
  for (const auto &p : ReadBack(file))
    if (p.stream == 1) audio++;
  CHECK(audio * 1024 >= 20000);
}

// finalize() must not flush the codecs and write the container trailer after a
// write has failed (the muxer state can be inconsistent and av_write_trailer
// can abort), nor when no packet ever reached the muxer (the fragmented-MP4
// muxer aborts on an empty fragment list, which short-lived events on hardware
// encoders hit). A prior failure takes priority over the empty case.
TEST_CASE("videostore_finalize_action", "[videostore]") {
  SECTION("writes the trailer when packets were written and none failed") {
    REQUIRE(videostore_finalize_action(false, 5) == VideoStoreFinalizeAction::kWriteTrailer);
  }
  SECTION("skips on a prior write failure") {
    REQUIRE(videostore_finalize_action(true, 5) == VideoStoreFinalizeAction::kSkipWriteFailed);
  }
  SECTION("skips when no packet ever reached the muxer") {
    REQUIRE(videostore_finalize_action(false, 0) == VideoStoreFinalizeAction::kSkipNoPackets);
  }
  SECTION("a prior failure takes priority over the empty case") {
    REQUIRE(videostore_finalize_action(true, 0) == VideoStoreFinalizeAction::kSkipWriteFailed);
  }
}

// Only an error that leaves the muxer unusable may stop the event; a single
// packet the muxer rejects (bad timestamps, say) is dropped while later packets
// still write, so write_packet must not make the whole event sticky on it.
TEST_CASE("write_error_is_fatal", "[videostore]") {
  SECTION("an unusable output (full or failing disk) is fatal") {
    CHECK(write_error_is_fatal(AVERROR(EIO)));
    CHECK(write_error_is_fatal(AVERROR(ENOSPC)));
    CHECK(write_error_is_fatal(AVERROR(ENOMEM)));
    CHECK(write_error_is_fatal(AVERROR(EFBIG)));
    CHECK(write_error_is_fatal(AVERROR(EDQUOT)));
  }
  SECTION("a rejected packet is not fatal, so the event continues") {
    CHECK_FALSE(write_error_is_fatal(AVERROR(EINVAL)));
    CHECK_FALSE(write_error_is_fatal(AVERROR_INVALIDDATA));
    CHECK_FALSE(write_error_is_fatal(AVERROR(EAGAIN)));
    CHECK_FALSE(write_error_is_fatal(0));
  }
}

// finalize() must drain the encoder before it decides on the trailer. Feed one
// audio packet shorter than a single AAC frame (1024 samples) and no video, so
// the AAC encoder holds every sample and nothing is written during the session
// — packets_written is 0 right up until finalize() calls flush_codecs(). If the
// no-packets decision were made before the flush (the bug), the buffered tail
// would be dropped and the file would come back empty. After the fix the flush
// produces the frame, the trailer is written, and the sample survives.
TEST_CASE("VideoStore transcode: a tail shorter than one encoder frame is flushed, not dropped",
          "[VideoStore][write]") {
  EnsureConfig();
  TempDir dir;
  const std::string file = (dir.path / "out.mp4").string();
  PassthroughMonitor mon;
  InputFormat in;
  AVStream *vs = in.NewVideo({1, 90000});
  AVStream *as = in.NewMuLaw();
  {
    VideoStore store(file.c_str(), "mp4", vs, nullptr, as, &mon);
    REQUIRE(store.open());
    // 500 mu-law samples: fewer than one 1024-sample AAC frame, so the encoder
    // buffers them and emits nothing until the flush in finalize().
    store.writePacket(MakePacket(as, AVMEDIA_TYPE_AUDIO, 0, 0, 500, true, 500));
    store.finalize();
  }
  size_t audio = 0;
  for (const auto &p : ReadBack(file))
    if (p.stream == 1) audio++;
  CHECK(audio >= 1);
}

// --- Write failures ---------------------------------------------------------
//
// SetWriteFrameForTest() stands in for av_interleaved_write_frame(), so a
// failure can be put on a chosen packet or on the final flush (pkt == nullptr).

namespace {

// Writes count one-frame-a-keyframe video packets, 3000 ticks apart at 1/90000.
void WriteKeyframes(VideoStore *store, AVStream *vs, int count, int size = 100) {
  for (int i = 0; i < count; i++) {
    store->writePacket(MakePacket(vs, AVMEDIA_TYPE_VIDEO, i * 3000, i * 3000, 3000, true, size));
  }
}

bool FileContains(const std::string &file, const std::string &needle) {
  std::ifstream in(file, std::ios::binary);
  const std::string data((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());
  return data.find(needle) != std::string::npos;
}

// Every playlist fragment has to lie inside the file that is really on disk.
void CheckFragmentsOnDisk(const VideoStore &store, const std::string &file) {
  const auto size = static_cast<int64_t>(std::filesystem::file_size(file));
  for (const auto &frag : store.fragments()) {
    INFO("fragment at " << frag.offset << " size " << frag.size << ", file " << size);
    CHECK(frag.offset + frag.size <= size);
  }
}

}  // namespace

TEST_CASE("VideoStore: a fatal write failure stops further muxer writes and skips the trailer",
          "[VideoStore][write]") {
  EnsureConfig();
  TempDir dir;
  const std::string file = (dir.path / "out.mp4").string();
  PassthroughMonitor mon;
  InputFormat in;
  AVStream *vs = in.NewVideo({1, 90000});
  int calls = 0;
  {
    VideoStore store(file.c_str(), "mp4", vs, nullptr, nullptr, &mon);
    REQUIRE(store.open());
    store.SetWriteFrameForTest([&calls](AVFormatContext *oc, AVPacket *pkt) {
      calls++;
      if (calls == 4) return AVERROR(ENOSPC);  // the disk filled up
      return av_interleaved_write_frame(oc, pkt);
    });
    WriteKeyframes(&store, vs, 8);
    store.finalize();
    // Nothing reached the muxer after the failure, not even the final flush.
    CHECK(calls == 4);
    CheckFragmentsOnDisk(store, file);
  }
  CHECK_FALSE(FileContains(file, "mfra"));  // no trailer
}

TEST_CASE("VideoStore: an AVIO error found when a fragment is flushed stops further writes",
          "[VideoStore][write]") {
  EnsureConfig();
  TempDir dir;
  const std::string file = (dir.path / "out.mp4").string();
  PassthroughMonitor mon;
  InputFormat in;
  AVStream *vs = in.NewVideo({1, 90000});
  int calls = 0;
  {
    VideoStore store(file.c_str(), "mp4", vs, nullptr, nullptr, &mon);
    REQUIRE(store.open());
    store.SetWriteFrameForTest([&calls](AVFormatContext *oc, AVPacket *pkt) {
      calls++;
      const int ret = av_interleaved_write_frame(oc, pkt);
      // The muxer took the packet, but the output then failed underneath it.
      if (calls == 3) oc->pb->error = AVERROR(ENOSPC);
      return ret;
    });
    WriteKeyframes(&store, vs, 8);
    store.finalize();
    CHECK(calls == 3);
    CheckFragmentsOnDisk(store, file);
  }
  CHECK_FALSE(FileContains(file, "mfra"));
}

TEST_CASE("VideoStore: a failure first met in the final flush skips the trailer",
          "[VideoStore][write]") {
  EnsureConfig();
  TempDir dir;
  const std::string file = (dir.path / "out.mp4").string();
  PassthroughMonitor mon;
  InputFormat in;
  AVStream *vs = in.NewVideo({1, 90000});
  bool flushed = false;
  {
    VideoStore store(file.c_str(), "mp4", vs, nullptr, nullptr, &mon);
    REQUIRE(store.open());
    store.SetWriteFrameForTest([&flushed](AVFormatContext *oc, AVPacket *pkt) {
      if (pkt) return av_interleaved_write_frame(oc, pkt);
      // Only the flush reports the failure; the output context itself still
      // works, so a trailer written anyway would land in the file.
      flushed = true;
      return AVERROR(ENOSPC);
    });
    WriteKeyframes(&store, vs, 6);
    store.finalize();
    REQUIRE(flushed);
    CHECK_FALSE(store.fragments().empty());  // the completed fragments are kept
    CheckFragmentsOnDisk(store, file);
  }
  CHECK_FALSE(FileContains(file, "mfra"));
}

TEST_CASE("VideoStore: a packet the muxer rejects is dropped and the event goes on",
          "[VideoStore][write]") {
  EnsureConfig();
  TempDir dir;
  const std::string file = (dir.path / "out.mp4").string();
  PassthroughMonitor mon;
  InputFormat in;
  AVStream *vs = in.NewVideo({1, 90000});
  int calls = 0;
  {
    VideoStore store(file.c_str(), "mp4", vs, nullptr, nullptr, &mon);
    REQUIRE(store.open());
    store.SetWriteFrameForTest([&calls](AVFormatContext *oc, AVPacket *pkt) {
      calls++;
      if (calls == 3) return AVERROR(EINVAL);  // this one packet only
      return av_interleaved_write_frame(oc, pkt);
    });
    WriteKeyframes(&store, vs, 6);
    store.finalize();
    // Six packets and the final flush all reached the muxer.
    CHECK(calls == 7);
  }
  CHECK(ReadBack(file).size() == 5);
  CHECK(FileContains(file, "mfra"));  // the trailer was written
}

// A real write failure: the file-size limit makes the disk "full" mid-event.
TEST_CASE("VideoStore: running out of space mid-event ends the file cleanly", "[VideoStore][write]") {
  EnsureConfig();
  TempDir dir;
  const std::string file = (dir.path / "out.mp4").string();
  PassthroughMonitor mon;
  InputFormat in;
  AVStream *vs = in.NewVideo({1, 90000});

  struct rlimit saved;
  REQUIRE(getrlimit(RLIMIT_FSIZE, &saved) == 0);
  void (*saved_handler)(int) = signal(SIGXFSZ, SIG_IGN);
  size_t read_back = 0;
  {
    VideoStore store(file.c_str(), "mp4", vs, nullptr, nullptr, &mon);
    REQUIRE(store.open());
    WriteKeyframes(&store, vs, 5, 2000);
    struct rlimit limit = saved;
    limit.rlim_cur = std::filesystem::file_size(file) + 8000;
    REQUIRE(setrlimit(RLIMIT_FSIZE, &limit) == 0);
    for (int i = 5; i < 60; i++) {
      store.writePacket(MakePacket(vs, AVMEDIA_TYPE_VIDEO, i * 3000, i * 3000, 3000, true, 2000));
    }
    store.finalize();
    setrlimit(RLIMIT_FSIZE, &saved);
    CheckFragmentsOnDisk(store, file);
  }
  setrlimit(RLIMIT_FSIZE, &saved);
  signal(SIGXFSZ, saved_handler);
  read_back = ReadBack(file).size();
  CHECK(read_back >= 5);
  CHECK(read_back < 60);
}

// The disk fills exactly when the trailer goes out: every packet was written,
// and the trailer is the first write that cannot reach the disk.
TEST_CASE("VideoStore: running out of space in the trailer keeps the last fragment out of the playlist",
          "[VideoStore][write]") {
  EnsureConfig();
  TempDir dir;
  const std::string file = (dir.path / "out.mp4").string();
  PassthroughMonitor mon;
  InputFormat in;
  AVStream *vs = in.NewVideo({1, 90000});

  struct rlimit saved;
  REQUIRE(getrlimit(RLIMIT_FSIZE, &saved) == 0);
  void (*saved_handler)(int) = signal(SIGXFSZ, SIG_IGN);
  {
    VideoStore store(file.c_str(), "mp4", vs, nullptr, nullptr, &mon);
    REQUIRE(store.open());
    WriteKeyframes(&store, vs, 6, 2000);
    // Each keyframe flushed the fragment before it, so the disk holds all of
    // them but the last, which only the trailer writes. Let the first 100
    // bytes of it land, so the file ends in a partial fragment and the rescan
    // of the file in finalize() fails too.
    struct rlimit limit = saved;
    limit.rlim_cur = std::filesystem::file_size(file) + 100;
    REQUIRE(setrlimit(RLIMIT_FSIZE, &limit) == 0);
    store.finalize();
    setrlimit(RLIMIT_FSIZE, &saved);
    CHECK_FALSE(store.fragments().empty());  // the completed fragments are kept
    CheckFragmentsOnDisk(store, file);
  }
  setrlimit(RLIMIT_FSIZE, &saved);
  signal(SIGXFSZ, saved_handler);
}
