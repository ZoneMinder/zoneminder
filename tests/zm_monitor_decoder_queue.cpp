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

#include "zm_decoder_thread.h"
#include "zm_ffmpeg_decoder.h"
#include "zm_monitor.h"

#include <filesystem>
#include <set>
#include <vector>

// Monitor::MatchDecodedFrame(): pairing a decoded frame with the packet it came
// from when the codec consumed some packets without returning a frame (RTP loss).

namespace {

void EnsureConfig() {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
}

class DecoderQueue : public Monitor {
 public:
  DecoderQueue() : Monitor() {}
  using Monitor::DecoderQueueLimit;
  using Monitor::CanPassthroughFormat;

  // Packets sent to the codec, in decode order, by pts.
  std::vector<std::shared_ptr<ZMPacket>> Send(const std::vector<int64_t> &pts) {
    std::vector<std::shared_ptr<ZMPacket>> sent;
    for (int64_t p : pts) {
      auto packet = std::make_shared<ZMPacket>();
      packet->packet->pts = p;
      packet->codec_type = AVMEDIA_TYPE_VIDEO;
      decoder_queue.emplace_back(packet);
      sent.push_back(packet);
    }
    return sent;
  }

  // The pts of the matched entry (or -1 for end(), -2 for begin() on an empty
  // queue) and what stays queued after it is taken out, as Decode() does.
  int64_t Receive(int64_t frame_pts) {
    auto match = MatchDecodedFrame(frame_pts);
    if (match == decoder_queue.end()) return -1;
    int64_t pts = match->packet_->packet->pts;
    decoder_queue.erase(match);
    return pts;
  }

  // Decode()'s full-queue flush, as far as what goes to the codec next.
  void Flushed() { decoder_needs_keyframe = true; }
  bool Skip(bool keyframe) { return SkipUntilKeyframe(keyframe); }
  bool Sends(DecodingOption mode, bool keyframe, const DecodeDemand &demand = {}) {
    return SendToDecoder(mode, keyframe, demand);
  }
  bool NeedsKeyframe() const { return decoder_needs_keyframe; }

  std::vector<int64_t> Queued() const {
    std::vector<int64_t> pts;
    for (const auto &lock : decoder_queue) pts.push_back(lock.packet_->packet->pts);
    return pts;
  }
};

// A monitor whose Decode() runs on packets the test queues, without a camera
// or shared memory.
class DecodingMonitor : public Monitor {
 public:
  static constexpr int kWidth = 160, kHeight = 120, kSlots = 3;

  explicit DecodingMonitor(const std::string &file) : Monitor() {
    width = camera_width = kWidth;
    height = camera_height = kHeight;
    shared_data = &data_;
    data_.last_write_index = kSlots;   // no image yet
    image_buffer_count = kSlots;
    for (int i = 0; i < kSlots; i++) {
      image_buffer.push_back(new Image(kWidth, kHeight, ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA));
      image_buffer.back()->HoldBuffer(true);
    }
    image_pixelformats = formats_;
    shared_timestamps = timestamps_;

    REQUIRE(avformat_open_input(&input_, file.c_str(), nullptr, nullptr) == 0);
    REQUIRE(avformat_find_stream_info(input_, nullptr) >= 0);
    REQUIRE(decoder_.Open(input_->streams[0]));
    mVideoCodecContext = decoder_.context();

    video_stream_id = packetqueue.addStream();
    packetqueue.setMaxVideoPackets(1000);
    decoder_it = packetqueue.get_video_it(false);
    av_packet_ptr packet{av_packet_alloc()};
    while (av_read_frame(input_, packet.get()) >= 0) {
      auto queued = std::make_shared<ZMPacket>();
      REQUIRE(av_packet_ref(queued->packet.get(), packet.get()) == 0);
      av_packet_unref(packet.get());
      queued->codec_type = AVMEDIA_TYPE_VIDEO;
      queued->keyframe = queued->packet->flags & AV_PKT_FLAG_KEY;
      queued->timestamp = std::chrono::system_clock::now();
      queued->image_index = static_cast<int>(packets.size());
      packets.push_back(queued);
      REQUIRE(packetqueue.queuePacket(queued));
    }
  }
  ~DecodingMonitor() {
    decoder_queue.clear();
    mVideoCodecContext = nullptr;   // decoder_ owns it
    avformat_close_input(&input_);
    for (Image *image : image_buffer) {
      image->HoldBuffer(false);
      delete image;
    }
    image_buffer.clear();
    shared_data = nullptr;
  }

