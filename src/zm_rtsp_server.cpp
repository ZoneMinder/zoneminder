//
// ZoneMinder RTSP Daemon
// Copyright (C) 2021 Isaac Connor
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

zm_rtsp_server - The ZoneMinder RTSP server

=head1 SYNOPSIS

 zm_rtsp_server -m <monitor_id>
 zm_rtsp_server --monitor <monitor_id>
 zm_rtsp_server -h
 zm_rtsp_server --help
 zm_rtsp_server -v
 zm_rtsp_server --version

=head1 DESCRIPTION

This binary's job is to connect to the media stream sockets provided by local
zmc processes and provide those streams over rtsp

=head1 OPTIONS

 -m, --monitor <monitor_id>     - ID of a monitor to stream (default: all of them)
 -h, --help                 - Display usage information
 -v, --version              - Print the installed version of ZoneMinder

=cut

*/

#include "zm.h"
#include "zm_db.h"
#include "zm_define.h"
#include "zm_monitor.h"
#include "zm_rtsp_server_authenticator.h"
#include "zm_rtsp_server_pts_tracker.h"
#include "zm_rtsp_server_session_tracker.h"
#include "zm_rtsp_server_session.h"
#include "zm_rtsp_server_stream_h264_source.h"
#include "zm_rtsp_server_stream_av1_source.h"
#include "zm_rtsp_server_stream_adts_source.h"
#include "zm_signal.h"
#include "zm_stream_socket_client.h"
#include "zm_stream_socket_protocol.h"
#include "zm_time.h"
#include "zm_utils.h"

#include "xop/G711USource.h"
#include "xop/RtspServer.h"

#include <cerrno>
#include <climits>
#include <condition_variable>
#include <getopt.h>
#include <iostream>
#include <map>
#include <mutex>
#include <set>
#include <unordered_map>
#include <vector>

using zm::stream_socket::HelloInfo;
using zm::stream_socket::Header;
using zm::stream_socket::StreamId;

namespace {

// Wakes the main loop when a HELLO requires (re)building a session
std::mutex rebuild_mutex;
std::condition_variable rebuild_cv;
bool rebuild_pending = false;  // guarded by rebuild_mutex

// One monitor's path from its stream socket to an xop RTSP session.
//
// The StreamSocketClient reader thread records HELLOs and forwards media to
// the packing sources; the main thread (re)builds the xop session from the
// recorded HELLOs - on first connect and whenever the parameters change
// (camera reconfigure, zmc restart with a different codec).
class MonitorRtspStream {
 public:
  MonitorRtspStream(std::shared_ptr<xop::RtspServer> rtsp_server,
                    std::shared_ptr<Monitor> monitor) :
    rtsp_server_(std::move(rtsp_server)),
    monitor_(std::move(monitor)),
    stream_name_(monitor_->GetRTSPStreamName()) {
    StreamSocketClient::Callbacks callbacks;
    callbacks.on_hello = [this](StreamId stream, const HelloInfo &info, uint32_t generation) {
      {
        std::lock_guard<std::mutex> lock(mutex_);
        tracker_.OnHello(stream, info, generation);
      }
      // Flag under the wake mutex so a HELLO arriving between the main
      // loop's Update() pass and its wait cannot be lost until the timeout
      {
        std::lock_guard<std::mutex> wake_lock(rebuild_mutex);
        rebuild_pending = true;
      }
      rebuild_cv.notify_all();
    };
    callbacks.on_media = [this](const Header &header, const uint8_t *data, size_t size) {
      std::lock_guard<std::mutex> lock(mutex_);
      // Feed the packers only once the main thread has reconciled the session
      // with the latest HELLO set (see RtspSessionTracker). After a parameter
      // change, or a producer restart that reuses a generation number, the
      // reader thread sees the new HELLO before the session is rebuilt; media
      // sent to the old packer in that window is codec-mismatch garbage.
      if (!session_ or !tracker_.Accepts(header.generation))
        return;
      int64_t pts = header.pts_us == AV_NOPTS_VALUE ? header.pts_us : pts_tracker_.Map(header.pts_us);
      if (header.stream == static_cast<uint8_t>(StreamId::Video)) {
        if (video_source_)
          video_source_->OnPacket(data, size, pts);
      } else {
        if (audio_source_)
          audio_source_->OnPacket(data, size, pts);
      }
    };
    // The camera was reconnected: its timestamps start over under clients that stay connected
    callbacks.on_event = [this](const Header &, const zm::stream_socket::MonitorEvent &event) {
      if (event.code != zm::stream_socket::kEventCaptureResumed)
        return;
      std::lock_guard<std::mutex> lock(mutex_);
      pts_tracker_.Discontinuity();
    };
    // The built session is kept across a disconnect; if the next producer
    // announces identical parameters it is adopted, clients and all.
    callbacks.on_disconnect = [this]() {
      std::lock_guard<std::mutex> lock(mutex_);
      tracker_.OnDisconnect();
      pts_tracker_.Discontinuity();
    };
    std::string path = stringtf("%s/stream_%u.sock", staticConfig.PATH_SOCKS.c_str(), monitor_->Id());
    Info("Monitor %u: consuming stream socket %s", monitor_->Id(), path.c_str());
    client_ = zm::make_unique<StreamSocketClient>(std::move(path), std::move(callbacks));
  }

