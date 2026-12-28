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

#include "zm_catch2.h"

#include "zm_monitor.h"

#include <type_traits>
#include <utility>

// Monitor::UpdateFPS() turns the interval between two readings into a rate and
// decides whether to refresh Monitor_Status. A backward wall clock step made
// that interval negative, suppressing every update until wall time caught up;
// a forward step produced one huge interval and a near-zero rate. The interval
// clocks are therefore steady_clock (TimePoint), as the rest of the repo does
// for measured intervals. refs #4242

namespace {

// The members are protected, so expose their declared types through the return
// type. This needs no Monitor instance and no connect().
class FpsClockProbe : public Monitor {
 public:
  auto LastFpsTime() const -> decltype(last_fps_time) { return last_fps_time; }
  auto LastStatusTime() const -> decltype(last_status_time) { return last_status_time; }
  auto LastAnalysisFpsTime() const -> decltype(last_analysis_fps_time) {
    return last_analysis_fps_time;
  }
};

}  // namespace

TEST_CASE("Monitor measures fps and status intervals on the steady clock", "[Monitor][fps]") {
  REQUIRE(std::is_same<decltype(std::declval<FpsClockProbe>().LastFpsTime()), TimePoint>::value);
  REQUIRE(std::is_same<decltype(std::declval<FpsClockProbe>().LastStatusTime()), TimePoint>::value);
  REQUIRE(std::is_same<decltype(std::declval<FpsClockProbe>().LastAnalysisFpsTime()),
                       TimePoint>::value);
}
