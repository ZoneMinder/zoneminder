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
constexpr std::chrono::seconds kReadTimeout(10);
constexpr std::chrono::seconds kMaxBackoff(30);
// A stream relayed for less than this before it failed is retried with the
// growing delay, as one that will not open is.
constexpr std::chrono::seconds kStableRelay(10);
// A video pts this far behind the last one means the camera restarted its
// clock; consumers have to re-base, so the stream takes a new generation.
constexpr int64_t kPtsRewindUs = 10 * AV_TIME_BASE;

int64_t SteadyNowNs() {
  return std::chrono::duration_cast<std::chrono::nanoseconds>(
      std::chrono::steady_clock::now().time_since_epoch()).count();
}

}  // namespace

SecondaryStream::SecondaryStream(unsigned int monitor_id, Config config, StreamSocket *socket) :
  monitor_id_(monitor_id),
  config_(std::move(config)),
  masked_path_(remove_authentication(config_.path)),
  socket_(socket) {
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

void SecondaryStream::SetDeadline(std::chrono::seconds from_now) {
  deadline_ns_ = SteadyNowNs() + std::chrono::duration_cast<std::chrono::nanoseconds>(from_now).count();
}

int SecondaryStream::InterruptCallback(void *opaque) {
  SecondaryStream *self = static_cast<SecondaryStream *>(opaque);
  if (self->stop_ or zm_terminate)
    return 1;
  return SteadyNowNs() > self->deadline_ns_ ? 1 : 0;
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
    // The camera stream is only held while somebody is connected
    if (socket_->ClientCount() == 0) {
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

    const auto opened_at = std::chrono::steady_clock::now();
    Ended ended = Relay();
    if (std::chrono::steady_clock::now() - opened_at >= kStableRelay)
      backoff = config_.retry_delay;

    open_ = false;
    Close();
    // No stream any more: consumers still connected see the generation change
    // and get fresh HELLOs when it is opened again.
    socket_->SetStreams(nullptr, {0, 0}, nullptr);
    socket_->InvalidateKeyframe();
    if (ended == Ended::Failed) {
      Report(kEventConnectionFailed, "The secondary stream ended");
      Wait(backoff);
      backoff = std::min<std::chrono::milliseconds>(backoff * 2, kMaxBackoff);
    } else if (ended == Ended::Idle) {
      Info("Monitor %u: closed secondary stream, nobody is connected", monitor_id_);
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
  Clock::time_point last_check = Clock::now();
  Clock::time_point idle_since;
  bool idle = false;

  while (!stop_ and !zm_terminate) {
    SetDeadline(kReadTimeout);
    int ret = av_read_frame(format_context_, packet.get());
    if (ret == AVERROR(EAGAIN))
      continue;
    if (ret < 0) {
      if (stop_)
        return Ended::Stopped;
      Info("Monitor %u: secondary stream read ended: %s", monitor_id_,
           av_make_error_string(ret).c_str());
      return Ended::Failed;
    }

    if (video and packet->stream_index == video_index_) {
      int64_t pts = RescalePts(packet->pts, video->time_base);
      if (pts != AV_NOPTS_VALUE) {
        if (last_video_pts_ != AV_NOPTS_VALUE and pts < last_video_pts_ - kPtsRewindUs) {
          Info("Monitor %u: secondary stream timestamps went back %" PRId64 " us,"
               " announcing it again", monitor_id_, last_video_pts_ - pts);
          socket_->SetStreams(nullptr, {0, 0}, nullptr);
          socket_->SetStreams(video->codecpar,
                              av_guess_frame_rate(format_context_, video, nullptr),
                              audio ? audio->codecpar : nullptr);
        }
        last_video_pts_ = pts;
      }
      socket_->SendMedia(packet.get(), StreamId::Video, packet->flags & AV_PKT_FLAG_KEY, pts);
    } else if (audio and packet->stream_index == audio_index_) {
      socket_->SendMedia(packet.get(), StreamId::Audio, false,
                         RescalePts(packet->pts, audio->time_base));
    }
    av_packet_unref(packet.get());

    Clock::time_point now = Clock::now();
    if (now - last_check < config_.poll_interval)
      continue;
    last_check = now;
    if (socket_->ClientCount() > 0) {
      idle = false;
    } else if (!idle) {
      idle = true;
      idle_since = now;
    } else if (now - idle_since >= config_.linger) {
      return Ended::Idle;
    }
  }
  return Ended::Stopped;
}