  // Lets the reader thread start winding down ahead of the destructor's join
  void RequestStop() { client_->RequestStop(); }

  ~MonitorRtspStream() {
    client_.reset();  // stop callbacks before tearing the session down
    std::lock_guard<std::mutex> lock(mutex_);
    TeardownLocked();
  }

  bool HasClients() {
    std::lock_guard<std::mutex> lock(mutex_);
    return session_ and session_->GetNumClient() > 0;
  }

  // Called from the main loop: bring the xop session in line with the latest
  // complete HELLO set - keep it when the parameters are unchanged (a zmc
  // restart, where generations start again at 0), rebuild it otherwise.
  void Update() {
    std::lock_guard<std::mutex> lock(mutex_);
    RtspSessionTracker::Action action = tracker_.Plan(session_ != nullptr);
    if (action == RtspSessionTracker::Action::Rebuild) {
      TeardownLocked();
      BuildLocked(tracker_.HavePendingAudio());
    }
    tracker_.Confirm(action, session_ != nullptr);
  }

 private:
  // mutex_ must be held
  void TeardownLocked() {
    // Stop and join each packer's write thread while the object is still the
    // most-derived type: it calls the virtual PushFrame, which must not run
    // once destruction has devolved the vtable to the pure base.
    if (video_source_) {
      video_source_->StopAndJoin();
      delete video_source_;
      video_source_ = nullptr;
    }
    if (audio_source_) {
      audio_source_->StopAndJoin();
      delete audio_source_;
      audio_source_ = nullptr;
    }
    if (session_) {
      rtsp_server_->RemoveSession(session_->GetMediaSessionId());
      session_ = nullptr;
    }
    tracker_.SessionGone();
  }

