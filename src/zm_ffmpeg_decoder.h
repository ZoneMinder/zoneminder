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

#ifndef ZM_FFMPEG_DECODER_H
#define ZM_FFMPEG_DECODER_H

#include "zm_ffmpeg.h"

#include <string>

// A decoder, and everything that has to live as long as it does.
//
//   FFmpeg_Decoder decoder;
//   if (!decoder.Open(stream)) return;
//   decoder.Send(packet);
//   av_frame_ptr frame;
//   while (decoder.Receive(frame) > 0) { ... }
//
// For video, Open() picks the decoder the way open_video_decoder() does: the
// preferred decoders for the codec in order, hardware decoding if it was asked
// for and can be had, then whatever decoder this ffmpeg build has. Anything
// else, such as audio, gets the decoder this ffmpeg build has for it.
//
// The object owns the codec context, the hardware device, and the hardware
// pixel format the context points at, and frees them in the order they need.
// It cannot be copied or moved, because the context holds a pointer into it.
//
// Not thread safe: use one from one thread at a time.
class FFmpeg_Decoder {
 public:
  struct Options {
    // The first four apply to video only.
    // A decoder by name, or "" or "auto" for the preferred ones in order
    std::string decoder_name;
    // "" for none, "auto" to probe, or a comma separated list of device types
    // tried in order, such as "cuda,vaapi"
    std::string hwaccel_name;
    // The device to open, such as /dev/dri/renderD128. "" for the default.
    std::string hwaccel_device;
    // Codec options as key=value, as in a monitor's Options. thread_count is
    // read from here; without it the decoder gets two threads.
    std::string codec_options;
    // Names the source in log lines
    std::string label;
    // The time base of the packets that will be sent, and for video the frame
    // rate. Each is set on the context when given. Open(const AVStream *)
    // takes whichever is left at 0 from the stream.
    AVRational time_base = {0, 1};
    AVRational framerate = {0, 1};
  };

  FFmpeg_Decoder() = default;
  ~FFmpeg_Decoder();
  FFmpeg_Decoder(const FFmpeg_Decoder &) = delete;
  FFmpeg_Decoder &operator=(const FFmpeg_Decoder &) = delete;

  // Both close whatever was open first, and leave the decoder closed when
  // they return false.
  bool Open(const AVCodecParameters *codecpar, const Options &options);
  bool Open(const AVStream *stream, const Options &options);
  bool Open(const AVCodecParameters *codecpar) { return Open(codecpar, Options()); }
  bool Open(const AVStream *stream) { return Open(stream, Options()); }
  void Close();
  bool IsOpen() const { return context_ != nullptr; }

  // Hands a packet to the decoder. nullptr says there is no more input, after
  // which Receive() returns the frames held back and then AVERROR_EOF.
  // Returns 1 when taken, 0 when the decoder is full and Receive() must be
  // called first, and an AVERROR below 0 otherwise.
  int Send(const AVPacket *packet);
  // Takes the next decoded frame. A frame decoded on a hardware device is
  // downloaded, so the caller always gets one in system memory.
  // Returns 1 with a frame, 0 when the decoder needs more input, and an
  // AVERROR below 0 otherwise.
  // frame is allocated if it is empty and reused if it is not, so one can be
  // kept across calls. It holds a picture only when 1 is returned. A frame
  // downloaded from a device is a new one that replaces it.
  int Receive(av_frame_ptr &frame);
  // Drops everything the decoder holds, for a seek or a break in the stream
  void Flush();

  // nullptr when closed
  AVCodecContext *context() const { return context_; }
  // The decoder in use, such as "h264". "" when closed.
  const char *name() const;
  // Whether a hardware device is attached. A stream the device turns out not
  // to handle is still decoded in software.
  bool UsesHardware() const { return context_ and context_->hw_device_ctx; }

 private:
  AVCodecContext *context_ = nullptr;
  // The context's opaque pointer points here, so it must outlive the context
  AVPixelFormat hw_pix_fmt_ = AV_PIX_FMT_NONE;
  AVBufferRef *hw_device_ctx_ = nullptr;
};

#endif  // ZM_FFMPEG_DECODER_H
