#include "zm_ffmpeg_input.h"

#include "zm_ffmpeg.h"
#include "zm_logger.h"
#include "zm_signal.h"
#include "zm_utils.h"

FFmpeg_Input::FFmpeg_Input() :
  video_stream_id(-1),
  audio_stream_id(-1),
  input_format_context(nullptr),
  last_seek_request(-1)
{
  FFMPEGInit();
}

FFmpeg_Input::~FFmpeg_Input() {
  if (input_format_context) {
    Close();
  }
}  // end ~FFmpeg_Input()

int FFmpeg_Input::InterruptCallback(void *opaque) {
  const FFmpeg_Input *input = static_cast<const FFmpeg_Input *>(opaque);
  if (zm_terminate) return 1;
  return input->opening and (std::chrono::steady_clock::now() - input->open_start > Seconds(10));
}

FFmpeg_Decoder *FFmpeg_Input::Decoder(int stream_id) {
  if (stream_id < 0 or static_cast<size_t>(stream_id) >= streams.size())
    return nullptr;
  FFmpeg_Decoder &decoder = streams[stream_id].decoder;
  return decoder.IsOpen() ? &decoder : nullptr;
}

/* Takes streams provided from elsewhere.  They might not come from the same source
 * but we will treat them as if they are.  */
int FFmpeg_Input::Open(
  const AVStream * video_in_stream,
  const AVCodecContext * video_in_ctx,
  const AVStream * audio_in_stream,
  const AVCodecContext * audio_in_ctx
) {
  int max_stream_index = video_stream_id = video_in_stream->index;

  if (audio_in_stream) {
    max_stream_index = video_in_stream->index > audio_in_stream->index ? video_in_stream->index : audio_in_stream->index;
    audio_stream_id = audio_in_stream->index;
  }
  streams = std::vector<Stream>(max_stream_index + 1);
  return 1;
}

int FFmpeg_Input::Open(const char *filepath) {
  int error;
  // The path can be a URL with a password in it
  const std::string log_path = url_for_log(filepath);

  // Without a callback a network input that accepts the connection and never
  // answers blocks avformat_open_input() for good, past SIGTERM.
  struct OpenWindow {
    bool &flag;
    ~OpenWindow() { flag = false; }
  } window{opening};
  open_start = std::chrono::steady_clock::now();
  opening = true;

  input_format_context = avformat_alloc_context();
  if (!input_format_context) {
    Error("Unable to allocate format context");
    return AVERROR(ENOMEM);
  }
  input_format_context->interrupt_callback.callback = InterruptCallback;
  input_format_context->interrupt_callback.opaque = this;

  /** Open the input file to read from it. */
  error = avformat_open_input(&input_format_context, filepath, nullptr, nullptr);
  if ( error < 0 ) {
    if (std::string(filepath).find("incomplete") != std::string::npos) {
      Warning("Could not open input file '%s' (error '%s')",
              log_path.c_str(), av_make_error_string(error).c_str());
    } else {
      Error("Could not open input file '%s' (error '%s')",
            log_path.c_str(), av_make_error_string(error).c_str());
    }
    input_format_context = nullptr;
    return error;
  }

  /** Get information on the input file (number of streams etc.). */
  if ( (error = avformat_find_stream_info(input_format_context, nullptr)) < 0 ) {
    Error(
      "Could not open find stream info (error '%s')",
      av_make_error_string(error).c_str()
    );
    avformat_close_input(&input_format_context);
    return error;
  }

  streams = std::vector<Stream>(input_format_context->nb_streams);
  Debug(2, "Have %d streams", input_format_context->nb_streams);


  for (unsigned int i = 0; i < input_format_context->nb_streams; i += 1) {
    //av_seek_frame(input_format_context, i, 0, AVSEEK_FLAG_FRAME);

    if (is_video_stream(input_format_context->streams[i])) {
      zm_dump_stream_format(input_format_context, i, 0, 0);
      if (video_stream_id == -1) {
        video_stream_id = i;
        // if we break, then we won't find the audio stream
      } else {
        Warning("Have another video stream.");
      }
    } else if (is_audio_stream(input_format_context->streams[i])) {
      if (audio_stream_id == -1) {
        Debug(2, "Audio stream is %d", i);
        audio_stream_id = i;
      } else {
        Warning("Have another audio stream.");
      }
    } else {
      Warning("Unknown stream type");
    }

    // One thread and no hardware decoding, as this class has always decoded
    FFmpeg_Decoder::Options options;
    options.label = log_path;
    options.codec_options = "thread_count=1";
    streams[i].decoder.Open(input_format_context->streams[i]->codecpar, options);
  } // end foreach stream

  if (video_stream_id == -1)
    Debug(1, "Unable to locate video stream in %s", log_path.c_str());
  if (audio_stream_id == -1)
    Debug(3, "Unable to locate audio stream in %s", log_path.c_str());

  return 1;
} // end int FFmpeg_Input::Open( const char * filepath )