  // mutex_ must be held; the tracker has a complete HELLO set. build_audio says whether
  // the pending audio HELLO is current (see Update) and should be served.
  void BuildLocked(bool build_audio) {
    if (stream_name_.empty()) {
      // rtsp://host:port/ cannot reach a session registered under "", and it would
      // take the "" slot away from every other monitor without a name
      Warning("Monitor %u: RTSPStreamName is empty, not serving this monitor over rtsp", monitor_->Id());
      return;
    }
    xop::MediaSession *session = xop::MediaSession::CreateNew(stream_name_);
    if (!session) {
      Error("Unable to create session for %s", stream_name_.c_str());
      return;
    }
    session->AddNotifyConnectedCallback(
        [](xop::MediaSessionId, const std::string &peer_ip, uint16_t peer_port) {
          Debug(1, "RTSP client connect, ip=%s, port=%hu", peer_ip.c_str(), peer_port);
        });
    session->AddNotifyDisconnectedCallback(
        [](xop::MediaSessionId, const std::string &peer_ip, uint16_t peer_port) {
          Debug(1, "RTSP client disconnect, ip=%s, port=%hu", peer_ip.c_str(), peer_port);
        });
    if (!RtspAddSession(*rtsp_server_, session)) {
      Error("Monitor %u: rtsp stream name '%s' is already served by another monitor, not serving this one",
            monitor_->Id(), stream_name_.c_str());
      return;
    }
    xop::MediaSessionId session_id = session->GetMediaSessionId();

    const HelloInfo &video = tracker_.PendingVideo();
    int width = video.width ? video.width : monitor_->Width();
    int height = video.height ? video.height : monitor_->Height();

    switch (video.codec_id) {
      case AV_CODEC_ID_H264: {
        xop::H264Source *h264Source = xop::H264Source::CreateNew();
        h264Source->SetResolution(width, height);
        session->AddSource(xop::channel_0, h264Source);
        auto *source = new H264_ZoneMinderStreamSource(rtsp_server_, session_id, xop::channel_0);
        source->setH264Source(h264Source);  // Allow stream source to set SPS/PPS
        source->setWidth(width);
        source->setHeight(height);
        video_source_ = source;
        break;
      }
      case AV_CODEC_ID_HEVC: {
        xop::H265Source *h265Source = xop::H265Source::CreateNew();
        h265Source->SetResolution(width, height);
        session->AddSource(xop::channel_0, h265Source);
        auto *source = new H265_ZoneMinderStreamSource(rtsp_server_, session_id, xop::channel_0);
        source->setH265Source(h265Source);  // Allow stream source to set VPS/SPS/PPS
        source->setWidth(width);
        source->setHeight(height);
        video_source_ = source;
        break;
      }
      case AV_CODEC_ID_AV1: {
        xop::AV1Source *av1Source = xop::AV1Source::CreateNew();
        av1Source->SetResolution(width, height);
        session->AddSource(xop::channel_0, av1Source);
        auto *source = new AV1_ZoneMinderStreamSource(rtsp_server_, session_id, xop::channel_0);
        source->setAV1Source(av1Source);  // Allow stream source to set sequence header
        source->setWidth(width);
        source->setHeight(height);
        video_source_ = source;
        break;
      }
      default:
        Warning("Monitor %u: unsupported video codec %s for rtsp",
                monitor_->Id(), avcodec_get_name(video.codec_id));
        break;
    }
    if (!video_source_) {
      rtsp_server_->RemoveSession(session_id);
      return;
    }
    // Parameter sets from the HELLO prime the packer the same way the FIFO's
    // in-band extradata used to (Annex B for H.26x, sequence OBU for AV1)
    if (!video.extradata.empty())
      video_source_->OnPacket(video.extradata.data(), video.extradata.size(), 0);

    if (build_audio) {
      const HelloInfo &audio = tracker_.PendingAudio();
      bool supported = true;
      switch (audio.codec_id) {
        case AV_CODEC_ID_AAC:
          Debug(1, "Adding aac source at %uHz %u channels", audio.sample_rate, audio.channels);
          session->AddSource(xop::channel_1, xop::AACSource::CreateNew(
                                 audio.sample_rate, audio.channels, false /* has_adts */));
          break;
        case AV_CODEC_ID_PCM_ALAW:
          Debug(1, "Adding G711A source at %uHz %u channels", audio.sample_rate, audio.channels);
          session->AddSource(xop::channel_1, xop::G711ASource::CreateNew());
          break;
        case AV_CODEC_ID_PCM_MULAW:
          Debug(1, "Adding G711U source at %uHz %u channels", audio.sample_rate, audio.channels);
          session->AddSource(xop::channel_1, xop::G711USource::CreateNew());
          break;
        default:
          Warning("Monitor %u: unsupported audio codec %s for rtsp",
                  monitor_->Id(), avcodec_get_name(audio.codec_id));
          supported = false;
          break;
      }
      if (supported) {
        auto *source = new ADTS_ZoneMinderStreamSource(rtsp_server_, session_id, xop::channel_1);
        // G.711 is always 8 kHz; use that as the fallback when the HELLO
        // omitted the sample rate, rather than the AAC-oriented 44.1 kHz
        // default in setFrequency (a wrong rate skews the RTP timestamps).
        int frequency = audio.sample_rate;
        if (frequency <= 0
            and (audio.codec_id == AV_CODEC_ID_PCM_ALAW
                 or audio.codec_id == AV_CODEC_ID_PCM_MULAW))
          frequency = 8000;
        source->setFrequency(frequency);
        source->setChannels(audio.channels);
        audio_source_ = source;
      }
    }

    session_ = session;
    Info("Monitor %u: rtsp session %s serving %s%s%s (generation %u)", monitor_->Id(),
         stream_name_.c_str(), avcodec_get_name(video.codec_id),
         audio_source_ ? " + " : "",
         audio_source_ ? avcodec_get_name(tracker_.PendingAudio().codec_id) : "",
         tracker_.LatestGeneration());
  }

