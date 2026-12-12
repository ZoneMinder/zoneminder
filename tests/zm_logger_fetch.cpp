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

#include "zm_logger.h"

#include <atomic>
#include <thread>
#include <vector>

// With no logger in place, the first log call creates one (Logger::fetchSlow).
// Two threads making that first call together each built their own: both
// filled the static code tables at once, and the second constructor found the
// first instance and panicked. The RTSP stream sources hit it, because their
// write thread logs as it starts while the thread that created the source logs
// from OnPacket; the macOS CI job crashed in those tests with a segfault.
TEST_CASE("Threads making the first log call together share one logger", "[logger]") {
  constexpr int kThreads = 8;
  constexpr int kRounds = 50;

  for (int round = 0; round < kRounds; round++) {
    logTerm();  // no logger, so the next fetch has to create one

    std::atomic<int> waiting(kThreads);
    std::vector<Logger *> got(kThreads, nullptr);
    std::vector<std::thread> threads;
    for (int i = 0; i < kThreads; i++) {
      threads.emplace_back([&waiting, &got, i] {
        // Line every thread up so the fetches overlap
        waiting--;
        while (waiting.load() > 0) std::this_thread::yield();
        got[i] = Logger::fetch();
      });
    }
    for (std::thread &t : threads) t.join();

    Logger *logger = Logger::fetch();
    REQUIRE(logger != nullptr);
    for (int i = 0; i < kThreads; i++) {
      INFO("round " << round << ", thread " << i);
      REQUIRE(got[i] == logger);
    }
  }
  logTerm();
}
