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
#include "zm_utils.h"
#include "zm_rgb.h"
#include "zm_utils.h"

#include <algorithm>
#include <set>
#include <string>

extern "C" {
#include "libavutil/pixdesc.h"
}

#if HAVE_LIBAVCODEC || HAVE_LIBAVUTIL || HAVE_LIBSWSCALE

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
      log->logPrint(false, __FILE__, __LINE__, log_level, "%s", message.c_str());
    } else {
      log->logPrint(false, __FILE__, __LINE__, AV_LOG_ERROR, "Can't encode log from av. fmt was %s", fmt);
    }
  }
}

static bool bInit = false;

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

#if HAVE_LIBAVUTIL
enum _AVPIXELFORMAT GetFFMPEGPixelFormat(unsigned int p_colours, unsigned p_subpixelorder) {
  enum _AVPIXELFORMAT pf;

  Debug(8,"Colours: %d SubpixelOrder: %d",p_colours,p_subpixelorder);

  switch (p_colours) {
    case ZM_COLOUR_RGB24:
        if(p_subpixelorder == ZM_SUBPIX_ORDER_BGR) {
          /* BGR subpixel order */
          pf = AV_PIX_FMT_BGR24;
        } else {
          /* Assume RGB subpixel order */
          pf = AV_PIX_FMT_RGB24;
        }
        break;
    case ZM_COLOUR_RGB32:
        if (p_subpixelorder == ZM_SUBPIX_ORDER_ARGB) {
          /* ARGB subpixel order */
          pf = AV_PIX_FMT_ARGB;
        } else if (p_subpixelorder == ZM_SUBPIX_ORDER_ABGR) {
          /* ABGR subpixel order */
          pf = AV_PIX_FMT_ABGR;
        } else if (p_subpixelorder == ZM_SUBPIX_ORDER_BGRA) {
          /* BGRA subpixel order */
          pf = AV_PIX_FMT_BGRA;
        } else {
          /* Assume RGBA subpixel order */
          pf = AV_PIX_FMT_RGBA;
        }
        break;
    case ZM_COLOUR_GRAY8:
      pf = AV_PIX_FMT_GRAY8;
      break;
    default:
      Panic("Unexpected colours: %d", p_colours);
      pf = AV_PIX_FMT_GRAY8; /* Just to shush gcc variable may be unused warning */
      break;
  }

  return pf;
}
/* The following is copied directly from newer ffmpeg. */
#if LIBAVUTIL_VERSION_CHECK(52, 7, 0, 17, 100)
#else
static int parse_key_value_pair(AVDictionary **pm, const char **buf,
                                const char *key_val_sep, const char *pairs_sep,
                                int flags)
{
    char *key = av_get_token(buf, key_val_sep);
    char *val = nullptr;
    int ret;

    if (key && *key && strspn(*buf, key_val_sep)) {
      (*buf)++;
      val = av_get_token(buf, pairs_sep);
    }

    if (key && *key && val && *val)
      ret = av_dict_set(pm, key, val, flags);
    else
      ret = AVERROR(EINVAL);

    av_freep(&key);
    av_freep(&val);

    return ret;
}

int av_dict_parse_string(AVDictionary **pm, const char *str,
    const char *key_val_sep, const char *pairs_sep,
    int flags) {
  if (!str)
    return 0;

  /* ignore STRDUP flags */
  flags &= ~(AV_DICT_DONT_STRDUP_KEY | AV_DICT_DONT_STRDUP_VAL);

  while (*str) {
    int ret;
    if ( (ret = parse_key_value_pair(pm, &str, key_val_sep, pairs_sep, flags)) < 0)
      return ret;

    if (*str)
      str++;
  }

  return 0;
}
#endif
#endif // HAVE_LIBAVUTIL

#endif // HAVE_LIBAVCODEC || HAVE_LIBAVUTIL || HAVE_LIBSWSCALE

