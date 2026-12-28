//
// ZoneMinder Capture Daemon, $Date$, $Revision$
// Copyright (C) 2001-2008 Philip Coombes
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
// Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
//

/*

=head1 NAME

zmc - The ZoneMinder Capture daemon

=head1 SYNOPSIS

 zmc -d <device_path>
 zmc --device <device_path>
 zmc -f <file_path>
 zmc --file <file_path>
 zmc -m <monitor_id>
 zmc --monitor <monitor_id>
 zmc -h
 zmc --help
 zmc -v
 zmc --version

=head1 DESCRIPTION

This binary's job is to sit on a video device and suck frames off it as fast as
possible, this should run at more or less constant speed.

=head1 OPTIONS

 -d, --device <device_path>         - For local cameras, device to access. e.g /dev/video0 etc
 -f, --file <file_path>           - For local images, jpg file to access.
 -m, --monitor <monitor_id>     - ID of the monitor to analyse
 -h, --help                 - Display usage information
 -v, --version              - Print the installed version of ZoneMinder

=cut

*/

#include "zm.h"
#include "zm_camera.h"
#include "zm_db.h"
#include "zm_define.h"
#include "zm_fifo.h"
#include "zm_monitor.h"
#include "zm_signal.h"
#include "zm_stream_socket_protocol.h"
#include "zm_time.h"
#include "zm_utils.h"

#include <algorithm>
#include <cerrno>
#include <climits>
#include <functional>
#include <getopt.h>
#include <iostream>
#include <unistd.h>

static void Usage(int status = 1) {
  fprintf(stderr, "zmc -d <device_path> or -r <proto> -H <host> -P <port> -p <path> or -f <file_path> or -m <monitor_id>\n");

  fprintf(stderr, "Options:\n");
#if defined(BSD)
  fprintf(stderr, "  -d, --device <device_path> : For local cameras, device to access. E.g /dev/bktr0 etc\n");
#else
  fprintf(stderr, "  -d, --device <device_path> : For local cameras, device to access. E.g /dev/video0 etc\n");
#endif
  fprintf(stderr, "  -f, --file <file_path>     : For local images, jpg file to access.\n");
  fprintf(stderr, "  -m, --monitor <monitor_id> : For sources associated with a single monitor\n");
  fprintf(stderr, "  -h, --help                 : This screen\n");
  fprintf(stderr, "  -v, --version              : Report the installed version of ZoneMinder\n");
  exit(status);
}

// -r takes the protocol and -h is a flag
static const char *const kZmcShortOptions = "d:r:H:P:p:f:m:hv";

// The -m argument: a positive integer. Returns -1 for anything else.
static int ParseMonitorId(const char *arg) {
  if (!arg || !*arg) return -1;
  char *end = nullptr;
  errno = 0;
  long id = strtol(arg, &end, 10);
  if (errno || *end || id <= 0 || id > INT_MAX) return -1;
  return static_cast<int>(id);
}

// Pacing feedback for one monitor's configured frame rate. The interval
// measured for the next frame already includes the sleep taken after the
// previous one, so the stored sleep is added back before working out how much
// longer to wait. It has to be per monitor: sharing it lets one monitor's
// delay leak into another's interval, roughly halving everyone's pacing.
class CapturePacer {
 public:
  Microseconds SleepFor(Microseconds delay, Microseconds delta_time) {
    Microseconds sleep = delay - (delta_time - sleep_);
    // Limit negative feedback: an error can lose seconds and then run too
    // fast for a while, so rather accept the frame loss. Likewise a long
    // exposure should not build up credit and burst later.
    if (sleep < (delay * -1)) sleep = delay * -1;
    sleep_ = sleep;
    // Never wait longer than one frame interval, whatever the measured delta was
    if (sleep > delay) return delay;
    return sleep;
  }

 private:
  Microseconds sleep_ = Microseconds(0);
};

// Wait up to total, calling tick() about every 100ms; returns false when stop() ends the wait early.
static bool InterruptibleSleep(std::chrono::milliseconds total, const std::function<bool()> &stop,
                               const std::function<void()> &tick) {
  const auto end = std::chrono::steady_clock::now() + total;
  while (!stop()) {
    const auto now = std::chrono::steady_clock::now();
    if (now >= end) return true;
    if (tick) tick();
    std::this_thread::sleep_for(std::min<std::chrono::steady_clock::duration>(std::chrono::milliseconds(100), end - now));
  }
  return false;
}

