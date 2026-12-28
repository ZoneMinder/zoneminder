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

#include "zm_config.h"
#include "zm_ffmpeg.h"
#include "zm_ffmpeg_camera.h"
#include "zm_monitor.h"

#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <memory>
#include <string>
#include <unistd.h>
#include <vector>

// With a Second Path, FfmpegCamera borrows the secondary input's format context
// and audio codec context from the FFmpeg_Input that owns them. ~Camera() used
// to free the format context again after FFmpeg_Input had closed it, which
// crashed zmc on shutdown in avformat_free_context (#5564). A reconnect
// (PrimeCapture) left the audio codec context pointing at freed memory, so the
// next Close() freed it a second time if the Second Path then failed to open.

namespace {

// Monitor() builds Images, which read the font path from config.
void EnsureConfig() {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
}

constexpr int kWidth = 16;
constexpr int kHeight = 16;

std::string TempPath(const char *suffix) {
  char tmpl[] = "/tmp/zm_second_input_XXXXXX";
  int fd = mkstemp(tmpl);
  REQUIRE(fd >= 0);
  close(fd);
  unlink(tmpl);
  return std::string(tmpl) + suffix;
}

void WritePacket(AVFormatContext *oc, AVPacket *pkt, AVRational from) {
  pkt->stream_index = 0;
  av_packet_rescale_ts(pkt, from, oc->streams[0]->time_base);
  REQUIRE(av_interleaved_write_frame(oc, pkt) >= 0);
}

void FinishFile(AVFormatContext *oc) {
  REQUIRE(av_write_trailer(oc) >= 0);
  avio_closep(&oc->pb);
  avformat_free_context(oc);
}

// A short MJPEG clip: MJPEG is in ZM's decoder table and FFmpeg always has its encoder.
void WriteVideo(const std::string &path) {
  AVFormatContext *oc = nullptr;
  REQUIRE(avformat_alloc_output_context2(&oc, nullptr, nullptr, path.c_str()) >= 0);
  const AVCodec *codec = avcodec_find_encoder(AV_CODEC_ID_MJPEG);
  REQUIRE(codec);
  AVCodecContext *enc = avcodec_alloc_context3(codec);
  enc->width = kWidth;
  enc->height = kHeight;
  enc->pix_fmt = AV_PIX_FMT_YUVJ420P;
  enc->time_base = {1, 10};
  REQUIRE(avcodec_open2(enc, codec, nullptr) >= 0);
  AVStream *st = avformat_new_stream(oc, nullptr);
  REQUIRE(st);
  REQUIRE(avcodec_parameters_from_context(st->codecpar, enc) >= 0);
  st->time_base = enc->time_base;
  REQUIRE(avio_open(&oc->pb, path.c_str(), AVIO_FLAG_WRITE) >= 0);
  REQUIRE(avformat_write_header(oc, nullptr) >= 0);

  AVFrame *frame = av_frame_alloc();
  frame->width = kWidth;
  frame->height = kHeight;
  frame->format = enc->pix_fmt;
  REQUIRE(av_frame_get_buffer(frame, 0) >= 0);
  AVPacket *pkt = av_packet_alloc();
  for (int i = 0; i <= 10; i++) {
    if (i < 10) {
      REQUIRE(av_frame_make_writable(frame) >= 0);
      for (int plane = 0; plane < 3; plane++) {
        int rows = plane ? kHeight / 2 : kHeight;
        for (int y = 0; y < rows; y++) memset(frame->data[plane] + y * frame->linesize[plane], 0x80, frame->linesize[plane]);
      }
      frame->pts = i;
      REQUIRE(avcodec_send_frame(enc, frame) >= 0);
    } else {
      REQUIRE(avcodec_send_frame(enc, nullptr) >= 0);
    }
    while (avcodec_receive_packet(enc, pkt) == 0) {
      WritePacket(oc, pkt, enc->time_base);
      av_packet_unref(pkt);
    }
  }
  av_packet_free(&pkt);
  av_frame_free(&frame);
  avcodec_free_context(&enc);
  FinishFile(oc);
}

// A short PCM clip, which needs no encoder.
void WriteAudio(const std::string &path) {
  constexpr int kSamples = 800;
  AVFormatContext *oc = nullptr;
  REQUIRE(avformat_alloc_output_context2(&oc, nullptr, nullptr, path.c_str()) >= 0);
  AVStream *st = avformat_new_stream(oc, nullptr);
  REQUIRE(st);
  st->codecpar->codec_type = AVMEDIA_TYPE_AUDIO;
  st->codecpar->codec_id = AV_CODEC_ID_PCM_S16LE;
  st->codecpar->sample_rate = 8000;
#if LIBAVUTIL_VERSION_CHECK(57, 28, 100, 28, 0)
  av_channel_layout_default(&st->codecpar->ch_layout, 1);
#else
  st->codecpar->channels = 1;
  st->codecpar->channel_layout = AV_CH_LAYOUT_MONO;
#endif
  st->codecpar->bits_per_coded_sample = 16;
  st->codecpar->block_align = 2;
  st->time_base = {1, 8000};
  REQUIRE(avio_open(&oc->pb, path.c_str(), AVIO_FLAG_WRITE) >= 0);
  REQUIRE(avformat_write_header(oc, nullptr) >= 0);
  for (int i = 0; i < 10; i++) {
    AVPacket *pkt = av_packet_alloc();
    REQUIRE(av_new_packet(pkt, kSamples * 2) == 0);
    memset(pkt->data, 0, kSamples * 2);
    pkt->pts = pkt->dts = i * kSamples;
    pkt->duration = kSamples;
    WritePacket(oc, pkt, AVRational{1, 8000});
    av_packet_free(&pkt);
  }
  FinishFile(oc);
}

class SecondPathMonitor : public Monitor {
 public:
  explicit SecondPathMonitor(const std::string &p_second_path) : Monitor() {
    second_path = p_second_path;
    decoder_name = "";
    wallclock_timestamps = false;
    importance = 0;
  }
};

std::unique_ptr<FfmpegCamera> MakeCamera(const Monitor *monitor, const std::string &path) {
  return std::unique_ptr<FfmpegCamera>(new FfmpegCamera(
      monitor, path, monitor->GetSecondPath(), "", "", "", "",
      kWidth, kHeight, ZM_COLOUR_RGB24, -1, -1, -1, -1,
      true, true, "", ""));
}

struct Files {
  std::string video = TempPath(".avi");
  std::string audio = TempPath(".wav");
  Files() {
    WriteVideo(video);
    WriteAudio(audio);
  }
  ~Files() {
    unlink(video.c_str());
    unlink(audio.c_str());
  }
};

}  // namespace