  std::shared_ptr<xop::RtspServer> rtsp_server_;
  std::shared_ptr<Monitor> monitor_;
  std::string stream_name_;
  std::unique_ptr<StreamSocketClient> client_;

  std::mutex mutex_;
  xop::MediaSession *session_ = nullptr;
  ZoneMinderStreamSource *video_source_ = nullptr;
  ZoneMinderStreamSource *audio_source_ = nullptr;
  RtspSessionTracker tracker_;  // HELLO/generation bookkeeping, guarded by mutex_
  RtspPtsTracker pts_tracker_;  // guarded by mutex_
};

// Monitors are only reloaded into the map when their stream name changes, so a
// copy loaded before zmc restarted with another resolution, image buffer count
// or zone count expects a shared memory size that no longer matches the file
// and connect() fails on every pass. Returns the copy loaded in this pass for
// monitor_id, which matches the restarted zmc.
std::shared_ptr<Monitor> FindLoadedMonitor(
    const std::vector<std::shared_ptr<Monitor>> &loaded, unsigned int monitor_id) {
  for (const auto &candidate : loaded) {
    if (candidate->Id() == monitor_id)
      return candidate;
  }
  return nullptr;
}

// The stream names the authenticator checks requests against, and the monitor
// behind each. xop serves a name for the first monitor whose session it
// registers and refuses the others, which need not be the monitor this map
// would name, so a request could be allowed for one monitor and streamed from
// another. A name more than one monitor uses maps to monitor 0, which
// Authenticate() refuses; it is kept in the map rather than left out so that a
// shorter name that is a prefix of it ("cams" for "cams/garage") cannot match
// the request instead. The names are returned in shared.
std::map<std::string, unsigned int> StreamMonitors(
    const std::unordered_map<unsigned int, std::shared_ptr<Monitor>> &monitors,
    std::set<std::string> &shared) {
  std::map<std::string, unsigned int> stream_monitors;
  shared.clear();
  for (const auto &entry : monitors) {
    const std::string name = entry.second->GetRTSPStreamName();
    if (name.empty()) continue;
    if (!stream_monitors.emplace(name, entry.second->Id()).second)
      shared.insert(name);
  }
  for (const std::string &name : shared)
    stream_monitors[name] = 0;
  return stream_monitors;
}

void Usage(int status = 1) {
  fprintf(stderr, "zm_rtsp_server -m <monitor_id>\n");

  fprintf(stderr, "Options:\n");
  fprintf(stderr, "  -m, --monitor <monitor_id> : We default to all monitors use this to specify just one\n");
  fprintf(stderr, "  -h, --help                 : This screen\n");
  fprintf(stderr, "  -v, --version              : Report the installed version of ZoneMinder\n");
  exit(status);
}

// The -m argument: a positive integer. Returns -1 for anything else.
int ParseMonitorId(const char *arg) {
  if (!arg || !*arg) return -1;
  char *end = nullptr;
  errno = 0;
  long id = strtol(arg, &end, 10);
  if (errno || *end || id <= 0 || id > INT_MAX) return -1;
  return static_cast<int>(id);
}

}  // namespace