#if HAVE_LIBAVUTIL
#if LIBAVUTIL_VERSION_CHECK(56, 0, 0, 17, 100)
int64_t av_rescale_delta(AVRational in_tb, int64_t in_ts,  AVRational fs_tb, int duration, int64_t *last, AVRational out_tb){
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
#endif

static void zm_log_fps(double d, const char *postfix) {
  uint64_t v = lrintf(d * 100);
  if (!v) {
    Debug(1, "%1.4f %s", d, postfix);
  } else if (v % 100) {
    Debug(1, "%3.2f %s", d, postfix);
  } else if (v % (100 * 1000)) {
    Debug(1, "%1.0f %s", d, postfix);
  } else {
    Debug(1, "%1.0fk %s", d / 1000, postfix);
  }
}

#if LIBAVCODEC_VERSION_CHECK(57, 64, 0, 64, 0)
void zm_dump_codecpar(const AVCodecParameters *par) {
  Debug(1, "Dumping codecpar codec_type(%d %s) codec_id(%d %s) codec_tag(%" PRIu32 ") width(%d) height(%d) bit_rate(%" PRIu64 ") format(%d %s)",
      par->codec_type,
      av_get_media_type_string(par->codec_type),
      par->codec_id,
      avcodec_get_name(par->codec_id),
      par->codec_tag,
      par->width,
      par->height,
      par->bit_rate,
      par->format,
      (((AVPixelFormat)par->format == AV_PIX_FMT_NONE) ? "none" : av_get_pix_fmt_name((AVPixelFormat)par->format))
      ); 
}
#endif

void zm_dump_codec(const AVCodecContext *codec) {
  Debug(1, "Dumping codec_context codec_type(%d %s) codec_id(%d %s) width(%d) height(%d)  timebase(%d/%d) format(%s) "
      "gop_size %d max_b_frames %d me_cmp %d me_range %d qmin %d qmax %d",
    codec->codec_type,
    av_get_media_type_string(codec->codec_type),
    codec->codec_id,
    avcodec_get_name(codec->codec_id),
    codec->width,
    codec->height,
    codec->time_base.num,
    codec->time_base.den,
#if LIBAVCODEC_VERSION_CHECK(57, 64, 0, 64, 0)
    (codec->pix_fmt == AV_PIX_FMT_NONE ? "none" : av_get_pix_fmt_name(codec->pix_fmt)),
#else
    "unsupported on avconv",
#endif
    codec->gop_size,
    codec->max_b_frames,
    codec->me_cmp,
    codec->me_range,
    codec->qmin,
    codec->qmax
    );
}

/* "user interface" functions */
void zm_dump_stream_format(AVFormatContext *ic, int i, int index, int is_output) {
  Debug(1, "Dumping stream index i(%d) index(%d)", i, index);
  int flags = (is_output ? ic->oformat->flags : ic->iformat->flags);
  AVStream *st = ic->streams[i];
  AVDictionaryEntry *lang = av_dict_get(st->metadata, "language", nullptr, 0);
#if LIBAVCODEC_VERSION_CHECK(57, 64, 0, 64, 0)
  AVCodecParameters *codec = st->codecpar;
#else
  AVCodecContext *codec = st->codec;
#endif

  Debug(1, "    Stream #%d:%d", index, i);

  /* the pid is an important information, so we display it */
  /* XXX: add a generic system */
  if (flags & AVFMT_SHOW_IDS)
    Debug(1, "ids [0x%x]", st->id);
  if (lang)
    Debug(1, "language (%s)", lang->value);
  Debug(1, "frame_size:%d stream timebase: %d/%d",
      codec->frame_size,
      st->time_base.num, st->time_base.den
      );

#if LIBAVCODEC_VERSION_CHECK(57, 64, 0, 64, 0)
  Debug(1, "codec: %s %s",
      avcodec_get_name(st->codecpar->codec_id),
      av_get_media_type_string(st->codecpar->codec_type)
      );
#else
  char buf[256];
  avcodec_string(buf, sizeof(buf), st->codec, is_output);
  Debug(1, "codec: %s", buf);
#endif

  if (st->sample_aspect_ratio.num && // default
      av_cmp_q(st->sample_aspect_ratio, codec->sample_aspect_ratio)
      ) {
    AVRational display_aspect_ratio;
    av_reduce(&display_aspect_ratio.num,
        &display_aspect_ratio.den,
        codec->width  * (int64_t)st->sample_aspect_ratio.num,
        codec->height * (int64_t)st->sample_aspect_ratio.den,
        1024 * 1024);
    Debug(1, ", SAR %d:%d DAR %d:%d",
        st->sample_aspect_ratio.num, st->sample_aspect_ratio.den,
        display_aspect_ratio.num, display_aspect_ratio.den);
  }

  if (codec->codec_type == AVMEDIA_TYPE_VIDEO) {
    int fps = st->avg_frame_rate.den && st->avg_frame_rate.num;
    int tbn = st->time_base.den && st->time_base.num;

    if (fps)
      zm_log_fps(av_q2d(st->avg_frame_rate), "fps");
    if (tbn)
      zm_log_fps(1 / av_q2d(st->time_base), "stream tb numerator");
  } else if (codec->codec_type == AVMEDIA_TYPE_AUDIO) {
    Debug(1, "profile %d channels %d sample_rate %d",
        codec->profile, 
#if LIBAVUTIL_VERSION_CHECK(57, 28, 100, 28, 0)
        codec->ch_layout.nb_channels,
#else
        codec->channels,
#endif
        codec->sample_rate);
  } else {
    Debug(1, "Unknown codec type %d", codec->codec_type);
  }

  if (st->disposition & AV_DISPOSITION_DEFAULT)
    Debug(1, " (default)");
  if (st->disposition & AV_DISPOSITION_DUB)
    Debug(1, " (dub)");
  if (st->disposition & AV_DISPOSITION_ORIGINAL)
    Debug(1, " (original)");
  if (st->disposition & AV_DISPOSITION_COMMENT)
    Debug(1, " (comment)");
  if (st->disposition & AV_DISPOSITION_LYRICS)
    Debug(1, " (lyrics)");
  if (st->disposition & AV_DISPOSITION_KARAOKE)
    Debug(1, " (karaoke)");
  if (st->disposition & AV_DISPOSITION_FORCED)
    Debug(1, " (forced)");
  if (st->disposition & AV_DISPOSITION_HEARING_IMPAIRED)
    Debug(1, " (hearing impaired)");
  if (st->disposition & AV_DISPOSITION_VISUAL_IMPAIRED)
    Debug(1, " (visual impaired)");
  if (st->disposition & AV_DISPOSITION_CLEAN_EFFECTS)
    Debug(1, " (clean effects)");

  //dump_metadata(NULL, st->metadata, "    ");

  //dump_sidedata(NULL, st, "    ");
}

int check_sample_fmt(const AVCodec *codec, enum AVSampleFormat sample_fmt) {
  const enum AVSampleFormat *p = codec->sample_fmts;

  while (*p != AV_SAMPLE_FMT_NONE) {
    if (*p == sample_fmt)
      return 1;
    else Debug(2, "Not %s", av_get_sample_fmt_name( *p ) );
    p++;
  }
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
    case AV_PIX_FMT_NONE :
    case AV_PIX_FMT_YUVJ420P :
      return AV_PIX_FMT_YUV420P;
    default:
      return fmt;
  }
}

