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

#include "zm_secondary_stream.h"

#include "zm_logger.h"
#include "zm_signal.h"
#include "zm_stream_socket.h"
#include "zm_stream_socket_protocol.h"
#include "zm_utils.h"

#include <algorithm>
#include <cinttypes>

using namespace zm::stream_socket;

namespace {

constexpr std::chrono::seconds kOpenTimeout(20);   // covers find_stream_info too
constexpr std::chrono::seconds kMaxBackoff(30);
// How long to leave an input that has nothing to give right now
constexpr std::chrono::milliseconds kAgainWait(10);
// A video pts this far behind the last one means the camera restarted its
// clock; consumers have to re-base, so the stream takes a new generation.
constexpr int64_t kPtsRewindUs = 10 * AV_TIME_BASE;

int64_t SteadyNowNs() {
  return std::chrono::duration_cast<std::chrono::nanoseconds>(
      std::chrono::steady_clock::now().time_since_epoch()).count();
}

}  // namespace

SecondaryStream::SecondaryStream(unsigned int monitor_id, Config config, StreamSocket *socket,
                                 std::shared_ptr<SecondaryStreamSink> sink) :
  monitor_id_(monitor_id),
  config_(std::move(config)),
  masked_path_(url_for_log(config_.path)),
  socket_(socket),
  sink_(std::move(sink)) {
}

SecondaryStream::~SecondaryStream() {
  Stop();
}

void SecondaryStream::Start() {
  if (thread_.joinable())
    return;
  stop_ = false;
  // A consumer that connects before the camera stream is open still gets a
  // snapshot, as it does on the main socket.
  Report(0, "");
  thread_ = std::thread(&SecondaryStream::Run, this);
}

void SecondaryStream::Stop() {
  if (!thread_.joinable())
    return;
  {
    std::lock_guard<std::mutex> lock(wait_mutex_);
    stop_ = true;
  }
  wait_cv_.notify_all();
  thread_.join();
}

int64_t SecondaryStream::RescalePts(int64_t pts, AVRational time_base) {
  if (pts == AV_NOPTS_VALUE)
    return AV_NOPTS_VALUE;
  return av_rescale_q(pts, time_base, AV_TIME_BASE_Q);
}

void SecondaryStream::SetDeadline(std::chrono::milliseconds from_now) {
  deadline_ns_ = SteadyNowNs() + std::chrono::duration_cast<std::chrono::nanoseconds>(from_now).count();
  timed_out_ = false;
}

int SecondaryStream::InterruptCallback(void *opaque) {
  SecondaryStream *self = static_cast<SecondaryStream *>(opaque);
  if (self->stop_ or zm_terminate)
    return 1;
  // FFmpeg calls this while it waits for the camera, so a read that is blocked
  // on a quiet stream still ends when the last consumer has been gone for linger
  if (self->relaying_ and self->IdleExpired())
    return 1;
  if (SteadyNowNs() > self->deadline_ns_) {
    self->timed_out_ = true;
    return 1;
  }
  return 0;
}

bool SecondaryStream::Wanted() const {
  return socket_->ClientCount() > 0
         or (sink_ and sink_->Wanted(std::chrono::steady_clock::now()));
}

bool SecondaryStream::IdleExpired() {
  if (idle_expired_)
    return true;
  const auto now = std::chrono::steady_clock::now();
  if (now - idle_checked_ < config_.poll_interval)
    return false;
  idle_checked_ = now;
  if (Wanted()) {
    idle_ = false;
  } else if (!idle_) {
    idle_ = true;
    idle_since_ = now;
  } else if (now - idle_since_ >= config_.linger) {
    idle_expired_ = true;
  }
  return idle_expired_;
}

void SecondaryStream::Wait(std::chrono::milliseconds delay) {
  std::unique_lock<std::mutex> lock(wait_mutex_);
  wait_cv_.wait_for(lock, delay, [this] { return stop_.load(); });
}

void SecondaryStream::Report(uint16_t code, const std::string &message) {
  if (code == kEventConnectionFailed) {
    health_code_ = code;
    health_message_ = message;
  } else {
    health_code_ = 0;
    health_message_.clear();
  }
  const uint64_t now_us = std::chrono::duration_cast<std::chrono::microseconds>(
      std::chrono::system_clock::now().time_since_epoch()).count();

  MonitorEvent snapshot;
  snapshot.code = kEventSnapshot;
  snapshot.wall_clock_us = now_us;
  snapshot.has_wall_clock = true;
  if (health_code_ != 0) {
    snapshot.health_code = health_code_;
    snapshot.has_health_code = true;
    snapshot.message = health_message_;
  }
  socket_->SetSnapshotEvent(BuildEvent(snapshot));

  if (code == 0)
    return;
  MonitorEvent event;
  event.code = code;
  event.wall_clock_us = now_us;
  event.has_wall_clock = true;
  event.message = message;
  socket_->SendMonitorEvent(BuildEvent(event));
}