int main(int argc, char *argv[]) {
  self = argv[0];

  srand(getpid() * time(nullptr));

  int monitor_id = -1;

  static struct option long_options[] = {
    {"monitor", 1, nullptr, 'm'},
    {"help", 0, nullptr, 'h'},
    {"version", 0, nullptr, 'v'},
    {nullptr, 0, nullptr, 0}
  };

  while (1) {
    int option_index = 0;
    int c = getopt_long(argc, argv, "m:hv", long_options, &option_index);
    if (c == -1)
      break;

    switch (c) {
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

  if (optind < argc) {
    fprintf(stderr, "Extraneous options, ");
    while (optind < argc)
      fprintf(stderr, "%s ", argv[optind++]);
    fprintf(stderr, "\n");
    Usage();
  }

  const char *log_id_string = "zm_rtsp_server";

  logInit(log_id_string);
  zmLoadStaticConfig();
  zmDbConnect();
  zmLoadDBConfig();
  logInit(log_id_string);
  if (!config.min_rtsp_port) {
    Debug(1, "Not starting RTSP server because min_rtsp_port not set");
    exit(-1);
  }

  HwCapsDetect();

  std::string where = "`Deleted` = 0 AND `Capturing` != 'None' AND `RTSPServer` != false";
  if (staticConfig.SERVER_ID)
    where += stringtf(" AND `ServerId`=%d", staticConfig.SERVER_ID);
  if (monitor_id > 0)
    where += stringtf(" AND `Id`=%d", monitor_id);

  Info("Starting RTSP Server version %s", ZM_VERSION);
  zmSetDefaultHupHandler();
  zmSetDefaultTermHandler();
  zmSetDefaultDieHandler();

  std::shared_ptr<xop::EventLoop> eventLoop(new xop::EventLoop());
  std::shared_ptr<xop::RtspServer> rtspServer = xop::RtspServer::Create(eventLoop.get());
  rtspServer->SetVersion("ZoneMinder RTSP Server");

  // Always installed: it checks opt_use_auth when a connection authenticates, so a reload can turn auth on.
  std::shared_ptr<ZM_RtspServer_Authenticator> authenticator(new ZM_RtspServer_Authenticator());
  rtspServer->SetAuthenticator(authenticator);

  if (!rtspServer->Start("0.0.0.0", config.min_rtsp_port)) {
    Debug(1, "Failed starting RTSP server on port %d", config.min_rtsp_port);
    exit(-1);
  }

  std::unordered_map<unsigned int, std::unique_ptr<MonitorRtspStream>> streams;
  std::unordered_map<unsigned int, std::shared_ptr<Monitor>> monitors;
  std::set<std::string> warned_shared;

  size_t last_monitor_count = SIZE_MAX;
  while (!zm_terminate) {
    std::vector<std::shared_ptr<Monitor>> new_monitors = Monitor::LoadMonitors(where, Monitor::QUERY);
    if (new_monitors.size() != last_monitor_count) {
      Info("Serving %zu monitor(s) matching: %s", new_monitors.size(), where.c_str());
      last_monitor_count = new_monitors.size();
    }

    std::unordered_map<unsigned int, std::shared_ptr<Monitor>> old_monitors = monitors;
    for (const auto &monitor : new_monitors) {
      auto old_it = old_monitors.find(monitor->Id());
      if (old_it != old_monitors.end()
          and old_it->second->GetRTSPStreamName() == monitor->GetRTSPStreamName()) {
        old_monitors.erase(old_it);
      } else {
        Debug(1, "Adding monitor %d to monitors", monitor->Id());
        monitors[monitor->Id()] = monitor;
      }
    }
    // Drop monitors that are gone or whose stream name changed (the latter
    // get rebuilt with the new name on the next pass)
    for (auto it = old_monitors.begin(); it != old_monitors.end(); ++it) {
      Debug(1, "Removing %d %s from monitors", it->second->Id(), it->second->Name());
      streams.erase(it->first);
      monitors.erase(it->first);
    }

    {
      // Tell the authenticator which stream name belongs to which monitor
      std::set<std::string> shared;
      authenticator->SetStreams(StreamMonitors(monitors, shared));
      // Logged once per name, not on every pass
      for (const std::string &name : shared) {
        if (warned_shared.insert(name).second)
          Warning("More than one monitor has RTSPStreamName '%s'; with authentication on, rtsp requests for it are refused", name.c_str());
      }
      for (auto it = warned_shared.begin(); it != warned_shared.end(); )
        it = shared.count(*it) ? std::next(it) : warned_shared.erase(it);
    }

    for (auto it = monitors.begin(); it != monitors.end(); ++it) {
      auto &monitor = it->second;

      auto stream_it = streams.find(monitor->Id());
      if (stream_it == streams.end()) {
        Debug(1, "Monitor %d not in streams, connecting to its stream socket", monitor->Id());
        stream_it = streams.emplace(monitor->Id(),
                                    zm::make_unique<MonitorRtspStream>(rtspServer, monitor)).first;
      }
      MonitorRtspStream &stream = *stream_it->second;
      stream.Update();

      if (stream.HasClients()) {
        // The shm connection is only needed for viewer accounting now
        if (!monitor->ShmValid()) {
          // zmc restarted: unmap its old shared memory instead of leaking it
          monitor->disconnect();
          // and take the copy loaded in this pass, whose settings match the restarted zmc
          std::shared_ptr<Monitor> reloaded = FindLoadedMonitor(new_monitors, monitor->Id());
          if (reloaded)
            monitor = reloaded;
          if (!monitor->connect()) {
            Debug(1, "Monitor %d shared memory not available yet, retrying next pass", monitor->Id());
            continue;
          }
        }
        monitor->setLastViewed(std::chrono::system_clock::now());
      }
    }  // end foreach monitor

    {
      // Sleep until the next periodic pass, or earlier if a HELLO arrives
      // that needs a session (re)build
      // Signal handlers cannot notify the condition variable, so poll for them
      std::unique_lock<std::mutex> lock(rebuild_mutex);
      auto deadline = std::chrono::steady_clock::now() + std::chrono::seconds(10);
      while (!rebuild_pending and !zm_terminate and !zm_reload
             and std::chrono::steady_clock::now() < deadline)
        rebuild_cv.wait_for(lock, std::chrono::milliseconds(200));
      rebuild_pending = false;
    }

    if (zm_reload) {
      // Clear first so a SIGHUP that arrives while reloading is not lost.
      zm_reload = false;
      Info("Reloading configuration");
      zmLoadStaticConfig();
      zmLoadDBConfig();
      // The RTSP server threads keep logging through the reload.
      logReload(log_id_string);
    }  // end if zm_reload
  } // end while !zm_terminate

  Info("RTSP Server shutting down");

  // Signal every reader first so the joins in the destructors overlap
  for (auto &entry : streams)
    entry.second->RequestStop();
  streams.clear();
  monitors.clear();
  rtspServer->Stop();

  Image::Deinitialise();
  logTerm();
  // Stop the queue before closing the connection it writes through; every other
  // daemon already does. Outside zmDbClose because that holds db_mutex, and the
  // queue thread wants that same mutex to drain, so joining it from in there
  // would deadlock.
  dbQueue.stop();
  zmDbClose();

  return 0;
}
