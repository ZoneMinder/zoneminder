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

#include "zm_analysis_feed.h"

#include "zm_image.h"
#include "zm_logger.h"

#include <algorithm>
#include <cmath>
#include <utility>

AnalysisFeed::AnalysisFeed(unsigned int monitor_id, Options options) :
  monitor_id_(monitor_id),
  options_(options) {
}

AnalysisFeed::~AnalysisFeed() {
  Stop();
}

void AnalysisFeed::Release(Item &item) {
  if (item.par)
    avcodec_parameters_free(&item.par);
}

void AnalysisFeed::SetSettings(const Settings &settings) {
  std::lock_guard<std::mutex> lock(mutex_);
  settings_ = settings;
  // Sizes are checked against the monitor again, and warned about again
  rejected_width_ = rejected_height_ = 0;
  aspect_warned_ = false;
  rejected_format_ = -1;
}

void AnalysisFeed::Stop() {
  std::thread thread;
  {
    std::lock_guard<std::mutex> lock(mutex_);
    stopped_ = true;
    for (Item &item : queue_)
      Release(item);
    queue_.clear();
    queued_packets_ = 0;
    thread = std::move(thread_);
  }
  cv_.notify_all();
  if (thread.joinable())
    thread.join();
  ResetHealth();
}

void AnalysisFeed::StreamOpened(const AVCodecParameters *par, AVRational time_base) {
  Item item;
  item.kind = Item::Kind::Open;
  item.par = avcodec_parameters_alloc();
  if (!item.par or avcodec_parameters_copy(item.par, par) < 0) {
    Release(item);
    return;
  }
  item.time_base = time_base;
  // A new session of the secondary stream: its camera time starts again
  clock_.ResetSecondary();
  {
    std::lock_guard<std::mutex> lock(mutex_);
    if (stopped_) {
      Release(item);
      return;
    }
    if (!thread_.joinable())
      thread_ = std::thread(&AnalysisFeed::Run, this);
    waiting_for_keyframe_ = true;
    queue_.push_back(std::move(item));
  }
  cv_.notify_all();
}

bool AnalysisFeed::Behind(std::chrono::steady_clock::time_point now) const {
  if (queued_packets_ >= options_.queue_limit)
    return true;
  auto oldest = std::find_if(queue_.begin(), queue_.end(),
                             [](const Item &item) { return item.kind == Item::Kind::Packet; });
  return oldest != queue_.end() and now - oldest->queued > options_.queue_age;
}

void AnalysisFeed::StreamPacket(const AVPacket *packet, SystemTimePoint received) {
  const bool keyframe = packet->flags & AV_PKT_FLAG_KEY;
  const int64_t camera_us = PacketCameraTimeUs(packet);
  const auto now = std::chrono::steady_clock::now();
  clock_.AddSecondary(Us(received), camera_us);
  {
    std::lock_guard<std::mutex> lock(mutex_);
    if (stopped_ or !thread_.joinable())
      return;
    if (!Wanted(now)) {
      // Nobody is analysing: Analysis Source is back on Primary, or motion
      // detection is off, and a socket consumer is what keeps the stream
      // open. Decode nothing, and start again at a keyframe when asked.
      waiting_for_keyframe_ = true;
      ++packets_dropped_;
      return;
    }
    if (Behind(now)) {
      // Decoding has fallen behind. Drop the backlog and pick up at the next
      // keyframe rather than holding up the relay.
      Debug(1, "Monitor %u: analysis decode is behind, dropping %zu packets", monitor_id_,
            queued_packets_);
      for (auto it = queue_.begin(); it != queue_.end();) {
        if (it->kind == Item::Kind::Packet) {
          it = queue_.erase(it);
        } else {
          ++it;
        }
      }
      packets_dropped_ += queued_packets_;
      queued_packets_ = 0;
      waiting_for_keyframe_ = true;
    }
    if (waiting_for_keyframe_) {
      if (!keyframe) {
        ++packets_dropped_;
        return;
      }
      waiting_for_keyframe_ = false;
      Item flush;
      flush.kind = Item::Kind::Flush;
      queue_.push_back(std::move(flush));
    }
    Item item;
    item.kind = Item::Kind::Packet;
    item.packet = av_packet_ptr{av_packet_alloc()};
    if (!item.packet or av_packet_ref(item.packet.get(), packet) < 0) {
      ++packets_dropped_;
      return;
    }
    item.received = received;
    item.camera_us = camera_us;
    item.queued = now;
    queue_.push_back(std::move(item));
    ++queued_packets_;
  }
  cv_.notify_all();
}

