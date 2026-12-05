/*
 * This file is part of the ZoneMinder Project. See AUTHORS file for Copyright information
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation; either version 2 of the License, or (at your
 * option) any later version.
 */

#include "zm_catch2.h"

#include <unistd.h>

// The command line handling lives in zma.cpp; build it here with its main() renamed.
// exit() in a forked child of this binary never returns, so zma's exits end the child with _exit().
#define exit(status) _exit(status)
#define main zma_main
#include "zma.cpp"
#undef main
#undef exit

#include <fcntl.h>
#include <sys/wait.h>
#include <vector>

namespace {
// Run zma's main() on args in a child, which exits before it reaches the
// database for every command line used below. Returns the exit status.
int run_zma(std::vector<const char *> args) {
  args.insert(args.begin(), "zma");
  args.push_back(nullptr);
  fflush(nullptr);
  pid_t pid = fork();
  if (pid == 0) {
    int null_fd = open("/dev/null", O_WRONLY);
    dup2(null_fd, STDOUT_FILENO);
    dup2(null_fd, STDERR_FILENO);
    alarm(10);
    optind = 1;
    _exit(zma_main(static_cast<int>(args.size()) - 1, const_cast<char **>(args.data())) + 100);
  }
  int status = 0;
  waitpid(pid, &status, 0);
  return WIFEXITED(status) ? WEXITSTATUS(status) : -1;
}
}  // namespace

TEST_CASE("zma exits non-zero on a bad command line", "[zmamain]") {
  REQUIRE(run_zma({"-x"}) == 1);
  REQUIRE(run_zma({"--nosuchoption"}) == 1);
  REQUIRE(run_zma({}) == 1);
  REQUIRE(run_zma({"stray"}) == 1);
  REQUIRE(run_zma({"-e", "5", "-n", "-c"}) == 1);
  REQUIRE(run_zma({"-e", "5", "-z", "2"}) == 1);
  REQUIRE(run_zma({"-e", "5", "-s", "=3"}) == 1);
}

TEST_CASE("zma -h and -V exit 0", "[zmamain]") {
  REQUIRE(run_zma({"-h"}) == 0);
  REQUIRE(run_zma({"--help"}) == 0);
  REQUIRE(run_zma({"-V"}) == 0);
}

TEST_CASE("zma ids are positive whole numbers only", "[zmamain]") {
  // strtoull and atoi read these as 12, 12 and 0, and zma went on with event 12
  REQUIRE(run_zma({"-e", "12abc"}) == 1);
  REQUIRE(run_zma({"-e", "abc"}) == 1);
  REQUIRE(run_zma({"-e", "-3"}) == 1);
  REQUIRE(run_zma({"-e", "0"}) == 1);
  REQUIRE(run_zma({"-e", ""}) == 1);
  REQUIRE(run_zma({"-e", "99999999999999999999"}) == 1);
  REQUIRE(run_zma({"-e", "5", "-m", "12abc"}) == 1);
  REQUIRE(run_zma({"-e", "5", "-m", "abc"}) == 1);
  REQUIRE(run_zma({"-e", "5", "-m", "0"}) == 1);
  REQUIRE(run_zma({"-e", "5", "-m", "-1"}) == 1);
  REQUIRE(run_zma({"-e", "5", "-m", "99999999999"}) == 1);
  REQUIRE(run_zma({"-e", "5", "-z", "3x", "-s", "a=1"}) == 1);
  REQUIRE(run_zma({"-e", "5", "-z", "-1", "-s", "a=1"}) == 1);
  REQUIRE(ParseId("7", UINT64_MAX) == 7);
  REQUIRE(ParseId("18446744073709551615", UINT64_MAX) == UINT64_MAX);
  REQUIRE(ParseId("2147483647", INT_MAX) == 2147483647);
  REQUIRE(ParseId("2147483648", INT_MAX) == 0);
  REQUIRE(ParseId(nullptr, INT_MAX) == 0);
}

TEST_CASE("zma: scores are not saved without analysed frames or after a signal", "[zmamain]") {
  // Frames that could not be decoded are skipped; the rest still give scores,
  // including all zeros for an event that really has no alarm frames.
  REQUIRE(ZmaScoresUsable(250, false));
  REQUIRE(ZmaScoresUsable(249, false));
  REQUIRE(ZmaScoresUsable(1, false));

  // No frame analysed: nothing was measured.
  REQUIRE_FALSE(ZmaScoresUsable(0, false));

  // Stopped by a signal: the totals cover part of the event.
  REQUIRE_FALSE(ZmaScoresUsable(40, true));
  REQUIRE_FALSE(ZmaScoresUsable(0, true));
}
