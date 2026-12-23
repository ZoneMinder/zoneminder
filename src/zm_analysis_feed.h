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

#ifndef ZM_ANALYSIS_FEED_H
#define ZM_ANALYSIS_FEED_H

#include "zm_camera_clock.h"
#include "zm_ffmpeg.h"
#include "zm_secondary_stream.h"
#include "zm_time.h"

#include <atomic>
#include <chrono>
#include <condition_variable>
#include <deque>
#include <memory>
#include <mutex>
#include <optional>
#include <thread>

class Image;

// Decodes the monitor's secondary stream when Analysis Source is Secondary,
// so motion detection can run on its small frames while events record the
// main stream.
//
// The secondary stream's relay thread hands packets in (SecondaryStreamSink).
// A decode thread of its own turns them into frames, so a slow decode never
// holds up the relay or its socket consumers: once a packet has waited
// `queue_age` the backlog is dropped and decoding resumes at the next keyframe.
// Packets are decoded only while analysis holds the lease, so a relay kept open
// by a socket consumer alone costs no decoding. The analysis thread takes
// frames by wall-clock time with Select().
class AnalysisFeed : public SecondaryStreamSink {
 public:
  struct Options {
    // Decoding is behind when a packet has waited queue_age. The number waiting
    // does not show it: after a network stall seconds of packets arrive at once
    // and decode in a moment. queue_limit only bounds the memory they take.
    std::chrono::milliseconds queue_age = std::chrono::seconds(2);
    size_t queue_limit = 500;
    // The ring keeps the newest ring_frames frames and none older than
    // ring_age, whichever is fewer: 25 frames are 2 s of a 12 fps stream and
    // 0.8 s of a 30 fps one.
    size_t ring_frames = 25;
    std::chrono::milliseconds ring_age = std::chrono::seconds(2);
    int healthy_after = 5;                   // consecutive frames before use
    // No frame for this long and analysis goes back to the main stream. It
    // has to outlast the wait for a keyframe after a dropped backlog, or a
    // slow decode would flip analysis between the streams.
    std::chrono::milliseconds stale_after = std::chrono::seconds(3);
    std::chrono::milliseconds lease = std::chrono::seconds(10);
    std::chrono::milliseconds never_healthy_warning = std::chrono::seconds(30);
    unsigned int min_size = 64;              // smallest usable width or height
  };

  // How the monitor turns its images. Frames are turned the same way, so
  // they line up with zones drawn on the monitor's picture.
  enum class Orientation { None, Rotate90, Rotate180, Rotate270, FlipHorizontal, FlipVertical };

  struct Settings {
    unsigned int monitor_width = 0;   // after orientation
    unsigned int monitor_height = 0;
    Orientation orientation = Orientation::None;
  };

  struct Frame {
    uint64_t seq = 0;
    SystemTimePoint ts;            // when the packet it came from was read
    int64_t camera_us = 0;         // its camera wall clock time, 0 if none
    unsigned int width = 0;        // after orientation, rounded down to even
    unsigned int height = 0;
    Orientation orientation = Orientation::None;  // as set when decoded
    av_frame_ptr frame;            // as decoded
  };

  AnalysisFeed(unsigned int monitor_id, Options options);
  explicit AnalysisFeed(unsigned int monitor_id) : AnalysisFeed(monitor_id, Options()) {}
  ~AnalysisFeed() override;
  AnalysisFeed(const AnalysisFeed &) = delete;
  AnalysisFeed &operator=(const AnalysisFeed &) = delete;

  void SetSettings(const Settings &settings);
  // Ends the decode thread. Later calls from the relay do nothing.
  void Stop();

  // SecondaryStreamSink, called on the relay thread
  void StreamOpened(const AVCodecParameters *par, AVRational time_base) override;
  void StreamPacket(const AVPacket *packet, SystemTimePoint received) override;
  void StreamClosed() override;
  bool Wanted(std::chrono::steady_clock::time_point now) const override;

  // Called by analysis for each packet while motion detection is on; keeps
  // the secondary stream open (see Wanted()).
  void Lease(std::chrono::steady_clock::time_point now);
  // Frames have kept arriving: healthy_after in a row, the last within
  // stale_after. Analysis uses the feed only while this holds. Logs each
  // change, and warns once if it has not been healthy at all by
  // never_healthy_warning after the lease started.
  bool Healthy(std::chrono::steady_clock::time_point now) const;
  bool Healthy() const { return Healthy(std::chrono::steady_clock::now()); }
  // Frames published since the feed started.
  uint64_t FramesDecoded() const { return frames_decoded_; }
  // Packets the decode thread has finished with, whether or not a frame came
  // of them, and packets never decoded: no lease, a backlog, or before a
  // keyframe. Every packet handed in ends up in one of the two.
  uint64_t PacketsDecoded() const { return packets_decoded_; }
  uint64_t PacketsDropped() const { return packets_dropped_; }
  // Times the "no frames from the secondary stream yet" warning was logged.
  int NoFramesWarnings() const { return no_frames_warnings_; }
  // Times the "secondary stream stopped delivering frames" warning was logged.
  int StoppedWarnings() const { return stopped_warnings_; }