  void SetDecoding(DecodingOption option) { decoding = option; }
  // Runs Decode() until it is done with packet `index`. The packets after it
  // stay queued, so Decode() never waits for one. The decode loop lives in
  // DecoderThread; drive it directly without starting its background thread.
  void DecodeThrough(size_t index) {
    for (int i = 0; i < 1000 and !packets[index]->decoded; i++) {
      decoder_thread_.Decode();
      // Decode() puts a packet here once the codec has taken it, and takes it
      // out in a later call.
      for (const auto &lock : decoder_queue) sent.insert(lock.packet_->image_index);
    }
    REQUIRE(packets[index]->decoded);
  }

  std::vector<std::shared_ptr<ZMPacket>> packets;
  std::set<int> sent;   // the packets the codec was given, by index

 private:
  SharedData data_ = {};
  AVPixelFormat formats_[kSlots] = {};
  timeval timestamps_[kSlots] = {};
  AVFormatContext *input_ = nullptr;
  FFmpeg_Decoder decoder_;
  // No background thread: DecodeThrough() calls Decode() itself.
  DecoderThread decoder_thread_{this, false};
};

}  // namespace

TEST_CASE("Monitor decoder queue: one frame per packet pairs in order", "[Monitor][decoder]") {
  EnsureConfig();
  DecoderQueue q;
  q.Send({0, 3600, 7200});
  CHECK(q.Receive(0) == 0);
  CHECK(q.Receive(3600) == 3600);
  CHECK(q.Queued() == std::vector<int64_t>{7200});
}

TEST_CASE("Monitor decoder queue: packets the codec dropped are released", "[Monitor][decoder]") {
  EnsureConfig();
  DecoderQueue q;
  auto sent = q.Send({0, 3600, 7200, 10800, 14400});
  // Corrupt slices: no frame for 0, 3600 and 7200, the next one is 10800.
  CHECK(q.Receive(10800) == 10800);
  CHECK(q.Queued() == std::vector<int64_t>{14400});
  for (int i = 0; i < 3; i++) {
    CHECK(sent[i]->decoded);
    CHECK(sent[i]->image == nullptr);
  }
  CHECK_FALSE(sent[4]->decoded);
}

TEST_CASE("Monitor decoder queue: the queue does not grow over many losses", "[Monitor][decoder]") {
  EnsureConfig();
  DecoderQueue q;
  int64_t pts = 0;
  for (int burst = 0; burst < 50; burst++) {
    // 15 packets in, the codec returns frames for the last 11 only
    std::vector<int64_t> in;
    for (int i = 0; i < 15; i++) in.push_back(pts + i * 3600);
    q.Send(in);
    for (int i = 4; i < 15; i++) CHECK(q.Receive(in[i]) == in[i]);
    pts += 15 * 3600;
  }
  CHECK(q.Queued().empty());
}

TEST_CASE("Monitor decoder queue: reordered frames keep the references still to come", "[Monitor][decoder]") {
  EnsureConfig();
  DecoderQueue q;
  // Decode order I P B B (pts 0, 3, 1, 2): output order 0 1 2 3.
  q.Send({0, 3, 1, 2});
  CHECK(q.Receive(0) == 0);
  CHECK(q.Receive(1) == 1);
  CHECK(q.Queued() == std::vector<int64_t>{3, 2});
  CHECK(q.Receive(2) == 2);
  CHECK(q.Receive(3) == 3);
  CHECK(q.Queued().empty());
}

