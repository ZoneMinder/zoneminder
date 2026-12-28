/*
 * This file is part of the ZoneMinder Project. See AUTHORS file for Copyright information
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

#include "zm_catch2.h"

#include "zm_ffmpeg_decoder.h"

extern "C" {
#include <libavutil/pixdesc.h>
}

#include <filesystem>
#include <string>
#include <vector>

namespace {

// A fixture clip opened for reading, with its video stream found
struct Clip {
  AVFormatContext *format = nullptr;
  AVStream *video = nullptr;

  explicit Clip(const std::string &name) {
    const std::string path =
      (std::filesystem::path(ZM_SOURCE_DIR) / "tests" / "data" / "mp4" / name).string();
    if (avformat_open_input(&format, path.c_str(), nullptr, nullptr) < 0) {
      format = nullptr;
      return;
    }
    if (avformat_find_stream_info(format, nullptr) < 0)
      return;
    const int index = av_find_best_stream(format, AVMEDIA_TYPE_VIDEO, -1, -1, nullptr, 0);
    if (index >= 0)
      video = format->streams[index];
  }
  ~Clip() {
    if (format)
      avformat_close_input(&format);
  }
  bool Rewind() {
    return av_seek_frame(format, video->index, 0, AVSEEK_FLAG_BACKWARD) >= 0;
  }
};

struct Decoded {
  int packets = 0;
  std::vector<int64_t> pts;
  bool hardware_frame = false;   // a frame came back still on the device
  bool bad_size = false;         // a frame was not the stream's size
  int send_errors = 0;
  int last = 0;                  // what Receive() said once the clip ran out
};

// Reads the clip from where it stands and decodes every video packet
Decoded DecodeAll(Clip &clip, FFmpeg_Decoder &decoder) {
  Decoded out;
  auto receive = [&]() {
    while (true) {
      av_frame_ptr frame;
      const int ret = decoder.Receive(frame);
      if (ret <= 0)
        return ret;
      out.pts.push_back(frame->best_effort_timestamp);
      if (frame->hw_frames_ctx)
        out.hardware_frame = true;
      if (frame->width != clip.video->codecpar->width or frame->height != clip.video->codecpar->height)
        out.bad_size = true;
    }
  };

  av_packet_ptr packet{av_packet_alloc()};
  while (av_read_frame(clip.format, packet.get()) >= 0) {
    if (packet->stream_index == clip.video->index) {
      out.packets++;
      int sent = decoder.Send(packet.get());
      if (sent == 0) {
        // Full: take what is ready, then it has room
        receive();
        sent = decoder.Send(packet.get());
      }
      if (sent != 1)
        out.send_errors++;
      receive();
    }
    av_packet_unref(packet.get());
  }
  // No more input: the decoder hands over what it was holding back
  if (decoder.Send(nullptr) != 1)
    out.send_errors++;
  out.last = receive();
  return out;
}

// No picture in it: nothing was received, or it was never allocated
bool Blank(const av_frame_ptr &frame) {
  return !frame or !frame->buf[0];
}

bool Ascending(const std::vector<int64_t> &values) {
  for (size_t i = 1; i < values.size(); i++) {
    if (values[i] <= values[i - 1])
      return false;
  }
  return true;
}

AVCodecParameters *VideoParameters(enum AVCodecID id) {
  AVCodecParameters *par = avcodec_parameters_alloc();
  par->codec_type = AVMEDIA_TYPE_VIDEO;
  par->codec_id = id;
  par->width = 1280;
  par->height = 720;
  par->format = AV_PIX_FMT_YUV420P;
  return par;
}

}  // namespace

TEST_CASE("FFmpeg_Decoder decodes a clip opened from codec parameters", "[ffmpeg][ffmpeg_decoder]") {
  Clip clip("video-only.mp4");
  REQUIRE(clip.video);

  FFmpeg_Decoder decoder;
  REQUIRE_FALSE(decoder.IsOpen());
  REQUIRE(decoder.Open(clip.video->codecpar));
  REQUIRE(decoder.IsOpen());
  REQUIRE(decoder.context());
  REQUIRE(std::string(decoder.name()) == "h264");
  REQUIRE_FALSE(decoder.UsesHardware());

  Decoded decoded = DecodeAll(clip, decoder);
  // video-only.mp4 holds five frames
  REQUIRE(decoded.packets == 5);
  REQUIRE(decoded.send_errors == 0);
  REQUIRE(decoded.pts.size() == 5);
  REQUIRE(Ascending(decoded.pts));
  REQUIRE_FALSE(decoded.bad_size);
  REQUIRE(decoded.last == AVERROR_EOF);
}

TEST_CASE("FFmpeg_Decoder opened from a stream takes its frame rate and time base", "[ffmpeg][ffmpeg_decoder]") {
  Clip clip("video-only.mp4");
  REQUIRE(clip.video);

  FFmpeg_Decoder decoder;
  REQUIRE(decoder.Open(clip.video));
  REQUIRE(av_cmp_q(decoder.context()->framerate, clip.video->r_frame_rate) == 0);
  REQUIRE(av_cmp_q(decoder.context()->pkt_timebase, clip.video->time_base) == 0);
  REQUIRE(DecodeAll(clip, decoder).pts.size() == 5);

  SECTION("values given in the options win over the stream's") {
    FFmpeg_Decoder::Options options;
    options.framerate = {7, 1};
    options.time_base = {1, 1234};
    REQUIRE(decoder.Open(clip.video, options));
    REQUIRE(av_cmp_q(decoder.context()->framerate, AVRational{7, 1}) == 0);
    REQUIRE(av_cmp_q(decoder.context()->pkt_timebase, AVRational{1, 1234}) == 0);
  }
}

TEST_CASE("FFmpeg_Decoder returns reordered frames in display order", "[ffmpeg][ffmpeg_decoder]") {
  Clip clip("bframes.mp4");
  REQUIRE(clip.video);

  FFmpeg_Decoder decoder;
  REQUIRE(decoder.Open(clip.video));
  Decoded decoded = DecodeAll(clip, decoder);
  REQUIRE(decoded.packets > 0);
  REQUIRE(decoded.send_errors == 0);
  // Every packet comes out as a frame once the decoder is drained
  REQUIRE(static_cast<int>(decoded.pts.size()) == decoded.packets);
  REQUIRE(Ascending(decoded.pts));
}

TEST_CASE("FFmpeg_Decoder::Flush drops what the decoder holds and decodes again", "[ffmpeg][ffmpeg_decoder]") {
  Clip clip("bframes.mp4");
  REQUIRE(clip.video);

  FFmpeg_Decoder decoder;
  REQUIRE(decoder.Open(clip.video));

  // Feed it without receiving, so it is holding frames
  av_packet_ptr packet{av_packet_alloc()};
  int sent = 0;
  while (sent < 3 and av_read_frame(clip.format, packet.get()) >= 0) {
    if (packet->stream_index == clip.video->index and decoder.Send(packet.get()) == 1)
      sent++;
    av_packet_unref(packet.get());
  }
  REQUIRE(sent == 3);

  decoder.Flush();
  av_frame_ptr frame;
  REQUIRE(decoder.Receive(frame) == 0);
  REQUIRE(Blank(frame));

  REQUIRE(clip.Rewind());
  Decoded decoded = DecodeAll(clip, decoder);
  REQUIRE(decoded.send_errors == 0);
  REQUIRE(static_cast<int>(decoded.pts.size()) == decoded.packets);
}

TEST_CASE("FFmpeg_Decoder closes and opens again", "[ffmpeg][ffmpeg_decoder]") {
  Clip clip("video-only.mp4");
  REQUIRE(clip.video);

  FFmpeg_Decoder decoder;
  av_packet_ptr packet{av_packet_alloc()};
  av_frame_ptr frame;

  SECTION("a decoder that was never opened refuses work and closes quietly") {
    REQUIRE(decoder.Send(packet.get()) < 0);
    REQUIRE(decoder.Receive(frame) < 0);
    decoder.Flush();
    decoder.Close();
    REQUIRE_FALSE(decoder.IsOpen());
    REQUIRE(decoder.context() == nullptr);
    REQUIRE(std::string(decoder.name()).empty());
  }

  SECTION("after Close it is as if it was never opened, and Open works again") {
    REQUIRE(decoder.Open(clip.video));
    decoder.Close();
    REQUIRE_FALSE(decoder.IsOpen());
    REQUIRE(decoder.context() == nullptr);
    REQUIRE(decoder.Send(packet.get()) < 0);
    REQUIRE(decoder.Receive(frame) < 0);

    REQUIRE(decoder.Open(clip.video));
    REQUIRE(DecodeAll(clip, decoder).pts.size() == 5);
  }

  SECTION("Open on an open decoder replaces it") {
    REQUIRE(decoder.Open(clip.video));
    REQUIRE(decoder.Open(clip.video));
    REQUIRE(DecodeAll(clip, decoder).pts.size() == 5);
  }
}

TEST_CASE("FFmpeg_Decoder takes the thread count from the codec options", "[ffmpeg][ffmpeg_decoder]") {
  Clip clip("video-only.mp4");
  REQUIRE(clip.video);

  FFmpeg_Decoder decoder;
  REQUIRE(decoder.Open(clip.video));
  REQUIRE(decoder.context()->thread_count == 2);

  FFmpeg_Decoder::Options options;
  options.codec_options = "thread_count=1";
  REQUIRE(decoder.Open(clip.video, options));
  REQUIRE(decoder.context()->thread_count == 1);
  REQUIRE(DecodeAll(clip, decoder).pts.size() == 5);
}

TEST_CASE("FFmpeg_Decoder opens a codec that is not in the preferred list", "[ffmpeg][ffmpeg_decoder]") {
  if (!avcodec_find_decoder(AV_CODEC_ID_MPEG2VIDEO)) {
    WARN("mpeg2video decoder not present in this ffmpeg build; skipping");
    return;
  }
  AVCodecParameters *par = VideoParameters(AV_CODEC_ID_MPEG2VIDEO);
  FFmpeg_Decoder decoder;
  REQUIRE(decoder.Open(par));
  REQUIRE(std::string(decoder.name()) == "mpeg2video");

  // The packet time base reaches a decoder opened this way too
  FFmpeg_Decoder::Options options;
  options.time_base = {1, 90000};
  REQUIRE(decoder.Open(par, options));
  REQUIRE(av_cmp_q(decoder.context()->pkt_timebase, AVRational{1, 90000}) == 0);
  avcodec_parameters_free(&par);
}

TEST_CASE("FFmpeg_Decoder opens an audio decoder", "[ffmpeg][ffmpeg_decoder]") {
  // MP2 has a native decoder that needs nothing but its parameters
  if (!avcodec_find_decoder(AV_CODEC_ID_MP2)) {
    WARN("mp2 decoder not present in this ffmpeg build; skipping");
    return;
  }
  AVCodecParameters *par = avcodec_parameters_alloc();
  par->codec_type = AVMEDIA_TYPE_AUDIO;
  par->codec_id = AV_CODEC_ID_MP2;
  par->sample_rate = 48000;

  FFmpeg_Decoder::Options options;
  options.time_base = {1, 48000};
  // Asked for, but hardware decoding is for video
  options.hwaccel_name = "auto";
  FFmpeg_Decoder decoder;
  REQUIRE(decoder.Open(par, options));
  REQUIRE(decoder.context()->codec_type == AVMEDIA_TYPE_AUDIO);
  REQUIRE(decoder.context()->codec_id == AV_CODEC_ID_MP2);
  REQUIRE(av_cmp_q(decoder.context()->pkt_timebase, AVRational{1, 48000}) == 0);
  REQUIRE_FALSE(decoder.UsesHardware());
  avcodec_parameters_free(&par);
}

TEST_CASE("FFmpeg_Decoder::Receive reuses the frame it is given", "[ffmpeg][ffmpeg_decoder]") {
  Clip clip("video-only.mp4");
  REQUIRE(clip.video);
  FFmpeg_Decoder decoder;
  REQUIRE(decoder.Open(clip.video));

  // One frame object for the whole clip
  av_frame_ptr frame;
  av_packet_ptr packet{av_packet_alloc()};
  int frames = 0;
  int64_t last_pts = AV_NOPTS_VALUE;
  const AVFrame *kept = nullptr;
  auto take = [&]() {
    int ret;
    while ((ret = decoder.Receive(frame)) > 0) {
      REQUIRE_FALSE(Blank(frame));
      REQUIRE(frame->best_effort_timestamp > last_pts);
      last_pts = frame->best_effort_timestamp;
      frames++;
    }
    // Whatever it said, the frame does not keep the last picture
    REQUIRE(Blank(frame));
    if (!kept)
      kept = frame.get();
    REQUIRE(frame.get() == kept);
    return ret;
  };
  while (av_read_frame(clip.format, packet.get()) >= 0) {
    if (packet->stream_index == clip.video->index) {
      REQUIRE(decoder.Send(packet.get()) == 1);
      REQUIRE(take() == 0);
    }
    av_packet_unref(packet.get());
  }
  REQUIRE(decoder.Send(nullptr) == 1);
  REQUIRE(take() == AVERROR_EOF);
  REQUIRE(frames == 5);
}

TEST_CASE("FFmpeg_Decoder refuses what it cannot decode", "[ffmpeg][ffmpeg_decoder]") {
  FFmpeg_Decoder decoder;

  SECTION("no parameters, or no stream") {
    REQUIRE_FALSE(decoder.Open(static_cast<const AVCodecParameters *>(nullptr)));
    REQUIRE_FALSE(decoder.Open(static_cast<const AVStream *>(nullptr)));
    REQUIRE_FALSE(decoder.IsOpen());
  }

  SECTION("a codec with no decoder") {
    AVCodecParameters *par = VideoParameters(AV_CODEC_ID_NONE);
    REQUIRE_FALSE(decoder.Open(par));
    REQUIRE_FALSE(decoder.IsOpen());
    avcodec_parameters_free(&par);
  }

  SECTION("a failed Open closes the decoder that was open") {
    Clip clip("video-only.mp4");
    REQUIRE(clip.video);
    REQUIRE(decoder.Open(clip.video));
    REQUIRE_FALSE(decoder.Open(static_cast<const AVCodecParameters *>(nullptr)));
    REQUIRE_FALSE(decoder.IsOpen());
  }
}

TEST_CASE("FFmpeg_Decoder falls back to software when the hwaccel asked for is unknown", "[ffmpeg][ffmpeg_decoder]") {
  Clip clip("video-only.mp4");
  REQUIRE(clip.video);

  FFmpeg_Decoder::Options options;
  options.hwaccel_name = "nosuchaccel";
  FFmpeg_Decoder decoder;
  REQUIRE(decoder.Open(clip.video, options));
  REQUIRE_FALSE(decoder.UsesHardware());
  Decoded decoded = DecodeAll(clip, decoder);
  REQUIRE(decoded.pts.size() == 5);
  REQUIRE_FALSE(decoded.hardware_frame);
}

TEST_CASE("FFmpeg_Decoder with hwaccel auto hands back frames in system memory", "[ffmpeg][ffmpeg_decoder]") {
  // Runs with whatever this machine has. With a usable device the frames are
  // decoded on it and downloaded; without one this is software decoding. Either
  // way the caller gets every frame, and none is left on the device.
  Clip clip("video-only.mp4");
  REQUIRE(clip.video);

  FFmpeg_Decoder::Options options;
  options.hwaccel_name = "auto";
  FFmpeg_Decoder decoder;
  REQUIRE(decoder.Open(clip.video, options));
  Decoded decoded = DecodeAll(clip, decoder);
  // After decoding, the format on the context says where the frames were made
  const AVPixFmtDescriptor *made_as = av_pix_fmt_desc_get(decoder.context()->pix_fmt);
  const bool on_device = made_as and (made_as->flags & AV_PIX_FMT_FLAG_HWACCEL);
  INFO("device in use: " << decoder.UsesHardware() << ", frames decoded as "
       << (made_as ? made_as->name : "?") << (on_device ? " on the device" : " in software"));
  REQUIRE(decoded.send_errors == 0);
  REQUIRE(decoded.pts.size() == 5);
  REQUIRE_FALSE(decoded.hardware_frame);
  REQUIRE_FALSE(decoded.bad_size);
}