void SecondaryStream::Run() {
  Debug(1, "Monitor %u: secondary stream relay ready for %s", monitor_id_, masked_path_.c_str());
  std::chrono::milliseconds backoff = config_.retry_delay;

  while (!stop_ and !zm_terminate) {
    // The camera stream is only held while somebody is connected, or while
    // the sink wants it
    if (!Wanted()) {
      Wait(config_.poll_interval);
      continue;
    }

    if (!Open()) {
      // Tell consumers once, not on every retry
      if (health_code_ == 0 and !stop_)
        Report(kEventConnectionFailed, "Unable to open the secondary stream");
      Wait(backoff);
      backoff = std::min<std::chrono::milliseconds>(backoff * 2, kMaxBackoff);
      continue;
    }
    if (health_code_ != 0)
      Report(kEventConnectionRestored, "");
    Info("Monitor %u: relaying secondary stream from %s", monitor_id_, masked_path_.c_str());
    ++opens_;
    open_ = true;

    Ended ended = Relay();
    // Only a stream that kept delivering earns a quick retry. One that opens
    // and then goes quiet until the read times out has been open just as long.
    if (delivered_for_ >= config_.stable_after)
      backoff = config_.retry_delay;

    open_ = false;
    Close();
    if (sink_)
      sink_->StreamClosed();
    // No stream any more: consumers still connected see the generation change
    // and get fresh HELLOs when it is opened again.
    socket_->SetStreams(nullptr, {0, 0}, nullptr);
    socket_->InvalidateKeyframe();
    if (ended == Ended::Failed) {
      Report(kEventConnectionFailed, "The secondary stream ended");
      Wait(backoff);
      backoff = std::min<std::chrono::milliseconds>(backoff * 2, kMaxBackoff);
    } else if (ended == Ended::Idle) {
      Info("Monitor %u: closed secondary stream, nobody is using it", monitor_id_);
    }
  }
  Debug(1, "Monitor %u: secondary stream relay stopped", monitor_id_);
}

bool SecondaryStream::Open() {
  AVDictionary *opts = nullptr;
  std::string url = config_.path;
  if (!config_.user.empty())
    url = UrlWithCredentials(url, config_.user, config_.pass);
  SetRtspTransport(&opts, url, config_.method);
  av_dict_set(&opts, "protocol_whitelist", config_.protocol_whitelist.c_str(), 0);

  format_context_ = avformat_alloc_context();
  if (!format_context_) {
    av_dict_free(&opts);
    return false;
  }
  format_context_->interrupt_callback.callback = InterruptCallback;
  format_context_->interrupt_callback.opaque = this;
  format_context_->flags |= AVFMT_FLAG_NOBUFFER | AVFMT_FLAG_FLUSH_PACKETS;

  SetDeadline(kOpenTimeout);
  int ret = avformat_open_input(&format_context_, url.c_str(), nullptr, &opts);
  av_dict_free(&opts);
  if (ret != 0) {
    // avformat_open_input frees the context on failure
    format_context_ = nullptr;
    if (!stop_)
      Warning("Monitor %u: unable to open secondary stream at %s: %s", monitor_id_,
              masked_path_.c_str(), av_make_error_string(ret).c_str());
    return false;
  }

  SetDeadline(kOpenTimeout);
  ret = avformat_find_stream_info(format_context_, nullptr);
  if (ret < 0) {
    if (!stop_)
      Warning("Monitor %u: unable to find stream info for secondary stream at %s: %s",
              monitor_id_, masked_path_.c_str(), av_make_error_string(ret).c_str());
    Close();
    return false;
  }

  video_index_ = -1;
  audio_index_ = -1;
  for (unsigned int i = 0; i < format_context_->nb_streams; ++i) {
    const AVStream *stream = format_context_->streams[i];
    if (stream->codecpar->codec_id == AV_CODEC_ID_NONE)
      continue;
    if (video_index_ < 0 and is_video_stream(stream))
      video_index_ = i;
    else if (audio_index_ < 0 and is_audio_stream(stream))
      audio_index_ = i;
  }
  if (video_index_ < 0 and audio_index_ < 0) {
    Warning("Monitor %u: secondary stream at %s has no video or audio",
            monitor_id_, masked_path_.c_str());
    Close();
    return false;
  }

  // A SecondPath set up only to supply audio has no video; it is relayed as it is.
  const AVStream *video = video_index_ >= 0 ? format_context_->streams[video_index_] : nullptr;
  const AVStream *audio = audio_index_ >= 0 ? format_context_->streams[audio_index_] : nullptr;
  AVRational frame_rate = {0, 0};
  if (video)
    frame_rate = av_guess_frame_rate(format_context_, format_context_->streams[video_index_], nullptr);
  socket_->SetStreams(video ? video->codecpar : nullptr, frame_rate,
                      audio ? audio->codecpar : nullptr);
  last_video_pts_ = AV_NOPTS_VALUE;
  if (sink_ and video)
    sink_->StreamOpened(video->codecpar, video->time_base);
  Debug(1, "Monitor %u: secondary stream has %s%s%s", monitor_id_,
        video ? avcodec_get_name(video->codecpar->codec_id) : "no video",
        audio ? " and " : "", audio ? avcodec_get_name(audio->codecpar->codec_id) : "");
  return true;
}