TEST_CASE("Monitor decoder queue: a frame older than every packet is dropped", "[Monitor][decoder]") {
  EnsureConfig();
  DecoderQueue q;
  q.Send({7200, 10800});
  CHECK(q.Receive(3600) == -1);
  CHECK(q.Queued() == std::vector<int64_t>{7200, 10800});
}

TEST_CASE("Monitor decoder queue: without a pts the oldest entry is used", "[Monitor][decoder]") {
  EnsureConfig();
  DecoderQueue q;
  q.Send({0, 3600});
  CHECK(q.Receive(AV_NOPTS_VALUE) == 0);
  // A pts no packet has, newer than one of them: also the oldest entry.
  CHECK(q.Receive(99999) == 3600);
  CHECK(q.Queued().empty());
}

TEST_CASE("Monitor decoder queue: the limit allows for the codec's own delay", "[Monitor][decoder]") {
  CHECK(DecoderQueue::DecoderQueueLimit(25, nullptr) == 50);

  AVCodecContext *context = avcodec_alloc_context3(nullptr);
  REQUIRE(context);
  CHECK(DecoderQueue::DecoderQueueLimit(25, context) == 50);

  context->has_b_frames = 2;
  CHECK(DecoderQueue::DecoderQueueLimit(25, context) == 52);

  // All-intra stream (keyframe interval 1) decoded with 8 frame threads: the
  // codec holds 7 frames before returning one, more than 2 x 1.
  context->has_b_frames = 0;
  context->thread_count = 8;
  context->active_thread_type = FF_THREAD_FRAME;
  CHECK(DecoderQueue::DecoderQueueLimit(1, context) == 9);

  // Slice threads add no delay
  context->active_thread_type = FF_THREAD_SLICE;
  CHECK(DecoderQueue::DecoderQueueLimit(1, context) == 2);

  avcodec_free_context(&context);
}

TEST_CASE("Monitor decoder queue: after a flush nothing is sent until a keyframe", "[Monitor][decoder]") {
  EnsureConfig();
  DecoderQueue q;
  CHECK_FALSE(q.Skip(false));

  q.Flushed();
  CHECK(q.Skip(false));
  CHECK(q.Skip(false));
  CHECK_FALSE(q.Skip(true));
  // The wait is over once the keyframe went to the codec
  CHECK_FALSE(q.Skip(false));
}

TEST_CASE("Monitor decoder queue: after a skipped packet nothing is sent until a keyframe", "[Monitor][decoder]") {
  EnsureConfig();
  using M = Monitor;
  M::DecodeDemand next, viewers;
  next.next_packet = true;
  viewers.viewers = true;

  SECTION("the feed fails between keyframes: Keyframes + Ondemand becomes Always") {
    DecoderQueue q;
    CHECK(q.Sends(M::DECODING_KEYFRAMESONDEMAND, true));
    // The packet after the keyframe refers only to it
    CHECK(q.Sends(M::DECODING_KEYFRAMESONDEMAND, false, next));
    CHECK_FALSE(q.Sends(M::DECODING_KEYFRAMESONDEMAND, false));
    CHECK_FALSE(q.Sends(M::DECODING_ALWAYS, false));
    CHECK_FALSE(q.Sends(M::DECODING_ALWAYS, false));
    CHECK(q.Sends(M::DECODING_ALWAYS, true));
    CHECK(q.Sends(M::DECODING_ALWAYS, false));
  }

  SECTION("a viewer arrives between keyframes") {
    DecoderQueue q;
    CHECK_FALSE(q.Sends(M::DECODING_ONDEMAND, false));
    CHECK_FALSE(q.Sends(M::DECODING_ONDEMAND, false, viewers));
    CHECK(q.Sends(M::DECODING_ONDEMAND, true, viewers));
    CHECK(q.Sends(M::DECODING_ONDEMAND, false, viewers));
  }

  SECTION("nothing was skipped: nothing is held back") {
    DecoderQueue q;
    CHECK(q.Sends(M::DECODING_KEYFRAMESONDEMAND, true));
    CHECK(q.Sends(M::DECODING_ALWAYS, false));
    CHECK(q.Sends(M::DECODING_ALWAYS, false));
  }
}