#if LIBAVCODEC_VERSION_CHECK(56, 8, 0, 60, 100)
#else
unsigned int zm_av_packet_ref(AVPacket *dst, AVPacket *src) {
  av_new_packet(dst,src->size);
  memcpy(dst->data, src->data, src->size);
  dst->flags = src->flags;
  dst->pts = src->pts;
  dst->dts = src->dts;
  dst->duration = src->duration;
  dst->stream_index = src->stream_index;
  return 0;
}
const char *avcodec_get_name(enum AVCodecID id) {
  const AVCodecDescriptor *cd;
  if ( id == AV_CODEC_ID_NONE)
    return "none";
  cd = avcodec_descriptor_get(id);
  if (cd)
    return cd->name;
  AVCodec *codec;
  codec = avcodec_find_decoder(id);
  if (codec) 
    return codec->name;
  codec = avcodec_find_encoder(id);
  if (codec)
    return codec->name;
  return "unknown codec";
}

void av_packet_rescale_ts(
    AVPacket *pkt,
    AVRational src_tb,
    AVRational dst_tb
    ) {
  if ( pkt->pts != AV_NOPTS_VALUE)
    pkt->pts = av_rescale_q(pkt->pts, src_tb, dst_tb);
  if ( pkt->dts != AV_NOPTS_VALUE)
    pkt->dts = av_rescale_q(pkt->dts, src_tb, dst_tb);
  if ( pkt->duration != AV_NOPTS_VALUE)
    pkt->duration = av_rescale_q(pkt->duration, src_tb, dst_tb);
}
#endif

bool is_video_stream(const AVStream * stream) {
  #if LIBAVCODEC_VERSION_CHECK(57, 64, 0, 64, 0)
  if (stream->codecpar->codec_type == AVMEDIA_TYPE_VIDEO)
  #else
  #if (LIBAVCODEC_VERSION_CHECK(52, 64, 0, 64, 0) || LIBAVUTIL_VERSION_CHECK(50, 14, 0, 14, 0))
  if (stream->codec->codec_type == AVMEDIA_TYPE_VIDEO)
  #else
  if (stream->codec->codec_type == CODEC_TYPE_VIDEO)
  #endif
  #endif
      {
    return true;
  }
  #if LIBAVCODEC_VERSION_CHECK(57, 64, 0, 64, 0)
  Debug(2, "Not a video type %d != %d for stream %d", stream->codecpar->codec_type, AVMEDIA_TYPE_VIDEO, stream->index);
  #endif

  return false;
}

