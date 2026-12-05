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

#ifndef ZM_CAMERA_CLOCK_H
#define ZM_CAMERA_CLOCK_H

#include <cstdint>
#include <deque>
#include <mutex>
#include <string>
#include <utility>

// The camera's wall clock as one stream session reports it. RTSP cameras
// send RTCP sender reports that tie the stream's RTP timestamps to their own
// clock, and FFmpeg gives each packet that time once the first report is in.
// This tracks the offset between when packets arrive here and the time the
// camera puts on them, and whether that time can be trusted. All times are
// microseconds since the Unix epoch. Not thread safe; see FeedClockMatch.
class CameraClock {
 public:
  struct Options {
    int min_run = 25;                  // consistent packets before the time is used
    int64_t min_span_us = 2000000;     // and the arrival time they cover
    int64_t window_us = 10000000;      // the offset is the minimum over this much arrival time
    int64_t backward_us = 1000000;     // camera time may step back this far (reordered frames)
    int64_t frozen_us = 1000000;       // camera time standing still this long is frozen
    int64_t earlier_us = 1000000;      // an offset this far below the minimum is a jump
    int64_t later_us = 5000000;        // and this far above it
  };
  // Why the time is or is not usable
  enum class State { NoTime, Settling, Usable, Frozen, Jumped };

  CameraClock() : CameraClock(Options()) {}
  explicit CameraClock(Options options) : options_(options) {}

  void Reset();
  // camera_us of 0 or less: the packet carried no camera time.
  void Add(int64_t arrival_us, int64_t camera_us);

  State GetState() const { return state_; }
  bool Usable() const { return state_ == State::Usable; }
  // Arrival minus camera time: the least over the window, which is the
  // packets that were delayed least on the way. Only meaningful when Usable().
  int64_t Offset() const { return window_.empty() ? 0 : window_.front().second; }
  static const char *StateName(State state);

 private:
  // Starts a new run with this packet as its first. state is what is
  // reported until the run is long enough to use.
  void StartRun(State state, int64_t arrival_us, int64_t camera_us);

  Options options_;
  State state_ = State::NoTime;
  // (arrival, offset) with offsets rising from front to back, so the front is
  // the window's minimum
  std::deque<std::pair<int64_t, int64_t>> window_;
  int run_ = 0;
  int64_t run_start_us_ = 0;
  int64_t max_camera_us_ = 0;
  int64_t camera_advanced_us_ = 0;  // arrival time when camera time last moved on
};

// Decides how secondary stream frames are matched to main stream packets
// for Analysis Source = Secondary. By camera time when both streams carry a
// usable camera time on one clock, as two streams of one camera do. By
// arrival time otherwise: no camera time (not RTSP, no sender report yet),
// a time that is frozen or jumps, or two clocks that plainly differ.
//
// The camera's clock does not have to be right, only shared. A secondary
// frame matched by camera time is given its camera time plus the main
// stream's offset: the time a main packet captured at the same moment
// arrived. The main stream is fed on the capture thread, the secondary on
// the relay thread, and Decide() runs on the analysis thread.
class FeedClockMatch {
 public:
  struct Options {
    CameraClock::Options clock;
    int64_t same_clock_us = 3000000;   // the offsets of one clock differ by less
    int64_t retry_us = 30000000;       // after a time that froze, jumped or differed, wait this long
  };
  struct Decision {
    bool camera_time = false;
    int64_t main_offset_us = 0;   // when camera_time
    bool changed = false;         // since the last Decide()
    std::string reason;           // when changed
  };

  FeedClockMatch() : FeedClockMatch(Options()) {}
  explicit FeedClockMatch(Options options);

  void AddMain(int64_t arrival_us, int64_t camera_us);
  void AddSecondary(int64_t arrival_us, int64_t camera_us);
  // A stream reconnected: its offset starts again
  void ResetMain();
  void ResetSecondary();

  Decision Decide(int64_t now_us);
  // Whether camera time could be used right now, and why or why not
  std::string Describe();

 private:
  // unsteady: the time is not just missing or settling, it misbehaved
  bool Usable(char *why, size_t size, bool *unsteady) const;
  Options options_;
  std::mutex mutex_;
  CameraClock main_;
  CameraClock secondary_;
  bool camera_time_ = false;
  bool fell_back_ = false;
  int64_t fell_back_us_ = 0;
};

#endif  // ZM_CAMERA_CLOCK_H