void AnalysisFeed::StreamClosed() {
  clock_.ResetSecondary();
  {
    std::lock_guard<std::mutex> lock(mutex_);
    if (stopped_ or !thread_.joinable())
      return;
    Item item;
    item.kind = Item::Kind::Close;
    queue_.push_back(std::move(item));
  }
  cv_.notify_all();
  // Unusable from now: analysis goes back to the main stream at once
  fresh_frames_ = 0;
}

bool AnalysisFeed::Wanted(std::chrono::steady_clock::time_point now) const {
  int64_t lease = lease_ns_;
  return lease and SteadyClockNanos(now) - lease < std::chrono::duration_cast<std::chrono::nanoseconds>(options_.lease).count();
}

void AnalysisFeed::Lease(std::chrono::steady_clock::time_point now) {
  if (!Wanted(now)) {
    // Analysis has just started (again): the relay is only now asked to open
    // the stream, so the wait for its first frames starts here.
    wanted_since_ns_ = SteadyClockNanos(now);
    never_healthy_warned_ = false;
    // Frames from before the gap say nothing about the stream now, and their
    // going stale while nobody asked is not the stream stopping
    fresh_frames_ = 0;
    reported_ = 0;
  }
  lease_ns_ = SteadyClockNanos(now);
}

bool AnalysisFeed::Healthy(std::chrono::steady_clock::time_point now) const {
  // Without a lease nobody is analysing, so the stream is not asked for and
  // there is nothing to report
  if (!Wanted(now))
    return false;
  const int64_t now_ns = SteadyClockNanos(now);
  bool healthy = fresh_frames_ >= options_.healthy_after
                 and now_ns - last_frame_ns_ < std::chrono::duration_cast<std::chrono::nanoseconds>(options_.stale_after).count();

  int state = healthy ? 1 : 2;
  int previous = reported_.exchange(state);
  if (previous != state) {
    if (healthy) {
      Info("Monitor %u: motion detection is using the secondary stream", monitor_id_);
    } else if (previous == 1) {
      Warning("Monitor %u: the secondary stream stopped delivering frames,"
              " motion detection is using the main stream", monitor_id_);
      ++stopped_warnings_;
    }
  }
  // Frames have come since the lease started, so "no frames yet" no longer
  // applies; losing them is logged above
  if (healthy)
    never_healthy_warned_ = true;
  if (!healthy and previous != 1 and !never_healthy_warned_) {
    int64_t since = wanted_since_ns_;
    if (since and now_ns - since > std::chrono::duration_cast<std::chrono::nanoseconds>(options_.never_healthy_warning).count()
        and !never_healthy_warned_.exchange(true)) {
      Warning("Monitor %u: no frames from the secondary stream yet,"
              " motion detection is using the main stream", monitor_id_);
      ++no_frames_warnings_;
    }
  }
  return healthy;
}

void AnalysisFeed::ResetHealth() {
  fresh_frames_ = 0;
}

std::shared_ptr<const AnalysisFeed::Frame> AnalysisFeed::Select(SystemTimePoint latest,
                                                                 uint64_t after_seq,
                                                                 std::optional<Microseconds> camera_offset) const {
  std::lock_guard<std::mutex> lock(mutex_);
  for (auto it = ring_.rbegin(); it != ring_.rend(); ++it) {
    const Frame &frame = **it;
    if (frame.seq <= after_seq)
      break;  // older ones are scored already
    SystemTimePoint ts = frame.ts;
    if (camera_offset and frame.camera_us > 0)
      ts = SystemTimePoint(std::chrono::duration_cast<SystemTimePoint::duration>(
                             Microseconds(frame.camera_us) + *camera_offset));
    if (ts <= latest)
      return *it;
  }
  // Nothing matched, and the caller's last frame or ones after it have left
  // the ring: it is a whole ring behind
  if (evicted_seq_ and evicted_seq_ >= after_seq and !ring_.empty() and ring_.front()->seq > after_seq)
    return ring_.front();
  return nullptr;
}

void AnalysisFeed::MainPacket(SystemTimePoint arrival, int64_t camera_us) {
  clock_.AddMain(Us(arrival), camera_us);
}