bool is_video_context(const AVCodecContext *codec_context) {
  return
  #if (LIBAVCODEC_VERSION_CHECK(52, 64, 0, 64, 0) || LIBAVUTIL_VERSION_CHECK(50, 14, 0, 14, 0))
      (codec_context->codec_type == AVMEDIA_TYPE_VIDEO);
  #else
      (codec_context->codec_type == CODEC_TYPE_VIDEO);
  #endif
}

bool is_audio_stream(const AVStream * stream) {
  #if LIBAVCODEC_VERSION_CHECK(57, 64, 0, 64, 0)
  if (stream->codecpar->codec_type == AVMEDIA_TYPE_AUDIO)
  #else
  #if (LIBAVCODEC_VERSION_CHECK(52, 64, 0, 64, 0) || LIBAVUTIL_VERSION_CHECK(50, 14, 0, 14, 0))
  if (stream->codec->codec_type == AVMEDIA_TYPE_AUDIO)
  #else
  if (stream->codec->codec_type == CODEC_TYPE_AUDIO)
  #endif
  #endif
      {
    return true;
  }
  return false;
}

bool is_audio_context(const AVCodecContext *codec_context) {
  return
  #if (LIBAVCODEC_VERSION_CHECK(52, 64, 0, 64, 0) || LIBAVUTIL_VERSION_CHECK(50, 14, 0, 14, 0))
      (codec_context->codec_type == AVMEDIA_TYPE_AUDIO);
  #else
      (codec_context->codec_type == CODEC_TYPE_AUDIO);
  #endif
}

int zm_receive_packet(AVCodecContext *context, AVPacket &packet) {
#if LIBAVCODEC_VERSION_CHECK(57, 64, 0, 64, 0)
  int ret = avcodec_receive_packet(context, &packet);
  if ((ret < 0) and (AVERROR_EOF != ret)) {
    Error("Error encoding (%d) (%s)", ret, av_err2str(ret));
  }
  return ret; // 1 or 0
#else
  int got_packet = 0;
  int ret = avcodec_encode_audio2(context, &packet, nullptr, &got_packet);
  if (ret < 0) {
    Error("Error encoding (%d) (%s)", ret, av_err2str(ret));
    return ret;
  }
  return got_packet; // 1
#endif
}  // end int zm_receive_packet(AVCodecContext *context, AVPacket &packet)

int zm_send_packet_receive_frame(
    AVCodecContext *context,
    AVFrame *frame,
    AVPacket &packet) {
  int ret;
#if LIBAVCODEC_VERSION_CHECK(57, 64, 0, 64, 0)
  if ((ret = avcodec_send_packet(context, &packet)) < 0) {
    Error("Unable to send packet %s, continuing",
       av_make_error_string(ret).c_str());
    return ret;
  }

  if ((ret = avcodec_receive_frame(context, frame)) < 0) {
    if (AVERROR(EAGAIN) == ret) {
      // The codec may need more samples than it has, perfectly valid
      Debug(2, "Codec not ready to give us a frame");
    } else {
      Error("Could not recieve frame (error %d = '%s')", ret,
          av_make_error_string(ret).c_str());
    }
    return ret;
  }
  // In this api the packet is always consumed, so return packet.bytes
  return packet.size;
# else
  int frameComplete = 0;
  if (is_video_context(context)) {
    ret = zm_avcodec_decode_video(context, frame, &frameComplete, &packet);
    Debug(2, "ret from decode_video %d, framecomplete %d", ret, frameComplete);
  } else {
    ret = avcodec_decode_audio4(context, frame, &frameComplete, &packet);
    Debug(2, "ret from decode_audio %d, framecomplete %d", ret, frameComplete);
  }
  if (ret < 0) {
    Error("Unable to decode frame: %s", av_make_error_string(ret).c_str());
    return ret;
  }
  return frameComplete ? ret : 0;
#endif
}  // end int zm_send_packet_receive_frame(AVCodecContext *context, AVFrame *frame, AVPacket &packet)

/* Returns < 0 on error, 0 if codec not ready, 1 on success
 */