void SecondaryStream::Close() {
  if (format_context_)
    avformat_close_input(&format_context_);
  format_context_ = nullptr;
  video_index_ = -1;
  audio_index_ = -1;
}

SecondaryStream::Ended SecondaryStream::Relay() {
  av_packet_ptr packet{av_packet_alloc()};
  if (!packet)
    return Ended::Failed;
  AVStream *video = video_index_ >= 0 ? format_context_->streams[video_index_] : nullptr;
  AVStream *audio = audio_index_ >= 0 ? format_context_->streams[audio_index_] : nullptr;

  using Clock = std::chrono::steady_clock;
  const Clock::time_point started = Clock::now();
  Clock::time_point first_packet;
  Clock::time_point last_packet = started;
  bool any_packet = false;
  delivered_for_ = Clock::duration::zero();
  idle_ = false;
  idle_expired_ = false;
  idle_checked_ = started;
  relaying_ = true;
  // The interrupt callback reads the idle state only while this runs
  struct NotRelaying {
    bool &relaying;
    ~NotRelaying() { relaying = false; }
  } not_relaying{relaying_};

  while (!stop_ and !zm_terminate) {
    SetDeadline(config_.read_timeout);
    int ret = av_read_frame(format_context_, packet.get());
    if (timed_out_) {
      // FFmpeg hands over the packets it was still holding before it reports
      // an interrupted read. They are as old as the timeout: relayed, they
      // would pass for a stream that had come back.
      Info("Monitor %u: secondary stream read ended: no packet for %.1f s", monitor_id_,
           std::chrono::duration<double>(config_.read_timeout).count());
      return Ended::Failed;
    }
    if (ret == AVERROR(EAGAIN)) {
      // Nothing to read yet. That is no packet, so it neither renews the read
      // timeout nor skips the idle check.
      if (IdleExpired())
        return Ended::Idle;
      if (Clock::now() - last_packet >= config_.read_timeout) {
        Info("Monitor %u: secondary stream read ended: no packet for %.1f s", monitor_id_,
             std::chrono::duration<double>(config_.read_timeout).count());
        return Ended::Failed;
      }
      Wait(kAgainWait);
      continue;
    }
    if (ret < 0) {
      if (stop_)
        return Ended::Stopped;
      // The callback interrupted the read because nobody is connected
      if (idle_expired_)
        return Ended::Idle;
      Info("Monitor %u: secondary stream read ended: %s", monitor_id_,
           av_make_error_string(ret).c_str());
      return Ended::Failed;
    }
    last_packet = Clock::now();
    if (!any_packet) {
      any_packet = true;
      first_packet = last_packet;
    }
    delivered_for_ = last_packet - first_packet;

    if (video and packet->stream_index == video_index_) {
      const SystemTimePoint received = std::chrono::system_clock::now();
      int64_t pts = RescalePts(packet->pts, video->time_base);
      if (pts != AV_NOPTS_VALUE) {
        if (last_video_pts_ != AV_NOPTS_VALUE and pts < last_video_pts_ - kPtsRewindUs) {
          Info("Monitor %u: secondary stream timestamps went back %" PRId64 " us,"
               " announcing it again", monitor_id_, last_video_pts_ - pts);
          socket_->SetStreams(nullptr, {0, 0}, nullptr);
          socket_->SetStreams(video->codecpar,
                              av_guess_frame_rate(format_context_, video, nullptr),
                              audio ? audio->codecpar : nullptr);
          if (sink_) {
            sink_->StreamClosed();
            sink_->StreamOpened(video->codecpar, video->time_base);
          }
        }
        last_video_pts_ = pts;
      }
      socket_->SendMedia(packet.get(), StreamId::Video, packet->flags & AV_PKT_FLAG_KEY, pts);
      if (sink_)
        sink_->StreamPacket(packet.get(), received);
    } else if (audio and packet->stream_index == audio_index_) {
      socket_->SendMedia(packet.get(), StreamId::Audio, false,
                         RescalePts(packet->pts, audio->time_base));
    }
    av_packet_unref(packet.get());

    if (IdleExpired())
      return Ended::Idle;
  }
  return Ended::Stopped;
}