int FFmpeg_Input::Close( ) {
  // The decoders go before the input they were opened for
  streams.clear();

  if (input_format_context) {
    avformat_close_input(&input_format_context);
    input_format_context = nullptr;
  }
  return 1;
} // end int FFmpeg_Input::Close()

AVFrame *FFmpeg_Input::get_frame(int stream_id) {
  FFmpeg_Decoder *decoder = Decoder(stream_id);
  if (!decoder) {
    Error("No context for stream %d", stream_id);
    return nullptr;
  }

  bool frameComplete = false;
  av_packet_ptr packet{av_packet_alloc()};

  if (!packet) {
    Error("Unable to allocate packet.");
    return nullptr;
  }

  while (!frameComplete) {

    frame = av_frame_ptr{av_frame_alloc()};
    if (!frame) {
      Error("Unable to allocate frame.");
      return nullptr;
    }

    // Since technically sending a packet can result in multiple frames (or buffered_frames) try receive_frame first.
    int ret = decoder->Receive(frame);
    Debug(1, "Ret from receive_frame ret: %d %s", ret, ret > 0 ? "frame" : av_make_error_string(ret).c_str());
    if (ret == 0) {
      // Perfectly normal: it needs more input
    } else if (ret == AVERROR_EOF) {
      Debug(1, "Decoder drained for stream %d", stream_id);
      return nullptr;
    } else if (ret < 0) {
      Error("Ret from receive_frame ret: %d %s", ret, av_make_error_string(ret).c_str());
      return nullptr;
    } else {
      frameComplete = true;
      if (is_video_stream(input_format_context->streams[stream_id])) {
        zm_dump_video_frame(frame.get(), "resulting video frame");
      } else {
        zm_dump_frame(frame.get(), "resulting frame");
      }
      break;
    }

    if (streams[stream_id].drained) {
      // Already sent the flush packet; nothing more to read.
      return nullptr;
    }

    ret = av_read_frame(input_format_context, packet.get());
    if (ret < 0) {
      if (ret == AVERROR_EOF || (input_format_context->pb && input_format_context->pb->eof_reached)) {
        Info("av_read_frame returned %s, draining decoder.", av_make_error_string(ret).c_str());
        streams[stream_id].drained = true;
        ret = decoder->Send(nullptr);
        if (ret < 0 && ret != AVERROR_EOF) {
          Debug(1, "Unable to send flush packet %d %s", ret, av_make_error_string(ret).c_str());
        }
        continue;
      }
      if (
        // Check for Connection failure.
        (ret == -110)
      ) {
        Info("av_read_frame returned %s.", av_make_error_string(ret).c_str());
        return nullptr;
      }
      Error("Unable to read packet from stream %d: error %d \"%s\".",
            packet->stream_index, ret, av_make_error_string(ret).c_str());
      return nullptr;
    }
    ZM_DUMP_STREAM_PACKET(input_format_context->streams[packet->stream_index], packet, "Received packet");

    av_packet_guard pkt_guard{packet};

    if ((stream_id >= 0) && (packet->stream_index != stream_id)) {
      Debug(4, "Packet is not for our stream (%d)", packet->stream_index );
      continue;
    }

    ret = decoder->Send(packet.get());
    if (ret == 0) {
      Debug(2, "Unable to send packet, the decoder is full");
      continue;
    }
    if (ret < 0) {
      Error("Unable to send packet %d %s", ret, av_make_error_string(ret).c_str());
      return nullptr;
    }
  } // end while !frameComplete
  return frame.get();
}  // end AVFrame *FFmpeg_Input::get_frame

