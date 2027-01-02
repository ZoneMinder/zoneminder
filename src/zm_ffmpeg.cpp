/*
 * ZoneMinder FFMPEG implementation, $Date$, $Revision$
 * Copyright (C) 2001-2008 Philip Coombes
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
*/

#include "zm_ffmpeg.h"

#include "zm_logger.h"
#include "zm_pixformat.h"
#include "zm_rgb.h"
#include "zm_utils.h"

#include <algorithm>
#include <cmath>
#include <cerrno>
#include <climits>
#include <cstdlib>

extern "C" {
#include <libavutil/eval.h>
#include <libavdevice/version.h>
#include <libavutil/pixdesc.h>
}
#include <dlfcn.h>

#include <atomic>
#include <chrono>
#include <mutex>
#include <set>

/*
      AVCodecID codec_id;
      const char *codec_codec;
      const char *codec_name;
      enum AVPixelFormat sw_pix_fmt;
      enum AVPixelFormat hw_pix_fmt;
      AVHWDeviceType hwdevice_type;
      const char *hwdevice_default
      const char *options_default
      */

// Decoders only. A name here must be resolvable by avcodec_find_decoder_by_name:
// encoder-only names (av1_vaapi, hevc_vaapi, libx265, libsvtav1 were all listed
// here once) are skipped silently at runtime, so they look like hardware support
// and provide none.
//
// VAAPI deliberately has no entry. There is no hevc_vaapi/av1_vaapi decoder in
// ffmpeg; VAAPI attaches to the ordinary decoder through hw_device_ctx and
// get_format. Only backends with their own named decoder -- e.g. v4l2m2m, cuvid,
// qsv -- belong in this table.
static CodecData dec_codecs[] = {
  { AV_CODEC_ID_AV1, "av1", "libaom-av1", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_MJPEG, "mjpeg", "mjpeg", AV_PIX_FMT_YUVJ422P, AV_PIX_FMT_YUVJ422P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_H264, "h264", "h264", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_H264, "h264", "h264_v4l2m2m", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_H265, "hevc", "hevc", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_H265, "hevc", "hevc_v4l2m2m", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_H265, "hevc", "hevc_cuvid", AV_PIX_FMT_YUV420P, AV_PIX_FMT_NV12, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_H264, "h264", "h264_cuvid", AV_PIX_FMT_YUV420P, AV_PIX_FMT_NV12, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_MPEG4, "mpeg4", "mpeg4", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
#if HAVE_LIBAVUTIL_HWCONTEXT_H && LIBAVCODEC_VERSION_CHECK(57, 107, 0, 107, 0)
  { AV_CODEC_ID_H264, "h264", "h264_qsv", AV_PIX_FMT_YUV420P, AV_PIX_FMT_QSV, AV_HWDEVICE_TYPE_QSV, nullptr, nullptr },
  { AV_CODEC_ID_H265, "hevc", "hevc_qsv", AV_PIX_FMT_YUV420P, AV_PIX_FMT_QSV, AV_HWDEVICE_TYPE_QSV, nullptr, nullptr },
#endif
};

static CodecData enc_codecs[] = {
#if HAVE_LIBAVUTIL_HWCONTEXT_H && LIBAVCODEC_VERSION_CHECK(57, 107, 0, 107, 0)
  { AV_CODEC_ID_H265, "hevc", "hevc_vaapi", AV_PIX_FMT_NV12, AV_PIX_FMT_VAAPI, AV_HWDEVICE_TYPE_VAAPI, nullptr, nullptr },
  { AV_CODEC_ID_H265, "hevc", "hevc_qsv", AV_PIX_FMT_YUV420P, AV_PIX_FMT_QSV, AV_HWDEVICE_TYPE_QSV, nullptr, nullptr },
  { AV_CODEC_ID_H265, "hevc", "hevc_nvenc", AV_PIX_FMT_NV12, AV_PIX_FMT_NV12, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_H264, "h264", "h264_vaapi", AV_PIX_FMT_NV12, AV_PIX_FMT_VAAPI, AV_HWDEVICE_TYPE_VAAPI, nullptr, nullptr },
  { AV_CODEC_ID_H264, "h264", "h264_qsv", AV_PIX_FMT_YUV420P, AV_PIX_FMT_QSV, AV_HWDEVICE_TYPE_QSV, nullptr, nullptr },
  { AV_CODEC_ID_H264, "h264", "h264_nvenc", AV_PIX_FMT_NV12, AV_PIX_FMT_NV12, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_H264, "h264", "h264_omx", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P,  AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_H264, "h264", "h264_v4l2m2m", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P,  AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_AV1, "av1", "av1_qsv", AV_PIX_FMT_YUV420P, AV_PIX_FMT_QSV, AV_HWDEVICE_TYPE_QSV, nullptr, nullptr },
  { AV_CODEC_ID_AV1, "av1", "av1_vaapi", AV_PIX_FMT_YUV420P, AV_PIX_FMT_VAAPI, AV_HWDEVICE_TYPE_VAAPI, nullptr, nullptr },
  { AV_CODEC_ID_AV1, "av1", "av1_nvenc", AV_PIX_FMT_NV12, AV_PIX_FMT_NV12, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_VP9, "vp9", "vp9_qsv", AV_PIX_FMT_YUV420P, AV_PIX_FMT_QSV, AV_HWDEVICE_TYPE_QSV, nullptr, nullptr },
#endif
  { AV_CODEC_ID_H265, "hevc", "libx265", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_H264, "h264", "h264", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_H264, "h264", "libx264", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_MJPEG, "mjpeg", "mjpeg", AV_PIX_FMT_YUVJ420P, AV_PIX_FMT_YUVJ420P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_VP9, "vp9", "libvpx-vp9", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_AV1, "av1", "libsvtav1", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
  { AV_CODEC_ID_AV1, "av1", "libaom-av1", AV_PIX_FMT_YUV420P, AV_PIX_FMT_YUV420P, AV_HWDEVICE_TYPE_NONE, nullptr, nullptr },
};

// libaom-av1 is not viable for live capture; it runs at <2 fps even at 640x480
// and triggers internal asserts when the encoder backs up. Pass over it during
// auto selection; an explicit Encoder choice still uses it.
bool encoder_excluded_from_auto(const std::string &codec_name, const std::string &wanted_encoder) {
  const bool automatic = wanted_encoder.empty() or wanted_encoder == "auto";
  return automatic and codec_name == "libaom-av1";
}

AVRational svtav1_framerate(AVRational in_rate) {
  constexpr double kSvtAv1MaxFps = 240.0;
  if (in_rate.num <= 0 or in_rate.den <= 0 or av_q2d(in_rate) > kSvtAv1MaxFps)
    return AVRational{25, 1};
  return in_rate;
}

std::list<const CodecData*> get_encoder_data(const std::string &wanted_codec, const std::string &wanted_encoder) {
  std::list<const CodecData*> results;

  for (unsigned int i = 0; i < sizeof(enc_codecs) / sizeof(*enc_codecs); i++) {
    const CodecData *chosen_codec_data = &enc_codecs[i];
    if (wanted_encoder != "" and wanted_encoder != "auto") {
      if (wanted_encoder != enc_codecs[i].codec_name) {
        Debug(1, "Not the right codec name %s != %s", enc_codecs[i].codec_name, wanted_encoder.c_str());
        continue;
      } else {
        Debug(1, "Have the right codec name %s == %s", enc_codecs[i].codec_name, wanted_encoder.c_str());
      }
    }
    if ((!wanted_codec.empty() and (wanted_codec != "auto")) and (enc_codecs[i].codec_codec != wanted_codec)) {
      Debug(1, "Not the right codec id %s != %s for %s",
          chosen_codec_data->codec_codec,
          wanted_codec.c_str(),
          chosen_codec_data->codec_name
          );
      continue;
    } else {
      Debug(1, "Have the right codec id %s == %s for %s",
          chosen_codec_data->codec_codec,
          wanted_codec.c_str(),
          chosen_codec_data->codec_name
          );
    }
    const AVCodec *codec = avcodec_find_encoder_by_name(chosen_codec_data->codec_name);
    if (!codec) {
      Debug(1, "Didn't find codec for %s", chosen_codec_data->codec_name);
      continue;
    }
    if (encoder_excluded_from_auto(chosen_codec_data->codec_name, wanted_encoder)) {
      Debug(1, "Skipping %s in auto mode (not real-time viable)", chosen_codec_data->codec_name);
      continue;
    }
    results.push_back(chosen_codec_data);
  }
  return results;
}

std::list<const CodecData*> get_decoder_data(int wanted_codec, const std::string &wanted_decoder) {
  std::list<const CodecData*> results;

  for (unsigned int i = 0; i < sizeof(dec_codecs) / sizeof(*dec_codecs); i++) {
    const CodecData *chosen_codec_data = &dec_codecs[i];
    if (!wanted_decoder.empty() and wanted_decoder != "auto") {
      if (wanted_decoder != chosen_codec_data->codec_name) {
        Debug(1, "Not the right codec name %s != %s", chosen_codec_data->codec_name, wanted_decoder.c_str());
        continue;
      }
    }
    if (wanted_codec and (chosen_codec_data->codec_id != wanted_codec)) {
      Debug(1, "Not the right codec id %d %s != wanted %d %s for %s",
          chosen_codec_data->codec_id,
          avcodec_get_name(chosen_codec_data->codec_id),
          wanted_codec,
          avcodec_get_name((AVCodecID)wanted_codec),
          chosen_codec_data->codec_name
          );
      continue;
    }
    const AVCodec *codec = avcodec_find_decoder_by_name(chosen_codec_data->codec_name);
    if (!codec) {
      Debug(1, "Didn't find codec for %s", chosen_codec_data->codec_name);
      continue;
    }
    results.push_back(chosen_codec_data);
  }
  return results;
}

AVCodecContext *open_fallback_decoder(const AVCodecParameters *codecpar, const AVCodec **codec_out) {
  const AVCodec *codec = avcodec_find_decoder(codecpar->codec_id);
  if (!codec) {
    Debug(1, "No fallback decoder available for codec %s",
        avcodec_get_name(codecpar->codec_id));
    return nullptr;
  }
  Debug(1, "Trying fallback decoder %s for codec %s",
      codec->name, avcodec_get_name(codecpar->codec_id));
  AVCodecContext *ctx = avcodec_alloc_context3(codec);
  if (!ctx) {
    Error("Failed to allocate context for fallback decoder %s", codec->name);
    return nullptr;
  }
  int ret = avcodec_parameters_to_context(ctx, codecpar);
  if (ret < 0) {
    Error("Could not copy codec parameters (error '%s')", av_make_error_string(ret).c_str());
    avcodec_free_context(&ctx);
    return nullptr;
  }
  zm_dump_codec(ctx);
  ret = avcodec_open2(ctx, codec, nullptr);
  if (ret < 0) {
    Error("Could not open fallback decoder %s (error '%s')",
        codec->name, av_make_error_string(ret).c_str());
    avcodec_free_context(&ctx);
    return nullptr;
  }
  if (codec_out) *codec_out = codec;
  return ctx;
}

#if HAVE_LIBAVUTIL_HWCONTEXT_H
#if LIBAVCODEC_VERSION_CHECK(57, 89, 0, 89, 0)

// Callback to select hardware pixel format.
// ctx->opaque must point to an AVPixelFormat containing the desired hw format.
AVCodecContext *open_video_decoder(
    const AVCodecParameters *codecpar,
    AVRational framerate,
    AVRational pkt_timebase,
    const std::string &decoder_name,
    const std::string &hwaccel_name,
    const std::string &hwaccel_device,
    const std::string &options,
    const std::string &label,
    AVPixelFormat &hw_pix_fmt,
    AVBufferRef *&hw_device_ctx) {
  const AVCodec *codec = nullptr;
  AVCodecContext *ctx = nullptr;
  // Was a camera member, but only ever read at the gate below and cleared
  // when a candidate's hwaccel fails, so the next codec attempt does not
  // retry it. Nothing outside the open read it.
  bool use_hwaccel = true;
  AVDictionary *opts = nullptr;
  int ret = 0;
  std::list<const CodecData *>codec_data = get_decoder_data(codecpar->codec_id, decoder_name.c_str());
  if (codec_data.size() == 0 and (!decoder_name.empty() and (decoder_name != "auto"))) {
    Warning("No decoder for codec %d found with name %s. Trying auto.", codecpar->codec_id, decoder_name.c_str());
    codec_data = get_decoder_data(codecpar->codec_id, "auto");
  }

  for (auto it = codec_data.begin(); it != codec_data.end(); it ++) {
    const CodecData *chosen_codec_data = *it;
    Debug(1, "Found codec %s", chosen_codec_data->codec_name);

    codec = avcodec_find_decoder_by_name(chosen_codec_data->codec_name);

    if (!codec) {
      codec = avcodec_find_decoder(codecpar->codec_id);
      if (!codec) {
        // Try and get the codec from the codec context
        Error("Can't find codec for video stream from %s", label.c_str());
        continue;
      }
    }

    ctx = avcodec_alloc_context3(codec);
    ret = avcodec_parameters_to_context(ctx, codecpar);
    if (ret < 0) {
      Error("Could not copy codec parameters (error '%s')", av_make_error_string(ret).c_str());
      avcodec_free_context(&ctx);
      continue;
    }
    ctx->framerate = framerate;
    if (pkt_timebase.num)
      ctx->pkt_timebase = pkt_timebase;
    ctx->sw_pix_fmt = chosen_codec_data->sw_pix_fmt;

    // libavcodec defaults thread_count to 1, making software 1080p H.264
    // decode hit ~60ms/frame and saturate a core per camera.  Default to 2
    // frame-threads instead.  User can override (including 0 = auto) via
    // thread_count in monitor Options.
    ctx->thread_count = 2;
    ctx->thread_type = FF_THREAD_FRAME | FF_THREAD_SLICE;

    // Set default options for this codec
    if (chosen_codec_data->options_defaults) {
      AVDictionary *opts_defaults = nullptr;
      av_dict_parse_string(&opts_defaults, chosen_codec_data->options_defaults, "=", ",", 0);
      AVDictionaryEntry *e = nullptr;
      while ((e = av_dict_get(opts_defaults, "", e, AV_DICT_IGNORE_SUFFIX)) != nullptr) {
        const AVDictionaryEntry *entry = av_dict_get(opts, e->key, nullptr, AV_DICT_MATCH_CASE);
        if (!entry) {
          int ret;
          if ((ret = av_dict_set(&opts, e->key, e->value, 0)) < 0) {
            Error("Couldn't set default Option %s set to %s", e->key, e->value);
          }
          Debug(1, "Option %s set to %s from default", e->key, e->value);
        }
      }
      av_dict_free(&opts_defaults);
    }

    //Set user-specified options, which may override codec defaults
    if (!options.empty()) {
      av_dict_parse_string(&opts, options.c_str(), "=", kOptionSeparators, 0);
      const AVDictionaryEntry *entry = av_dict_get(opts, "thread_count", nullptr, AV_DICT_MATCH_CASE);
      if (entry) {
        char *end = nullptr;
        errno = 0;
        const unsigned long threads = strtoul(entry->value, &end, 10);
        if (end == entry->value || *end != '\0' || errno != 0 || threads > INT_MAX) {
          Warning("Ignoring invalid thread_count '%s', keeping %d", entry->value, ctx->thread_count);
        } else {
          ctx->thread_count = static_cast<int>(threads);
          Debug(1, "Setting codec thread_count to %d", ctx->thread_count);
        }
        av_dict_set(&opts, "thread_count", nullptr, AV_DICT_MATCH_CASE);
      }
      // reorder_queparse for avforpts, mOpcodec
      av_dict_set(&opts, "reorder_queue_size", nullptr, AV_DICT_MATCH_CASE);
      av_dict_set(&opts, "probesize", nullptr, AV_DICT_MATCH_CASE);
      // loop / realtime (re) are consumed by FfmpegCamera, not the decoder;
      // strip them so avcodec_open2 doesn't report them as unrecognized.
      av_dict_set(&opts, "loop", nullptr, AV_DICT_MATCH_CASE);
      av_dict_set(&opts, "realtime", nullptr, AV_DICT_MATCH_CASE);
      av_dict_set(&opts, "re", nullptr, AV_DICT_MATCH_CASE);
    }

    if (use_hwaccel && (hwaccel_name != "")) {
#if HAVE_LIBAVUTIL_HWCONTEXT_H
      // 3.2 doesn't seem to have all the bits in place, so let's require 3.4 and up
#if LIBAVCODEC_VERSION_CHECK(57, 107, 0, 107, 0)
      // Build the list of hw device types to try. A DecoderHWAccelName of
      // "auto" probes every hwaccel libav offers and uses the first that both
      // the decoder supports and whose device can be created; any other value
      // is a comma-separated priority list of device-type names, tried in
      // order (e.g. "cuda,vaapi"; a single name like "vaapi" is just the
      // one-element case and behaves as before). If nothing usable is found
      // we transparently fall back to software.
      const bool auto_detect = (hwaccel_name == "auto");
      const std::vector<enum AVHWDeviceType> candidate_types =
          hwaccel_candidate_types(hwaccel_name);

      for (enum AVHWDeviceType type : candidate_types) {
        Debug(1, "Trying hwdevice %s", av_hwdevice_get_type_name(type));
        hw_pix_fmt = AV_PIX_FMT_NONE;
#if LIBAVUTIL_VERSION_CHECK(56, 22, 0, 14, 0)
        // Does this decoder advertise a hw config for this device type?
        for (int i = 0;; i++) {
          const AVCodecHWConfig *config = avcodec_get_hw_config(codec, i);
          if (!config) break;
          if ((config->methods & AV_CODEC_HW_CONFIG_METHOD_HW_DEVICE_CTX)
              && (config->device_type == type)) {
            hw_pix_fmt = config->pix_fmt;
            Debug(1, "Decoder %s supports type %s (pix_fmt %s).",
                codec->name, av_hwdevice_get_type_name(type),
                zm_get_pix_fmt_name(hw_pix_fmt));
          }
        }  // end foreach hwconfig
#else
        hw_pix_fmt = find_fmt_by_hw_type(type);
#endif
        if (hw_pix_fmt == AV_PIX_FMT_NONE) {
          Debug(1, "Decoder %s has no hw_pix_fmt for %s, skipping.",
              codec->name, av_hwdevice_get_type_name(type));
          continue;
        }

        ret = av_hwdevice_ctx_create(&hw_device_ctx, type,
            (hwaccel_device != "" ? hwaccel_device.c_str() : nullptr), nullptr, 0);
        if (ret < 0 and hwaccel_device != "")
          ret = av_hwdevice_ctx_create(&hw_device_ctx, type, nullptr, nullptr, 0);
        if (ret < 0) {
          Warning("Failed to create %s hwaccel device: %s",
              av_hwdevice_get_type_name(type), av_make_error_string(ret).c_str());
          hw_pix_fmt = AV_PIX_FMT_NONE;
          hw_device_ctx = nullptr;
          continue;  // try the next candidate
        }

        // Success: wire up hardware decoding and stop searching.
        Info("Using %s hardware decoding for %s",
            av_hwdevice_get_type_name(type), codec->name);
        ctx->hwaccel_flags |= AV_HWACCEL_FLAG_IGNORE_LEVEL;
        // Set opaque to point to our hw_pix_fmt so callback can access it
        ctx->opaque = &hw_pix_fmt;
        ctx->get_format = get_hw_format;
        ctx->hw_device_ctx = av_buffer_ref(hw_device_ctx);
        break;
      }  // end foreach candidate type

      if (hw_pix_fmt == AV_PIX_FMT_NONE) {
        // "auto" asks us to probe, so finding nothing is unremarkable. But if
        // the admin named hwaccels explicitly and none of them worked, this
        // monitor now decodes on the CPU and nothing else will ever say so:
        // a default install does not log Debug, and we only get here once, at
        // capture start. That silence hides a dead GPU for as long as nobody
        // wonders why the load average doubled.
        if (auto_detect) {
          Debug(1, "No usable hardware decoder found; falling back to software decoding.");
        } else {
          Warning("None of the requested hwaccels (%s) are usable for %s; "
              "falling back to software decoding.",
              hwaccel_name.c_str(), codec->name);
        }
        use_hwaccel = false;
      }
#else
      Debug(1, "AVCodec not new enough for hwaccel");
#endif
#else
      Warning("HWAccel support not compiled in.");
#endif
    }  // end if hwaccel_name

    ret = avcodec_open2(ctx, codec, &opts);

    // Declared here rather than at the top: in the camera this shared a
    // variable with the input-open above, which is the only reason it was not
    // local already.
    AVDictionaryEntry *e = nullptr;
    while ((e = av_dict_get(opts, "", e, AV_DICT_IGNORE_SUFFIX)) != nullptr) {
      Warning("Option %s not recognized by ffmpeg", e->key);
    }
    av_dict_free(&opts);

    if (ret < 0) {
      Error("Unable to open codec for video stream from %s", label.c_str());
      avcodec_free_context(&ctx);
      ctx = nullptr;
      continue;
    }
    Debug(1, "Thread count? %d", ctx->thread_count);
    zm_dump_codec(ctx);
    break;
  } // end foreach codec

  if (!ctx) {
    Debug(1, "Failed with known codecs, trying harder");
    ctx = open_fallback_decoder(codecpar, &codec);
    if (ctx and pkt_timebase.num)
      ctx->pkt_timebase = pkt_timebase;
  }
  return ctx;
}

AVCodecContext *open_video_decoder(
    AVStream *stream,
    const std::string &decoder_name,
    const std::string &hwaccel_name,
    const std::string &hwaccel_device,
    const std::string &options,
    const std::string &label,
    AVPixelFormat &hw_pix_fmt,
    AVBufferRef *&hw_device_ctx) {
  // The packet time base is left alone here, as it always was for a stream
  return open_video_decoder(stream->codecpar, stream->r_frame_rate, AVRational{0, 1},
                            decoder_name, hwaccel_name, hwaccel_device, options, label,
                            hw_pix_fmt, hw_device_ctx);
}

std::vector<enum AVHWDeviceType> hwaccel_candidate_types(const std::string &hwaccel_name) {
  std::vector<enum AVHWDeviceType> candidates;
  if (hwaccel_name.empty()) return candidates;

  const bool auto_detect = (hwaccel_name == "auto");

  // Walked even when not auto-detecting: the list of what this build offers is
  // the first thing wanted when a named hwaccel turns out not to exist.
  enum AVHWDeviceType available = AV_HWDEVICE_TYPE_NONE;
  while ((available = av_hwdevice_iterate_types(available)) != AV_HWDEVICE_TYPE_NONE) {
    Debug(1, "Available hwdevice type %s", av_hwdevice_get_type_name(available));
    if (auto_detect) candidates.push_back(available);
  }
  if (auto_detect) return candidates;

  for (const std::string &token : Split(hwaccel_name, ',')) {
    const std::string name = TrimSpaces(token);
    if (name.empty()) continue;
    const enum AVHWDeviceType named = av_hwdevice_find_type_by_name(name.c_str());
    if (named == AV_HWDEVICE_TYPE_NONE) {
      Warning("Unknown hwaccel device type '%s', skipping.", name.c_str());
    } else {
      candidates.push_back(named);
    }
  }
  return candidates;
}

enum AVPixelFormat get_hw_format(AVCodecContext *ctx, const enum AVPixelFormat *pix_fmts) {
  if (!ctx->opaque) {
    Error("get_hw_format called with null opaque pointer");
    return AV_PIX_FMT_NONE;
  }

  const enum AVPixelFormat hw_pix_fmt = *static_cast<enum AVPixelFormat*>(ctx->opaque);

  for (const enum AVPixelFormat *p = pix_fmts; *p != AV_PIX_FMT_NONE; p++) {
    if (*p == hw_pix_fmt) return *p;
  }

  // The hardware can't decode this stream, so let libavcodec decode it in software.
  for (const enum AVPixelFormat *p = pix_fmts; *p != AV_PIX_FMT_NONE; p++) {
    const AVPixFmtDescriptor *desc = av_pix_fmt_desc_get(*p);
    if (desc && !(desc->flags & AV_PIX_FMT_FLAG_HWACCEL)) {
      static std::atomic<bool> warned{false};
      if (!warned.exchange(true))
        Warning("Hardware surface format %s not offered for this stream, decoding in software as %s.",
            av_get_pix_fmt_name(hw_pix_fmt), av_get_pix_fmt_name(*p));
      return *p;
    }
  }

  Error("Failed to get HW surface format for %s and no software format is offered.",
      av_get_pix_fmt_name(hw_pix_fmt));
  return AV_PIX_FMT_NONE;
}
#if !LIBAVUTIL_VERSION_CHECK(56, 22, 0, 14, 0)
static enum AVPixelFormat find_fmt_by_hw_type(const enum AVHWDeviceType type) {
  switch (type) {
  case AV_HWDEVICE_TYPE_VAAPI:
        return AV_PIX_FMT_VAAPI;
  case AV_HWDEVICE_TYPE_DXVA2:
    return AV_PIX_FMT_DXVA2_VLD;
  case AV_HWDEVICE_TYPE_D3D11VA:
    return AV_PIX_FMT_D3D11;
  case AV_HWDEVICE_TYPE_VDPAU:
    return AV_PIX_FMT_VDPAU;
  case AV_HWDEVICE_TYPE_CUDA:
    return AV_PIX_FMT_CUDA;
  case AV_HWDEVICE_TYPE_QSV:
    return AV_PIX_FMT_VAAPI;
#ifdef QUADRA
  case AV_HWDEVICE_TYPE_NI_QUADRA:
    return AV_PIX_FMT_NI_QUAD;
#endif
#ifdef AV_HWDEVICE_TYPE_MMAL
  case AV_HWDEVICE_TYPE_MMAL:
    return AV_PIX_FMT_MMAL;
#endif
  case AV_HWDEVICE_TYPE_VIDEOTOOLBOX:
    return AV_PIX_FMT_VIDEOTOOLBOX;
  default:
    return AV_PIX_FMT_NONE;
  }
}
#endif
#endif
#endif

// Encoder options can name files the encoder then creates or overwrites as the
// zmc user (two-pass stats, csv logs, reconstructed frames). The options come
// from the monitor's EncoderParameters, so an account that can edit monitors
// must not be able to point them at arbitrary paths.
//
// x264-params and its like hold a list of the encoder library's own options. These are the ones
// that neither name a file nor belong to the command line tool. A library that gains an option
// that writes a file is safe until someone adds that here. x264's opencl is left out because it
// writes a cache of its compiled code.
static const std::set<std::string> kX264Params = {
  "8x8dct", "alternative-transfer", "analyse", "annexb", "aq-mode", "aq-strength", "asm", "aud",
  "avcintra-class", "avcintra-flavor", "b-adapt", "b-bias", "b-pyramid", "bff", "bframes", "bitrate",
  "bluray-compat", "cabac", "cabac-idc", "chroma-me", "chroma-qp-offset", "chromaloc", "cll", "colormatrix",
  "colorprim", "constrained-intra", "cplx-blur", "cplxblur", "cpu-independent", "cqm4", "cqm4ic", "cqm4p",
  "cqm8", "crf", "crf-max", "crop-rect", "dct-decimate", "deadzone-inter", "deadzone-intra", "deblock",
  "deterministic", "direct", "direct-pred", "dpb-size", "fake-interlaced", "fast-pskip", "filler", "filter",
  "force-cfr", "fps", "frame-packing", "frameref", "fullrange", "global-header", "interlaced",
  "intra-refresh", "ip-factor", "ipratio", "keyint", "keyint-min", "level", "level-idc", "log",
  "lookahead-threads", "mastering-display", "mbtree", "me", "me-range", "merange", "min-keyint", "mixed-refs",
  "mv-range", "mv-range-thread", "mvrange", "mvrange-thread", "n-deterministic", "nal-hrd", "nf",
  "non-deterministic", "nr", "open-gop", "overscan", "partitions", "pb-factor", "pbratio", "pic-struct",
  "psnr", "psy", "psy-rd", "qblur", "qcomp", "qp", "qp-max", "qp-min", "qp-step", "qpmax", "qpmin", "qpstep",
  "range", "ratetol", "rc-lookahead", "ref", "repeat-headers", "sar", "scenecut", "slice-max-mbs",
  "slice-max-size", "slice-min-mbs", "sliced-threads", "slices", "slices-max", "sps-id", "ssim", "stitchable",
  "subme", "subq", "sync-lookahead", "tff", "thread-input", "threads", "transfer", "trellis", "vbv-bufsize",
  "vbv-init", "vbv-maxrate", "videoformat", "weight-b", "weightb", "weightp"};
static const std::set<std::string> kX265Params = {
  "allow-non-conformance", "amp", "analysis-load-reuse-level", "analysis-reuse-level",
  "analysis-save-reuse-level", "analyze-src-pics", "annexb", "aq-mode", "aq-motion", "aq-strength", "asm",
  "atc-sei", "aud", "b-adapt", "b-intra", "b-pyramid", "bframe-bias", "bframes", "bitrate", "cbqpoffs",
  "chromaloc", "chunk-end", "chunk-start", "cip", "cll", "colormatrix", "colorprim", "const-vbv",
  "constrained-intra", "copy-pic", "cplxblur", "cra-nal", "crf", "crf-max", "crf-min", "crop-rect",
  "crqpoffs", "ctu", "ctu-info", "cu-lossless", "cutree", "deblock", "display-window", "dither",
  "dolby-vision-profile", "dup-threshold", "dynamic-rd", "dynamic-refine", "early-skip", "eob", "eos",
  "fades", "fast-intra", "field", "force-flush", "fps", "frame-dup", "frame-rc", "frame-threads",
  "gop-lookahead", "hash", "hdr", "hdr-opt", "hdr10", "hdr10-opt", "hevc-aq", "high-tier", "hist-scenecut",
  "hme", "hme-range", "hme-search", "hrd", "hrd-concat", "idr-recovery-sei", "info", "input-csp",
  "input-depth", "interlace", "intra-refresh", "ip-factor", "ipratio", "keyint", "level", "level-idc", "lft",
  "limit-modes", "limit-refs", "limit-sao", "limit-tu", "log", "log-level", "log2-max-poc-lsb",
  "lookahead-slices", "lookahead-threads", "lossless", "lowpass-dct", "masking-strength", "master-display",
  "max-ausize-factor", "max-cll", "max-luma", "max-merge", "max-tu-size", "max-vbv-fullness", "mcstf", "me",
  "merange", "min-cu-size", "min-keyint", "min-luma", "min-vbv-fullness", "nr-inter", "nr-intra",
  "numa-pools", "open-gop", "opt-cu-delta-qp", "opt-qp-pps", "opt-ref-list-length-pps", "overscan",
  "pb-factor", "pbratio", "pic-struct", "pme", "pmode", "pools", "psnr", "psy-rd", "psy-rdoq", "qblur",
  "qcomp", "qg-size", "qp", "qp-adaptation-range", "qpmax", "qpmin", "qpstep", "radl", "range", "rc-grain",
  "rc-lookahead", "rd", "rd-refine", "rdoq-level", "rdpenalty", "rect", "ref", "refine-analysis-type",
  "refine-ctu-distortion", "refine-inter", "refine-intra", "refine-mv", "repeat-headers", "rskip",
  "rskip-edge-threshold", "sao", "sao-non-deblock", "sar", "sbrc", "scale-factor", "scenecut",
  "scenecut-aware-qp", "scenecut-bias", "selective-sao", "signhide", "single-sei", "slices", "slow-firstpass",
  "splitrd-skip", "ssim", "ssim-rd", "strict-cbr", "strong-intra-smoothing", "subme", "temporal-layers",
  "temporal-mvp", "total-frames", "transfer", "tskip", "tskip-fast", "tu-inter-depth", "tu-intra-depth",
  "uhd-bd", "vbv-bufsize", "vbv-end", "vbv-end-fr-adj", "vbv-init", "vbv-live-multi-pass", "vbv-maxrate",
  "video-signal-type-preset", "videoformat", "vui-hrd-info", "vui-timing-info", "weightb", "weightp", "wpp"};
static const std::set<std::string> kSvtAv1Params = {
  "aq-mode", "asm", "buf-initial-sz", "buf-optimal-sz", "buf-sz", "chroma-qindex-offsets",
  "chroma-sample-position", "chroma-u-ac-qindex-offset", "chroma-u-dc-qindex-offset",
  "chroma-v-ac-qindex-offset", "chroma-v-dc-qindex-offset", "color-format", "color-primaries", "color-range",
  "content-light", "crf", "enable-cdef", "enable-dg", "enable-dlf", "enable-hdr", "enable-mfmv",
  "enable-overlays", "enable-qm", "enable-restoration", "enable-tf", "enable-tpl-la", "enable-variance-boost",
  "fast-decode", "film-grain", "film-grain-denoise", "force-key-frames", "forced-max-frame-height",
  "forced-max-frame-width", "fps-denom", "fps-num", "frame-resz-denoms", "frame-resz-events",
  "frame-resz-kf-denoms", "gop-constraint-rc", "hierarchical-levels", "irefresh-type",
  "key-frame-chroma-qindex-offset", "key-frame-qindex-offset", "keyint", "lambda-scale-factors", "level",
  "lookahead", "lp", "luma-y-dc-qindex-offset", "mastering-display", "matrix-coefficients", "max-qp",
  "maxsection-pct", "mbr", "mbr-overshoot-pct", "min-qp", "minsection-pct", "no-progress", "overshoot-pct",
  "pin", "pred-struct", "preset", "qindex-offsets", "qm-max", "qm-min", "qp", "rc", "recode-loop",
  "resize-denom", "resize-kf-denom", "resize-mode", "rmv", "scd", "scm", "sframe-dist", "sframe-mode",
  "startup-mg-size", "superres-denom", "superres-kf-denom", "superres-kf-qthres", "superres-mode",
  "superres-qthres", "tbr", "tile-columns", "tile-rows", "transfer-characteristics", "tune", "undershoot-pct",
  "use-fixed-qindex-offsets", "variance-boost-strength", "variance-octile"};
static const std::set<std::string> kAomParams = {
  "annexb", "aq-mode", "arnr-maxframes", "arnr-strength", "auto-alt-ref", "auto-intra-tools-off",
  "auto-tiles", "bias-pct", "buf-initial-sz", "buf-optimal-sz", "buf-sz", "cdf-update-mode",
  "chroma-sample-position", "coeff-cost-upd-freq", "color-primaries", "cpu-used", "cq-level", "delta-lf-mode",
  "deltaq-mode", "deltaq-strength", "denoise-block-size", "denoise-noise-level", "disable-kf",
  "disable-trellis-quant", "dist-metric", "drop-frame", "dv-cost-upd-freq", "enable-1to4-partitions",
  "enable-ab-partitions", "enable-angle-delta", "enable-cdef", "enable-cfl-intra", "enable-chroma-deltaq",
  "enable-diagonal-intra", "enable-diff-wtd-comp", "enable-directional-intra", "enable-dist-wtd-comp",
  "enable-dnl-denoising", "enable-dual-filter", "enable-filter-intra", "enable-flip-idtx", "enable-fwd-kf",
  "enable-global-motion", "enable-interinter-wedge", "enable-interintra-comp", "enable-interintra-wedge",
  "enable-intra-edge-filter", "enable-intrabc", "enable-keyframe-filtering", "enable-masked-comp",
  "enable-obmc", "enable-onesided-comp", "enable-order-hint", "enable-overlay", "enable-paeth-intra",
  "enable-palette", "enable-qm", "enable-rate-guide-deltaq", "enable-rect-partitions", "enable-rect-tx",
  "enable-ref-frame-mvs", "enable-restoration", "enable-smooth-interintra", "enable-smooth-intra",
  "enable-tpl-model", "enable-tx-size-search", "enable-tx64", "enable-warped-motion", "end-usage",
  "error-resilient", "film-grain-test", "force-video-mode", "fp-mt", "frame-parallel", "fwd-kf-dist",
  "gf-cbr-boost", "gf-max-pyr-height", "gf-min-pyr-height", "global-error-resilient",
  "input-chroma-subsampling-x", "input-chroma-subsampling-y", "kf-max-dist", "kf-max-pyr-height",
  "kf-min-dist", "lag-in-frames", "loopfilter-control", "lossless", "matrix-coefficients", "max-gf-interval",
  "max-inter-rate", "max-intra-rate", "max-partition-size", "max-q", "max-reference-frames", "maxsection-pct",
  "min-cr", "min-gf-interval", "min-partition-size", "min-q", "minsection-pct", "mode-cost-upd-freq",
  "monochrome", "mtu-size", "mv-cost-upd-freq", "noise-sensitivity", "num-tile-groups", "overshoot-pct",
  "psnr", "qm-max", "qm-min", "quant-b-adapt", "reduced-reference-set", "reduced-tx-type-set",
  "resize-denominator", "resize-kf-denominator", "resize-mode", "row-mt", "sb-qp-sweep", "sb-size",
  "set-tier-mask", "sframe-dist", "sframe-mode", "sharpness", "static-thresh", "strict-level-conformance",
  "superres-denominator", "superres-kf-denominator", "superres-kf-qthresh", "superres-mode",
  "superres-qthresh", "target-bitrate", "target-seq-level-idx", "threads", "tile-columns", "tile-rows",
  "timing-info", "transfer-characteristics", "tune", "tune-content", "undershoot-pct", "use-inter-dct-only",
  "use-intra-dct-only", "use-intra-default-tx-only", "vbr-corpus-complexity-lap"};

// Returns the entries of an encoder's option list that are in allowed.
static std::string zm_filter_option_list(const std::string &key, const std::string &value, const std::set<std::string> &allowed) {
  std::string out;
  for (size_t pos = 0, end; pos <= value.size(); pos = end + 1) {
    end = value.find(':', pos);
    if (end == std::string::npos) end = value.size();
    const std::string item = value.substr(pos, end - pos);
    const size_t eq = item.find('=');
    // libavcodec ignores the space around a name and a value.
    const std::string given = Trim(item.substr(0, eq), " \t\r\n");
    const std::string setting = eq == std::string::npos ? "" : Trim(item.substr(eq + 1), " \t\r\n");
    if (given.empty() and setting.empty()) continue;

    // The libraries read '_' as '-', x265 drops a leading "--", and both take "no-" or "no" in
    // front of the name of a switch.
    std::string name = given;
    if (name.compare(0, 2, "--") == 0) name.erase(0, 2);
    std::replace(name.begin(), name.end(), '_', '-');
    bool ok = allowed.count(name)
      or (name.compare(0, 3, "no-") == 0 and allowed.count(name.substr(3)))
      or (name.compare(0, 2, "no") == 0 and allowed.count(name.substr(2)));
    // scaling-list takes a file or the name of a built-in preset
    if (name == "scaling-list") {
      ok = setting == "off" or setting == "none" or setting == "flat" or setting == "jvt" or setting == "default";
    }
    // x264 opens anything but these as a file
    if (name == "cqm" and &allowed == &kX264Params) ok = setting == "flat" or setting == "jvt";
    // libavcodec takes these out of the text, so what it reads is not what was checked. A quote
    // also hides a ':'.
    if (item.find_first_of("'\\") != std::string::npos or setting.find_first_of(" \t\r\n") != std::string::npos) ok = false;

    if (!ok) {
      Warning("Ignoring '%s' in encoder option %s, it is not an option ZoneMinder allows there", given.c_str(), key.c_str());
      continue;
    }
    if (!out.empty()) out += ':';
    out += given;
    if (eq != std::string::npos) out += '=' + setting;
  }
  return out;
}

// Returns the value to use, empty when the whole option has to go.
static std::string zm_filter_file_option(const std::string &key, const std::string &value) {
  static const char *const file_keys[] = {"passlogfile", "stats", "dump-yuv", "recon", nullptr};
  for (const char *const *k = file_keys; *k; k++) {
    if (key == *k) return "";
  }
  if ((key == "flags" or key == "flags2") and (value.find("pass1") != std::string::npos or value.find("pass2") != std::string::npos)) {
    return "";
  }
  if (key == "x264-params" or key == "x264opts") return zm_filter_option_list(key, value, kX264Params);
  if (key == "x265-params") return zm_filter_option_list(key, value, kX265Params);
  if (key == "svtav1-params") return zm_filter_option_list(key, value, kSvtAv1Params);
  if (key == "aom-params") return zm_filter_option_list(key, value, kAomParams);
  // The option list of an encoder that we have no list for
  if (key.size() > 7 and key.compare(key.size() - 7, 7, "-params") == 0) return "";
  return value;
}

int zm_parse_options(AVDictionary **pm, const std::string &options, const char *separators) {
  const std::string key_terminators = std::string("=") + separators;
  const bool hash_comments = strchr(separators, '#') != nullptr;
  const char *p = options.c_str();
  int result = 0;

  while (*p) {
    if (hash_comments) {
      p += strspn(p, " \t\r");
      if (*p == '#') {
        p += strcspn(p, "\n");
        if (*p) p++;
        continue;
      }
    }
    char *key = av_get_token(&p, key_terminators.c_str());
    if (!key) return AVERROR(ENOMEM);
    char *value = nullptr;
    if (*p == '=') {
      p++;
      // av_get_token() skips leading whitespace, newlines included, which would
      // pull the next entry in as the value of an empty one
      p += strspn(p, " \t\r");
      if (*p && !strchr(separators, *p)) {
        value = av_get_token(&p, separators);
        if (!value) {
          av_free(key);
          return AVERROR(ENOMEM);
        }
      }
    }
    const std::string safe = (*key and value and *value) ? zm_filter_file_option(key, value) : std::string();
    if (*key and value and *value and safe.empty()) {
      Warning("Ignoring option '%s' as nothing in it is allowed, it could write a file", key);
    } else if (*key) {
      if (value and *value) {
        int ret = av_dict_set(pm, key, safe.c_str(), 0);
        if (ret < 0) result = ret;
      } else {
        Warning("Ignoring option '%s' as it has no value", key);
      }
    } else if (value) {
      Warning("Ignoring option with value '%s' as it has no name", value);
    }
    av_free(key);
    av_free(value);
    if (hash_comments and *p == '#') p += strcspn(p, "\n");
    if (*p) p++;
  }
  return result;
}

bool zm_parse_option_number(const char *text, uint64_t &out) {
  char *end = nullptr;
  double value = av_strtod(text, &end);
  if (end == text or *end or !std::isfinite(value) or value < 0 or value >= 9.2e18) return false;
  out = static_cast<uint64_t>(value);
  return true;
}

int setup_hwaccel(
    AVCodecContext *codec_ctx,
    const CodecData *codec_data,
    AVBufferRef * &hw_device_ctx,
    const std::string &device,
    int width,
    int height) {
#if HAVE_LIBAVUTIL_HWCONTEXT_H && LIBAVCODEC_VERSION_CHECK(57, 107, 0, 107, 0)
  if (codec_data->hwdevice_type == AV_HWDEVICE_TYPE_NONE) {
    return 0;
  }
  int ret = 0;
  // Reuse a device context the caller already owns (one cached on the Monitor
  // and shared across events) when it supplies one; only open the render node
  // ourselves when it does not. Creating and destroying a device per event
  // leaked a /dev/dri/renderD128 fd each time on some VAAPI drivers (refs
  // #5300). The reference handed in is consumed here either way (unref'd at the
  // end), matching the create path's previous ownership.
  if (!hw_device_ctx) {
    ret = av_hwdevice_ctx_create(&hw_device_ctx,
        codec_data->hwdevice_type,
        device.empty() ? codec_data->hwdevice_default : device.c_str(),
        nullptr, 0);
    if (0>ret) {
      Error("Failed to create hwdevice_ctx %s", av_make_error_string(ret).c_str());
      return ret;
    }
  }
  codec_ctx->get_format = get_hw_format;
  codec_ctx->hw_device_ctx = av_buffer_ref(hw_device_ctx);

  AVBufferRef *hw_frames_ref;
  AVHWFramesContext *frames_ctx = nullptr;

  if (!(hw_frames_ref = av_hwframe_ctx_alloc(hw_device_ctx))) {
    Error("Failed to create hwaccel frame context.");
    return -1;
  }
  frames_ctx = (AVHWFramesContext *)(hw_frames_ref->data);
  frames_ctx->format    = codec_data->hw_pix_fmt;
  frames_ctx->sw_format = codec_data->sw_pix_fmt;
  frames_ctx->width     = width;
  frames_ctx->height    = height;
  frames_ctx->initial_pool_size = 20;
  if ((ret = av_hwframe_ctx_init(hw_frames_ref)) < 0) {
    Error("Failed to initialize hwaccel frame context."
        "Error code: %s", av_err2str(ret));
    av_buffer_unref(&hw_frames_ref);
  } else {
    codec_ctx->hw_frames_ctx = av_buffer_ref(hw_frames_ref);
    if (!codec_ctx->hw_frames_ctx) {
      Error("Failed to allocate hw_frames_ctx");
      return -1;
    }
  }
  av_buffer_unref(&hw_frames_ref);
  av_buffer_unref(&hw_device_ctx);
#endif
  return 0;
} // end setup_hwaccel

namespace {
// How long a distinct libav message is suppressed after it is printed.
constexpr int64_t kAvLogRepeatIntervalUs = 60 * 1000 * 1000;

int64_t steady_now_us() {
  return std::chrono::duration_cast<std::chrono::microseconds>(
      std::chrono::steady_clock::now().time_since_epoch()).count();
}
}  // namespace

bool av_log_should_print(AvLogRepeat &state, const std::string &message, int level,
                         int64_t now_us, int64_t interval_us,
                         uint64_t *suppressed_out) {
  for (AvLogRepeat::Entry &entry : state.recent) {
    if ((entry.level != level) || (entry.message != message)) continue;
    entry.last_seen_us = now_us;
    if (now_us - entry.last_logged_us < interval_us) {
      entry.suppressed++;
      return false;
    }
    if (suppressed_out) *suppressed_out = entry.suppressed;
    entry.suppressed = 0;
    entry.last_logged_us = now_us;
    return true;
  }

  // Not seen before. Evict the entry seen longest ago if the table is full. Not
  // the one printed longest ago: a message being suppressed is printed only once
  // an interval however often it comes, so it would go first and lose its count.
  if (state.recent.size() >= kAvLogRepeatTracked) {
    size_t oldest = 0;
    for (size_t i = 1; i < state.recent.size(); i++) {
      if (state.recent[i].last_seen_us < state.recent[oldest].last_seen_us) oldest = i;
    }
    state.recent.erase(state.recent.begin() + oldest);
  }
  state.recent.push_back({message, level, now_us, now_us, 0});
  if (suppressed_out) *suppressed_out = 0;
  return true;
}

bool av_log_level_rate_limited(int log_level, int database_level, int file_level) {
  // FATAL/PANIC must always print: logPrint turns them into process
  // termination, so suppressing an identical-text repeat would skip that.
  if (log_level <= Logger::FATAL) return false;
  // Debug is read for its sequences, so never collapse repeats there.
  if (log_level >= Logger::DEBUG1) return false;
  // Otherwise limit only what actually reaches a persistent sink. ffmpeg's
  // AV_LOG_WARNING maps to INFO and the database level defaults to INFO, so a
  // fixed WARNING cutoff would miss the common case; use the live thresholds.
  return (log_level <= database_level) || (log_level <= file_level);
}

void log_libav_callback(void *ptr, int level, const char *fmt, va_list vargs) {
  Logger *log = Logger::fetch();
  int log_level = 0;
  if (level == AV_LOG_QUIET) { // -8
    log_level = Logger::NOLOG;
  } else if (level == AV_LOG_PANIC) { //0
    log_level = Logger::PANIC;
  } else if (level == AV_LOG_FATAL) { // 8
    log_level = Logger::FATAL;
  } else if (level == AV_LOG_ERROR) { // 16
    log_level = Logger::WARNING; // ffmpeg outputs a lot of errors that don't really affect anything.
  } else if (level == AV_LOG_WARNING) { //24
    log_level = Logger::INFO;
  } else if (level == AV_LOG_INFO) { //32
    log_level = Logger::DEBUG1;
  } else if (level == AV_LOG_VERBOSE) { //40
    log_level = Logger::DEBUG2;
  } else if (level == AV_LOG_DEBUG) { //48
    log_level = Logger::DEBUG3;
#ifdef AV_LOG_TRACE
  } else if (level == AV_LOG_TRACE) {
    log_level = Logger::DEBUG8;
#endif
#ifdef AV_LOG_MAX_OFFSET
  } else if (level == AV_LOG_MAX_OFFSET) {
    log_level = Logger::DEBUG9;
#endif
  } else {
    Error("Unknown log level %d", level);
  }

  if (log and (log->level() >= log_level) ) {
    char logString[8192];
    int length = vsnprintf(logString, sizeof(logString)-1, fmt, vargs);
    if (length > 0) {
      if (static_cast<size_t>(length) > sizeof(logString)-1) length = sizeof(logString)-1;
      // ffmpeg logs have a carriage return, so replace it with terminator
      logString[length-1] = 0;
      // ffmpeg names the URLs it opens and the HTTP requests it sends, and those
      // can hold the camera's login
      const std::string message = message_for_log(logString);

      // Rate limit only repeated diagnostics that land in a persistent sink,
      // never the fatal levels that terminate the process or debug output.
      if (av_log_level_rate_limited(log_level, log->databaseLevel(), log->fileLevel())) {
        static std::mutex repeat_mutex;
        static AvLogRepeat repeat;
        uint64_t suppressed = 0;
        bool print;
        {
          std::lock_guard<std::mutex> lock(repeat_mutex);
          print = av_log_should_print(repeat, message.c_str(), log_level, steady_now_us(),
                                      kAvLogRepeatIntervalUs, &suppressed);
        }
        if (!print) return;
        if (suppressed > 0) {
          log->logPrint(false, __FILE__, __LINE__, log_level, "%s (%ju repeats suppressed)",
                        message.c_str(), static_cast<uintmax_t>(suppressed));
          return;
        }
      }
      log->logPrint(false, __FILE__, __LINE__, log_level, "%s", message.c_str());
    } else {
      log->logPrint(false, __FILE__, __LINE__, AV_LOG_ERROR, "Can't encode log from av. fmt was %s", fmt);
    }
  }
}

static bool bInit = false;

// libavdevice pulls in libavfilter and its dependencies (on some distros OpenBLAS,
// which starts a thread per core), so it is only loaded when a V4L2 input needs it.
bool zm_load_avdevice() {
  static const bool loaded = []() {
#ifdef __APPLE__
    const std::string soname = stringtf("libavdevice.%d.dylib", LIBAVDEVICE_VERSION_MAJOR);
#else
    const std::string soname = stringtf("libavdevice.so.%d", LIBAVDEVICE_VERSION_MAJOR);
#endif
    void *handle = dlopen(soname.c_str(), RTLD_NOW | RTLD_GLOBAL);
#ifdef ZM_AVDEVICE_DIR
    // Where cmake found it, for installs off the default search path (Homebrew)
    if (!handle) handle = dlopen((ZM_AVDEVICE_DIR "/" + soname).c_str(), RTLD_NOW | RTLD_GLOBAL);
#endif
    if (!handle) {
      Error("Cannot load %s: %s", soname.c_str(), dlerror());
      return false;
    }
    void (*register_all)() = nullptr;
    *reinterpret_cast<void **>(&register_all) = dlsym(handle, "avdevice_register_all");
    if (!register_all) {
      Error("Cannot find avdevice_register_all in %s: %s", soname.c_str(), dlerror());
      return false;
    }
    register_all();
    return true;
  }();
  return loaded;
}

void FFMPEGInit() {

  if (!bInit) {
    if (logDebugging() && config.log_ffmpeg) {
      av_log_set_level(AV_LOG_DEBUG);
      av_log_set_callback(log_libav_callback);
      Info("Enabling ffmpeg logs, as LOG_DEBUG+LOG_FFMPEG are enabled in options");
    } else {
      Debug(1,"Not enabling ffmpeg logs, as LOG_FFMPEG and/or LOG_DEBUG is disabled in options, or this monitor is not part of your debug targets");
      av_log_set_level(AV_LOG_QUIET);
    }
#if !LIBAVFORMAT_VERSION_CHECK(58, 9, 58, 9, 0)
    av_register_all();
#endif
    avformat_network_init();
    bInit = true;
  }
}

void FFMPEGDeInit() {
  avformat_network_deinit();
  bInit = false;
}

// DEPRECATED: use zm_pixformat_from_colours() from zm_pixformat.h instead.
enum _AVPIXELFORMAT GetFFMPEGPixelFormat(unsigned int p_colours, unsigned p_subpixelorder) {
  return zm_pixformat_from_colours(p_colours, p_subpixelorder);
}

#if LIBAVUTIL_VERSION_CHECK(56, 0, 0, 17, 100)
int64_t av_rescale_delta(AVRational in_tb, int64_t in_ts,  AVRational fs_tb, int duration, int64_t *last, AVRational out_tb) {
  int64_t a, b, this_thing;

  av_assert0(in_ts != AV_NOPTS_VALUE);
  av_assert0(duration >= 0);

  if (*last == AV_NOPTS_VALUE || !duration || in_tb.num*(int64_t)out_tb.den <= out_tb.num*(int64_t)in_tb.den) {
simple_round:
    *last = av_rescale_q(in_ts, in_tb, fs_tb) + duration;
    return av_rescale_q(in_ts, in_tb, out_tb);
  }

  a =  av_rescale_q_rnd(2*in_ts-1, in_tb, fs_tb, AV_ROUND_DOWN)   >>1;
  b = (av_rescale_q_rnd(2*in_ts+1, in_tb, fs_tb, AV_ROUND_UP  )+1)>>1;
  if (*last < 2*a - b || *last > 2*b - a)
    goto simple_round;

  this_thing = av_clip64(*last, a, b);
  *last = this_thing + duration;

  return av_rescale_q(this_thing, fs_tb, out_tb);
}
#endif

const std::string get_fps_string(double d, const char *postfix) {
  uint64_t v = lrintf(d * 100);
  if (!v) {
    return stringtf("%1.4f %s", d, postfix);
  } else if (v % 100) {
    return stringtf("%3.2f %s", d, postfix);
  } else if (v % (100 * 1000)) {
    return stringtf("%1.0f %s", d, postfix);
  } else {
    return stringtf("%1.0fk %s", d / 1000, postfix);
  }
}

void zm_log_fps(double d, const char *postfix) {
  Debug(1, "%s", get_fps_string(d, postfix).c_str());
}

void zm_dump_codecpar(const AVCodecParameters *par) {
  Debug(1, "Dumping codecpar codec_type %d %s codec_id %d %s codec_tag %c%c%c%c"
        " width %d height %d bit_rate%" PRIu64 " bpcs %d bprs %d format%d %s"
        " extradata:%d:%s profile %d level %d field order %d color_range %d"
        " color_primaries %d color_trc %d color_space %d location %d video_delay %d",
        static_cast<int>(par->codec_type),
        av_get_media_type_string(par->codec_type),
        static_cast<int>(par->codec_id),
        avcodec_get_name(par->codec_id),
        (char)(par->codec_tag& 0xFF),
        (char)((par->codec_tag >> 8) & 0xFF),
        (char)((par->codec_tag >> 16) & 0xFF),
        (char)((par->codec_tag >> 24) & 0xFF),
        par->width,
        par->height,
        par->bit_rate,
        par->bits_per_coded_sample,
        par->bits_per_raw_sample,
        par->format,
        (((AVPixelFormat)par->format == AV_PIX_FMT_NONE) ? "none" : av_get_pix_fmt_name((AVPixelFormat)par->format)),
  par->extradata_size, ByteArrayToHexString(nonstd::span<const uint8> {
    par->extradata,
#if __cplusplus >= 202002L
    static_cast<std::span<const unsigned char>::size_type>(par->extradata_size)
#else
    static_cast<nonstd::span_lite::span<const unsigned char>::size_type>(par->extradata_size)
#endif
  }).c_str(),
  par->profile,
  par->level,
  static_cast<int>(par->field_order),
  static_cast<int>(par->color_range),
  static_cast<int>(par->color_primaries),
  static_cast<int>(par->color_trc),
  static_cast<int>(par->color_space),
  static_cast<int>(par->chroma_location),
  static_cast<int>(par->video_delay)
       );
}

void zm_clear_incompatible_codec_tag(const AVOutputFormat *format, AVCodecParameters *par) {
  unsigned int tag;
  if (format->codec_tag
      and av_codec_get_id(format->codec_tag, par->codec_tag) != par->codec_id
      and av_codec_get_tag2(format->codec_tag, par->codec_id, &tag))
    par->codec_tag = 0;
}

void zm_dump_codec(const AVCodecContext *codec) {
  Debug(1, "Dumping codec_context codec_type %d %s codec_id %d %s tag %c%c%c%c width %d height %d timebase %d/%d format %s profile %d level %d "
        "gop_size %d has_b_frames %d max_b_frames %d me_cmp %d me_range %d qmin %d qmax %d bit_rate %" PRId64 " qcompress %f extradata:%d:%s",
        codec->codec_type,
        av_get_media_type_string(codec->codec_type),
        codec->codec_id,
        avcodec_get_name(codec->codec_id),
        (char)(codec->codec_tag& 0xFF),
        (char)((codec->codec_tag >> 8) & 0xFF),
        (char)((codec->codec_tag >> 16) & 0xFF),
        (char)((codec->codec_tag >> 24) & 0xFF),
        codec->width,
        codec->height,
        codec->time_base.num,
        codec->time_base.den,
        (codec->pix_fmt == AV_PIX_FMT_NONE ? "none" : av_get_pix_fmt_name(codec->pix_fmt)),
        codec->profile,
        codec->level,
        codec->gop_size,
        codec->has_b_frames,
        codec->max_b_frames,
        codec->me_cmp,
        codec->me_range,
        codec->qmin,
        codec->qmax,
        codec->bit_rate,
        codec->qcompress,
        codec->extradata_size,
  ByteArrayToHexString(nonstd::span<const uint8> {
    codec->extradata,
#if __cplusplus >= 202002L
    static_cast<std::span<const unsigned char>::size_type>(codec->extradata_size)
#else
    static_cast<nonstd::span_lite::span<const unsigned char>::size_type>(codec->extradata_size)
#endif
  }).c_str()
       );
}

/* "user interface" functions */
void zm_dump_stream_format(AVFormatContext *ic, int i, int index, int is_output) {
  Debug(1, "Dumping stream index i(%d) index(%d)", i, index);
  AVStream *st = ic->streams[i];
  int flags = (is_output ? ic->oformat->flags : ic->iformat->flags);
  if (flags & AVFMT_SHOW_IDS)
    Debug(1, "ids [0x%x]", st->id);
  Debug(1, "    Stream #%d:%d", index, i);
  zm_dump_stream(st);
}

void zm_dump_stream(AVStream *st) {
  AVCodecParameters *codec = st->codecpar;
  std::string output;

  output += stringtf("frame_size:%d timebase: %d/%d", codec->frame_size, st->time_base.num, st->time_base.den);
  output += stringtf(" codec: %s %s", avcodec_get_name(st->codecpar->codec_id), av_get_media_type_string(st->codecpar->codec_type));

  if (st->sample_aspect_ratio.num && // default
      av_cmp_q(st->sample_aspect_ratio, codec->sample_aspect_ratio)
     ) {
    AVRational display_aspect_ratio;
    av_reduce(&display_aspect_ratio.num,
              &display_aspect_ratio.den,
              codec->width  * (int64_t)st->sample_aspect_ratio.num,
              codec->height * (int64_t)st->sample_aspect_ratio.den,
              1024 * 1024);
    output += stringtf(" SAR %d:%d DAR %d:%d",
          st->sample_aspect_ratio.num, st->sample_aspect_ratio.den,
          display_aspect_ratio.num, display_aspect_ratio.den);
  } else {
    output += stringtf(" SAR %d:%d ",
          st->sample_aspect_ratio.num, st->sample_aspect_ratio.den);
  }

  if (codec->codec_type == AVMEDIA_TYPE_VIDEO) {
    int fps = st->avg_frame_rate.den && st->avg_frame_rate.num;
    int tbn = st->time_base.den && st->time_base.num;

    if (fps)
      output += get_fps_string(av_q2d(st->avg_frame_rate), "fps");
    if (tbn)
      output += get_fps_string(1 / av_q2d(st->time_base), "stream tb numerator");
  } else if (codec->codec_type == AVMEDIA_TYPE_AUDIO) {
#if LIBAVUTIL_VERSION_CHECK(57, 28, 100, 28, 0)
    output += stringtf("profile %d channels %d sample_rate %d",
          codec->profile, codec->ch_layout.nb_channels, codec->sample_rate);
#else
    output += stringtf("profile %d channels %d sample_rate %d",
          codec->profile, codec->channels, codec->sample_rate);
#endif
  } else {
    output += stringtf("Unknown codec type %d", codec->codec_type);
  }

  if (st->disposition & AV_DISPOSITION_DEFAULT)
    output += " (default)";
  if (st->disposition & AV_DISPOSITION_DUB)
    output += " (dub)";
  if (st->disposition & AV_DISPOSITION_ORIGINAL)
    output += " (original)";
  if (st->disposition & AV_DISPOSITION_COMMENT)
    output += " (comment)";
  if (st->disposition & AV_DISPOSITION_LYRICS)
    output += " (lyrics)";
  if (st->disposition & AV_DISPOSITION_KARAOKE)
    output += " (karaoke)";
  if (st->disposition & AV_DISPOSITION_FORCED)
    output += " (forced)";
  if (st->disposition & AV_DISPOSITION_HEARING_IMPAIRED)
    output += " (hearing impaired)";
  if (st->disposition & AV_DISPOSITION_VISUAL_IMPAIRED)
    output += " (visual impaired)";
  if (st->disposition & AV_DISPOSITION_CLEAN_EFFECTS)
    output += " (clean effects)";

  Debug(1, "%s", output.c_str());
}

int check_sample_fmt(const AVCodec *codec, enum AVSampleFormat sample_fmt) {
#if LIBAVCODEC_VERSION_CHECK(61, 19,100, 19, 100)
  const enum AVSampleFormat *sample_fmts;
  int num_sample_fmts;
  int ret = avcodec_get_supported_config(nullptr, codec, AV_CODEC_CONFIG_SAMPLE_FORMAT, 0, (const void **) &sample_fmts, &num_sample_fmts);
  if (ret < 0)
    return ret;
  if (sample_fmts) {
    for (int i = 0; i < num_sample_fmts; i++) {
      if (sample_fmt == sample_fmts[i])
        return 1;
    }
  } // end if sample_fmts

#else
  const enum AVSampleFormat *p = codec->sample_fmts;

  while (*p != AV_SAMPLE_FMT_NONE) {
    if (*p == sample_fmt)
      return 1;
    else Debug(2, "Not %s", av_get_sample_fmt_name( *p ) );
    p++;
  }
#endif
  return 0;
}

enum AVPixelFormat fix_deprecated_pix_fmt(enum AVPixelFormat fmt) {
  // Fix deprecated formats
  switch ( fmt ) {
  case AV_PIX_FMT_YUVJ422P  :
        return AV_PIX_FMT_YUV422P;
  case AV_PIX_FMT_YUVJ444P   :
    return AV_PIX_FMT_YUV444P;
  case AV_PIX_FMT_YUVJ440P :
    return AV_PIX_FMT_YUV440P;
  case AV_PIX_FMT_YUVJ411P :
    return AV_PIX_FMT_YUV411P;
  case AV_PIX_FMT_NONE :
  case AV_PIX_FMT_YUVJ420P :
    return AV_PIX_FMT_YUV420P;
  default:
    return fmt;
  }
}

bool pix_fmt_is_jpeg_range(enum AVPixelFormat fmt) {
  // The deprecated YUVJ* formats carry full-range (0-255) luma/chroma, as
  // opposed to the limited/broadcast range (16-235) of their non-J equivalents.
  switch (fmt) {
  case AV_PIX_FMT_YUVJ411P:
  case AV_PIX_FMT_YUVJ420P:
  case AV_PIX_FMT_YUVJ422P:
  case AV_PIX_FMT_YUVJ440P:
  case AV_PIX_FMT_YUVJ444P:
    return true;
  default:
    return false;
  }
}

static bool pix_fmt_is_planar_yuv(enum AVPixelFormat fmt) {
  // Non-J YUV formats (limited range by swscale default), not RGB or gray.
  const AVPixFmtDescriptor *desc = av_pix_fmt_desc_get(fix_deprecated_pix_fmt(fmt));
  return desc && !(desc->flags & (AV_PIX_FMT_FLAG_RGB | AV_PIX_FMT_FLAG_PAL | AV_PIX_FMT_FLAG_BAYER))
         && desc->nb_components >= 3;
}

void zm_sws_set_ranges(struct SwsContext *ctx,
                       enum AVPixelFormat original_src_fmt,
                       enum AVPixelFormat original_dst_fmt) {
  // swscale assumes limited (MPEG) range by default. When a side of the
  // conversion was a full-range JPEG format (YUVJ*) that got mapped to its
  // non-J equivalent by fix_deprecated_pix_fmt(), swscale would otherwise
  // treat full-range samples as limited (or crush full-range output into
  // limited range) and wash the colours out. Tell it which sides are full
  // range. Pass the ORIGINAL (pre-fix) formats.
  const bool src_full = pix_fmt_is_jpeg_range(original_src_fmt);
  const bool dst_full = pix_fmt_is_jpeg_range(original_dst_fmt);
  // sws_getCachedContext() keeps the same context across a YUVJ420P ->
  // YUV420P change, because both map to one format. A range set for the
  // earlier frame must therefore be put back to limited for a plain YUV side.
  const bool src_yuv = pix_fmt_is_planar_yuv(original_src_fmt);
  const bool dst_yuv = pix_fmt_is_planar_yuv(original_dst_fmt);
  if (!src_full && !dst_full && !src_yuv && !dst_yuv) return;

  int *inv_table, *table;
  int srcRange, dstRange, brightness, contrast, saturation;
  // Returns < 0 when the conversion does not expose colorspace details (e.g.
  // RGB->RGB); nothing to correct in that case.
  if (sws_getColorspaceDetails(ctx, &inv_table, &srcRange, &table, &dstRange,
                               &brightness, &contrast, &saturation) < 0)
    return;
  bool changed = false;
  const int want_src = src_full ? 1 : 0;
  const int want_dst = dst_full ? 1 : 0;
  if ((src_full || src_yuv) && srcRange != want_src) { srcRange = want_src; changed = true; }
  if ((dst_full || dst_yuv) && dstRange != want_dst) { dstRange = want_dst; changed = true; }
  if (!changed) return;
  sws_setColorspaceDetails(ctx, inv_table, srcRange, table, dstRange,
                           brightness, contrast, saturation);
}

bool SetRtspTransport(AVDictionary **opts, const std::string &url, const std::string &method) {
  if (StringToUpper(url.substr(0, 4)) != "RTSP")
    return true;
  const char *transport = nullptr;
  if (method == "rtpMulti") {
    transport = "udp_multicast";
  } else if (method == "rtpRtsp") {
    transport = "tcp";
  } else if (method == "rtpRtspHttp") {
    transport = "http";
  } else if (method == "rtpUni") {
    transport = "udp";
  } else {
    Warning("Unknown method (%s)", method.c_str());
    return false;
  }
  if (av_dict_set(opts, "rtsp_transport", transport, 0) < 0) {
    Warning("Could not set rtsp_transport method '%s'", method.c_str());
    return false;
  }
  return true;
}

int64_t PacketCameraTimeUs(const AVPacket *packet) {
#if LIBAVCODEC_VERSION_CHECK(58, 66, 100, 66, 100)
  if (!packet)
    return 0;
  for (int i = 0; i < packet->side_data_elems; i++) {
    const AVPacketSideData &side_data = packet->side_data[i];
    if (side_data.type == AV_PKT_DATA_PRFT and side_data.size >= sizeof(AVProducerReferenceTime)) {
      AVProducerReferenceTime prft;
      memcpy(&prft, side_data.data, sizeof(prft));
      return prft.wallclock > 0 ? prft.wallclock : 0;
    }
  }
#endif
  return 0;
}

bool is_video_stream(const AVStream * stream) {
  if (stream->codecpar->codec_type == AVMEDIA_TYPE_VIDEO) {
    return true;
  }

  Debug(2, "Not a video type %d != %d", stream->codecpar->codec_type, AVMEDIA_TYPE_VIDEO);
  return false;
}

bool is_video_context(const AVCodecContext *codec_context) {
  return codec_context->codec_type == AVMEDIA_TYPE_VIDEO;
}

bool is_audio_stream(const AVStream *stream) {
  return stream->codecpar->codec_type == AVMEDIA_TYPE_AUDIO;
}

bool is_audio_context(const AVCodecContext *codec_context) {
  return codec_context->codec_type == AVMEDIA_TYPE_AUDIO;
}

int zm_receive_packet(AVCodecContext *context, AVPacket &packet) {
  int ret = avcodec_receive_packet(context, &packet);
  if ((ret < 0) and (AVERROR_EOF != ret)) {
    Error("Error encoding (%d) (%s)", ret, av_err2str(ret));
  }
  return ret; // 1 or 0
}  // end int zm_receive_packet(AVCodecContext *context, AVPacket &packet)

int zm_send_packet_receive_frame(AVCodecContext *context, AVFrame *frame, AVPacket &packet) {
  int pkt_ret, frm_ret;

  pkt_ret = avcodec_send_packet(context, &packet);
  frm_ret = avcodec_receive_frame(context, frame);

  if (pkt_ret == 0 && frm_ret == 0) {
    // In this api the packet is always consumed, so return packet.bytes
    return packet.size;
  } else if (pkt_ret != 0 && pkt_ret != AVERROR(EAGAIN)) {
    //Error("Could not send packet (error %d = %s)", pkt_ret,
          //av_make_error_string(pkt_ret).c_str());
    return pkt_ret;
  } else if (frm_ret != 0 && frm_ret != AVERROR(EAGAIN)) {
    //Error("Could not receive frame (error %d = %s)", frm_ret,
          //av_make_error_string(frm_ret).c_str());
    return frm_ret;
  }

  return 0;
}  // end int zm_send_packet_receive_frame(AVCodecContext *context, AVFrame *frame, AVPacket &packet)

/* Returns < 0 on error, 0 if codec not ready, 1 on success
 */
int zm_send_frame_receive_packet(AVCodecContext *ctx, AVFrame *frame, AVPacket &packet) {
  int frm_ret, pkt_ret;

  frm_ret = avcodec_send_frame(ctx, frame);
  pkt_ret = avcodec_receive_packet(ctx, &packet);

  if (frm_ret != 0 && frame) {
    Error("Could not send frame (error '%s')",
          av_make_error_string(frm_ret).c_str());
    return frm_ret;
  } else if (pkt_ret != 0) {
    if (pkt_ret == AVERROR(EAGAIN)) {
      // The codec may need more samples than it has, perfectly valid
      Debug(2, "Codec not ready to give us a packet");
      return 0;
    } else if (frame) {
      // May get EOF if frame is NULL because it signals flushing
      Error("Could not receive packet (error %d = '%s')", pkt_ret,
            av_make_error_string(pkt_ret).c_str());
    }
    zm_av_packet_unref(&packet);
    return pkt_ret;
  }
  return 1;
}  // end int zm_send_frame_receive_packet

void zm_free_codec(AVCodecContext **ctx) {
  if (*ctx) {
    // We allocate and copy in newer ffmpeg, so need to free it
    avcodec_free_context(ctx);
    *ctx = nullptr;
  }
}

void zm_packet_copy_rescale_ts(const AVPacket *ipkt, AVPacket *opkt, const AVRational src_tb, const AVRational dst_tb) {
  opkt->pts = ipkt->pts;
  opkt->dts = ipkt->dts;
  opkt->duration = ipkt->duration;
  av_packet_rescale_ts(opkt, src_tb, dst_tb);
}

int zm_resample_audio(SwrContext *resample_ctx, AVFrame *in_frame, AVFrame *out_frame) {
  if (in_frame) {
    // Resample the in_frame into the audioSampleBuffer until we process the whole
    // decoded data. Note: pts does not survive resampling or converting
    Debug(2, "Converting %d to %d samples using swresample",
          in_frame->nb_samples, out_frame->nb_samples);
  } else {
    Debug(2, "Sending NULL frame to flush resampler");
  }
  int ret = swr_convert_frame(resample_ctx, out_frame, in_frame);
  if (ret < 0) {
    Error("Could not resample frame (error '%s')",
          av_make_error_string(ret).c_str());
    return 0;
  }
  Debug(3, "swr_get_delay %" PRIi64, swr_get_delay(resample_ctx, out_frame->sample_rate));
  zm_dump_frame(out_frame, "Out frame after resample");
  return 1;
}

int zm_resample_get_delay(SwrContext *resample_ctx, int time_base) {
  return swr_get_delay(resample_ctx, time_base);
}

int zm_add_samples_to_fifo(AVAudioFifo *fifo, AVFrame *frame) {
  int ret = av_audio_fifo_realloc(fifo, av_audio_fifo_size(fifo) + frame->nb_samples);
  if (ret < 0) {
    Error("Could not reallocate FIFO to %d samples",
          av_audio_fifo_size(fifo) + frame->nb_samples);
    return 0;
  }
  /** Store the new samples in the FIFO buffer. */
  ret = av_audio_fifo_write(fifo, (void **)frame->data, frame->nb_samples);
  if (ret < frame->nb_samples) {
    Error("Could not write data to FIFO. %d written, expecting %d. Reason %s",
          ret, frame->nb_samples, av_make_error_string(ret).c_str());
    return 0;
  }
  return 1;
}

int zm_get_samples_from_fifo(AVAudioFifo *fifo, AVFrame *frame) {
  // AAC requires 1024 samples per encode.  Our input tends to be something else, so need to buffer them.
  if (frame->nb_samples > av_audio_fifo_size(fifo)) {
    Debug(1, "Not enough samples in fifo for AAC codec frame_size %d > fifo size %d",
          frame->nb_samples, av_audio_fifo_size(fifo));
    return 0;
  }

  if (av_audio_fifo_read(fifo, (void **)frame->data, frame->nb_samples) < frame->nb_samples) {
    Error("Could not read data from FIFO");
    return 0;
  }
//out_frame->nb_samples = frame_size;
  zm_dump_frame(frame, "Out frame after fifo read");
  return 1;
}
#include <algorithm> // for std::max and std::min

// Converts libjpeg quality [0-100] to ffmpeg -q:v [2-31] for MJPEG encoding
int libjpeg_to_ffmpeg_qv(int libjpeg_quality) {
    // Clamp libjpeg_quality to valid range
    libjpeg_quality = std::max(0, std::min(100, libjpeg_quality));
    // Map libjpeg 0-100 to ffmpeg 31-2
    int ffmpeg_qv = 31 - static_cast<int>(libjpeg_quality * 29.0 / 100.0 + 0.5);
    // Clamp ffmpeg_qv to valid range
    ffmpeg_qv = std::max(2, std::min(31, ffmpeg_qv));
    return ffmpeg_qv;
}