int main(int argc, char *argv[]) {
  self = argv[0];

  srand(getpid() * time(nullptr));

  const char *device = "";
  const char *protocol = "";
  const char *host = "";
  const char *port = "";
  const char *path = "";
  const char *file = "";
  int monitor_id = -1;

  static struct option long_options[] = {
    {"device", 1, nullptr, 'd'},
    {"protocol", 1, nullptr, 'r'},
    {"host", 1, nullptr, 'H'},
    {"port", 1, nullptr, 'P'},
    {"path", 1, nullptr, 'p'},
    {"file", 1, nullptr, 'f'},
    {"monitor", 1, nullptr, 'm'},
    {"help", 0, nullptr, 'h'},
    {"version", 0, nullptr, 'v'},
    {nullptr, 0, nullptr, 0}
  };

  while (1) {
    int option_index = 0;

    int c = getopt_long(argc, argv, kZmcShortOptions, long_options, &option_index);
    if ( c == -1 ) {
      break;
    }

    switch (c) {
    case 'd':
      device = optarg;
      break;
    case 'r':
      protocol = optarg;
      break;
    case 'H':
      host = optarg;
      break;
    case 'P':
      port = optarg;
      break;
    case 'p':
      path = optarg;
      break;
    case 'f':
      file = optarg;
      break;
    case 'm':
      monitor_id = ParseMonitorId(optarg);
      if (monitor_id < 0) {
        fprintf(stderr, "Error, invalid monitor id '%s'\n", optarg);
        Usage();
      }
      break;
    case 'h':
      Usage(0);
      break;
    case '?':
      Usage();
      break;
    case 'v':
      std::cout << ZM_VERSION << "\n";
      exit(0);
    default:
      // fprintf(stderr, "?? getopt returned character code 0%o ??\n", c);
      break;
    }
  }

  if ( optind < argc ) {
    fprintf(stderr, "Extraneous options, ");
    while ( optind < argc )
      fprintf(stderr, "%s ", argv[optind++]);
    fprintf(stderr, "\n");
    Usage();
  }

  int modes = ( (device[0]?1:0) + (host[0]?1:0) + (file[0]?1:0) + (monitor_id > 0 ? 1 : 0) );
  if ( modes > 1 ) {
    fprintf(stderr, "Only one of device, host/port/path, file or monitor id allowed\n");
    Usage();
  }

  if ( modes < 1 ) {
    fprintf(stderr, "One of device, host/port/path, file or monitor id must be specified\n");
    Usage();
  }

  char log_id_string[32] = "";
  if ( device[0] ) {
    const char *slash_ptr = strrchr(device, '/');
    snprintf(log_id_string, sizeof(log_id_string), "zmc_d%s", slash_ptr?slash_ptr+1:device);
  } else if ( host[0] ) {
    snprintf(log_id_string, sizeof(log_id_string), "zmc_h%s", host);
  } else if ( file[0] ) {
    const char *slash_ptr = strrchr(file, '/');
    snprintf(log_id_string, sizeof(log_id_string), "zmc_f%s", slash_ptr?slash_ptr+1:file);
  } else {
    snprintf(log_id_string, sizeof(log_id_string), "zmc_m%d", monitor_id);
  }

  logInit(log_id_string);
  zmLoadStaticConfig();
  zmDbConnect();
  zmLoadDBConfig();
  logInit(log_id_string);

  RecordCaptureCpu();
  HwCapsDetect();
#if HAVE_LIBCURL
  curl_global_init(CURL_GLOBAL_DEFAULT);
#endif  // HAVE_LIBCURL

  std::vector<std::shared_ptr<Monitor>> monitors;
#if ZM_HAS_V4L2
  if ( device[0] ) {
    monitors = Monitor::LoadLocalMonitors(device, Monitor::CAPTURE);
  } else
#endif  // ZM_HAS_V4L2
    if ( host[0] ) {
      if (!port[0])
        port = "80";
      monitors = Monitor::LoadRemoteMonitors(protocol, host, port, path, Monitor::CAPTURE);
    } else if ( file[0] ) {
      monitors = Monitor::LoadFileMonitors(file, Monitor::CAPTURE);
    } else {
      std::shared_ptr<Monitor> monitor = Monitor::Load(monitor_id, true, Monitor::CAPTURE);
      if ( monitor ) {
        monitors.push_back(monitor);
      }
    }

  if (monitors.empty()) {
    Error("No monitors found");
    exit(-1);
  } else {
    Debug(2, "%zu monitors loaded", monitors.size());
  }

  // If any monitor this process serves asked for CPU affinity, pin this capture
  // thread to the capture CPU's cache set, so the worker threads it spawns --
  // pinned to the same set -- stay cache-local to it.
  //
  // A single zmc serves more than one monitor only for legacy V4L2 capture cards
  // sharing one device. The capture thread's affinity -- and the affinity its
  // worker threads inherit -- is process-wide, so mixing opted-in and opted-out
  // monitors on such a device is not supported: opted-out monitors' workers would
  // inherit the restriction. Set CPUAffinity the same for all monitors sharing a
  // capture device (and the pairing is unlikely in practice).
  for (const std::shared_ptr<Monitor> &monitor : monitors) {
    if (monitor->CPUAffinity()) {
      PinSelfToCaptureCpuSet();
      break;
    }
  }

  Info("Starting Capture version %s", ZM_VERSION);
  zmSetDefaultHupHandler();
  zmSetDefaultTermHandler();
  zmSetDefaultDieHandler();

  struct sigaction sa;
  sa.sa_handler = SIG_IGN; //handle signal by ignoring
  sigemptyset(&sa.sa_mask);
  sa.sa_flags = 0;
  if (sigaction(SIGCHLD, &sa, 0) == -1) {
    Error("Unable to set SIGCHLD to ignore. There may be zombies.");
  }

  int result = 0;
  int prime_capture_log_count = 0;
  // Tracks whether a monitor's capture pipeline has faulted since it was last
  // healthy, so a single capture_resumed fires once the pipeline recovers. The
  // per-edge events ride the monitor stream socket (no-op until it exists,
  // which is after the first successful prime; observable on every reconnect).
  std::vector<bool> monitor_faulted(monitors.size(), false);
  Seconds reconnect_delay = Seconds(0);
  bool resized_last_time = false;

  while (!zm_terminate) {
    result = 0;

    for (size_t monitor_index = 0; monitor_index < monitors.size(); ++monitor_index) {
      const std::shared_ptr<Monitor> &monitor = monitors[monitor_index];
      std::string sql = stringtf(
                          "INSERT INTO Monitor_Status (MonitorId,Status,CaptureFPS,AnalysisFPS,CaptureBandwidth)"
                          " VALUES (%u, 'Running',0,0,0) ON DUPLICATE KEY UPDATE Status='Running',CaptureFPS=0,AnalysisFPS=0,CaptureBandwidth=0",
                          monitor->Id());
      zmDbDo(sql);

      monitor->LoadCamera();

      // Start the media stream socket before the first connect attempt so a
      // consumer can observe connection/prime faults that happen before the
      // camera ever comes up (the listener needs no camera, only lifecycle
      // events until the first HELLO).
      monitor->StartStreamSocket();
      monitor->StartSecondaryStream();

      // connect() sizes shared memory, so an Auto monitor has to know its size
      // by now. There is no shared memory yet, and so no heartbeat to keep fresh.
      Seconds resolve_delay = Seconds(0);
      int resolve_log_count = 0;
      while (!zm_terminate and !zm_reload and !monitor->ResolveCameraSize()) {
        if (resolve_log_count % 60 == 0) {
          logPrintf(Logger::ERROR + monitor->Importance(), "Unable to find out the camera resolution of monitor %d %s",
              monitor->Id(), monitor->Name());
        } else {
          Debug(1, "Unable to find out the camera resolution");
        }
        resolve_log_count++;
        if (resolve_delay < Seconds(static_cast<int>(config.watch_max_delay))) {
          resolve_delay++;
        }
        InterruptibleSleep(std::chrono::duration_cast<std::chrono::milliseconds>(resolve_delay),
                           []() { return zm_terminate.load() or zm_reload.load(); }, []() {});
      }
      if (zm_terminate) break;
      if (zm_reload) {
        // The camera may stay away for days, so don't make the reload wait for it
        result = -1;
        break;
      }

      bool connection_failed = false;
      while (!monitor->connect() and !zm_terminate) {
        Warning("Couldn't connect to monitor %d", monitor->Id());
        if (!connection_failed) {
          monitor->SendStreamHealthEvent(zm::stream_socket::kEventConnectionFailed,
                                         "Unable to connect to the capture source");
          connection_failed = true;
          monitor_faulted[monitor_index] = true;
        }
        monitor->SetHeartbeatTime(std::chrono::system_clock::now());
        sleep(1);
      }
      if (zm_terminate) break;
      if (connection_failed)
        monitor->SendStreamHealthEvent(zm::stream_socket::kEventConnectionRestored,
                                       "Capture source connection restored");

      SystemTimePoint now = std::chrono::system_clock::now();
      monitor->SetStartupTime(now);

      if (monitor->StartupDelay() > 0) {
        Debug(1, "Doing startup sleep for %ds", monitor->StartupDelay());
        // Keep the heartbeat fresh, or zmwatch restarts us for being stuck.
        for (int i = 0; i < monitor->StartupDelay() and !zm_terminate; i++) {
          monitor->SetHeartbeatTime(std::chrono::system_clock::now());
          std::this_thread::sleep_for(Seconds(1));
        }
      }
      if (zm_terminate) break;

      Seconds sleep_time = Seconds(0);
      bool priming_failed = false;
      while ((monitor->PrimeCapture() <= 0) and !zm_terminate) {
        if (monitor->ResizePending()) break;
        if (prime_capture_log_count % 60 == 0) {
          logPrintf(Logger::ERROR + monitor->Importance(), "Failed to prime capture of initial monitor");
        } else {
          Debug(1, "Failed to prime capture of initial monitor");
        }
        if (!priming_failed) {
          monitor->SendStreamHealthEvent(zm::stream_socket::kEventPrimeCaptureFailed,
                                         "Unable to prime the capture source");
          priming_failed = true;
          monitor_faulted[monitor_index] = true;
        }

        prime_capture_log_count++;
        if (sleep_time < Seconds(static_cast<int>(config.watch_max_delay))) {
          sleep_time++;
        }

        // Keep the heartbeat fresh and stay responsive to SIGTERM while waiting.
        InterruptibleSleep(std::chrono::duration_cast<std::chrono::milliseconds>(sleep_time),
                           []() { return zm_terminate.load(); },
                           [&monitor]() { monitor->SetHeartbeatTime(std::chrono::system_clock::now()); });
      }
      if (zm_terminate) break;
      if (monitor->ResizePending()) {
        // Shared memory has to be mapped again at the new size
        result = -1;
        break;
      }
      monitor->ResetFPSBaseline();
      if (priming_failed)
        monitor->SendStreamHealthEvent(zm::stream_socket::kEventPrimeCaptureRestored,
                                       "Capture priming restored");
      if (monitor_faulted[monitor_index]) {
        monitor->SendStreamHealthEvent(zm::stream_socket::kEventCaptureResumed,
                                       "Capture pipeline resumed");
        monitor_faulted[monitor_index] = false;
      }

      sql = stringtf(
              "INSERT INTO Monitor_Status (MonitorId,Status) VALUES (%u, 'Connected') ON DUPLICATE KEY UPDATE Status='Connected'",
              monitor->Id());
      zmDbDo(sql);
    }  // end foreach monitor

    // No break on zm_terminate here: the capture loop below doesn't run then,
    // and the Close()/disconnect() loop after it must, or the monitors started
    // so far keep their threads and are never freed (their zones hold them).

    TimePoint connect_time = std::chrono::steady_clock::now();
    int failed_monitor_id = monitors[0]->Id();
    // Pacing is measured on the steady clock, so a step of the system clock cannot stretch a sleep
    std::vector<TimePoint> last_capture_times(monitors.size());
    std::vector<CapturePacer> capture_pacers(monitors.size());

    // Skipped when a monitor above has to be resized first
    while (!zm_terminate and result == 0) {
      for (size_t i = 0; i < monitors.size(); i++) {
        monitors[i]->CheckAction();

        if (monitors[i]->Capturing() == Monitor::CAPTURING_ONDEMAND) {
          SystemTimePoint now = std::chrono::system_clock::now();
          monitors[i]->SetHeartbeatTime(now);

          // Captures while watched, through an alarm and its post-event frames,
          // and when a linked monitor alarms; otherwise pauses once it has one
          // image for thumbnails and mode=single.
          const Monitor::OndemandStep step = monitors[i]->CheckOndemand();
          if (step == Monitor::OndemandStep::PAUSE) monitors[i]->Pause();
          if (step == Monitor::OndemandStep::PAUSE or step == Monitor::OndemandStep::SLEEP) {
            monitors[i]->UpdateFPS();
            std::this_thread::sleep_for(Microseconds(100000));
            result = 0;
            continue;
          }
          if (step == Monitor::OndemandStep::PLAY) {
            const int play_result = monitors[i]->Play();
            if (1 > play_result) {
              result = play_result;
              Debug(1, "Failed to play");
              failed_monitor_id = monitors[i]->Id();
              break;
            }
          }
        } // end if ONDEMAND

        if (monitors[i]->PreCapture() < 0) {
          Error("Failed to pre-capture monitor %d %s (%zu/%zu)",
                monitors[i]->Id(), monitors[i]->Name(), i + 1, monitors.size());
          monitors[i]->SendStreamHealthEvent(zm::stream_socket::kEventCaptureFailed,
                                             "Pre-capture failed");
          monitor_faulted[i] = true;
          failed_monitor_id = monitors[i]->Id();
          result = -1;
          break;
        }
        if (monitors[i]->Capture() < 0) {
          if (!zm_terminate)
            logPrintf(Logger::ERROR + monitors[i]->Importance(), "Failed to capture image from monitor %d %s (%zu/%zu)",
                monitors[i]->Id(), monitors[i]->Name(), i + 1, monitors.size());
          monitors[i]->SendStreamHealthEvent(zm::stream_socket::kEventCaptureFailed,
                                             "Capture failed");
          monitor_faulted[i] = true;
          failed_monitor_id = monitors[i]->Id();
          result = -1;
          break;
        }
        if (monitors[i]->PostCapture() < 0) {
          Error("Failed to post-capture monitor %d %s (%zu/%zu)",
                monitors[i]->Id(), monitors[i]->Name(), i + 1, monitors.size());
          monitors[i]->SendStreamHealthEvent(zm::stream_socket::kEventCaptureFailed,
                                             "Post-capture failed");
          monitor_faulted[i] = true;
          failed_monitor_id = monitors[i]->Id();
          result = -1;
          break;
        }

        if (!result) monitors[i]->UpdateFPS();

        SystemTimePoint now = std::chrono::system_clock::now();
        TimePoint steady_now = std::chrono::steady_clock::now();
        monitors[i]->SetHeartbeatTime(now);

        if (reconnect_delay > Seconds(0) and (std::chrono::steady_clock::now() - connect_time >= Seconds(10))) {
          reconnect_delay = Seconds(0);
        }

        // capture_delay is the amount of time we should sleep in useconds to achieve the desired framerate.
        Microseconds delay = (monitors[i]->GetState() == Monitor::ALARM) ? monitors[i]->GetAlarmCaptureDelay()
                             : monitors[i]->GetCaptureDelay();
        if (delay != Microseconds(0)) {
          if (last_capture_times[i].time_since_epoch() != Seconds(0)) {
            Microseconds delta_time = std::chrono::duration_cast<Microseconds>(steady_now - last_capture_times[i]);

            // You have to add back in the previous sleep time
            Microseconds sleep_time = capture_pacers[i].SleepFor(delay, delta_time);

            Debug(4,
                  "Sleep time is %" PRIi64 " us from now: %.3f s last: %.3f s delta % " PRIi64 " us delay: %" PRIi64 " us",
                  static_cast<int64>(Microseconds(sleep_time).count()),
                  FPSeconds(steady_now.time_since_epoch()).count(),
                  FPSeconds(last_capture_times[i].time_since_epoch()).count(),
                  static_cast<int64>(delta_time.count()),
                  static_cast<int64>(Microseconds(delay).count()));

            // When negative the capture took more than the configured FPS time and no need to sleep
            if (sleep_time > Microseconds(0)) {
              std::this_thread::sleep_for(sleep_time);
            }
          }  // end if has a last_capture time

          last_capture_times[i] = steady_now;
        }  // end if delay
      }  // end foreach n_monitors

      if ((result < 0) or zm_reload) {
        // Failure, try reconnecting
        break;
      }
    }  // end while ! zm_terminate and connected

    FPSeconds capture_duration = std::chrono::steady_clock::now() - connect_time;

    for (std::shared_ptr<Monitor> & monitor : monitors) {
      monitor->SetHeartbeatTime(std::chrono::system_clock::now());
      monitor->Close();
      monitor->SetHeartbeatTime(std::chrono::system_clock::now());
      monitor->disconnect();
    }

    const auto resized = std::find_if(monitors.begin(), monitors.end(),
        [](const std::shared_ptr<Monitor> &monitor) { return monitor->ResizePending(); });
    const bool resizing = resized != monitors.end();

    if ((result < 0) and !zm_reload and !zm_terminate) {
      if (resizing and !resized_last_time) {
        // Not a failure, so no wait. A camera that changes size again before
        // anything is captured does get one.
        Info("Monitor %d camera resolution changed, reconnecting", (*resized)->Id());
      } else if (capture_duration < Seconds(10)) {
        Seconds max_delay = std::max(Seconds(1), Seconds(static_cast<int>(config.watch_max_delay)));
        if (reconnect_delay == Seconds(0)) {
          reconnect_delay = Seconds(1);
        } else {
          reconnect_delay = std::min(reconnect_delay * 2, max_delay);
        }
        Warning("Monitor %d capture failed %.1fs after connecting, waiting %ds before reconnecting",
                resizing ? (*resized)->Id() : failed_monitor_id, capture_duration.count(),
                static_cast<int>(reconnect_delay.count()));

        auto wait_until = std::chrono::steady_clock::now() + reconnect_delay;
        while (!zm_terminate and !zm_reload and (std::chrono::steady_clock::now() < wait_until)) {
          std::this_thread::sleep_for(std::min<std::chrono::steady_clock::duration>(
              Milliseconds(100), wait_until - std::chrono::steady_clock::now()));
        }
      } else {
        reconnect_delay = Seconds(0);
      }
    }

    resized_last_time = resizing;

    if (zm_reload) {
      // Clear first so a SIGHUP that arrives while reloading is not lost.
      zm_reload = false;
      zmLoadStaticConfig();
      zmLoadDBConfig();
      for (std::shared_ptr<Monitor> &monitor : monitors) {
        monitor->Reload();
      }
      // Capture CPU affinity is deliberately not re-evaluated here. It is applied
      // once at startup (above), and changing a monitor's CPUAffinity restarts its
      // zmc -- the web UI stops and starts the daemon on any monitor edit -- which
      // re-runs that startup pin. A bare SIGHUP reload leaves the existing pinning
      // in place rather than trying to restore a pre-pin mask it never recorded.
      // The dbQueue and stream socket threads are still running and logging.
      logReload(log_id_string);
    }  // end if zm_reload
  }  // end while ! zm_terminate outer connection loop

  for (std::shared_ptr<Monitor> &monitor : monitors) {
    std::string sql = stringtf(
                        "INSERT INTO Monitor_Status (MonitorId,Status) VALUES (%u, 'NotRunning') ON DUPLICATE KEY UPDATE Status='NotRunning',CaptureFPS=0,AnalysisFPS=0,CaptureBandwidth=0",
                        monitor->Id());
    zmDbDo(sql);
  }
  monitors.clear();
  Debug(1, "Cleared monitors");

  Image::Deinitialise();
#if HAVE_LIBCURL
  curl_global_cleanup();
#endif  // HAVE_LIBCURL
  Debug(1, "terminating");
  dbQueue.stop();
  zmDbClose();
  logTerm();

  return zm_terminate ? 0 : result;
}