int zm_send_frame_receive_packet(AVCodecContext *ctx, AVFrame *frame, AVPacket *packet) {
  int ret;
  #if LIBAVCODEC_VERSION_CHECK(57, 64, 0, 64, 0)
    if (( (ret = avcodec_send_frame(ctx, frame)) < 0 ) and frame) {
      Error("Could not send frame (error '%s')",
            av_make_error_string(ret).c_str());
      return ret;
    }

    if ((ret = avcodec_receive_packet(ctx, packet)) < 0) {
      if (AVERROR(EAGAIN) == ret) {
        // The codec may need more samples than it has, perfectly valid
        Debug(2, "Codec not ready to give us a packet");
        return 0;
      } else if (frame) {
        // May get EOF if frame is NULL because it signals flushing
        Error("Could not recieve packet (error %d = '%s')", ret,
              av_make_error_string(ret).c_str());
      }
      zm_av_packet_unref(packet);
      return ret;
    }
  #else
    int data_present;
    if (is_video_context(ctx)) {
      ret = avcodec_encode_video2(ctx, packet, frame, &data_present);
    } else {
      ret = avcodec_encode_audio2(ctx, packet, frame, &data_present);
    }
    if (ret < 0) {
      Error("Could not encode frame (error '%s')",
            av_make_error_string(ret).c_str());
      zm_av_packet_unref(packet);
      return ret;
    }
    if (!data_present) {
      Debug(2, "Not ready to out a frame yet.");
      zm_av_packet_unref(packet);
      return 0;
    }
  #endif
  return 1;
}  // end int zm_send_frame_receive_packet

void zm_free_codec(AVCodecContext **ctx) {
  if (*ctx) {
#if LIBAVCODEC_VERSION_CHECK(57, 64, 0, 64, 0)
    // We allocate and copy in newer ffmpeg, so need to free it
    avcodec_free_context(ctx);
#else
    avcodec_close(*ctx);
#endif
    *ctx = NULL;
  } // end if 
}

void zm_packet_copy_rescale_ts(const AVPacket *ipkt, AVPacket *opkt, const AVRational src_tb, const AVRational dst_tb) {
  opkt->pts = ipkt->pts;
  opkt->dts = ipkt->dts;
  opkt->duration = ipkt->duration;
  av_packet_rescale_ts(opkt, src_tb, dst_tb);
}

#if defined(HAVE_LIBSWRESAMPLE) || defined(HAVE_LIBAVRESAMPLE)
int zm_resample_audio(
#if defined(HAVE_LIBSWRESAMPLE)
    SwrContext *resample_ctx,
#else
#if defined(HAVE_LIBAVRESAMPLE)
    AVAudioResampleContext *resample_ctx,
#endif
#endif
    AVFrame *in_frame,
    AVFrame *out_frame
    ) {
#if defined(HAVE_LIBSWRESAMPLE)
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
#else
#if defined(HAVE_LIBAVRESAMPLE)
  if (!in_frame) {
    Error("Flushing resampler not supported by AVRESAMPLE");
    return 0;
  }
  int ret = avresample_convert(resample_ctx, nullptr, 0, 0, in_frame->data,
                            0, in_frame->nb_samples);
  if (ret < 0) {
    Error("Could not resample frame (error '%s')",
        av_make_error_string(ret).c_str());
    return 0;
  }
  int samples_available = avresample_available(resample_ctx);
  if (samples_available < out_frame->nb_samples) {
    Debug(1, "Not enough samples yet (%d)", samples_available);
    return 0;
  }

  // Read a frame audio data from the resample fifo
  if (avresample_read(resample_ctx, out_frame->data, out_frame->nb_samples) !=
      out_frame->nb_samples) {
    Warning("Error reading resampled audio.");
    return 0;
  }
#endif
#endif
  zm_dump_frame(out_frame, "Out frame after resample");
  return 1;
}

int zm_resample_get_delay(
#if defined(HAVE_LIBSWRESAMPLE)
        SwrContext *resample_ctx,
#else
#if defined(HAVE_LIBAVRESAMPLE)
        AVAudioResampleContext *resample_ctx,
#endif
#endif
        int time_base
    ) { 
#if defined(HAVE_LIBSWRESAMPLE)
  return swr_get_delay(resample_ctx, time_base);
#else
#if defined(HAVE_LIBAVRESAMPLE)
  return avresample_available(resample_ctx);
#endif
#endif
}
#endif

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

int zm_parse_encoder_options(AVDictionary **opts, const std::string &options) {
  AVDictionary *parsed = nullptr;
  int ret = av_dict_parse_string(&parsed, options.c_str(), "=", "#,\n", 0);
  const AVDictionaryEntry *e = nullptr;
  while ((e = av_dict_get(parsed, "", e, AV_DICT_IGNORE_SUFFIX))) {
    const std::string safe = zm_filter_file_option(e->key, e->value);
    if (safe.empty()) {
      Warning("Ignoring option '%s' as nothing in it is allowed, it could write a file", e->key);
      continue;
    }
    int set_ret = av_dict_set(opts, e->key, safe.c_str(), 0);
    if (set_ret < 0) ret = set_ret;
  }
  av_dict_free(&parsed);
  return ret;
}
