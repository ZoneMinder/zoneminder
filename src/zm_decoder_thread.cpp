#include "zm_decoder_thread.h"

#include "zm_monitor.h"
#include "zm_signal.h"
#include "zm_utils.h"

// Human-readable decoding-mode names for debug logging, defined in zm_monitor.cpp.
extern std::string Decoding_Strings[];

DecoderThread::DecoderThread(Monitor *monitor, bool start) :
  monitor_(monitor), terminate_(false) {
  if (!start) return;
  thread_ = std::thread(&DecoderThread::Run, this);
  if (monitor_->CPUAffinity()) PinToCaptureCpuSet(thread_);
}

DecoderThread::~DecoderThread() {
  Stop();
  if (thread_.joinable()) thread_.join();
}

void DecoderThread::Start() {
  Stop();  // Signal any running thread to terminate first
  if (thread_.joinable()) thread_.join();
  terminate_ = false;
  thread_ = std::thread(&DecoderThread::Run, this);
  if (monitor_->CPUAffinity()) PinToCaptureCpuSet(thread_);
}

void DecoderThread::Stop() {
  terminate_ = true;
}

void DecoderThread::Join() {
  if (thread_.joinable()) thread_.join();
}

void DecoderThread::Run() {
  // Report a stack overflow on this thread like one in main.
  zmSetThreadAltStack();
  Debug(2, "DecoderThread::Run() for %d", monitor_->Id());

  while (!(terminate_ or zm_terminate)) {
    if (!Decode()) {
      if (!(terminate_ or zm_terminate)) {
        // We wait on the packetqueue condition variable instead of sleeping.
        // This allows us to wake up immediately when new packets are queued.
        Microseconds wait_for = monitor_->Active() ? Microseconds(ZM_SAMPLE_RATE) : Microseconds(ZM_SUSPENDED_RATE);
        Debug(2, "Waiting for %" PRId64 "us", int64(wait_for.count()));
        monitor_->GetPacketQueue()->wait_for(wait_for);
      }
    }
  }

  // Release any packets we sent to the codec but never received frames for.
  // The codec context is about to be (or has been) torn down for Pause /
  // reconnect; leaving stale entries would create a permanent latency
  // offset against the next codec context on resume.
  monitor_->flushDecoderQueue();
}

