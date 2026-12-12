/*
 * This file is part of the ZoneMinder Project. See AUTHORS file for Copyright information
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation; either version 2 of the License, or (at your
 * option) any later version.
 */

#include "zm_catch2.h"

// The helpers live in zmc.cpp; build it here with its main() renamed.
#define main zmc_main
#include "zmc.cpp"
#undef main
#include "zm_monitor.h"

#include <atomic>
#include <fstream>
#include <sstream>
#include <getopt.h>
#include <string>
#include <vector>

namespace {
std::string fake_escape(const std::string &s) { return s; }

// Run getopt_long over args with zmc's option string; returns options seen in order.
std::string parse(std::vector<const char *> args) {
  static struct option long_options[] = {
    {"protocol", 1, nullptr, 'r'}, {"help", 0, nullptr, 'h'}, {nullptr, 0, nullptr, 0}};
  args.insert(args.begin(), "zmc");
  std::vector<char *> argv;
  for (const char *a : args) argv.push_back(const_cast<char *>(a));
  optind = 1;
  opterr = 0;
  std::string seen;
  int idx = 0;
  int c;
  while ((c = getopt_long(static_cast<int>(argv.size()), argv.data(), kZmcShortOptions, long_options, &idx)) != -1) {
    seen += static_cast<char>(c);
    if (c == 'r') seen += std::string("=") + optarg;
  }
  return seen;
}
}  // namespace

TEST_CASE("zmc short -r takes the protocol", "[zmcmain]") {
  REQUIRE(parse({"-r", "http", "-H", "cam"}) == "r=httpH");
}

TEST_CASE("zmc -m takes a positive whole number only", "[zmcmain]") {
  REQUIRE(ParseMonitorId("3") == 3);
  REQUIRE(ParseMonitorId("2147483647") == 2147483647);
  // atoi() read these as 12, 0 and 0, and the first one started monitor 12
  REQUIRE(ParseMonitorId("12abc") == -1);
  REQUIRE(ParseMonitorId("abc") == -1);
  REQUIRE(ParseMonitorId("0") == -1);
  REQUIRE(ParseMonitorId("-3") == -1);
  REQUIRE(ParseMonitorId("") == -1);
  REQUIRE(ParseMonitorId(nullptr) == -1);
  REQUIRE(ParseMonitorId("99999999999") == -1);
}

TEST_CASE("zmc -h is a flag and does not eat the next argument", "[zmcmain]") {
  REQUIRE(parse({"-h", "-m", "3"}) == "hm");
}

TEST_CASE("remote monitor filter matches only the given parts", "[zmcmain]") {
  REQUIRE(Monitor::RemoteMonitorFilter("", "cam", "80", "/x", fake_escape)
          == " AND `Host` = 'cam' AND `Port` = '80' AND `Path` = '/x'");
  REQUIRE(Monitor::RemoteMonitorFilter("http", "cam", "", "", fake_escape)
          == " AND `Protocol` = 'http' AND `Host` = 'cam'");
}

TEST_CASE("remote monitor filter escapes values", "[zmcmain]") {
  auto esc = [](const std::string &s) { return "<" + s + ">"; };
  REQUIRE(Monitor::RemoteMonitorFilter(nullptr, "h", "1", "p", esc)
          == " AND `Host` = '<h>' AND `Port` = '<1>' AND `Path` = '<p>'");
}

TEST_CASE("interruptible sleep stops when asked and keeps ticking", "[zmcmain]") {
  std::atomic<int> ticks{0};
  auto start = std::chrono::steady_clock::now();
  bool done = InterruptibleSleep(std::chrono::seconds(30),
                                 [&]() { return ticks.load() >= 3; }, [&]() { ticks++; });
  REQUIRE_FALSE(done);
  REQUIRE(ticks == 3);
  REQUIRE(std::chrono::steady_clock::now() - start < std::chrono::seconds(2));
  REQUIRE(InterruptibleSleep(std::chrono::milliseconds(150), []() { return false; }, nullptr));
}

TEST_CASE("zmc paces each monitor from its own sleep history", "[zmcmain]") {
  CapturePacer first;
  // A monitor with a 200ms target whose frame took 60ms sleeps the remainder.
  REQUIRE(first.SleepFor(Milliseconds(200), Milliseconds(60)) == Milliseconds(140));

  // A 40ms monitor must not add back the first monitor's 140ms sleep. With one
  // shared sleep_time that is 40 - (20 - 140) = 160ms, eight times the sleep
  // this monitor should take.
  CapturePacer second;
  REQUIRE(second.SleepFor(Milliseconds(40), Milliseconds(20)) == Milliseconds(20));

  // The sleep this monitor took is part of its next interval, so it is added
  // back exactly once.
  REQUIRE(first.SleepFor(Milliseconds(200), Milliseconds(250)) == Milliseconds(90));
}

TEST_CASE("zmc pacing never sleeps longer than one frame interval", "[zmcmain]") {
  CapturePacer pacer;
  const Microseconds delay(40000);
  // A delta far below zero, as a step back of the clock would give
  REQUIRE(pacer.SleepFor(delay, Microseconds(-5000000)) == delay);
  // and the pacer is back to normal on the next frame
  REQUIRE(pacer.SleepFor(delay, delay) <= delay);
}

TEST_CASE("zmc pacing does not build up credit after a slow frame", "[zmcmain]") {
  CapturePacer pacer;
  REQUIRE(pacer.SleepFor(Milliseconds(100), Milliseconds(900)) == Milliseconds(-100));
}

namespace {
std::string ReadZmcSource() {
  std::ifstream in(std::string(ZM_SOURCE_DIR) + "/src/zmc.cpp");
  std::stringstream ss;
  ss << in.rdbuf();
  return ss.str();
}
}  // namespace

TEST_CASE("prime failure logs an error on the first failure and every 60th", "[zmcmain]") {
  const std::string src = ReadZmcSource();
  const auto pos = src.find("Failed to prime capture of initial monitor");
  REQUIRE(pos != std::string::npos);
  const std::string before = src.substr(pos > 200 ? pos - 200 : 0, pos > 200 ? 200 : pos);
  REQUIRE(before.find("prime_capture_log_count % 60 == 0") != std::string::npos);
}

TEST_CASE("zmc clears zm_reload before reloading so a SIGHUP during reload is kept", "[zmcmain]") {
  const std::string src = ReadZmcSource();
  const auto reload = src.find("monitor->Reload();");
  REQUIRE(reload != std::string::npos);
  const auto start = src.rfind("if (zm_reload) {", reload);
  REQUIRE(start != std::string::npos);
  const auto clear = src.find("zm_reload = false;", start);
  REQUIRE(clear != std::string::npos);
  REQUIRE(clear < reload);
  // No clear after the reload finished, which would drop a SIGHUP that arrived meanwhile.
  size_t depth = 0, end = std::string::npos;
  for (size_t i = src.find('{', start); i < src.size(); ++i) {
    if (src[i] == '{') ++depth;
    else if (src[i] == '}' && --depth == 0) { end = i; break; }
  }
  REQUIRE(end != std::string::npos);
  REQUIRE(src.substr(reload, end - reload).find("zm_reload = false") == std::string::npos);
}

TEST_CASE("zmc keeps the -r/--protocol value for the remote monitor filter", "[zmcmain]") {
  const std::string src = ReadZmcSource();
  REQUIRE(src.find("case 'r':\n      protocol = optarg;") != std::string::npos);
}