/* at is FPSeconds */
AVFrame *FFmpeg_Input::get_frame(int stream_id, double at) {
  Debug(1, "Getting frame from stream %d at %f", stream_id, at);
  // Open() leaves the context null when no decoder opened for the stream; the
  // seeks below flush it, so stop here as the sequential get_frame() does.
  FFmpeg_Decoder *decoder = Decoder(stream_id);
  if (!decoder) {
    Error("No context for stream %d", stream_id);
    return nullptr;
  }

  int64_t seek_target = (int64_t)(at * AV_TIME_BASE);
  Debug(1, "Getting frame from stream %d at seektarget: %" PRId64, stream_id, seek_target);
  seek_target = av_rescale_q(seek_target, AV_TIME_BASE_Q, input_format_context->streams[stream_id]->time_base);
  Debug(1, "Getting frame from stream %d at %" PRId64, stream_id, seek_target);

  int ret;

  if (!frame) {
    // Don't have a frame yet, so get a keyframe before the timestamp
    ret = av_seek_frame(input_format_context, stream_id, seek_target, AVSEEK_FLAG_FRAME);
    if (ret < 0) {
      // No keyframe at or after the target (it is in the last GOP), so use the one before it.
      ret = av_seek_frame(input_format_context, stream_id, seek_target, AVSEEK_FLAG_FRAME | AVSEEK_FLAG_BACKWARD);
    }
    if (ret < 0) {
      Error("Unable to seek in stream");
      return nullptr;
    }
    decoder->Flush();
    streams[stream_id].drained = false;
    // Have to grab a frame to update our current frame to know where we are
    get_frame(stream_id);

    if (!frame) {
      Warning("Unable to get frame.");
      return nullptr;
    }

    // If the initial seek landed past the target (on a future keyframe),
    // re-seek backward to get the keyframe before the target instead.
    if (frame->pts > seek_target) {
      Debug(1, "Initial seek overshot: frame pts %" PRId64 " > seek_target %" PRId64 ", seeking backward",
            frame->pts, seek_target);
      ret = av_seek_frame(input_format_context, stream_id, seek_target,
                          AVSEEK_FLAG_BACKWARD);
      if (ret >= 0) {
        decoder->Flush();
        streams[stream_id].drained = false;
        get_frame(stream_id);
      }
    }
  }  // end if ! frame

  if (
    (last_seek_request >= 0)
    &&
    (last_seek_request > seek_target)
    &&
    (frame->pts > seek_target)
  ) {
    zm_dump_frame(frame, "frame->pts > seek_target, seek backwards");
    // our frame must be beyond our seek target. so go backwards to before it
    if (( ret = av_seek_frame(input_format_context, stream_id, seek_target,
                              AVSEEK_FLAG_BACKWARD | AVSEEK_FLAG_FRAME
                             ) ) < 0) {
      Error("Unable to seek in stream %d", ret);
      return nullptr;
    }
    decoder->Flush();
    streams[stream_id].drained = false;
    // Have to grab a frame to update our current frame to know where we are
    get_frame(stream_id);
    if ( is_video_stream(input_format_context->streams[stream_id]) ) {
      zm_dump_video_frame(frame, "frame->pts > seek_target, got");
    } else {
      zm_dump_frame(frame, "frame->pts > seek_target, got");
    }
  } else if ( last_seek_request == seek_target ) {
    // paused case, sending keepalives
    return frame.get();
  } // end if frame->pts > seek_target

  last_seek_request = seek_target;

  // If more than 5 seconds behind seek target, use av_seek_frame to jump
  // ahead instead of decoding packets sequentially (which is very slow for
  // large gaps). 5 seconds is well beyond a typical GOP, making seek
  // worthwhile even after decoding forward from the nearest keyframe.
  int64_t seek_threshold = av_rescale_q(5 * AV_TIME_BASE, AV_TIME_BASE_Q,
                                        input_format_context->streams[stream_id]->time_base);
  if (frame->pts + seek_threshold < seek_target)
  {
    Debug(1, "Jumping ahead to %" PRId64, seek_target);
    ret = av_seek_frame(input_format_context, stream_id, seek_target, AVSEEK_FLAG_FRAME);
    if (ret < 0) {
      ret = av_seek_frame(input_format_context, stream_id, seek_target, AVSEEK_FLAG_FRAME | AVSEEK_FLAG_BACKWARD);
    }
    if (ret < 0) {
      Error("Unable to seek in stream %d", ret);
      return nullptr;
    }
    decoder->Flush();
    streams[stream_id].drained = false;
    // Have to grab a frame to update our current frame to know where we are
    get_frame(stream_id);
    zm_dump_frame(frame, "got");
    if (frame->pts > seek_target) {
      if (( ret = av_seek_frame(input_format_context, stream_id, seek_target,
                                AVSEEK_FLAG_FRAME|AVSEEK_FLAG_BACKWARD
                               ) ) < 0) {
        Error("Unable to seek in stream %d", ret);
        return nullptr;
      }
      decoder->Flush();
      streams[stream_id].drained = false;
      get_frame(stream_id);
      zm_dump_frame(frame, "Had to seek backwards");
    }
  }
  // Seeking seems to typically seek to a keyframe, so then we have to decode until we get the frame we want.
  if (frame->pts <= seek_target) {
    Debug(1, "Frame pts %" PRId64 " + duration %" PRId64 "= %" PRId64 " <=? %" PRId64,
          frame->pts,
#if LIBAVCODEC_VERSION_CHECK(60, 3, 0, 3, 0)
          frame->duration, frame->pts + frame->duration,
#else
          frame->pkt_duration, frame->pts + frame->pkt_duration,
#endif
          seek_target);
    // A frame covers [pts, pts + duration): at pts + duration the next frame is the one to show.
    while (frame && (frame->pts +
#if LIBAVCODEC_VERSION_CHECK(60, 3, 0, 3, 0)
                     frame->duration
#else
                     frame->pkt_duration
#endif
                     <= seek_target)) {
      if (is_video_stream(input_format_context->streams[stream_id])) {
        zm_dump_video_frame(frame, "pts <= seek_target");
      } else {
        zm_dump_frame(frame, "pts <= seek_target");
      }
      if (!get_frame(stream_id)) {
        Warning("Got no frame. returning nothing");
        return nullptr;
      }
    }
    return frame.get();
  }

  return get_frame(stream_id);
}