bool DecoderThread::Decode() {
  // Taken once, so every phase below works to the same mode
  const Monitor::DecodingOption effective_decoding = Monitor::EffectiveDecoding(monitor_->decoding, monitor_->GetFeedState());
  AVCodecContext *context = monitor_->GetVideoCodecContext();
  ZMPacketLock packet_lock;
  std::shared_ptr<ZMPacket> packet;

  // ===========================================================================
  // PHASE 1: Try to receive a decoded frame from the decoder
  // ===========================================================================
  // We do receive BEFORE send (reverse of normal libavcodec workflow) because
  // we need to maintain packet locks on packets while they're in the decoder.
  // Packets in decoder_queue have been sent but not yet received.

  if (!monitor_->decoder_queue.empty()) {
    // If decoding is on-demand and no longer needed, flush rather than
    // trying to receive stale frames from the decoder.
    bool needs_decoding = Monitor::DecoderOutputWanted(effective_decoding, monitor_->GetDecodeDemand());

    if (!needs_decoding) {
      Debug(1, "Flushing decoder in phase 1: %zu packets queued but decoding no longer needed",
            monitor_->decoder_queue.size());
      avcodec_flush_buffers(context);
      for (auto &lock : monitor_->decoder_queue) {
        if (lock.packet_) {
          lock.packet_->decoded = true;
          lock.packet_->notify_all();
        }
      }
      monitor_->decoder_queue.clear();
      monitor_->decoder_needs_keyframe = true;
      monitor_->packetqueue.notify_all();
      // Fall through to Phase 2 which will skip decoding for the current packet
    } else {
      Debug(2, "Decoder queue has %zu packets, trying receive_frame", monitor_->decoder_queue.size());
      auto &front_lock = monitor_->decoder_queue.front();
      auto front_packet = front_lock.packet_;

      int ret = front_packet->receive_frame(context);
      if (ret > 0) {
        // Success - got a decoded frame; hand it to the packet it came from
        av_frame_ptr frame = std::move(front_packet->in_frame);
        auto match = monitor_->MatchDecodedFrame(frame->pts);
        if (match == monitor_->decoder_queue.end()) {
          Debug(1, "Dropping decoded frame pts %" PRId64 ", older than every packet in the decoder queue", frame->pts);
          return true;
        }
        packet_lock = std::move(*match);
        monitor_->decoder_queue.erase(match);
        packet = packet_lock.packet_;
        packet->in_frame = std::move(frame);
        Debug(2, "Received frame for packet %d, decoder queue pop size=%zu", packet->image_index, monitor_->decoder_queue.size());
        // Continue to PHASE 3 (frame processing)
      } else if (ret < 0) {
        // Decoder error
        return false;
      } else {
        // EAGAIN - no frame available yet.
        // The decoder still requires additional input packets.
        Debug(2, "Decoder needs additional input after packet %d (EAGAIN)", front_packet->image_index);
      }
    }  // end if needs_decoding
  }

  // ===========================================================================
  // PHASE 2: Get a new packet and send it to decoder (if needed)
  // ===========================================================================
  // Only if we didn't receive a frame above

  if (!packet) {
    // Throttle: don't queue too many packets in the decoder
    int max_keyframe = monitor_->packetqueue.get_max_keyframe_interval();
    if ((max_keyframe > 0) &&
        (monitor_->decoder_queue.size() > Monitor::DecoderQueueLimit(max_keyframe, context))) {
      // Only reached when receiving above came back EAGAIN: the codec waits for
      // input, so holding it back would stop decoding for good. Start over from
      // the next keyframe.
      Warning("Decoder queue full (%zu packets) and the codec wants more input, flushing it", monitor_->decoder_queue.size());
      avcodec_flush_buffers(context);
      monitor_->flushDecoderQueue();
      monitor_->decoder_needs_keyframe = true;
    }

    // Get next packet from the main packet queue
    packet_lock = monitor_->packetqueue.get_packet(monitor_->decoder_it);
    packet = packet_lock.packet_;
    if (!packet) {
      Debug(2, "No packet available");
      return false;
    }

    // Audio packets do not need video decoding
    if (packet->codec_type != AVMEDIA_TYPE_VIDEO) {
      Debug(3, "Audio packet %d, marking decoded", packet->image_index);
      packet->decoded = true;
      packet->notify_all();
      monitor_->packetqueue.notify_all();  // Wake up analysis thread
      monitor_->packetqueue.increment_it(monitor_->decoder_it, !monitor_->decoder_queue.empty());
      return true;
    }

    // Check if this packet needs to be sent to the decoder
    bool already_decoded = packet->image || packet->in_frame || !packet->packet->size;
    bool should_decode = !already_decoded
      && monitor_->SendToDecoder(effective_decoding, packet->keyframe, monitor_->GetDecodeDemand());

    if (!should_decode && !monitor_->decoder_queue.empty()) {
      // Viewer stopped (or decoding no longer needed) while packets were
      // queued in the decoder.  Flush the codec so we don't carry stale
      // state, and release all queued packet locks.
      Debug(1, "Flushing decoder: %zu packets queued but decoding no longer needed",
            monitor_->decoder_queue.size());
      avcodec_flush_buffers(context);
      for (auto &lock : monitor_->decoder_queue) {
        if (lock.packet_) {
          lock.packet_->decoded = true;
          lock.packet_->notify_all();
        }
      }
      monitor_->decoder_queue.clear();
      monitor_->packetqueue.notify_all();
    }

    if (should_decode) {
      Debug(2,
        "Sending packet=%d to decoder "
        "key=%d, "
        "flags=0x%x, "
        "pts=%lld, "
        "dts=%lld, "
        "decoder queue size=%zu",
        packet->image_index,
        packet->keyframe,
        packet->packet->flags,
        (long long)packet->packet->pts,
        (long long)packet->packet->dts,
        monitor_->decoder_queue.size()
      );
      SystemTimePoint starttime = std::chrono::system_clock::now();
      int ret = packet->send_packet(context);
      SystemTimePoint endtime = std::chrono::system_clock::now();

      // Warn if send_packet is taking too long
      int fps = static_cast<int>(monitor_->get_capture_fps());
      if (ret >= 0 && packet->keyframe && (effective_decoding == Monitor::DECODING_KEYFRAMES || (effective_decoding == Monitor::DECODING_KEYFRAMESONDEMAND && !monitor_->hasViewers()))) {
        monitor_->decoder_requires_next_packet = true;
        Debug(2, "Decoder requires follow-up packets after keyframe %d (EAGAIN=%s). Capture fps=%d, decoder queue size=%zu, duration=%.3f, ret=%d", packet->image_index, (ret == 0) ? "true" : "false", fps, monitor_->decoder_queue.size(), FPSeconds(endtime - starttime).count(), ret);
      }

      Milliseconds warning_threshold;
      if (monitor_->decoder_requires_next_packet) {
        // Decoder may legitimately require additional packets
        // before producing the first decoded frame.
        warning_threshold = Milliseconds(500);
      } else if (fps > 0) {
        warning_threshold = Milliseconds(1000 / fps);
      } else {
        warning_threshold = Milliseconds(1000);
      }

      if ((endtime - starttime > warning_threshold) && Logger::fetch()->debugOn()) {
        Warning(
            "Decode cycle for packet %d took %.3f seconds%s. "
            "Capture fps=%d, queue size=%zu, keyframe interval=%d, ret=%d",
            packet->image_index,
            FPSeconds(endtime - starttime).count(),
            monitor_->decoder_requires_next_packet
                ? " (keyframe startup / decoder latency)"
                : "",
            fps,
            monitor_->decoder_queue.size(),
            monitor_->packetqueue.get_max_keyframe_interval(),
            ret);
      } else {
        Debug(3, "send_packet took: %.3f seconds. Capture fps is %d", FPSeconds(endtime - starttime).count(), fps);
      }

      if (ret == 0) {
        // EAGAIN - decoder's input buffer is full, need to drain first
        // Return false to let caller wait before retrying
        Debug(2, "send_packet returned EAGAIN, waiting before retry");
        return false;
      } else if (ret < 0) {
        // Warn at the start of a run of rejected packets; a corrupt stream can
        // fail on every packet, so the rest of the run stays at Debug.
        if (monitor_->decode_send_failures++ == 0) {
          Warning("Monitor %u %s: decoder rejected packet %d: %s (%d)",
              monitor_->id, monitor_->name.c_str(), packet->image_index, av_make_error_string(ret).c_str(), ret);
        } else {
          Debug(1, "Monitor %u: decoder rejected packet %d: %s (%d)",
              monitor_->id, packet->image_index, av_make_error_string(ret).c_str(), ret);
        }
        return false;
      }

      if (monitor_->decode_send_failures) {
        Info("Monitor %u %s: decoder accepting packets again after %u rejected",
            monitor_->id, monitor_->name.c_str(), monitor_->decode_send_failures);
        monitor_->decode_send_failures = 0;
      }

      // Success - packet sent to decoder, queue it for receive later
      monitor_->decoder_queue.push_back(std::move(packet_lock));
      monitor_->packetqueue.increment_it(monitor_->decoder_it, false);
      return true;  // Frame will be received on a future call
    }

    // Packet doesn't need decoding (or already has frame/image)
    Debug(2, "Packet %d doesn't need decoding: %s%s", packet->image_index, Decoding_Strings[effective_decoding].c_str(),
          monitor_->decoder_needs_keyframe ? ", the decoder needs a keyframe next" : "");
    monitor_->packetqueue.increment_it(monitor_->decoder_it, !monitor_->decoder_queue.empty());

    // Update last_write_time even when not decoding so that zmwatch
    // doesn't think the monitor has stalled.  This matters for modes
    // like KEYFRAMESONDEMAND where non-keyframe packets are skipped
    // between keyframe decodes.
    if (packet->codec_type == AVMEDIA_TYPE_VIDEO) {
      monitor_->shared_data->last_write_time = std::chrono::system_clock::to_time_t(std::chrono::system_clock::now());
    }
  }

  // ===========================================================================
  // PHASE 3: Convert decoded frame to Image
  // ===========================================================================

  if (packet->in_frame) {
    // Handle hardware-accelerated frames
    int hw_ret = packet->transfer_hwframe(context);
    if (hw_ret < 0) {
      // Hardware transfer failed - frame is unusable
      Debug(1, "Hardware frame transfer failed for packet %d", packet->image_index);
      packet->decoded = true;
      packet->notify_all();
      monitor_->packetqueue.notify_all();
      if (monitor_->decoder_requires_next_packet ) {
        monitor_->decoder_requires_next_packet = false;
      }
      return false;
    }

    monitor_->CheckDecodedSize({packet->in_frame->width, packet->in_frame->height});

    if (!packet->image) {
      // Pick the most pipeline-friendly format Image can represent. If the
      // decoder's native format is one Image supports, capture into that
      // directly so sws_scale becomes a no-op identity copy via av_image_copy
      // (Image::Assign(AVFrame*) takes that fast path on src_fmt == format).
      // Otherwise fall back to YUV420P, which is universally supported and
      // the smallest planar option.
      //
      // Cross-process consistency with zms is maintained per-slot via
      // image_pixelformats[index] (written by WriteShmFrame, read on the
      // zms side before each frame is consumed) — not by pinning the SHM
      // to a single format here.
      unsigned int native_colours, native_subpixelorder;
      AVPixelFormat native_fmt = static_cast<AVPixelFormat>(packet->in_frame->format);
      const char *native_fmt_name = av_get_pix_fmt_name(native_fmt);
      if (!native_fmt_name) native_fmt_name = "unknown";

      if (Monitor::CanPassthroughFormat(native_fmt, monitor_->orientation) && zm_colours_from_pixformat(native_fmt, native_colours, native_subpixelorder)) {
        Debug(1, "Using native frame format %s", native_fmt_name);
      } else {
        Debug(1, "Converting %s to yuv420p for pipeline", native_fmt_name);
        native_colours = ZM_COLOUR_GRAY8;
        native_subpixelorder = ZM_SUBPIX_ORDER_YUV420P;
      }

      packet->image = new Image(monitor_->camera_width, monitor_->camera_height, native_colours, native_subpixelorder);

      bool have_converter = monitor_->setupConvertContext(packet->in_frame.get(), packet->image);
      if (have_converter) {
        if (!packet->image->Assign(packet->in_frame.get(), monitor_->convert_context)) {
          delete packet->image;
          packet->image = nullptr;
        }
      } else {
        delete packet->image;
        packet->image = nullptr;
      }
    }

    // ===========================================================================
    // PHASE 4: Prepare Y-channel image for analysis (if needed)
    // ===========================================================================

    if ((monitor_->shared_data->analysing != Monitor::ANALYSING_NONE) && (monitor_->analysis_image == Monitor::ANALYSISIMAGE_YCHANNEL)) {
      Image *y_image = packet->get_y_image();
      if (y_image) {
        if (packet->in_frame->width != monitor_->camera_width || packet->in_frame->height != monitor_->camera_height) {
          y_image->Scale(monitor_->camera_width, monitor_->camera_height);
        }
        monitor_->applyOrientation(y_image);
      } else if (effective_decoding == Monitor::DECODING_ALWAYS) {
        Error("Want to use y-channel, but no in_frame or wrong format");
      }
    }
  }  // end if packet->in_frame

  // ===========================================================================
  // PHASE 5: Process the RGB image (deinterlace, rotate, privacy, timestamp)
  // ===========================================================================

  if (packet->image) {
    Image *capture_image = packet->image;
    if (monitor_->decoder_requires_next_packet ) {
      monitor_->decoder_requires_next_packet = false;
    }

    // Deinterlacing
    if (monitor_->deinterlacing_value) {
      if (!monitor_->applyDeinterlacing(packet, capture_image)) {
        packet->decoded = true;
        packet->notify_all();
        monitor_->packetqueue.notify_all();  // Wake up analysis thread
        return false;
      }
    }

    // Rotation/flip
    monitor_->applyOrientation(capture_image);

    // Privacy masking
    if (monitor_->privacy_bitmask) {
      capture_image->MaskPrivacy(monitor_->privacy_bitmask);
    }

    // Timestamp overlay
    if (config.timestamp_on_capture) {
      monitor_->TimestampImage(capture_image, packet->timestamp);
    }

    // Write to shared image buffer.
    unsigned int index = (monitor_->shared_data->last_write_index + 1) % monitor_->image_buffer_count;
    monitor_->decoding_image_count++;
    Debug(5, "SHM WRITE packet=%d index=%u", packet->image_index, index);
    monitor_->WriteShmFrame(index, capture_image);
    monitor_->shared_timestamps[index] = zm::chrono::duration_cast<timeval>(packet->timestamp.time_since_epoch());
    monitor_->shared_data->signal = monitor_->signal_check_points ? monitor_->CheckSignal(capture_image) : true;
    monitor_->shared_data->last_write_index = index;
    monitor_->shared_data->last_write_time = std::chrono::system_clock::to_time_t(std::chrono::system_clock::now());

    // Warn if falling behind
    auto lag = std::chrono::system_clock::now() - packet->timestamp;
    if (lag > Seconds(static_cast<int>(config.watch_max_delay))) {
      Warning("Decoding is not keeping up. %.2f seconds behind capture.", FPSeconds(lag).count());
    }
  }

  // Capture paths that deliver a raw Image without an ffmpeg decode (e.g.
  // LocalCamera/V4L2) leave packet->in_frame null even though the pixels are
  // already present. Wrap the image's planes in an AVFrame — no copy, just
  // pointers via PopulateFrame — so in_frame consumers work without a real
  // decode step. Any format the Image supports is fine; consumers that need a
  // specific layout check for themselves (get_y_image, for instance, rejects
  // RGB with a precise "no Y plane" message rather than "no frame").
  //
  // Done here, after PHASE 5, so the frame reflects the oriented/masked image
  // (we don't re-run orientation on a shared Y plane), and after the codec
  // phases so transfer_hwframe is never called with a null codec context.
  // videostore is unaffected: it prefers packet->image for frame data and
  // always derives pts from packet->timestamp, never in_frame->pts.
  if (packet->image && !packet->in_frame) {
    av_frame_ptr synth{av_frame_alloc()};
    if (synth && (packet->image->PopulateFrame(synth.get()) >= 0)) {
      packet->in_frame = std::move(synth);
      Debug(2, "Synthesized in_frame from image for packet %d (%s)",
            packet->image_index, av_get_pix_fmt_name(packet->image->PixFormat()));
    }
  }

  packet->decoded = true;
  packet->notify_all();
  monitor_->packetqueue.notify_all();  // Wake up analysis thread waiting for decoded packets
  return true;
}
