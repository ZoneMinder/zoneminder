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

#include "zm_ffmpeg_decoder.h"

#include "zm_logger.h"

#include <utility>

FFmpeg_Decoder::~FFmpeg_Decoder() {
  Close();
}

bool FFmpeg_Decoder::Open(const AVCodecParameters *codecpar, const Options &options) {
  Close();
  if (!codecpar) {
    Warning("No codec parameters to open a decoder for %s", options.label.c_str());
    return false;
  }
  if (codecpar->codec_id == AV_CODEC_ID_NONE) {
    // A data stream, say. Not worth a warning: the caller knows what it asked for.
    Debug(1, "Nothing to decode in a stream of %s with no codec",
          options.label.c_str());
    return false;
  }

  if (codecpar->codec_type == AVMEDIA_TYPE_VIDEO) {
    context_ = open_video_decoder(codecpar, options.framerate, options.time_base,
                                  options.decoder_name, options.hwaccel_name, options.hwaccel_device,
                                  options.codec_options, options.label,
                                  hw_pix_fmt_, hw_device_ctx_);
  } else {
    context_ = open_fallback_decoder(codecpar);
    if (context_ and options.time_base.num)
      context_->pkt_timebase = options.time_base;
  }
  if (!context_) {
    // A device may have been made for a decoder that then failed to open
    Close();
    return false;
  }
  return true;
}

bool FFmpeg_Decoder::Open(const AVStream *stream, const Options &options) {
  if (!stream) {
    Close();
    Warning("No stream to open a decoder for %s", options.label.c_str());
    return false;
  }
  Options from_stream = options;
  if (!from_stream.framerate.num)
    from_stream.framerate = stream->r_frame_rate;
  if (!from_stream.time_base.num)
    from_stream.time_base = stream->time_base;
  return Open(stream->codecpar, from_stream);
}

void FFmpeg_Decoder::Close() {
  // Order matters: the context holds a reference to the device, and its opaque
  // points at hw_pix_fmt_. Free the context first so nothing reads either
  // afterwards.
  if (context_)
    avcodec_free_context(&context_);
  context_ = nullptr;
  if (hw_device_ctx_)
    av_buffer_unref(&hw_device_ctx_);
  hw_device_ctx_ = nullptr;
  hw_pix_fmt_ = AV_PIX_FMT_NONE;
}

const char *FFmpeg_Decoder::name() const {
  return (context_ and context_->codec) ? context_->codec->name : "";
}

int FFmpeg_Decoder::Send(const AVPacket *packet) {
  if (!context_)
    return AVERROR(EINVAL);
  const int ret = avcodec_send_packet(context_, packet);
  if (ret == AVERROR(EAGAIN))
    return 0;
  return ret < 0 ? ret : 1;
}

int FFmpeg_Decoder::Receive(av_frame_ptr &frame) {
  if (!context_)
    return AVERROR(EINVAL);
  if (!frame) {
    frame.reset(av_frame_alloc());
    if (!frame)
      return AVERROR(ENOMEM);
  }
  // Clears the frame before it fills it, so a reused one never keeps an old picture
  int ret = avcodec_receive_frame(context_, frame.get());
  if (ret == AVERROR(EAGAIN))
    return 0;
  if (ret < 0)
    return ret;

#if HAVE_LIBAVUTIL_HWCONTEXT_H
#if LIBAVCODEC_VERSION_CHECK(57, 89, 0, 89, 0)
  if (frame->hw_frames_ctx) {
    // Download at once, while the context is valid. A delay between decode and
    // transfer upsets some drivers, and holding the surface would run the
    // device's pool dry.
    av_frame_ptr downloaded{av_frame_alloc()};
    if (!downloaded)
      return AVERROR(ENOMEM);
    ret = av_hwframe_transfer_data(downloaded.get(), frame.get(), 0);
    if (ret < 0) {
      Error("Unable to download a frame from the %s decoder's device: %s",
            name(), av_make_error_string(ret).c_str());
      av_frame_unref(frame.get());
      return ret;
    }
    ret = av_frame_copy_props(downloaded.get(), frame.get());
    if (ret < 0)
      Warning("Failed to copy frame props: %s", av_make_error_string(ret).c_str());
    // The surface goes back to the device's pool here
    frame = std::move(downloaded);
  }
#endif
#endif

  return 1;
}

void FFmpeg_Decoder::Flush() {
  if (context_)
    avcodec_flush_buffers(context_);
}
