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

// Re-runs this binary through /proc/self/exe and replaces libc's sigaction, so
// it is Linux only.
#if defined(__linux__)

#include "zm_logger.h"
#include "zm_utils.h"

#include <cerrno>
#include <chrono>
#include <csignal>
#include <cstdlib>
#include <dlfcn.h>
#include <sys/wait.h>
#include <thread>
#include <unistd.h>

// With ZM_TEST_FAIL_SIGACTION set, installing a SIGUSR1 handler fails, which
// makes Logger::initialise() call Fatal(). Everything else goes to libc.
extern "C" int sigaction(int signum, const struct sigaction *act, struct sigaction *oldact) noexcept {
  if (signum == SIGUSR1 && act && getenv("ZM_TEST_FAIL_SIGACTION")) {
    errno = EINVAL;
    return -1;
  }
  using Real = int (*)(int, const struct sigaction *, struct sigaction *);
  static Real real = reinterpret_cast<Real>(dlsym(RTLD_NEXT, "sigaction"));
  return real(signum, act, oldact);
}

// Run by the test below in a fresh process, where the database queue thread
// is running as it is in a daemon. Hidden, so it never runs on its own.
TEST_CASE("logInit child whose sigaction fails", "[.][logger_fatal_init_child]") {
  // logPrint drops a Fatal no output wants, and the terminal is off when
  // stdout is not a tty, so send it to a log file.
  Logger::Options options(Logger::NOLOG, Logger::NOLOG, Logger::FATAL, Logger::NOLOG);
  options.mLogFile = stringtf("/tmp/zm_test_fatal_init_%d.log", getpid());
  unlink(options.mLogFile.c_str());
  logInit("zm_test_fatal_init", options);
  // Fatal() exits, so getting here means initialise() did not call it.
  _exit(0);
}

// Fatal() in Logger::initialise() calls logTerm() while logInit() holds
// instance_mutex. logTerm() locked it again, so the process hung for good
// instead of exiting.
TEST_CASE("A Fatal while the logger is being set up exits instead of hanging", "[logger]") {
  pid_t pid = fork();
  REQUIRE(pid >= 0);
  if (pid == 0) {
    setenv("ZM_TEST_FAIL_SIGACTION", "1", 1);
    execl("/proc/self/exe", "tests", "[logger_fatal_init_child]", static_cast<char *>(nullptr));
    _exit(127);
  }

  int status = 0;
  pid_t done = 0;
  // Fatal() gives the database queue up to 5 seconds to stop
  auto deadline = std::chrono::steady_clock::now() + std::chrono::seconds(20);
  while ((done = waitpid(pid, &status, WNOHANG)) == 0 && std::chrono::steady_clock::now() < deadline)
    std::this_thread::sleep_for(std::chrono::milliseconds(50));
  if (done == 0) {
    kill(pid, SIGKILL);
    waitpid(pid, &status, 0);
  }

  // The child exits through Fatal(), so the log file is left for us
  unlink(stringtf("/tmp/zm_test_fatal_init_%d.log", pid).c_str());

  REQUIRE(done == pid);
  REQUIRE(WIFEXITED(status));
  // exit(-1) from Fatal(), not 0 (no Fatal) or 127 (exec failed)
  CHECK(WEXITSTATUS(status) == 255);
}

#endif  // __linux__