void AnalysisFeed::Run() {
  std::unique_lock<std::mutex> lock(mutex_);
  while (true) {
    cv_.wait(lock, [this] { return stopped_ or !queue_.empty(); });
    if (stopped_)
      break;
    Item item = std::move(queue_.front());
    queue_.pop_front();
    if (item.kind == Item::Kind::Packet)
      --queued_packets_;
    lock.unlock();

    switch (item.kind) {
      case Item::Kind::Open:
        CloseDecoder();
        if (!OpenDecoder(item.par, item.time_base))
          ResetHealth();
        break;
      case Item::Kind::Flush:
        if (context_)
          avcodec_flush_buffers(context_);
        pending_.clear();
        break;
      case Item::Kind::Packet:
        Decode(item);
        ++packets_decoded_;
        break;
      case Item::Kind::Close:
        CloseDecoder();
        ResetHealth();
        break;
    }
    Release(item);
    lock.lock();
  }
  lock.unlock();
  CloseDecoder();
}

bool AnalysisFeed::OpenDecoder(const AVCodecParameters *par, AVRational time_base) {
  const AVCodec *codec = avcodec_find_decoder(par->codec_id);
  if (!codec) {
    Warning("Monitor %u: no decoder for the secondary stream's %s video", monitor_id_,
            avcodec_get_name(par->codec_id));
    return false;
  }
  context_ = avcodec_alloc_context3(codec);
  if (!context_)
    return false;
  if (avcodec_parameters_to_context(context_, par) < 0) {
    CloseDecoder();
    return false;
  }
  // Small frames: one thread keeps the cost low and the latency at one frame
  context_->thread_count = 1;
  context_->pkt_timebase = time_base;
  time_base_ = time_base;
  int ret = avcodec_open2(context_, codec, nullptr);
  if (ret < 0) {
    Warning("Monitor %u: unable to open the %s decoder for the secondary stream: %s", monitor_id_,
            codec->name, av_make_error_string(ret).c_str());
    CloseDecoder();
    return false;
  }
  pending_.clear();
  Debug(1, "Monitor %u: decoding the secondary stream with %s", monitor_id_, codec->name);
  return true;
}

void AnalysisFeed::CloseDecoder() {
  if (context_)
    avcodec_free_context(&context_);
  context_ = nullptr;
  pending_.clear();
}

void AnalysisFeed::Decode(Item &item) {
  if (!context_)
    return;
  // Decoders reorder and delay frames, so each frame finds its read time by
  // pts. Entries for frames that never come out age away.
  pending_.push_back({item.packet->pts, item.received, item.camera_us});
  while (pending_.size() > 64)
    pending_.pop_front();

  int ret = avcodec_send_packet(context_, item.packet.get());
  if (ret < 0 and ret != AVERROR(EAGAIN)) {
    Debug(1, "Monitor %u: secondary stream decode error: %s", monitor_id_,
          av_make_error_string(ret).c_str());
    return;
  }
  while (true) {
    av_frame_ptr frame{av_frame_alloc()};
    if (!frame)
      return;
    ret = avcodec_receive_frame(context_, frame.get());
    if (ret < 0)
      return;  // EAGAIN, EOF or an error: wait for more input

    Pending times = {AV_NOPTS_VALUE, item.received, item.camera_us};
    int64_t pts = frame->best_effort_timestamp != AV_NOPTS_VALUE ? frame->best_effort_timestamp : frame->pts;
    bool found = false;
    if (pts != AV_NOPTS_VALUE) {
      for (auto it = pending_.begin(); it != pending_.end(); ++it) {
        if (it->pts == pts) {
          times = *it;
          pending_.erase(it);
          found = true;
          break;
        }
      }
    }
    if (!found and !pending_.empty()) {
      times = pending_.front();
      pending_.pop_front();
    }
    Publish(std::move(frame), times);
  }
}