  // The newest frame after `after_seq` read no later than `latest`, or null.
  // With camera_offset, a frame that has a camera time counts as read at
  // that time plus camera_offset (see FeedClockMatch).
  // When frame `after_seq` or later ones have already aged out of the ring,
  // the caller is further behind than the ring is long (a backlog on the
  // main stream, or a main stream that lags the secondary by more). It then
  // gets the oldest frame kept, so motion detection carries on with the
  // nearest frame there is instead of waiting for ones that are gone.
  std::shared_ptr<const Frame> Select(SystemTimePoint latest, uint64_t after_seq,
                                      std::optional<Microseconds> camera_offset = std::nullopt) const;

  // The main stream's side of matching frames by camera time. MainPacket is
  // called on the capture thread for each main video packet, MainReset when
  // the main stream reconnects. MatchMode is for the analysis thread.
  void MainPacket(SystemTimePoint arrival, int64_t camera_us);
  void MainReset() { clock_.ResetMain(); }
  FeedClockMatch::Decision MatchMode(SystemTimePoint now) { return clock_.Decide(Us(now)); }
  std::string MatchReason() { return clock_.Describe(); }

  // The frame as a luma image or in the given colours, turned to the
  // monitor's orientation. Null if the frame has no usable luma plane.
  std::unique_ptr<Image> LumaImage(const Frame &frame) const;
  std::unique_ptr<Image> ColourImage(const Frame &frame, unsigned int colours,
                                     unsigned int subpixelorder) const;

 private:
  struct Item {
    enum class Kind { Open, Packet, Flush, Close } kind;
    AVCodecParameters *par = nullptr;   // Open: owned copy
    AVRational time_base = {1, 1};
    av_packet_ptr packet;
    SystemTimePoint received;
    int64_t camera_us = 0;
    std::chrono::steady_clock::time_point queued;   // Packet: when it was added
  };
  // A packet's read time and camera time, waiting for its frame
  struct Pending {
    int64_t pts;
    SystemTimePoint received;
    int64_t camera_us;
  };

  void Run();
  bool OpenDecoder(const AVCodecParameters *par, AVRational time_base);
  void CloseDecoder();
  void Decode(Item &item);
  void Publish(av_frame_ptr frame, const Pending &times);
  static int64_t Us(SystemTimePoint tp) {
    return std::chrono::duration_cast<Microseconds>(tp.time_since_epoch()).count();
  }
  void ResetHealth();
  static void Orient(Image *image, Orientation orientation);
  static bool Turned(Orientation orientation) {
    return orientation == Orientation::Rotate90 or orientation == Orientation::Rotate270;
  }
  // Whether decoding has fallen behind. Call with mutex_ held.
  bool Behind(std::chrono::steady_clock::time_point now) const;
  // Free Item::par of anything dropped from the queue
  static void Release(Item &item);

  unsigned int monitor_id_;
  Options options_;

  mutable std::mutex mutex_;          // queue, ring, settings
  std::condition_variable cv_;
  std::deque<Item> queue_;
  size_t queued_packets_ = 0;
  bool waiting_for_keyframe_ = true;
  bool stopped_ = false;
  std::thread thread_;
  Settings settings_;
  std::deque<std::shared_ptr<const Frame>> ring_;
  uint64_t evicted_seq_ = 0;          // newest frame dropped from the ring

  // Decode thread only
  AVCodecContext *context_ = nullptr;
  AVRational time_base_ = {1, 1};
  std::deque<Pending> pending_;

  // Guarded by mutex_: what has been warned about, cleared by SetSettings
  unsigned int rejected_width_ = 0;
  unsigned int rejected_height_ = 0;
  bool aspect_warned_ = false;
  // Decode thread: the pixel format last warned about, so it is said once
  std::atomic<int> rejected_format_{-1};

  FeedClockMatch clock_;

  std::atomic<int64_t> lease_ns_{0};
  std::atomic<int64_t> wanted_since_ns_{0};  // when the lease last started
  std::atomic<int64_t> last_frame_ns_{0};
  std::atomic<int> fresh_frames_{0};
  std::atomic<uint64_t> frames_decoded_{0};
  std::atomic<uint64_t> packets_decoded_{0};
  std::atomic<uint64_t> packets_dropped_{0};
  std::atomic<uint64_t> seq_{0};
  // Transition logging: 0 not yet reported, 1 healthy, 2 not healthy
  mutable std::atomic<int> reported_{0};
  mutable std::atomic<bool> never_healthy_warned_{false};
  mutable std::atomic<int> no_frames_warnings_{0};
  mutable std::atomic<int> stopped_warnings_{0};
};

#endif  // ZM_ANALYSIS_FEED_H
