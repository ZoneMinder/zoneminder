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

#include "zm_ffmpeg.h"
#include "zm_keyframe_size.h"

#include <string>
#include <vector>

namespace {

// Feeds every video packet of a file to a watcher. Returns the index of each
// packet that was reported as a change, and how many packets there were.
struct Watched {
  std::vector<int> changes;
  int packets = 0;
};

Watched WatchFile(const std::string &path) {
  AVFormatContext *input = nullptr;
  REQUIRE(avformat_open_input(&input, path.c_str(), nullptr, nullptr) == 0);
  REQUIRE(avformat_find_stream_info(input, nullptr) >= 0);
  const int stream = av_find_best_stream(input, AVMEDIA_TYPE_VIDEO, -1, -1, nullptr, 0);
  REQUIRE(stream >= 0);

  KeyframeSizeWatcher watcher;
  watcher.Open(input->streams[stream]->codecpar);
  Watched result;
  av_packet_ptr packet{av_packet_alloc()};
  while (av_read_frame(input, packet.get()) >= 0) {
    if (packet->stream_index == stream) {
      if (watcher.Changed(packet.get())) result.changes.push_back(result.packets);
      result.packets++;
    }
    av_packet_unref(packet.get());
  }
  avformat_close_input(&input);
  return result;
}

}  // namespace

TEST_CASE("A keyframe at a new size is noticed", "[KeyframeSize]") {
  // Ten packets at 160x120 then ten at 320x240, a keyframe every five. The mp4s
  // hold the same packets length-prefixed, as most containers do.
  const char *path = GENERATE("data/size-change/change.h264", "data/size-change/change.hevc",
                              "data/size-change/change-h264.mp4", "data/size-change/change-hevc.mp4");
  CAPTURE(path);
  const Watched watched = WatchFile(path);
  REQUIRE(watched.packets == 20);
  REQUIRE_FALSE(watched.changes.empty());
  CHECK(watched.changes.front() == 10);
}

TEST_CASE("A steady stream is never reported as changed", "[KeyframeSize]") {
  // mp4 packets are length-prefixed, with the headers in extradata
  const char *path = GENERATE("data/mp4/video-only.mp4", "data/mp4/hevc-gop.mp4", "data/mp4/bframes.mp4");
  CAPTURE(path);
  const Watched watched = WatchFile(path);
  CHECK(watched.packets > 0);
  CHECK(watched.changes.empty());
}

TEST_CASE("A codec with no parser is never reported as changed", "[KeyframeSize]") {
  AVCodecParameters *par = avcodec_parameters_alloc();
  par->codec_type = AVMEDIA_TYPE_VIDEO;
  par->codec_id = AV_CODEC_ID_RAWVIDEO;
  par->width = 160;
  par->height = 120;
  KeyframeSizeWatcher watcher;
  watcher.Open(par);
  avcodec_parameters_free(&par);

  av_packet_ptr packet{av_packet_alloc()};
  REQUIRE(av_new_packet(packet.get(), 64) == 0);
  packet->flags |= AV_PKT_FLAG_KEY;
  CHECK_FALSE(watcher.Changed(packet.get()));
  av_packet_unref(packet.get());
}

TEST_CASE("A watcher that was never opened reports nothing", "[KeyframeSize]") {
  KeyframeSizeWatcher watcher;
  av_packet_ptr packet{av_packet_alloc()};
  packet->flags |= AV_PKT_FLAG_KEY;
  CHECK_FALSE(watcher.Changed(packet.get()));
}