void AnalysisFeed::Publish(av_frame_ptr frame, const Pending &times) {
  const AVPixFmtDescriptor *desc = av_pix_fmt_desc_get(static_cast<AVPixelFormat>(frame->format));
  // LumaImage() reads plane 0 as one byte a pixel
  if (!desc or (desc->flags & AV_PIX_FMT_FLAG_RGB) or !(desc->flags & AV_PIX_FMT_FLAG_PLANAR)
      or desc->comp[0].depth != 8) {
    if (rejected_format_.exchange(frame->format) != frame->format) {
      Warning("Monitor %u: the secondary stream decodes to %s, which has no 8 bit luma plane;"
              " motion detection stays on the main stream",
              monitor_id_, desc ? desc->name : "an unknown format");
    }
    fresh_frames_ = 0;
    return;
  }

  Settings settings;
  unsigned int width = static_cast<unsigned int>(frame->width) & ~1u;
  unsigned int height = static_cast<unsigned int>(frame->height) & ~1u;
  {
    std::lock_guard<std::mutex> lock(mutex_);
    settings = settings_;
    if (Turned(settings.orientation))
      std::swap(width, height);

    bool too_small = width < options_.min_size or height < options_.min_size;
    bool too_big = settings.monitor_width and settings.monitor_height
                   and (width > settings.monitor_width or height > settings.monitor_height);
    if (too_small or too_big) {
      if (width != rejected_width_ or height != rejected_height_) {
        rejected_width_ = width;
        rejected_height_ = height;
        Warning("Monitor %u: the secondary stream is %ux%u, %s; motion detection stays on the main stream",
                monitor_id_, width, height,
                too_small ? "too small to analyse" : "larger than the monitor's own size");
      }
      fresh_frames_ = 0;
      return;
    }
    if (!aspect_warned_ and settings.monitor_width and settings.monitor_height) {
      double feed_aspect = static_cast<double>(width) / height;
      double main_aspect = static_cast<double>(settings.monitor_width) / settings.monitor_height;
      if (std::fabs(feed_aspect / main_aspect - 1.0) > 0.03) {
        aspect_warned_ = true;
        Warning("Monitor %u: the secondary stream is %ux%u but the monitor is %ux%u. Zones are"
                " stretched to fit; check they cover the same picture.", monitor_id_, width, height,
                settings.monitor_width, settings.monitor_height);
      }
    }
  }

  auto published = std::make_shared<Frame>();
  published->seq = ++seq_;
  published->ts = times.received;
  published->camera_us = times.camera_us;
  published->width = width;
  published->height = height;
  published->orientation = settings.orientation;
  published->frame = std::move(frame);

  const SystemTimePoint now = std::chrono::system_clock::now();
  {
    std::lock_guard<std::mutex> lock(mutex_);
    ring_.push_back(std::move(published));
    while (ring_.size() > options_.ring_frames
           or (ring_.size() > 1 and now - ring_.front()->ts > options_.ring_age)) {
      evicted_seq_ = ring_.front()->seq;
      ring_.pop_front();
    }
  }
  const int64_t now_ns = SteadyClockNanos(std::chrono::steady_clock::now());
  const int64_t last_ns = last_frame_ns_.exchange(now_ns);
  ++frames_decoded_;
  // After a silence the count starts again: a few late frames are not a
  // stream that is back
  if (last_ns and now_ns - last_ns >= std::chrono::duration_cast<std::chrono::nanoseconds>(options_.stale_after).count())
    fresh_frames_ = 0;
  if (fresh_frames_ < options_.healthy_after)
    ++fresh_frames_;
}

void AnalysisFeed::Orient(Image *image, Orientation orientation) {
  switch (orientation) {
    case Orientation::Rotate90: image->Rotate(90); break;
    case Orientation::Rotate180: image->Rotate(180); break;
    case Orientation::Rotate270: image->Rotate(270); break;
    case Orientation::FlipHorizontal: image->Flip(true); break;
    case Orientation::FlipVertical: image->Flip(false); break;
    case Orientation::None: break;
  }
}

std::unique_ptr<Image> AnalysisFeed::LumaImage(const Frame &frame) const {
  const AVFrame *f = frame.frame.get();
  if (!f or !f->data[0])
    return nullptr;
  // Even-sized and before orientation
  const bool turned = Turned(frame.orientation);
  unsigned int width = turned ? frame.height : frame.width;
  unsigned int height = turned ? frame.width : frame.height;
  // Wrap the decoder's plane with its real stride, then copy: the decoder
  // reuses its buffers once the frame is released.
  Image wrapped(width, f->linesize[0], height, 1, ZM_SUBPIX_ORDER_NONE, f->data[0], 0);
  auto image = std::unique_ptr<Image>(new Image(wrapped));
  Orient(image.get(), frame.orientation);
  return image;
}

std::unique_ptr<Image> AnalysisFeed::ColourImage(const Frame &frame, unsigned int colours,
                                                 unsigned int subpixelorder) const {
  const AVFrame *f = frame.frame.get();
  if (!f)
    return nullptr;
  const bool turned = Turned(frame.orientation);
  unsigned int width = turned ? frame.height : frame.width;
  unsigned int height = turned ? frame.width : frame.height;
  auto image = std::unique_ptr<Image>(new Image(width, height, colours, subpixelorder));
  if (!image->Assign(f))
    return nullptr;
  Orient(image.get(), frame.orientation);
  return image;
}