// hevc-gop.mp4: 40 frames of HEVC, keyframes at 0 and 20. Without the frames it
// refers to, an HEVC decoder may make up grey ones and return the result as
// good, or return nothing. So this checks what the codec was given as well.
TEST_CASE("Monitor::Decode waits for a keyframe when it goes back to decoding everything", "[Monitor][decoder]") {
  EnsureConfig();
  const std::filesystem::path file = std::filesystem::path(ZM_SOURCE_DIR) / "tests" / "data" / "mp4" / "hevc-gop.mp4";
  auto monitor = std::make_shared<DecodingMonitor>(file.string());
  auto &packets = monitor->packets;
  REQUIRE(packets.size() == 40);
  REQUIRE(packets[0]->keyframe);
  REQUIRE(packets[20]->keyframe);

  // As while the secondary stream is healthy, then as when it fails
  monitor->SetDecoding(Monitor::DECODING_KEYFRAMESONDEMAND);
  monitor->DecodeThrough(10);
  CHECK(packets[0]->image != nullptr);
  CHECK(packets[9]->image == nullptr);
  monitor->SetDecoding(Monitor::DECODING_ALWAYS);
  monitor->DecodeThrough(35);

  for (int i = 11; i < 20; i++) {
    INFO("packet " << i);
    CHECK(monitor->sent.count(i) == 0);
    CHECK(packets[i]->image == nullptr);
  }
  for (int i = 20; i <= 35; i++) {
    INFO("packet " << i);
    CHECK(monitor->sent.count(i) == 1);
    CHECK(packets[i]->image != nullptr);
  }
}

TEST_CASE("Monitor::CanPassthroughFormat keeps 4:2:2 out of quarter turns", "[Monitor]") {
  for (Monitor::Orientation o : {Monitor::ROTATE_0, Monitor::ROTATE_180, Monitor::FLIP_HORI, Monitor::FLIP_VERT}) {
    CHECK(DecoderQueue::CanPassthroughFormat(AV_PIX_FMT_YUV422P, o));
    CHECK(DecoderQueue::CanPassthroughFormat(AV_PIX_FMT_YUVJ422P, o));
  }
  for (Monitor::Orientation o : {Monitor::ROTATE_90, Monitor::ROTATE_270}) {
    CHECK_FALSE(DecoderQueue::CanPassthroughFormat(AV_PIX_FMT_YUV422P, o));
    CHECK_FALSE(DecoderQueue::CanPassthroughFormat(AV_PIX_FMT_YUVJ422P, o));
    CHECK(DecoderQueue::CanPassthroughFormat(AV_PIX_FMT_YUV420P, o));
    CHECK(DecoderQueue::CanPassthroughFormat(AV_PIX_FMT_YUVJ420P, o));
    CHECK(DecoderQueue::CanPassthroughFormat(AV_PIX_FMT_GRAY8, o));
    CHECK(DecoderQueue::CanPassthroughFormat(AV_PIX_FMT_RGB24, o));
    CHECK(DecoderQueue::CanPassthroughFormat(AV_PIX_FMT_BGRA, o));
  }
  CHECK_FALSE(DecoderQueue::CanPassthroughFormat(AV_PIX_FMT_YUV444P, Monitor::ROTATE_0));
  CHECK_FALSE(DecoderQueue::CanPassthroughFormat(AV_PIX_FMT_YUV420P10LE, Monitor::ROTATE_0));
}
