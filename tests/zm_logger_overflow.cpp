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
#include "zm_utils.h"

#include <cstdlib>
#include <fstream>
#include <sstream>
#include <string>
#include <vector>
#include <unistd.h>

static std::string slurp(const std::string &path) {
  std::ifstream in(path);
  std::stringstream ss;
  ss << in.rdbuf();
  return ss.str();
}

// vsnprintf returns the length it wanted, not what fit. A message longer than
// logString used to leave the syslog end pointer past the buffer: the database
// path copied past it and the syslog path wrote a NUL there. Camera responses
// reach Error() at any length. Run under ASAN to catch a regression: the
// lengths just past the buffer put the stray NUL in ASAN's redzone, where a
// long one lands in a caller's frame and goes unseen.
TEST_CASE("Logging a message longer than the log buffer stays in bounds") {
  std::string path = stringtf("/tmp/zm_test_loglong_%d.log", getpid());
  unlink(path.c_str());

  setenv("LOG_FLUSH", "1", 1);
  Logger::Options options(Logger::NOLOG, Logger::NOLOG, Logger::INFO, Logger::INFO);
  options.mLogFile = path;
  logInit("zm_test_loglong", options);

  std::vector<size_t> lengths;
  for (size_t length = 4000; length <= 4200; length += 4) lengths.push_back(length);
  lengths.push_back(20000);
  for (size_t length : lengths) {
    std::string query(length, 'x');
    Error("Can't run query %s: %d %s", query.c_str(), 1, "Unknown column");
  }
  Info("still logging");

  std::string contents = slurp(path);
  REQUIRE(contents.find("still logging") != std::string::npos);
  std::istringstream lines(contents);
  std::string line;
  while (std::getline(lines, line)) {
    REQUIRE(line.size() < 4096);
    REQUIRE(line.back() == ']');
  }

  logTerm();
  unlink(path.c_str());
}

// Logged from one place so every line has the same prefix length.
static void LogSized(const std::string &message) {
  Error("%s", message.c_str());
}

// "]\n" and its NUL need three bytes. A message ending at offset 4094 or 4095
// is under the clamp, so strncpy wrote "]\n" or "]" over the NUL without a new
// one, and the line was written out with whatever followed logString.
TEST_CASE("A message ending at the last bytes of the log buffer is terminated") {
  std::string path = stringtf("/tmp/zm_test_logedge_%d.log", getpid());
  unlink(path.c_str());

  setenv("LOG_FLUSH", "1", 1);
  Logger::Options options(Logger::NOLOG, Logger::NOLOG, Logger::INFO, Logger::INFO);
  options.mLogFile = path;
  logInit("zm_test_logedge", options);

  LogSized("probe");
  const std::string probe_line = slurp(path);
  const size_t prefix = probe_line.find("probe");
  REQUIRE(prefix != std::string::npos);
  REQUIRE(prefix < 4000);
  // The date and time at the start of every line, up to the seconds.
  const std::string line_start = probe_line.substr(0, 8);

  for (size_t message_end : {4092u, 4093u, 4094u, 4095u}) {
    CAPTURE(message_end);
    const size_t logged_before = slurp(path).size();

    LogSized(std::string(message_end - prefix, 'x'));
    LogSized("next");

    const std::string contents = slurp(path).substr(logged_before);
    const size_t first_line_end = contents.find('\n');
    REQUIRE(first_line_end != std::string::npos);
    // Room for "]\n" and the NUL: the message is cut to end at 4093 at most.
    REQUIRE(first_line_end <= 4094);
    REQUIRE(contents[first_line_end - 1] == ']');
    // Nothing from past the buffer between the two lines.
    REQUIRE(contents.compare(first_line_end + 1, line_start.size(), line_start) == 0);
    REQUIRE(contents.find("next]") != std::string::npos);
  }

  logTerm();
  unlink(path.c_str());
}

// Each byte of a hexdump takes three characters, so a dump of more than about
// 1350 bytes fills logString. The RTSP client dumps bytes it discards from the
// camera at Warning level, so the camera picks the length.
TEST_CASE("A hexdump longer than the log buffer stays in bounds") {
  std::string path = stringtf("/tmp/zm_test_loghex_%d.log", getpid());
  unlink(path.c_str());

  setenv("LOG_FLUSH", "1", 1);
  Logger::Options options(Logger::NOLOG, Logger::NOLOG, Logger::INFO, Logger::INFO);
  options.mLogFile = path;
  logInit("zm_test_loghex", options);

  std::vector<unsigned char> data(20000, 0xab);
  Hexdump(Logger::WARNING, data.data(), static_cast<int>(data.size()));
  Info("still logging");

  std::string contents = slurp(path);
  REQUIRE(contents.find("still logging") != std::string::npos);
  size_t first_line_end = contents.find('\n');
  REQUIRE(first_line_end != std::string::npos);
  REQUIRE(first_line_end < 4096);
  REQUIRE(contents.substr(first_line_end - 1, 1) == "]");
  REQUIRE(contents.find("20000: ab ab ab") != std::string::npos);

  logTerm();
  unlink(path.c_str());
}
