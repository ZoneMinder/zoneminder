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

#include "zm_camera_clock.h"

#include <cstdio>
#include <cstdlib>

const char *CameraClock::StateName(State state) {
  switch (state) {
    case State::NoTime: return "no camera time";
    case State::Settling: return "camera time not yet steady";
    case State::Usable: return "camera time steady";
    case State::Frozen: return "camera time frozen";
    case State::Jumped: return "camera time jumped";
  }
  return "unknown";
}

void CameraClock::Reset() {
  state_ = State::NoTime;
  window_.clear();
  run_ = 0;
}

void CameraClock::StartRun(State state, int64_t arrival_us, int64_t camera_us) {
  state_ = state;
  window_.clear();
  window_.emplace_back(arrival_us, arrival_us - camera_us);
  run_ = 1;
  run_start_us_ = arrival_us;
  max_camera_us_ = camera_us;
  camera_advanced_us_ = arrival_us;
}

void CameraClock::Add(int64_t arrival_us, int64_t camera_us) {
  if (camera_us <= 0) {
    Reset();
    return;
  }
  if (run_ == 0) {
    StartRun(State::Settling, arrival_us, camera_us);
    return;
  }

  if (camera_us > max_camera_us_) {
    max_camera_us_ = camera_us;
    camera_advanced_us_ = arrival_us;
  } else if (camera_us < max_camera_us_ - options_.backward_us) {
    StartRun(State::Jumped, arrival_us, camera_us);
    return;
  } else if (arrival_us - camera_advanced_us_ > options_.frozen_us) {
    // Starting again from here, it is frozen again frozen_us later, and a run
    // never lasts min_span_us
    StartRun(State::Frozen, arrival_us, camera_us);
    return;
  }

  // Packets that waited arrive with a larger offset, which the minimum
  // ignores. The offset cannot shrink, or grow by seconds, unless the clock
  // moved.
  const int64_t offset = arrival_us - camera_us;
  const int64_t least = window_.front().second;
  if (offset < least - options_.earlier_us or offset > least + options_.later_us) {
    StartRun(State::Jumped, arrival_us, camera_us);
    return;
  }

  while (!window_.empty() and window_.back().second >= offset)
    window_.pop_back();
  window_.emplace_back(arrival_us, offset);
  while (window_.size() > 1 and window_.front().first < arrival_us - options_.window_us)
    window_.pop_front();

  ++run_;
  if (run_ >= options_.min_run and arrival_us - run_start_us_ >= options_.min_span_us)
    state_ = State::Usable;
}

FeedClockMatch::FeedClockMatch(Options options) :
  options_(options),
  main_(options.clock),
  secondary_(options.clock) {
}

void FeedClockMatch::AddMain(int64_t arrival_us, int64_t camera_us) {
  std::lock_guard<std::mutex> lock(mutex_);
  main_.Add(arrival_us, camera_us);
}

void FeedClockMatch::AddSecondary(int64_t arrival_us, int64_t camera_us) {
  std::lock_guard<std::mutex> lock(mutex_);
  secondary_.Add(arrival_us, camera_us);
}

void FeedClockMatch::ResetMain() {
  std::lock_guard<std::mutex> lock(mutex_);
  main_.Reset();
}

void FeedClockMatch::ResetSecondary() {
  std::lock_guard<std::mutex> lock(mutex_);
  secondary_.Reset();
}

bool FeedClockMatch::Usable(char *why, size_t size, bool *unsteady) const {
  const auto bad = [](const CameraClock &clock) {
    return clock.GetState() == CameraClock::State::Frozen or clock.GetState() == CameraClock::State::Jumped;
  };
  if (unsteady)
    *unsteady = bad(main_) or bad(secondary_);
  if (!main_.Usable()) {
    snprintf(why, size, "main stream: %s", CameraClock::StateName(main_.GetState()));
  } else if (!secondary_.Usable()) {
    snprintf(why, size, "secondary stream: %s", CameraClock::StateName(secondary_.GetState()));
  } else if (std::llabs(main_.Offset() - secondary_.Offset()) > options_.same_clock_us) {
    if (unsteady)
      *unsteady = true;
    snprintf(why, size, "the two streams' camera clocks differ by %.1f s",
             std::llabs(main_.Offset() - secondary_.Offset()) / 1000000.0);
  } else {
    snprintf(why, size, "both streams carry camera time on one clock");
    return true;
  }
  return false;
}

std::string FeedClockMatch::Describe() {
  std::lock_guard<std::mutex> lock(mutex_);
  char why[128];
  Usable(why, sizeof(why), nullptr);
  return why;
}

FeedClockMatch::Decision FeedClockMatch::Decide(int64_t now_us) {
  std::lock_guard<std::mutex> lock(mutex_);
  char why[128];
  bool unsteady = false;
  const bool usable = Usable(why, sizeof(why), &unsteady);

  Decision decision;
  if (camera_time_ and !usable) {
    camera_time_ = false;
    // A stream that reconnected has to settle again, which is wait enough.
    // A time that froze, jumped or left the other stream's clock may do it again.
    if (unsteady) {
      fell_back_ = true;
      fell_back_us_ = now_us;
    }
    decision.changed = true;
    decision.reason = why;
  } else if (!camera_time_ and usable
             and (!fell_back_ or now_us - fell_back_us_ >= options_.retry_us)) {
    camera_time_ = true;
    decision.changed = true;
    decision.reason = why;
  }
  decision.camera_time = camera_time_;
  if (camera_time_)
    decision.main_offset_us = main_.Offset();
  return decision;
}