TEST_CASE("FfmpegCamera with a Second Path frees the secondary input once", "[FfmpegCamera]") {
  EnsureConfig();
  FFMPEGInit();
  Files files;
  SecondPathMonitor monitor(files.audio);

  SECTION("destroying the camera after priming") {
    auto camera = MakeCamera(&monitor, files.video);
    REQUIRE(camera->PrimeCapture() > 0);
    REQUIRE(camera->getAudioStream() != nullptr);
    camera.reset();
  }

  SECTION("priming again, as a reconnect does, then destroying the camera") {
    auto camera = MakeCamera(&monitor, files.video);
    REQUIRE(camera->PrimeCapture() > 0);
    REQUIRE(camera->PrimeCapture() > 0);
    REQUIRE(camera->getAudioStream() != nullptr);
    camera.reset();
  }

  SECTION("a reconnect where the Second Path no longer opens, then destroying the camera") {
    auto camera = MakeCamera(&monitor, files.video);
    REQUIRE(camera->PrimeCapture() > 0);
    REQUIRE(camera->getAudioStream() != nullptr);
    unlink(files.audio.c_str());
    REQUIRE(camera->PrimeCapture() > 0);
    REQUIRE(camera->getAudioStream() == nullptr);
    camera.reset();
  }

  SECTION("a Second Path that fails to open leaves no audio stream behind") {
    SecondPathMonitor bad_monitor(files.audio + ".missing");
    auto camera = MakeCamera(&bad_monitor, files.video);
    REQUIRE(camera->PrimeCapture() > 0);
    REQUIRE(camera->getAudioStream() == nullptr);
    camera.reset();
  }
}
