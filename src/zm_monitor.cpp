//
// ZoneMinder Monitor Class Implementation, $Date$, $Revision$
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

#include "zm_monitor.h"

#include "zm_analysis_feed.h"
#include "zm_eventstream.h"
#include "zm_ffmpeg_camera.h"
#include "zm_fifo.h"
#include "zm_file_camera.h"
#include "zm_group.h"
#include "zm_monitorlink_expression.h"
#include "zm_mqtt.h"
#include "zm_remote_camera.h"
#include "zm_remote_camera_http.h"
#include "zm_signal.h"
#include "zm_secondary_stream.h"
#include "zm_stream_socket.h"
#include "zm_time.h"
#include "zm_uri.h"
#include "zm_utils.h"
#include "zm_zone.h"

#if ZM_HAS_V4L2
#include "zm_local_camera.h"
#endif  // ZM_HAS_V4L2

#if HAVE_LIBVNC
#include "zm_libvnc_camera.h"
#endif  // HAVE_LIBVNC

#include <algorithm>
#include <chrono>
#include <climits>
#include <cstdlib>
#include <cstring>
#include <filesystem>
#include <sys/types.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <sys/un.h>
#include <string>
#include <utility>

#if ZM_MEM_MAPPED
#include <fcntl.h>
#include <sys/mman.h>
#else  // ZM_MEM_MAPPED
#include <sys/ipc.h>
#include <sys/shm.h>
#endif  // ZM_MEM_MAPPED

// SOLARIS - we don't have MAP_LOCKED on openSolaris/illumos
#ifndef MAP_LOCKED
#define MAP_LOCKED 0
#endif

#ifdef WITH_GSOAP
// Workaround for the gsoap library on RHEL
struct Namespace namespaces[] = {
  {NULL, NULL, NULL, NULL} // end of table
};
#endif

// This is the official SQL (and ordering of the fields) to load a Monitor.
// It will be used wherever a Monitor dbrow is needed.
std::string load_monitor_sql =
  "SELECT `Id`, `Name`, `Deleted`, `ServerId`, `StorageId`, `Type`, "
  "`Capturing`+0, `Analysing`+0, `AnalysisSource`+0, `AnalysisImage`+0, "
  "`Recording`+0, `RecordingSource`+0, `Decoding`+0, "
  "`RTSP2WebEnabled`, `RTSP2WebType`, `StreamChannel`+0,"
  "`Go2RTCEnabled`, "
  "`JanusEnabled`, `JanusAudioEnabled`, `Janus_Profile_Override`, "
  "`Restream`, `RTSP_User`, `Janus_RTSP_Session_Timeout`, "
  "`LinkedMonitors`, `EventStartCommand`, `EventEndCommand`, `AnalysisFPSLimit`,"
  "`AnalysisUpdateDelay`, `MaxFPS`, `AlarmMaxFPS`,"
  "`Device`, `Channel`, `Format`, `V4LMultiBuffer`, `V4LCapturesPerFrame`, "
  "`Protocol`, `Method`, `Options`, `User`, `Pass`, `Host`, `Port`, `Path`, "
  "`SecondPath`, `Width`, `Height`, `LastWidth`, `LastHeight`, `Colours`, `Palette`, `Orientation`+0, "
  "`Deinterlacing`, "
  "`Decoder`, `DecoderHWAccelName`, `DecoderHWAccelDevice`, "
  "`SaveJPEGs`, `VideoWriter`, `EncoderParameters`, "
  "`OutputCodecName`, `Encoder`, `EncoderHWAccelName`, `EncoderHWAccelDevice`, `OutputContainer`, "
  "`RecordAudio`, WallClockTimestamps,"
  "`Brightness`, `Contrast`, `Hue`, `Colour`, "
  "`EventPrefix`, `LabelFormat`, `LabelX`, `LabelY`, `LabelSize`,"
  "`ImageBufferCount`, `MaxImageBufferCount`, `WarmupCount`, `PreEventCount`, "
  "`PostEventCount`, `StreamReplayBuffer`, `AlarmFrameCount`, "
  "`SectionLength`, `SectionLengthWarn`, `MinSectionLength`, `EventCloseMode`+0, "
  "`MotionFrameSkip`, "
  "`FPSReportInterval`, `RefBlendPerc`, `AlarmRefBlendPerc`, `TrackMotion`, `Exif`, "
  "`Latitude`, `Longitude`, "
  "`RTSPServer`, `RTSPStreamName`, `SOAP_wsa_compl`, `ONVIF_Alarm_Text`,"
  "`ONVIF_URL`, `ONVIF_EVENTS_PATH`, `ONVIF_Username`, `ONVIF_Password`, `ONVIF_Options`, "
  "`ONVIF_Event_Listener`, `ONVIF_Event_Tags`, `use_Amcrest_API`,"
  "`SignalCheckPoints`, `SignalCheckColour`, `Importance`-1, ZoneCount "
#if MOSQUITTOPP_FOUND
  ", `MQTT_Enabled`, `MQTT_Subscriptions`"
#endif
  ", `StartupDelay`"
  ", `AudioDetection`, `AudioThreshold`, `AudioAlarmScore`, `DeviceClass`, `Go2RTCDisableBackChannel`"
  ", `CPUAffinity`"
  " FROM `Monitors`";

// Indexed by Monitor::CameraType, which starts at 1, so entry 0 covers the
// unset value. The static_assert is what keeps this honest: the table silently
// lost its LibCURL entry once already, which shifted every later name onto the
// wrong type and put VNC one past the end.
std::string CameraType_Strings[] = {
  "Unknown",
  "Local",
  "Remote",
  "File",
  "Ffmpeg",
  "LibCURL",
  "VNC"
};
static_assert(sizeof(CameraType_Strings)/sizeof(CameraType_Strings[0]) == Monitor::VNC + 1,
              "CameraType_Strings must have one entry per Monitor::CameraType, plus entry 0");

std::string State_Strings[] = {
  "Unknown",
  "IDLE",
  "PREALARM",
  "ALARM",
  "ALERT"
};

std::string Capturing_Strings[] = {
  "Unknown",
  "None",
  "On demand",
  "Always"
};

std::string Analysing_Strings[] = {
  "Unknown",
  "None",
  "Always"
};

std::string Recording_Strings[] = {
  "Unknown",
  "None",
  "On motion",
  "Always"
};

std::string Decoding_Strings[] = {
  "Unknown",
  "None",
  "On demand",
  "Keyframes",
  "Keyframes + Ondemand",
  "Always"
};

std::string RTSP2Web_Strings[] = {
  "HLS",
  "MSE",
  "WebRTC"
};

std::string TriggerState_Strings[] = {
  "Cancel", "On", "Off"
};

Monitor::Monitor() :
  id(0),
  name(""),
  server_id(0),
  storage_id(0),
  type(LOCAL),
  capturing(CAPTURING_ALWAYS),
  analysing(ANALYSING_ALWAYS),
  recording(RECORDING_ALWAYS),
  decoding(DECODING_ALWAYS),
  RTSP2Web_enabled(false),
  RTSP2Web_type(WEBRTC),
  Go2RTC_enabled(false),
  Go2RTC_disable_backchannel(true),
  janus_enabled(false),
  janus_audio_enabled(false),
  janus_profile_override(""),
  restream(false),
  rtsp_user(0),
  janus_rtsp_session_timeout(0),
  //protocol
  //method
  //options
  //host
  //port
  user(),
  pass(),
  //path
  onvif_event_listener(false),
  onvif_event_tags(false),
  use_Amcrest_API(false),
  //device
  palette(0),
  channel(0),
  format(0),

  width(0),
  height(0),
  //v4l_multi_buffer
  //v4l_captures_per_frame
  orientation(ROTATE_0),
  deinterlacing(0),
  deinterlacing_value(0),
  decoder_hwaccel_name(""),
  decoder_hwaccel_device(""),
  mVideoCodecContext(nullptr),
  decoder_hw_pix_fmt(AV_PIX_FMT_NONE),
  decoder_hw_device_ctx(nullptr),
  videoRecording(false),

  savejpegs(0),
  colours(0),
  videowriter(DISABLED),
  encoderparams(""),
  output_codec(""),
  encoder(""),
  encoder_hwaccel_name(""),
  encoder_hwaccel_device(""),
  output_container(""),
  imagePixFormat(AV_PIX_FMT_NONE),
  record_audio(false),
  audio_detection(false),
  audio_threshold(0),
  audio_alarm_score(0),
  wallclock_timestamps(false),
//event_prefix
//label_format
  label_coord(Vector2(0,0)),
  label_size(0),
  image_buffer_count(0),
  max_image_buffer_count(0),
  warmup_count(0),
  pre_event_count(0),
  post_event_count(0),
  stream_replay_buffer(0),
  section_length(0),
  section_length_warn(true),
  min_section_length(0),
  startstop_on_section_length(false),
  adaptive_skip(false),
  motion_frame_skip(0),
  analysis_fps_limit(0),
  analysis_update_delay(0),
  capture_delay(0),
  alarm_capture_delay(0),
  alarm_frame_count(0),
  alert_to_alarm_frame_count(0),
  fps_report_interval(0),
  ref_blend_perc(0),
  alarm_ref_blend_perc(0),
  track_motion(false),
  signal_check_points(0),
  signal_check_colour(0),
  embed_exif(false),
  latitude(0.0),
  longitude(0.0),
  rtsp_server(false),
  rtsp_streamname(""),
  soap_wsa_compl(false),
  onvif_alarm_txt(""),
  importance(0),
  zone_count(0),
  zones_loaded(true),
  capture_max_fps(0),
  purpose(QUERY),
  last_camera_bytes(0),
  event_count(0),
  //image_count(0),
  last_capture_image_count(0),
  last_fps_report_count(0),
  fps_reported(false),
  analysis_image_count(0),
  decoding_image_count(0),
  motion_frame_count(0),
  last_motion_frame_count(0),
  ready_count(0),
  first_alarm_count(0),
  last_alarm_count(0),
  last_signal(false),
  assume_signal_on_next_packet(false),
  buffer_count(0),
  state(IDLE),
  last_motion_score(0),
  event_close_mode(CLOSE_IDLE),
#if ZM_MEM_MAPPED
  map_fd(-1),
  mem_file(""),
#else // ZM_MEM_MAPPED
  shm_id(-1),
#endif // ZM_MEM_MAPPED
  mem_size(0),
  mem_ptr(nullptr),
  shared_data(nullptr),
  trigger_data(nullptr),
  video_store_data(nullptr),
  shared_timestamps(nullptr),
  shared_images(nullptr),
  image_pixelformats(nullptr),
  analysis_image_pixelformats(nullptr),
  shm_slot_size(0),
  video_stream_id(-1),
  audio_stream_id(-1),
  camera(nullptr),
  event(nullptr),
  storage(nullptr),
  videoStore(nullptr),
  analysis_it(nullptr),
  analysis_thread(nullptr),
  decoder_it(nullptr),
  decoder(nullptr),
  convert_context(nullptr),
  //zones(nullptr),
#if MOSQUITTOPP_FOUND
  mqtt_enabled(false),
  // mqtt_subscriptions,
  mqtt(nullptr),
#endif
  privacy_image(nullptr),
  privacy_bitmask(nullptr),
  //linked_monitors_string
  n_linked_monitors(0),
  linked_monitors(nullptr),
  alarm_actions_fired(false),
  RTSP2Web_Manager(nullptr),
  Go2RTC_Manager(nullptr),
  Janus_Manager(nullptr),
  Amcrest_Manager(nullptr),
  onvif(nullptr),
  red_val(0),
  green_val(0),
  blue_val(0),
  grayscale_val(0),
  luma_val(0),
  luma_full_val(0),
  colour_val(0) {
  if (strcmp(config.event_close_mode, "time") == 0) {
    event_close_mode = CLOSE_TIME;
  } else if (strcmp(config.event_close_mode, "alarm") == 0) {
    event_close_mode = CLOSE_ALARM;
  } else if (strcmp(config.event_close_mode, "idle") == 0) {
    event_close_mode = CLOSE_IDLE;
  } else if (strcmp(config.event_close_mode, "duration") == 0) {
    event_close_mode = CLOSE_DURATION;
  } else {
    Warning("Unknown value for event_close_mode: %s", config.event_close_mode);
  }

  event = nullptr;

  adaptive_skip = true;

  videoStore = nullptr;
}  // Monitor::Monitor


void Monitor::Load(MYSQL_ROW dbrow, bool load_zones=true, Purpose p = QUERY) {
  zones_loaded = load_zones;
  purpose = p;
  int col = 0;

  id = atoi(dbrow[col]);
#ifdef ZM_VULKAN
  LoadVulkanSelection();
#endif
  col++;
  name = dbrow[col];
  col++;
  deleted = dbrow[col] ? atoi(dbrow[col]) : false;
  col++;
  server_id = dbrow[col] ? atoi(dbrow[col]) : 0;
  col++;

  storage_id = dbrow[col] ? atoi(dbrow[col]) : 0;
  col++;
  delete storage;
  storage = new Storage(storage_id);
  if (p != QUERY && Storage::NeedsFallback(storage_id, storage->Id())) {
    // The configured storage area is gone, use another real one instead of the built-in events path.
    // Only the processes that write events need this, query loads (zms, zmu, web) leave it alone.
    zmDbRow storage_row;
    if (storage_row.fetch(Storage::FallbackSql(storage_id, server_id))) {
      delete storage;
      storage = new Storage(static_cast<unsigned int>(atoi(storage_row[0])));
      Warning("Storage area %u not found for monitor %u, using storage area %u", storage_id, id, storage->Id());
    }
  }

  if (!strcmp(dbrow[col], "Local")) {
    type = LOCAL;
  } else if (!strcmp(dbrow[col], "Ffmpeg")) {
    type = FFMPEG;
  } else if (!strcmp(dbrow[col], "Remote")) {
    type = REMOTE;
  } else if (!strcmp(dbrow[col], "File")) {
    type = FILE;
  } else if (!strcmp(dbrow[col], "VNC")) {
    type = VNC;
  } else {
    Fatal("Bogus monitor type '%s' for monitor %d", dbrow[col], id);
  }
  Debug(1, "Have camera type %s", CameraType_Strings[type].c_str());
  col++;
  capturing = (CapturingOption)atoi(dbrow[col]);
  col++;
  analysing = (AnalysingOption)atoi(dbrow[col]);
  col++;
  analysis_source = (AnalysisSourceOption)atoi(dbrow[col]);
  col++;
  analysis_image = (AnalysisImageOption)atoi(dbrow[col]);
  col++;
  recording = (RecordingOption)atoi(dbrow[col]);
  col++;
  recording_source = (RecordingSourceOption)atoi(dbrow[col]);
  col++;

  decoding = (DecodingOption)atoi(dbrow[col]);
  col++;
  // See below after save_jpegs for a recalculation of decoding_enabled
  RTSP2Web_enabled = dbrow[col] ? atoi(dbrow[col]) : false;
  col++;
  RTSP2Web_type = (RTSP2WebOption)atoi(dbrow[col]);
  col++;
  stream_channel = (StreamChannelOption)atoi(dbrow[col]) ;
  col++;

  Go2RTC_enabled = dbrow[col] ? atoi(dbrow[col]) : false;
  col++;

  janus_enabled = dbrow[col] ? atoi(dbrow[col]) : false;
  col++;
  janus_audio_enabled = dbrow[col] ? atoi(dbrow[col]) : false;
  col++;
  janus_profile_override = std::string(dbrow[col] ? dbrow[col] : "");
  col++;
  restream = dbrow[col] ? atoi(dbrow[col]) : false;
  col++;
  rtsp_user = dbrow[col] ? atoi(dbrow[col]) : 0;
  col++;
  janus_rtsp_session_timeout = dbrow[col] ? atoi(dbrow[col]) : 0;
  col++;

  linked_monitors_string = dbrow[col] ? dbrow[col] : "";
  col++;
  event_start_command = dbrow[col] ? dbrow[col] : "";
  col++;
  event_end_command = dbrow[col] ? dbrow[col] : "";
  col++;

  /* "AnalysisFPSLimit, AnalysisUpdateDelay, MaxFPS, AlarmMaxFPS," */
  analysis_fps_limit = dbrow[col] ? strtod(dbrow[col], nullptr) : 0.0;
  col++;
  analysis_update_delay = Seconds(strtoul(dbrow[col++], nullptr, 0));
  capture_delay =
    (dbrow[col] && atof(dbrow[col]) > 0.0) ?
    std::chrono::duration_cast<Microseconds>(FPSeconds(1 / atof(dbrow[col])))
    : Microseconds(0);
  col++;
  alarm_capture_delay =
    (dbrow[col] && atof(dbrow[col]) > 0.0) ?
    std::chrono::duration_cast<Microseconds>(FPSeconds(1 / atof(dbrow[col])))
    : Microseconds(0);
  col++;

  /* "Device, Channel, Format, V4LMultiBuffer, V4LCapturesPerFrame, " */
  device = dbrow[col] ? dbrow[col] : "";
  col++;
  channel = atoi(dbrow[col]);
  col++;
  format = atoi(dbrow[col]);
  col++;
  v4l_multi_buffer = config.v4l_multi_buffer;
  if ( dbrow[col] ) {
    if (*dbrow[col] == '0' ) {
      v4l_multi_buffer = false;
    } else if ( *dbrow[col] == '1' ) {
      v4l_multi_buffer = true;
    }
  }
  col++;

  v4l_captures_per_frame = 0;
  if (dbrow[col]) {
    v4l_captures_per_frame = atoi(dbrow[col]);
  } else {
    v4l_captures_per_frame = config.captures_per_frame;
  }
  col++;

  /* "Protocol, Method, Options, User, Pass, Host, Port, Path, SecondPath, Width, Height, LastWidth, LastHeight, Colours, Palette, Orientation+0, Deinterlacing, " */
  protocol = dbrow[col] ? dbrow[col] : "";
  col++;
  method = dbrow[col] ? dbrow[col] : "";
  col++;
  options = dbrow[col] ? dbrow[col] : "";
  col++;
  user = dbrow[col] ? dbrow[col] : "";
  col++;
  pass = dbrow[col] ? dbrow[col] : "";
  col++;
  host = dbrow[col] ? dbrow[col] : "";
  col++;
  port = dbrow[col] ? dbrow[col] : "";
  col++;
  path = dbrow[col] ? dbrow[col] : "";
  col++;
  second_path = dbrow[col] ? dbrow[col] : "";
  col++;
  // A Baichuan-only camera is read through neolink, which zmneolink.pl runs,
  // one for each such monitor on ZM_NEOLINK_PORT plus the monitor's Id, and
  // which serves it as RTSP on loopback. Everything that uses the path
  // from here on (capture, the second path, go2rtc) gets that RTSP url; the
  // camera's credentials stay with zmneolink.pl.
  // Only zmc reports a path it can't use; zms and zmu load the same monitor
  // for every request.
  const Logger::Level neolink_problem = (purpose == CAPTURE) ? Logger::ERROR : Logger::DEBUG1;
  for (std::string *source : {&path, &second_path}) {
    if (!IsNeolinkUrl(*source)) continue;
    // Without neolink installed nothing listens on that port. The path is
    // left as it is, which ffmpeg refuses as an unknown protocol: no
    // connection is made. zmpkg.pl starts zmneolink.pl on the same test.
    if (staticConfig.PATH_NEOLINK.empty()) {
      logPrintf(neolink_problem, "Monitor %u: %s needs neolink, and ZM_PATH_NEOLINK is empty",
            id, url_for_log(*source).c_str());
      continue;
    }
    if (!IsExecutableFile(staticConfig.PATH_NEOLINK)) {
      logPrintf(neolink_problem, "Monitor %u: %s needs neolink, and ZM_PATH_NEOLINK (%s) is not an executable file",
            id, url_for_log(*source).c_str(), staticConfig.PATH_NEOLINK.c_str());
      continue;
    }
    const std::string helper_url = NeolinkHelperUrl(
        *source, (config.neolink_port > 0 and id <= 65535) ? config.neolink_port + static_cast<int>(id) : 0);
    if (helper_url.empty()) {
      logPrintf(neolink_problem, "Monitor %u: %s is not a valid neolink:// path "
            "(neolink://host[:port][/main|/sub|/extern][?channel=N]), "
            "or ZM_NEOLINK_PORT plus the monitor's Id is not a port",
            id, url_for_log(*source).c_str());
      continue;
    }
    Debug(1, "Monitor %u: %s is read through neolink at %s", id, url_for_log(*source).c_str(), helper_url.c_str());
    if (source == &path) {
      method = "rtpRtsp";
      user.clear();
      pass.clear();
    }
    *source = helper_url;
  }
  camera_width = atoi(dbrow[col]);
  col++;
  camera_height = atoi(dbrow[col]);
  col++;
  // Without a typed size it comes from the camera. Start from the last one seen, so that
  // shared memory is there while the camera is away. Only FfmpegCamera reports its size.
  auto_resolution = (type == FFMPEG) and (!camera_width or !camera_height);
  if (auto_resolution) {
    camera_width = atoi(dbrow[col]);
    camera_height = atoi(dbrow[col + 1]);
  }
  col += 2;
  colours = atoi(dbrow[col]);
  // colours from DB is legacy {1,3,4}. Derive the actual pixel format.
  col++;
  palette = atoi(dbrow[col]);
  col++;
  orientation = (Orientation)atoi(dbrow[col]);
  col++;
  width = (orientation==ROTATE_90||orientation==ROTATE_270) ? camera_height : camera_width;
  height = (orientation==ROTATE_90||orientation==ROTATE_270) ? camera_width : camera_height;
  deinterlacing = atoi(dbrow[col]);
  col++;
  deinterlacing_value = deinterlacing & 0xff;

  /*"`Decoder`, `DecoderHWAccelName`, `DecoderHWAccelDevice`, " */
  decoder_name = dbrow[col] ? dbrow[col] : "";
  col++;
  decoder_hwaccel_name = dbrow[col] ? dbrow[col] : "";
  col++;
  decoder_hwaccel_device = dbrow[col] ? dbrow[col] : "";
  col++;


  /* "`SaveJPEGs`, `VideoWriter`, `EncoderParameters`, " */
  savejpegs = atoi(dbrow[col]);
  col++;
  videowriter = (VideoWriter)atoi(dbrow[col]);
  col++;
  encoderparams = dbrow[col] ? dbrow[col] : "";
  col++;

  Debug(3, "Decoding: %d savejpegs %d videowriter %d", decoding, savejpegs, videowriter);

  /*"`OutputCodecName`, `Encoder`, `OutputContainer`, " */
  output_codec = dbrow[col] ? dbrow[col] : "auto";
  col++;
  encoder = dbrow[col] ? dbrow[col] : "";
  col++;
  encoder_hwaccel_name = dbrow[col] ? dbrow[col] : "";
  col++;
  encoder_hwaccel_device = dbrow[col] ? dbrow[col] : "";
  col++;
  output_container = dbrow[col] ? dbrow[col] : "";
  col++;
  record_audio = (*dbrow[col] != '0');
  col++;
  wallclock_timestamps = (*dbrow[col] != '0');
  col++;

  /* "Brightness, Contrast, Hue, Colour, " */
  brightness = atoi(dbrow[col]);
  col++;
  contrast = atoi(dbrow[col]);
  col++;
  hue = atoi(dbrow[col]);
  col++;
  colour = atoi(dbrow[col]);
  col++;

  /* "EventPrefix, LabelFormat, LabelX, LabelY, LabelSize," */
  event_prefix = dbrow[col] ? dbrow[col] : "";
  col++;
  label_format = dbrow[col] ? ReplaceAll(dbrow[col], "\\n", "\n") : "";
  col++;
  label_coord = Vector2(atoi(dbrow[col]), atoi(dbrow[col + 1]));
  col += 2;
  label_size = atoi(dbrow[col]);
  col++;

  /* "ImageBufferCount, `MaxImageBufferCount`, WarmupCount, PreEventCount, PostEventCount, StreamReplayBuffer, AlarmFrameCount, " */
  image_buffer_count = SanitiseImageBufferCount(atoi(dbrow[col]));
  col++;
  max_image_buffer_count = atoi(dbrow[col]);
  col++;
  warmup_count = atoi(dbrow[col]);
  col++;
  pre_event_count = atoi(dbrow[col]);
  col++;
  post_event_count = atoi(dbrow[col]);
  col++;
  stream_replay_buffer = atoi(dbrow[col]);
  col++;
  alarm_frame_count = atoi(dbrow[col]);
  col++;
  if (alarm_frame_count < 1) {
    alarm_frame_count = 1;
  } else if (alarm_frame_count > MAX_PRE_ALARM_FRAMES) {
    alarm_frame_count = MAX_PRE_ALARM_FRAMES;
  }
  packetqueue.setMaxVideoPackets(max_image_buffer_count);
  packetqueue.setKeepKeyframes((videowriter == PASSTHROUGH) && (recording != RECORDING_NONE));

  /* "SectionLength, SectionLengthWarn, MinSectionLength, EventCloseMode, MotionFrameSkip, " */
  section_length = Seconds(atoi(dbrow[col]));
  col++;
  section_length_warn = dbrow[col] ? atoi(dbrow[col]) : false;
  col++;
  min_section_length = Seconds(atoi(dbrow[col]));
  col++;
  if (section_length < min_section_length) {
    section_length = min_section_length;
    Warning("Section length %" PRId64 " < Min Section Length %" PRId64 ". This is invalid.",
            static_cast<int64>(Seconds(section_length).count()),
            static_cast<int64>(Seconds(min_section_length).count())
           );
  }
  section_length = ClampSectionLength(section_length);
  event_close_mode = static_cast<Monitor::EventCloseMode>(dbrow[col] ? atoi(dbrow[col]) : 0);
  col++;
  switch (event_close_mode) {
    case CLOSE_SYSTEM:
      if (strcmp(config.event_close_mode, "time") == 0) {
        event_close_mode = CLOSE_TIME;
      } else if (strcmp(config.event_close_mode, "alarm") == 0) {
        event_close_mode = CLOSE_ALARM;
      } else if (strcmp(config.event_close_mode, "idle") == 0) {
        event_close_mode = CLOSE_IDLE;
      } else if (strcmp(config.event_close_mode, "duration") == 0) {
        event_close_mode = CLOSE_DURATION;
      } else {
        Warning("Unknown value for event_close_mode %s",
            config.event_close_mode);
        event_close_mode = CLOSE_IDLE;
      }
      break;
    case CLOSE_TIME:
    case CLOSE_ALARM:
    case CLOSE_IDLE:
    case CLOSE_DURATION:
      break;
    default:
      Warning("Unknown value for event_close_mode %d, defaulting to idle",
          event_close_mode);
      event_close_mode = CLOSE_IDLE;
  }

  motion_frame_skip = atoi(dbrow[col]);
  col++;
  packetqueue.setPreEventVideoPackets(PreEventWalkBack());

  /* "FPSReportInterval, RefBlendPerc, AlarmRefBlendPerc, TrackMotion, Exif," */
  fps_report_interval = atoi(dbrow[col]);
  col++;
  ref_blend_perc = atoi(dbrow[col]);
  col++;
  alarm_ref_blend_perc = atoi(dbrow[col]);
  col++;
  track_motion = atoi(dbrow[col]);
  col++;
  embed_exif = (*dbrow[col] != '0');
  col++;

  /* These will only be used to init shmem */
  latitude  = dbrow[col] ? atof(dbrow[col]) : 0.0;
  col++;
  longitude  = dbrow[col] ? atof(dbrow[col]) : 0.0;
  col++;

  /* "`RTSPServer`,`RTSPStreamName`, */
  rtsp_server = (*dbrow[col] != '0');
  col++;
  rtsp_streamname = dbrow[col];
  col++;
  // get soap_wsa_compliance value
  soap_wsa_compl = (*dbrow[col] != '0');
  col++;
  // get alarm text from table.
  onvif_alarm_txt = std::string(dbrow[col] ? dbrow[col] : "");
  col++;

  /* "`ONVIF_URL`, `ONVIF_Username`, `ONVIF_Password`, `ONVIF_Options`, `ONVIF_Event_Listener`, `ONVIF_Event_Tags`, `use_Amcrest_API`, " */
  onvif_url = std::string(dbrow[col] ? dbrow[col] : "");
  col++;
  if (onvif_url.empty()) {
    Uri path_uri(path);
    if (!path_uri.Host.empty()) {
      onvif_url = "http://"+path_uri.Host+"/onvif/device_service";
    }
  }
  onvif_events_path = std::string(dbrow[col] ? dbrow[col] : "");
  col++;
  if (onvif_events_path.empty()) onvif_events_path = "/Events";
  onvif_username = std::string(dbrow[col] ? dbrow[col] : "");
  col++;
  onvif_password = std::string(dbrow[col] ? dbrow[col] : "");
  col++;
  onvif_options = std::string(dbrow[col] ? dbrow[col] : "");
  col++;
  onvif_event_listener = (*dbrow[col] != '0');
  col++;
  onvif_event_tags = dbrow[col] && (*dbrow[col] != '0');
  col++;
  use_Amcrest_API = (*dbrow[col] != '0');
  col++;

  /*"SignalCheckPoints, SignalCheckColour, Importance-1 FROM Monitors"; */
  signal_check_points = atoi(dbrow[col]);
  col++;
  signal_check_colour = strtol(dbrow[col][0] == '#' ? dbrow[col]+1 : dbrow[col], 0, 16);
  col++;

  colour_val = rgb_convert(signal_check_colour, ZM_SUBPIX_ORDER_BGR); /* HTML colour code is actually BGR in memory, we want RGB */
  colour_val = rgb_convert(colour_val, palette);
  red_val = RED_VAL_BGRA(signal_check_colour);
  green_val = GREEN_VAL_BGRA(signal_check_colour);
  blue_val = BLUE_VAL_BGRA(signal_check_colour);
  grayscale_val = signal_check_colour & 0xff;  /* Clear all bytes but lowest byte */
  // What a 1-byte-per-pixel (Y plane or GRAY8) capture of that colour holds.
  luma_val = rgb_to_luma(red_val, green_val, blue_val, false);
  luma_full_val = rgb_to_luma(red_val, green_val, blue_val, true);

  importance = dbrow[col] ? atoi(dbrow[col]) : 0;
  col++;
  if (importance < 0) importance = 0;  // Should only be >= 0
  zone_count = dbrow[col] ? atoi(dbrow[col]) : 0;
  col++;

#if MOSQUITTOPP_FOUND
  mqtt_enabled = (*dbrow[col] != '0');
  col++;
  std::string mqtt_subscriptions_string = std::string(dbrow[col] ? dbrow[col] : "");
  mqtt_subscriptions = Split(mqtt_subscriptions_string, ',');
  col++;
  Debug(1, "MQTT enabled ? %d, subs %s", mqtt_enabled, mqtt_subscriptions_string.c_str());
#else
  Debug(1, "Not compiled with MQTT");
#endif
  startup_delay = dbrow[col] ? atoi(dbrow[col]) : 0;
  col++;

  audio_detection = dbrow[col] ? atoi(dbrow[col]) : false;
  col++;
  audio_threshold = dbrow[col] ? atoi(dbrow[col]) : 0;
  col++;
  audio_alarm_score = dbrow[col] ? atoi(dbrow[col]) : 0;
  col++;
  device_class = dbrow[col] ? dbrow[col] : "Camera";
  col++;
  Go2RTC_disable_backchannel = dbrow[col] && atoi(dbrow[col]);
  col++;

  cpu_affinity = dbrow[col] && atoi(dbrow[col]);
  col++;

  // How many frames we need to have before we start analysing.
  // Must account for the alarm frames because openEvent walks back
  // PreEventWalkBack() frames from the analysis point.
  ready_count = std::max({warmup_count, pre_event_count, PreEventWalkBack()});

  //shared_data->image_count = 0;
  last_alarm_count = 0;
  state = IDLE;
  last_signal = true;   // Defaulting to having signal so that we don't get a signal change on the first frame.
  // Instead initial failure to capture will cause a loss of signal change which I think makes more sense.

  // Should maybe store this for later use
  std::string monitor_dir = stringtf("%s/%u", storage->Path(), id);

  if (purpose != QUERY) {
    LoadCamera();

    if ( mkdir(monitor_dir.c_str(), 0755) && ( errno != EEXIST ) ) {
      Error("Can't mkdir %s: %s", monitor_dir.c_str(), strerror(errno));
    }

    if ( config.record_diag_images ) {
      if ( config.record_diag_images_fifo ) {
        diag_path_ref = stringtf("%s/diagpipe-r-%d.jpg", staticConfig.PATH_SOCKS.c_str(), id);
        diag_path_delta = stringtf("%s/diagpipe-d-%d.jpg", staticConfig.PATH_SOCKS.c_str(), id);
        Fifo::fifo_create_if_missing(diag_path_ref.c_str());
        Fifo::fifo_create_if_missing(diag_path_delta.c_str());
      } else {
        diag_path_ref = stringtf("%s/%d/diag-r.jpg", storage->Path(), id);
        diag_path_delta = stringtf("%s/%d/diag-d.jpg", storage->Path(), id);
      }
    }
  }  // end if purpose

} // Monitor::Load(MYSQL_ROW dbrow, bool load_zones=true, Purpose p = QUERY)

int OpenMonitorMapFile(const char *path, bool create) {
  if (!create) return open(path, O_RDWR);
  mode_t old_umask = umask(0);
  int fd = open(path, O_RDWR|O_CREAT, (mode_t)0660);
  umask(old_umask);
  return fd;
}

void Monitor::LoadCamera() {
  if (camera)
    return;

  switch (type) {
  case LOCAL: {
#if ZM_HAS_V4L2
    int extras = (deinterlacing >> 24) & 0xff;

    camera = zm::make_unique<LocalCamera>(this,
                                          device,
                                          channel,
                                          format,
                                          v4l_multi_buffer,
                                          v4l_captures_per_frame,
                                          method,
                                          camera_width,
                                          camera_height,
                                          colours,
                                          palette,
                                          brightness,
                                          contrast,
                                          hue,
                                          colour,
                                          purpose == CAPTURE,
                                          record_audio,
                                          extras
                                         );
#else
    Fatal("Not compiled with local v4l camera support");
#endif
    break;
  }
  case REMOTE: {
    if (protocol == "http") {
      camera = zm::make_unique<RemoteCameraHttp>(this,
               method,
               host,
               port,
               path,
               user,
               pass,
               camera_width,
               camera_height,
               colours,
               brightness,
               contrast,
               hue,
               colour,
               purpose == CAPTURE,
               record_audio
                                                );
    } else if (protocol == "rtsp") {
      // The hand-written rtsp client this used is gone. ffmpeg speaks rtsp
      // better than it did and is what every other rtsp monitor already uses,
      // so there is nothing left for a second implementation to do. Name the
      // exact Source Path to switch to rather than only saying no.
      Error("Monitor %u (%s): the Remote/RTSP capture method has been removed. "
            "Change this monitor to Type 'Ffmpeg' with Source Path %s",
            id, name.c_str(),
            remove_authentication(RtspUrlFromRemote(host, port, path, user, pass)).c_str());
    } else {
      Error("Unexpected remote camera protocol '%s'", protocol.c_str());
    }
    break;
  }
  case FILE: {
    camera = zm::make_unique<FileCamera>(this,
                                         path.c_str(),
                                         camera_width,
                                         camera_height,
                                         colours,
                                         brightness,
                                         contrast,
                                         hue,
                                         colour,
                                         purpose == CAPTURE,
                                         record_audio
                                        );
    break;
  }
  case FFMPEG: {
    camera = zm::make_unique<FfmpegCamera>(this,
                                           path,
                                           second_path,
                                           user,
                                           pass,
                                           method,
                                           options,
                                           camera_width,
                                           camera_height,
                                           colours,
                                           brightness,
                                           contrast,
                                           hue,
                                           colour,
                                           purpose == CAPTURE,
                                           record_audio
                                          );
    break;
  }
  case VNC: {
#if HAVE_LIBVNC
    camera = zm::make_unique<VncCamera>(this,
                                        host.c_str(),
                                        port.c_str(),
                                        user.c_str(),
                                        pass.c_str(),
                                        camera_width,
                                        camera_height,
                                        colours,
                                        brightness,
                                        contrast,
                                        hue,
                                        colour,
                                        purpose == CAPTURE,
                                        record_audio
                                       );
#else // HAVE_LIBVNC
    Fatal("You must have libvnc installed to use VNC cameras for monitor id %d", id);
#endif // HAVE_LIBVNC
    break;
  }
  default: {
    Fatal("Tried to load unsupported camera type %d for monitor %u", int(type), id);
    break;
  }
  }
}

std::shared_ptr<Monitor> Monitor::Load(unsigned int p_id, bool load_zones, Purpose purpose) {
  std::string sql = load_monitor_sql + stringtf(" WHERE Id=%d", p_id);

  zmDbRow dbrow;
  if (!dbrow.fetch(sql)) {
    Error("Can't use query result: %s", mysql_error(&dbconn));
    return nullptr;
  }

  std::shared_ptr<Monitor> monitor = std::make_shared<Monitor>();
  monitor->Load(dbrow.mysql_row(), load_zones, purpose);

  return monitor;
}

// ImageBufferCount comes straight from the database and the API accepts 0 or negative values. Zero makes
// Capture() take image_count % 0 and connect() index analysis_image_buffer[-1], so keep to the smallest value the web UI accepts.
int Monitor::SanitiseImageBufferCount(int count) {
  if (count < 1) {
    Warning("ImageBufferCount %d is invalid, using 2", count);
    return 2;
  }
  return count;
}

// Bytes for one picture in shared memory: RGBA, the largest format carried, with
// 32-byte aligned rows. 0 when the size is not valid.
static size_t ImageSlotBytes(int width, int height) {
  const int size = av_image_get_buffer_size(AV_PIX_FMT_RGBA, width, height, 32);
  return size > 0 ? size : 0;
}

bool Monitor::ResolveCameraSize() {
  Vector2 detected = pending_size;
  pending_size = {};
  if (!auto_resolution) return true;

  const bool known = camera_width and camera_height;
  if (detected == Vector2()) {
    if (known) return true;

    if (!camera) LoadCamera();
    if (camera->PrimeCapture() > 0) detected = camera->SourceSize();
    camera->Close();
    if (detected == Vector2()) return false;
  }

  if (TakeCameraSize(detected)) return true;
  if (!known) return false;
  // Go on at the old size. Without this the next prime would ask for the same
  // size again, and the monitor would reconnect without ever capturing.
  refused_size = detected;
  return true;
}

bool Monitor::SourceSizeChanged() {
  if (!auto_resolution) return false;
  const Vector2 detected = camera->SourceSize();
  if (detected == Vector2() or detected == Vector2(camera_width, camera_height)) return false;
  if (detected == refused_size) {
    // Tried just now and it failed. Try again after the next reconnect.
    refused_size = {};
    return false;
  }
  pending_size = detected;
  return true;
}

bool Monitor::TakeCameraSize(const Vector2 &detected) {
  // The camera chooses these numbers, so check them against what the LastWidth
  // and LastHeight columns can hold and what ffmpeg can allocate.
  if (detected.x_ > UINT16_MAX or detected.y_ > UINT16_MAX
      or av_image_check_size(detected.x_, detected.y_, 0, nullptr) < 0) {
    Error("%s: camera reports an unusable resolution of %dx%d", name.c_str(), detected.x_, detected.y_);
    return false;
  }

  // Both rings, which are nearly all of what connect() maps. Mapping more than there
  // is room for succeeds, and zmc is then killed when it writes there.
  const uint64_t needed = 2 * static_cast<uint64_t>(image_buffer_count) * ImageSlotBytes(detected.x_, detected.y_);
  const uint64_t available = ShmBytesAvailable();
  if (needed > available) {
    Error("%s: camera resolution %dx%d needs %" PRIu64 " MB of shared memory but %s has %" PRIu64 " MB free",
          name.c_str(), detected.x_, detected.y_, needed >> 20, staticConfig.PATH_MAP.c_str(), available >> 20);
    return false;
  }

  if (camera_width > 0 and camera_height > 0) {
    Warning("%s: resolution changed from %dx%d to %dx%d",
            name.c_str(), camera_width, camera_height, detected.x_, detected.y_);
    for (const std::string &zone : PixelZoneNames()) {
      Warning("%s: zone %s is stored in pixels and may not cover the same area at the new resolution. "
              "Save it again in the zone editor", name.c_str(), zone.c_str());
    }
  } else {
    Info("%s: camera resolution is %dx%d", name.c_str(), detected.x_, detected.y_);
  }

  SetCameraSize(detected);
  StoreLastSize(detected);
  UpdateFeedSettings();
  return true;
}

void Monitor::SetCameraSize(const Vector2 &size) {
  camera_width = size.x_;
  camera_height = size.y_;
  const bool swap = orientation == ROTATE_90 or orientation == ROTATE_270;
  width = swap ? camera_height : camera_width;
  height = swap ? camera_width : camera_height;
  RebuildResizedCamera();
}

Vector2 Monitor::PublishedSize() const {
#if ZM_MEM_MAPPED
  const std::string path = stringtf("%s/zm.mmap.%u", staticConfig.PATH_MAP.c_str(), id);
  const int fd = OpenMonitorMapFile(path.c_str(), false);
  if (fd < 0) return {};

  const auto read = [fd](void *value, size_t size, size_t offset) {
    return pread(fd, value, size, static_cast<off_t>(offset)) == static_cast<ssize_t>(size);
  };
  uint32_t struct_size = 0;
  uint32_t size[2] = {};
  decltype(SharedData::valid) valid = {};
  const bool ok = read(&struct_size, sizeof(struct_size), offsetof(SharedData, size))
      and read(size, sizeof(size), offsetof(SharedData, width))
      and read(&valid, sizeof(valid), offsetof(SharedData, valid));
  close(fd);
  if (!ok or struct_size != sizeof(SharedData) or !valid) return {};
  if (size[0] > UINT16_MAX or size[1] > UINT16_MAX or !size[0] or !size[1]) return {};
  return {static_cast<int>(size[0]), static_cast<int>(size[1])};
#else
  return {};
#endif
}

void Monitor::CheckDecodedSize(const Vector2 &size) {
  if (!auto_resolution or decoded_size_changed) return;
  if (decoded_size == Vector2()) decoded_size = size;
  if (size == decoded_size) return;
  Warning("%s: decoded pictures changed from %dx%d to %dx%d, reconnecting", name.c_str(),
          decoded_size.x_, decoded_size.y_, size.x_, size.y_);
  decoded_size_changed = true;
}

void Monitor::RebuildResizedCamera() {
  pending_size = {};
  refused_size = {};
  // V4L2 channels share static state between their camera objects
  if (!camera or type == LOCAL) return;
  if (camera->Width() == static_cast<unsigned int>(camera_width)
      and camera->Height() == static_cast<unsigned int>(camera_height)) return;

  camera = nullptr;
  LoadCamera();
  // Frames can't be compared with a reference image of another size
  ref_image_reset_ = true;
}

std::vector<std::string> Monitor::PixelZoneNames() {
  std::vector<std::string> names;
  std::lock_guard<std::mutex> lock(zone_specs_mutex);
  for (const Zone::Spec &spec : zone_specs) {
    // The same test as Zone::ParseCoords()
    if (spec.coords.find('.') == std::string::npos) names.push_back(spec.name);
  }
  return names;
}

void Monitor::StoreLastSize(const Vector2 &size) {
  // Queued, so that capture doesn't wait for the database
  dbQueue.push(stringtf("UPDATE Monitors SET LastWidth=%d, LastHeight=%d WHERE Id=%u", size.x_, size.y_, id));
}

uint64_t Monitor::ShmBytesAvailable() const {
  // On error this is the largest value, which leaves it to connect() to find out
  std::error_code ec;
  return std::filesystem::space(staticConfig.PATH_MAP, ec).available;
}

bool Monitor::connect() {
  if (purpose != CAPTURE) {
    // The rings are laid out by zmc's size. A reader's own is as old as its last look
    // at the database, and the file size doesn't tell 1920x1080 from 1080x1920.
    const Vector2 published = PublishedSize();
    if (published != Vector2() and published != Vector2(width, height)) {
      Debug(1, "%s: zmc is capturing at %dx%d, not %ux%u", name.c_str(), published.x_, published.y_, width, height);
      const bool swap = orientation == ROTATE_90 or orientation == ROTATE_270;
      SetCameraSize(swap ? Vector2(published.y_, published.x_) : published);
    }
  }
  if (auto_resolution and (!width or !height)) {
    Debug(1, "%s: camera resolution is not known yet", name.c_str());
    return false;
  }
  size_t n_zones;
  if (zones_loaded) {
    ReloadZones();
    n_zones = zones.size();
  } else {
    n_zones = Zone::Count(shared_from_this());
  }
  if (n_zones != zone_count) {
    Warning("Monitor %d has incorrect zone_count %d != %zu", id, zone_count, n_zones);
    zone_count = n_zones;
  }
  if (mem_ptr != nullptr) {
    Warning("Already connected. Please call disconnect first.");
  }
  if (!camera) LoadCamera();
  // SHM slot size must be an upper bound across every AVPixelFormat the
  // no-conversion pipeline can transport, not just the monitor's configured
  // colours. If the camera is configured as GRAY8 (1 byte/pixel) but the
  // decoder hands us YUV422P (2 bytes/pixel) or RGBA (4 bytes/pixel), the
  // capture-side Assign would fail with "Held buffer is undersized". Size
  // the slot for the largest supported format (RGBA at 4 bytes/pixel with
  // 32-byte alignment) and fall back to camera->ImageSize() if that probe
  // fails, so we never shrink the slot.
  size_t image_size = camera->ImageSize();
  const size_t upper_bound = ImageSlotBytes(width, height);
  if (upper_bound > image_size) {
    Debug(1, "SHM slot sized for upper bound %zu (was camera->ImageSize()=%zu)",
          upper_bound, image_size);
    image_size = upper_bound;
  }
  shm_slot_size = image_size;
  mem_size = sizeof(SharedData)
             + sizeof(TriggerData)
             + (zone_count * sizeof(int)) // Per zone scores
             + sizeof(VideoStoreData) //Information to pass back to the capture process
             + (image_buffer_count*sizeof(struct timeval))
             + (image_buffer_count*image_size)
             + (image_buffer_count*image_size) // analysis image ring (alarm_images)
             + (image_buffer_count*sizeof(AVPixelFormat)) // per-slot capture pix fmt
             + (image_buffer_count*sizeof(AVPixelFormat)) // per-slot analysis pix fmt (cross-process sync)
             // Padding covers two independent alignment adjustments:
             //   * up to 63 bytes to push shared_images to a 64-byte boundary
             //   * up to alignof(AVPixelFormat)-1 bytes to push
             //     image_pixelformats to its required alignment after the
             //     image_size-stride run of bytes.
             // Reserve the worst case so neither adjustment can run past the
             // mapped region.
             + 63 + (alignof(AVPixelFormat) - 1);

  Debug(1,
        "SharedData=%zu "
        "TriggerData=%zu "
        "zone_count %d * sizeof int %zu "
        "VideoStoreData=%zu "
        "timestamps=%zu "
        "images=%dx%zu = %zu "
        "analysis images=%dx%zu = %zu "
        "image_format = %dx%zu = %zu "
        "total=%jd",
        sizeof(SharedData),
        sizeof(TriggerData),
        zone_count,
        sizeof(int),
        sizeof(VideoStoreData),
        (image_buffer_count * sizeof(struct timeval)),
        image_buffer_count, image_size, static_cast<size_t>((image_buffer_count * image_size)),
        image_buffer_count, image_size, static_cast<size_t>((image_buffer_count * image_size)),
        image_buffer_count, sizeof(AVPixelFormat), static_cast<size_t>(image_buffer_count * sizeof(AVPixelFormat)),
        static_cast<intmax_t>(mem_size));
#if ZM_MEM_MAPPED
  mem_file = stringtf("%s/zm.mmap.%u", staticConfig.PATH_MAP.c_str(), id);
  map_fd = OpenMonitorMapFile(mem_file.c_str(), purpose == CAPTURE);

  if (map_fd < 0) {
    Info("Can't open memory map file %s: %s", mem_file.c_str(), strerror(errno));
    return false;
  } else {
    Debug(3, "Success opening mmap file at (%s)", mem_file.c_str());
  }

  struct stat map_stat;
  if (fstat(map_fd, &map_stat) < 0) {
    Error("Can't stat memory map file %s: %s, is the zmc process for this monitor running?", mem_file.c_str(), strerror(errno));
    close(map_fd);
    map_fd = -1;
    return false;
  }

  if (map_stat.st_size != mem_size) {
    if (purpose == CAPTURE) {
      // Allocate the size
      if (ftruncate(map_fd, mem_size) < 0) {
        Error("Can't extend memory map file %s to %jd bytes: %s", mem_file.c_str(), static_cast<intmax_t>(mem_size), strerror(errno));
        close(map_fd);
        map_fd = -1;
        return false;
      }
    } else if (map_stat.st_size == 0) {
      Error("Got empty memory map file size %jd, is the zmc process for this monitor running?", static_cast<intmax_t>(map_stat.st_size));
      close(map_fd);
      map_fd = -1;
      return false;
    } else {
      Error("Got unexpected memory map file size %jd, expected %jd", static_cast<intmax_t>(map_stat.st_size), static_cast<intmax_t>(mem_size));
      close(map_fd);
      map_fd = -1;
      return false;
    }
  }  // end if map_stat.st_size != mem_size

  Debug(3, "MMap file size is %jd", static_cast<intmax_t>(map_stat.st_size));
#ifdef MAP_LOCKED
  mem_ptr = (unsigned char *)mmap(nullptr, mem_size, PROT_READ|PROT_WRITE, MAP_SHARED|MAP_LOCKED, map_fd, 0);
  if (mem_ptr == MAP_FAILED) {
    if (errno == EAGAIN) {
      Debug(1, "Unable to map file %s (%jd bytes) to locked memory, trying unlocked", mem_file.c_str(), static_cast<intmax_t>(mem_size));
#endif
      mem_ptr = (unsigned char *)mmap(nullptr, mem_size, PROT_READ|PROT_WRITE, MAP_SHARED, map_fd, 0);
      Debug(1, "Mapped file %s (%jd bytes) to unlocked memory", mem_file.c_str(), static_cast<intmax_t>(mem_size));
#ifdef MAP_LOCKED
    } else {
      Error("Unable to map file %s (%jd bytes) to locked memory (%s)", mem_file.c_str(), static_cast<intmax_t>(mem_size), strerror(errno));
    }
  }
#endif
  if ((mem_ptr == MAP_FAILED) or (mem_ptr == nullptr)) {
    Error("Can't map file %s (%jd bytes) to memory: %s(%d)", mem_file.c_str(), static_cast<intmax_t>(mem_size), strerror(errno), errno);
    close(map_fd);
    map_fd = -1;
    mem_ptr = nullptr;
    return false;
  }
#else // ZM_MEM_MAPPED
  // Match the Perl Shared backend: the segment is shared with zms/zma, which may
  // run as another member of the same group. SysV modes are not filtered by the umask.
  shm_id = shmget((config.shm_key&0xffff0000)|id, mem_size, IPC_CREAT|0660);
  if (shm_id < 0) {
    Fatal("Can't shmget, probably not enough shared memory space free: %s", strerror(errno));
  }
  mem_ptr = (unsigned char *)shmat(shm_id, 0, 0);
  if (static_cast<void *>(mem_ptr) == -1) {
    Fatal("Can't shmat: %s", strerror(errno));
  }
#endif // ZM_MEM_MAPPED

  shared_data = (SharedData *)mem_ptr;
  trigger_data = (TriggerData *)((char *)shared_data + sizeof(SharedData));
  zone_scores = (int *)((unsigned long)trigger_data + sizeof(TriggerData));
  video_store_data = (VideoStoreData *)((unsigned long)zone_scores + (zone_count*sizeof(int)));
  shared_timestamps = (struct timeval *)((char *)video_store_data + sizeof(VideoStoreData));
  shared_images = (unsigned char *)((char *)shared_timestamps + (image_buffer_count*sizeof(struct timeval)));

  if (((unsigned long)shared_images % 64) != 0) {
    /* Align images buffer to nearest 64 byte boundary */
    unsigned char * aligned_shared_images = (unsigned char *)((unsigned long)shared_images + (64 - ((unsigned long)shared_images % 64)));
    Debug(3, "Aligning shared memory images to the next 64 byte boundary %p to %p moved %lu bytes",
          shared_images, aligned_shared_images,
          (unsigned long)(aligned_shared_images - shared_images)
         );
    shared_images = (unsigned char *)aligned_shared_images;
  }

  image_buffer.resize(image_buffer_count);
  for (int32_t i = 0; i < image_buffer_count; i++) {
    // The initial format is a placeholder. The actual SHM bytes can be in
    // any AVPixelFormat zm_pixformat supports — zmc records the per-slot
    // format via image_pixelformats[index] in WriteShmFrame, and ReadShmFrame
    // applies it to image_buffer[i] before each consumer access. image_size
    // is sized above to the RGBA upper bound so any supported format fits
    // the held SHM slot regardless of the monitor's configured colours.
    image_buffer[i] = new Image(width, height, ZM_COLOUR_YUV420P, ZM_SUBPIX_ORDER_YUV420P,
                                 &(shared_images[i*image_size]), image_size, 0);
    image_buffer[i]->HoldBuffer(true); /* Don't release the internal buffer or replace it with another */
  }
  // Analysis image ring: one Image per slot in the alarm_images SHM region
  // (the second image_buffer_count*image_size block). Each slot follows the
  // per-slot format convention; consumers sync via GetAlarmImage() which reads
  // the cross-process analysis_image_pixelformats[last_analysis_index].
  analysis_image_buffer.resize(image_buffer_count);
  for (int32_t i = 0; i < image_buffer_count; i++) {
    analysis_image_buffer[i] = new Image(width, height, ZM_COLOUR_YUV420P, ZM_SUBPIX_ORDER_YUV420P,
                                         &(shared_images[(image_buffer_count+i)*image_size]), image_size, 0);
    analysis_image_buffer[i]->HoldBuffer(true); /* Don't release the internal buffer or replace it with another */
  }
  if (analysis_image_buffer[image_buffer_count-1]->Buffer() + image_size > mem_ptr + mem_size) {
    Warning("We will exceed memsize by %td bytes!",
        (analysis_image_buffer[image_buffer_count-1]->Buffer() + image_size) - (mem_ptr + mem_size));
  }
  // Layout in SHM is: image_buffer_count*image_size for image_buffer slots,
  // then image_buffer_count*image_size for analysis_image_buffer slots, THEN
  // the image_pixelformats[image_buffer_count] array, THEN the
  // analysis_image_pixelformats[image_buffer_count] array. Placing
  // image_pixelformats at +1*image_buffer_count*image_size would collide with
  // the analysis image buffer region — zmc's writes to image_pixelformats[index]
  // would corrupt the analysis image, and zms would read analysis-image bytes
  // back as AVPixelFormat enum values, producing per-frame garble.
  //
  // image_size may not be a multiple of alignof(AVPixelFormat) (for
  // example GRAY8 with odd width when image_size comes from
  // camera->ImageSize()). Casting an unaligned address to AVPixelFormat*
  // is undefined behaviour on strict-alignment ISAs (and slow even on x86),
  // so round the offset up. mem_size reserves
  // 63 + (alignof(AVPixelFormat) - 1) bytes of slack so the combined
  // 64-byte alignment of shared_images and this pixformat alignment both
  // fit inside the mapped region.
  uintptr_t pixfmt_addr = reinterpret_cast<uintptr_t>(
      shared_images + (2 * image_buffer_count * image_size));
  const uintptr_t pixfmt_align = alignof(AVPixelFormat);
  pixfmt_addr = (pixfmt_addr + pixfmt_align - 1) & ~(pixfmt_align - 1);
  image_pixelformats = reinterpret_cast<AVPixelFormat *>(pixfmt_addr);
  analysis_image_pixelformats = image_pixelformats + image_buffer_count;

  if (purpose == CAPTURE) {
    memset(mem_ptr, 0, mem_size);
    shared_data->size = sizeof(SharedData);
    shared_data->analysing = analysing;
    shared_data->capturing = capturing;
    shared_data->recording = recording;
    shared_data->signal = false;
    assume_signal_on_next_packet = true;
    shared_data->capture_fps = 0.0;
    shared_data->analysis_fps = 0.0;
    shared_data->latitude = latitude;
    shared_data->longitude = longitude;
    SetState(IDLE);
    shared_data->last_write_index = image_buffer_count;
    shared_data->last_read_index = image_buffer_count;
    shared_data->last_analysis_index = image_buffer_count; // sentinel: nothing published yet
    shared_data->analysis_image_count = 0;
    shared_data->last_write_time = 0;
    shared_data->last_event_id = 0;
    shared_data->action = (Action)0;
    shared_data->brightness = -1;
    shared_data->hue = -1;
    shared_data->colour = -1;
    shared_data->contrast = -1;
    shared_data->alarm_x = -1;
    shared_data->alarm_y = -1;
    shared_data->format = camera->SubpixelOrder();
    shared_data->imagesize = camera->ImageSize();
    // memset zeroed image_pixelformats/alarm_image_pixelformat above; 0 is
    // AV_PIX_FMT_YUV420P, not the AV_PIX_FMT_NONE sentinel readers expect
    // for "format not yet published". Initialise explicitly.
    for (int32_t i = 0; i < image_buffer_count; i++) {
      image_pixelformats[i] = AV_PIX_FMT_NONE;
      analysis_image_pixelformats[i] = AV_PIX_FMT_NONE;
    }
    shared_data->alarm_cause[0] = 0;
    // Publish the media stream socket path for consumers. The socket itself is
    // served by zmc (StartStreamSocket); the path is the same deterministic
    // convention regardless, so any reader learns it here. Left empty if it
    // would not fit the fixed field (a very long PATH_SOCKS).
    std::string stream_socket_path =
        stringtf("%s/stream_%u.sock", staticConfig.PATH_SOCKS.c_str(), id);
    if (stream_socket_path.size() < sizeof(shared_data->stream_socket_path)) {
      // The guard leaves room for the terminator, so copy it along.
      memcpy(shared_data->stream_socket_path, stream_socket_path.c_str(),
             stream_socket_path.size() + 1);
    } else {
      shared_data->stream_socket_path[0] = 0;
    }
    shared_data->width = width;
    shared_data->height = height;
    shared_data->reserved_path2[0] = 0;
    shared_data->janus_pin[0] = 0;
    shared_data->last_frame_score = 0;
    shared_data->audio_frequency = -1;
    shared_data->audio_channels = -1;
    trigger_data->size = sizeof(TriggerData);
    trigger_data->trigger_state = TriggerState::TRIGGER_CANCEL;
    trigger_data->trigger_score = 0;
    trigger_data->trigger_cause[0] = 0;
    trigger_data->trigger_text[0] = 0;
    trigger_data->trigger_showtext[0] = 0;
    video_store_data->recording = {};
    // Uh, why nothing?  Why not nullptr?
    snprintf(video_store_data->event_file, sizeof(video_store_data->event_file), "nothing");
    video_store_data->size = sizeof(VideoStoreData);
    usedsubpixorder = camera->SubpixelOrder();  // Used in CheckSignal
    SystemTimePoint now = std::chrono::system_clock::now();
    shared_data->heartbeat_time = std::chrono::system_clock::to_time_t(now);
    shared_data->valid = true;

    ReloadLinkedMonitors();
    LoadActions();

    if (RTSP2Web_enabled) {
      RTSP2Web_Manager = new RTSP2WebManager(this);
      //RTSP2Web_Manager->add_to_RTSP2Web();
    }

    if (Go2RTC_enabled) {
      Go2RTC_Manager = new Go2RTCManager(this);
      //Go2RTC_Manager->add_to_Go2RTC();
    }

    if (janus_enabled) {
      Janus_Manager = new JanusManager(this);
      //Janus_Manager->add_to_janus();
    }

    delete Amcrest_Manager;
    Amcrest_Manager = use_Amcrest_API ? new AmcrestAPI(this) : nullptr;

    if (onvif_event_listener) {
      // Clean up existing ONVIF object to prevent memory leak and duplicate threads
      if (onvif) {
        Debug(1, "Cleaning up existing ONVIF object before reconnect");
        delete onvif;
        onvif = nullptr;
      }
      onvif = new ONVIF(this);
      onvif->setHealthy(false);
      onvif->start();
    }  // End ONVIF Setup

#if MOSQUITTOPP_FOUND
    if (mqtt_enabled) {
      mqtt = zm::make_unique<MQTT>(this);
      for (const std::string &subscription : mqtt_subscriptions) {
        if (!subscription.empty())
          mqtt->add_subscription(subscription);
      }
    }
#endif
  } else if (!shared_data->valid) {
    Error("Shared data not initialised by capture daemon for monitor %s", name.c_str());
    return false;
  } else if (shared_data->width.load() and shared_data->height.load()
             and (shared_data->width.load() != width or shared_data->height.load() != height)) {
    Info("%s: zmc changed the picture size while we were connecting", name.c_str());
    return false;
  }
  // image_buffer[] is constructed above with a hardcoded YUV420P placeholder
  // format because we don't yet know which AVPixelFormat zmc has written into
  // each SHM slot. Readers (zms, zma, etc.) MUST call ReadShmFrame() before
  // interpreting a slot's bytes — it adopts the per-slot AVPixelFormat from
  // image_pixelformats[] (written by zmc in WriteShmFrame) and updates the
  // Image's imagePixFormat, colours, subpixelorder, size and linesize
  // together. Direct image_buffer[i] access without ReadShmFrame() will
  // mis-interpret any slot whose actual format differs from the placeholder.

  // We set these here because otherwise the first fps calc is meaningless
  last_fps_time = std::chrono::steady_clock::now();
  last_analysis_fps_time = std::chrono::steady_clock::now();
  last_capture_image_count = 0;
  last_fps_report_count = 0;
  fps_reported = false;

  // Stagger the Monitor_Status writes. Left at its default (the epoch) every
  // monitor's first UpdateFPS() sees a huge elapsed time and writes at once,
  // and because the period is fixed they stay in lockstep from then on. A mass
  // restart therefore lands every monitor on the same second of the cycle
  // forever after, dropping the whole herd onto the smallest, hottest table in
  // the schema at the moment the system is least able to absorb it. Phase them
  // by id, which spreads them over the interval and, unlike a random offset,
  // survives a restart without re-clustering.
  last_status_time = last_fps_time - Seconds(id % kStatusUpdateInterval.count());

  Debug(3, "Success connecting");
  return true;
} // Monitor::connect

bool Monitor::disconnect() {
  // Zones hold the monitor; dropping them breaks the cycle
  zones.clear();
  feed_analysis.zones.clear();
  delete linked_monitors;
  linked_monitors = nullptr;
  if (mem_ptr == nullptr) {
    Debug(1, "Already disconnected");
    return true;
  }

  if (purpose == CAPTURE) {
    if (unlink(mem_file.c_str()) < 0) {
      Warning("Can't unlink '%s': %s", mem_file.c_str(), strerror(errno));
    }
    Debug(1, "Setting shared_data->valid = false");
    shared_data->valid = false;
  }
#if ZM_MEM_MAPPED
  msync(mem_ptr, mem_size, MS_ASYNC);
  munmap(mem_ptr, mem_size);
  if (map_fd >= 0) close(map_fd);

  map_fd = -1;
  mem_ptr = nullptr;
  shared_data = nullptr;

#else // ZM_MEM_MAPPED
  struct shmid_ds shm_data;
  if (shmctl(shm_id, IPC_STAT, &shm_data) < 0) {
    Debug(3, "Can't shmctl: %s", strerror(errno));
    return false;
  }

  if ((shm_data.shm_nattch <= 1) and (shmctl(shm_id, IPC_RMID, 0) < 0)) {
    Debug(3, "Can't shmctl: %s", strerror(errno));
    return false;
  }

  shm_id = 0;

  if (shmdt(mem_ptr) < 0) {
    Debug(3, "Can't shmdt: %s", strerror(errno));
    return false;
  }
#endif // ZM_MEM_MAPPED

  // These pointed into the mapping that is gone.
  trigger_data = nullptr;
  zone_scores = nullptr;
  video_store_data = nullptr;
  shared_timestamps = nullptr;
  shared_images = nullptr;
  image_pixelformats = nullptr;
  analysis_image_pixelformats = nullptr;

  for (int32_t i = 0; i < image_buffer_count; i++) {
    // We delete the image because it is an object pointing to space that won't be free'd.
    delete image_buffer[i];
    image_buffer[i] = nullptr;
    // analysis_image_buffer entries point into the same SHM mapping (with
    // HoldBuffer set) so deleting them won't free the SHM bytes.
    delete analysis_image_buffer[i];
    analysis_image_buffer[i] = nullptr;
  }

  return true;
}  // end bool Monitor::disconnect()

Monitor::~Monitor() {
  // First: the relay writes to its socket from a thread of its own
  if (secondary_stream)
    secondary_stream->Stop();
  secondary_stream.reset();
  secondary_stream_socket.reset();
  // After the relay, which feeds it
  if (analysis_feed)
    analysis_feed->Stop();
  analysis_feed.reset();
#if MOSQUITTOPP_FOUND
  if (mqtt) {
    mqtt->send("offline");
  }
#endif
  Close();

  if (mem_ptr != nullptr) {
    if (purpose != QUERY) {
      memset(mem_ptr, 0, mem_size);
    }  // end if purpose != query
    disconnect();
  }  // end if mem_ptr

  // Will be free by packetqueue destructor
  analysis_it = nullptr;
  decoder_it = nullptr;

  delete storage;
  delete linked_monitors;
  linked_monitors = nullptr;

  if (convert_context) {
    sws_freeContext(convert_context);
    convert_context = nullptr;
  }
  if (Amcrest_Manager != nullptr) {
    delete Amcrest_Manager;
  }
  if (onvif) delete onvif;

  // Release the shared encoder device contexts now that no VideoStore can be
  // borrowing them (refs #5300).
  for (auto &entry : encoder_hw_device_ctxs) {
    if (entry.second) av_buffer_unref(&entry.second);
  }
  encoder_hw_device_ctxs.clear();
}  // end Monitor::~Monitor()

void Monitor::AddPrivacyBitmask() {
  privacy_bitmask = nullptr;
  privacy_image.reset();

  for (const Zone &zone : zones) {
    if (zone.IsPrivacy()) {
      if (!privacy_image) {
        // MaskPrivacy indexes the bitmask as y*width+x, so the rows must not be padded.
        privacy_image = zm::make_unique<Image>(width, width, height, 1, ZM_SUBPIX_ORDER_NONE);
        privacy_image->Clear();
      }
      privacy_image->Fill(0xff, zone.GetPolygon());
      privacy_image->Outline(0xff, zone.GetPolygon());
    }
  } // end foreach zone
  if (privacy_image)
    privacy_bitmask = privacy_image->Buffer();
}

Image *Monitor::GetAlarmImage() {
  // Return the most recently published analysis-ring slot. The ring bytes live
  // in SHM and are written by the capture/analysis process;
  // analysis_image_pixelformats[index] carries the format that process used.
  // Without this sync, a reader process (zms) would interpret the bytes with
  // whatever placeholder format the slot Image was constructed with —
  // producing garbled output whenever the writer used RGB24/RGBA/etc.
  int32_t index = shared_data->last_analysis_index;
  // Sentinel (image_buffer_count) or an out-of-range value means "nothing
  // published yet" — fall back to slot 0 so callers still get a valid Image.
  if (index < 0 || index >= image_buffer_count) index = 0;
  Image *img = analysis_image_buffer[index];
  if (analysis_image_pixelformats != nullptr) {
    AVPixelFormat fmt = analysis_image_pixelformats[index];
    if (fmt != AV_PIX_FMT_NONE && img->PixFormat() != fmt) {
      unsigned int probe_colours, probe_subpix;
      if (!zm_colours_from_pixformat(fmt, probe_colours, probe_subpix)) {
        Warning("GetAlarmImage: ignoring unsupported pixelformat %d; keeping current %s",
                fmt, zm_get_pix_fmt_name(img->PixFormat()));
      } else {
        int required = av_image_get_buffer_size(fmt, width, height, 32);
        if (required < 0 || static_cast<size_t>(required) > shm_slot_size) {
          Warning("GetAlarmImage: format %s requires %d bytes but slot capacity is %zu; "
                  "keeping current %s",
                  zm_get_pix_fmt_name(fmt), required, shm_slot_size,
                  zm_get_pix_fmt_name(img->PixFormat()));
        } else {
          img->AVPixFormat(fmt);
        }
      }
    }
  }
  return img;
}

void Monitor::WriteAlarmImage(const Image &src) {
  // Publish src into the next analysis-ring slot. Mirror WriteShmFrame's
  // contract: copy bytes then publish the canonical AVPixelFormat so reader
  // processes can interpret the SHM correctly via GetAlarmImage().
  //
  // The slot is chosen from analysis_image_count so successive writes rotate
  // through the ring. last_analysis_index is published LAST (after the bytes
  // and format are in place) so a reader that samples last_analysis_index
  // always sees a fully written slot.
  //
  // Only publish the format if Assign actually adopted the source format.
  // Image::Assign silently leaves the destination untouched on failure
  // (held-buffer undersize, unknown src format), so publishing a new format
  // whose bytes never landed would make readers misinterpret the slot.
  int32_t index = shared_data->analysis_image_count % image_buffer_count;
  const AVPixelFormat src_fmt = src.PixFormat();
  Image *dst = analysis_image_buffer[index];
  dst->Assign(src);
  if (analysis_image_pixelformats != nullptr) {
    if (dst->PixFormat() == src_fmt) {
      analysis_image_pixelformats[index] = src_fmt;
    } else {
      Warning("WriteAlarmImage: assign failed (dst fmt %s != src fmt %s); "
              "keeping previously published pixelformat",
              zm_get_pix_fmt_name(dst->PixFormat()),
              zm_get_pix_fmt_name(src_fmt));
    }
  }
  shared_data->last_analysis_index = index;
  shared_data->analysis_image_count++;
}

bool Monitor::GetImage(int32_t index, int scale) {
  if (index < 0 || index >= image_buffer_count) {
    Debug(1, "Invalid index %d passed. image_buffer_count = %d", index, image_buffer_count);
    index = shared_data->last_write_index;
  }
  if (!image_buffer.size()) {
    Error("Image Buffer has not been allocated");
    return false;
  }
  // Check the sentinel BEFORE the bounds check: when last_write_index is
  // still image_buffer_count (no frames written yet), index equals the
  // sentinel which also equals image_buffer.size(), so a plain bounds
  // check would mask the intended "no images" branch and log a misleading
  // "buffer not allocated" error.
  if (index == image_buffer_count) {
    Error("Unable to generate image, no images in buffer");
    return false;
  }
  if (static_cast<size_t>(index) >= image_buffer.size()) {
    Error("GetImage: index %d out of range (image_buffer.size() = %zu)",
          index, image_buffer.size());
    return false;
  }

  // Route the slot read through ReadShmFrame so the per-slot AVPixelFormat
  // recorded by the capture process is adopted on image_buffer[index]
  // before its bytes are interpreted. Otherwise the JPEG would be encoded
  // using the placeholder format set at attach time and produce garbled
  // output whenever the slot's actual format differs.
  Image *src = ReadShmFrame(index);
  std::string filename = stringtf("Monitor%u.jpg", id);
  // If we are going to be modifying the snapshot before writing, then we need to copy it
  if ((scale != ZM_SCALE_BASE) || (!config.timestamp_on_capture)) {
    Image image;
    image.Assign(*src);

    if (scale != ZM_SCALE_BASE) {
      image.Scale(scale);
    }

    if (!config.timestamp_on_capture) {
      TimestampImage(&image, SystemTimePoint(zm::chrono::duration_cast<Microseconds>(shared_timestamps[index])));
    }
    return image.WriteJpeg(filename);
  } else {
    return src->WriteJpeg(filename);
  }
}

std::shared_ptr<ZMPacket> Monitor::getSnapshot(int index) {
  if ((index < 0) || (index >= image_buffer_count)) {
    index = shared_data->last_write_index;
  }
  if (!image_buffer.size()) {
    Error("Image Buffer has not been allocated");
    return nullptr;
  }
  // Sentinel before bounds: index == image_buffer_count means "no frames
  // written yet" (last_write_index is still the sentinel). Without this
  // ordering the bounds check below would fire first and log a misleading
  // "buffer not allocated" error.
  if (index == image_buffer_count) {
    Error("Unable to generate image, no images in buffer");
    return nullptr;
  }
  if (static_cast<size_t>(index) >= image_buffer.size()) {
    Error("getSnapshot: index %d out of range (image_buffer.size() = %zu)",
          index, image_buffer.size());
    return nullptr;
  }
  // ReadShmFrame syncs image_buffer[index] to the per-slot format that
  // zmc wrote, so the ZMPacket consumer can read its bytes in the
  // correct format instead of the placeholder set at attach time.
  // The packet deletes its image, so it needs its own copy of the ring slot.
  Image *src = new Image(*ReadShmFrame(index));
  return std::make_shared<ZMPacket>(src,
      SystemTimePoint(zm::chrono::duration_cast<Microseconds>(shared_timestamps[index])));
}

SystemTimePoint Monitor::GetTimestamp(int index) {
  std::shared_ptr<ZMPacket> packet = getSnapshot(index);
  if (packet)
    return packet->timestamp;

  return {};
}

int Monitor::GetLastReadIndex() const {
  return ( shared_data->last_read_index != image_buffer_count ? shared_data->last_read_index : -1 );
}

int Monitor::GetLastWriteIndex() const {
  return ( shared_data->last_write_index != image_buffer_count ? shared_data->last_write_index : -1 );
}

uint64_t Monitor::GetLastEventId() const {
  return shared_data->last_event_id;
}

// This function is crap.
double Monitor::GetFPS() const {
  return get_capture_fps();
}

/* I think this returns the # of micro seconds that we should sleep in order to maintain the desired analysis rate */
useconds_t Monitor::GetAnalysisRate() {
  double capture_fps = get_capture_fps();
  if ( !analysis_fps_limit ) {
    return 0;
  } else if ( analysis_fps_limit > capture_fps ) {
    if ( last_fps_time != last_analysis_fps_time ) {
      // At startup they are equal, should never be equal again
      Warning("Analysis fps (%.2f) is greater than capturing fps (%.2f)", analysis_fps_limit, capture_fps);
    }
    return 0;
  } else if ( capture_fps ) {
    return( ( 1000000 / analysis_fps_limit ) - ( 1000000 / capture_fps ) );
  }
  return 0;
}

void Monitor::UpdateAdaptiveSkip() {
  if ( config.opt_adaptive_skip ) {
    double capturing_fps = get_capture_fps();
    double analysis_fps = get_analysis_fps();
    if ( adaptive_skip && analysis_fps && ( analysis_fps < capturing_fps ) ) {
      Info("Analysis fps (%.2f) is lower than capturing fps (%.2f), disabling adaptive skip feature", analysis_fps, capturing_fps);
      adaptive_skip = false;
    } else if ( !adaptive_skip && ( !analysis_fps || ( analysis_fps >= capturing_fps ) ) ) {
      Info("Enabling adaptive skip feature");
      adaptive_skip = true;
    }
  } else {
    adaptive_skip = false;
  }
}

void Monitor::ForceAlarmOn( int force_score, const char *force_cause, const char *force_text ) {
  // Write score/cause/text before trigger_state so the analysis thread always
  // reads complete trigger data when it observes TRIGGER_ON.
  trigger_data->trigger_score = force_score;
  strncpy(trigger_data->trigger_cause, force_cause, sizeof(trigger_data->trigger_cause)-1);
  strncpy(trigger_data->trigger_text, force_text, sizeof(trigger_data->trigger_text)-1);
  trigger_data->trigger_state = TriggerState::TRIGGER_ON;
}

void Monitor::ForceAlarmOff() {
  trigger_data->trigger_state = TriggerState::TRIGGER_OFF;
}

void Monitor::CancelForced() {
  trigger_data->trigger_state = TriggerState::TRIGGER_CANCEL;
}

void Monitor::actionReload() {
  shared_data->action |= RELOAD;
}

void Monitor::actionEnable() {
  shared_data->capturing = capturing;
  Info("actionEnable, capturing enabled.");
}

void Monitor::actionDisable() {
  shared_data->capturing = CAPTURING_NONE;
  Info("actionDisable, capturing temporarily disabled.");
}

void Monitor::actionSuspend() {
  shared_data->action |= SUSPEND;
}

void Monitor::actionResume() {
  shared_data->action |= RESUME;
}

int Monitor::actionBrightness(int p_brightness) {
  if (purpose == CAPTURE) {
    // We are the capture process, so take the action
    return camera->Brightness(p_brightness);
  }

  // If we are an outside actor, sending the command
  shared_data->brightness = p_brightness;
  shared_data->action |= SET_SETTINGS;
  int wait_loops = 10;
  while (shared_data->action & SET_SETTINGS) {
    if (wait_loops--) {
      std::this_thread::sleep_for(Milliseconds(100));
    } else {
      Warning("Timed out waiting to set brightness");
      return -1;
    }
  }
  return shared_data->brightness;
}

int Monitor::actionBrightness() {
  if (purpose == CAPTURE) {
    // We are the capture process, so take the action
    return camera->Brightness();
  }

  // If we are an outside actor, sending the command
  shared_data->action |= GET_SETTINGS;
  int wait_loops = 10;
  while (shared_data->action & GET_SETTINGS) {
    if (wait_loops--) {
      std::this_thread::sleep_for(Milliseconds(100));
    } else {
      Warning("Timed out waiting to get brightness");
      return -1;
    }
  }
  return shared_data->brightness;
} // end int Monitor::actionBrightness()

int Monitor::actionContrast(int p_contrast) {
  if (purpose == CAPTURE) {
    return camera->Contrast(p_contrast);
  }

  shared_data->contrast = p_contrast;
  shared_data->action |= SET_SETTINGS;
  int wait_loops = 10;
  while (shared_data->action & SET_SETTINGS) {
    if (wait_loops--) {
      std::this_thread::sleep_for(Milliseconds(100));
    } else {
      Warning("Timed out waiting to set contrast");
      return -1;
    }
  }
  return shared_data->contrast;
}

int Monitor::actionContrast() {
  if (purpose == CAPTURE) {
    // We are the capture process, so take the action
    return camera->Contrast();
  }

  shared_data->action |= GET_SETTINGS;
  int wait_loops = 10;
  while (shared_data->action & GET_SETTINGS) {
    if (wait_loops--) {
      std::this_thread::sleep_for(Milliseconds(100));
    } else {
      Warning("Timed out waiting to get contrast");
      return -1;
    }
  }
  return shared_data->contrast;
} // end int Monitor::actionContrast()

int Monitor::actionHue(int p_hue) {
  if (purpose == CAPTURE) {
    return camera->Hue(p_hue);
  }

  shared_data->hue = p_hue;
  shared_data->action |= SET_SETTINGS;
  int wait_loops = 10;
  while (shared_data->action & SET_SETTINGS) {
    if (wait_loops--) {
      std::this_thread::sleep_for(Milliseconds(100));
    } else {
      Warning("Timed out waiting to set hue");
      return -1;
    }
  }
  return shared_data->hue;
}

int Monitor::actionHue() {
  if (purpose == CAPTURE) {
    return camera->Hue();
  }
  shared_data->action |= GET_SETTINGS;
  int wait_loops = 10;
  while (shared_data->action & GET_SETTINGS) {
    if (wait_loops--) {
      std::this_thread::sleep_for(Milliseconds(100));
    } else {
      Warning("Timed out waiting to get hue");
      return -1;
    }
  }
  return shared_data->hue;
} // end int Monitor::actionHue(int p_hue)

int Monitor::actionColour(int p_colour) {
  if (purpose == CAPTURE) {
    return camera->Colour(p_colour);
  }
  shared_data->colour = p_colour;
  shared_data->action |= SET_SETTINGS;
  int wait_loops = 10;
  while (shared_data->action & SET_SETTINGS) {
    if (wait_loops--) {
      std::this_thread::sleep_for(Milliseconds(100));
    } else {
      Warning("Timed out waiting to set colour");
      return -1;
    }
  }
  return shared_data->colour;
}

int Monitor::actionColour() {
  if (purpose == CAPTURE) {
    return camera->Colour();
  }
  shared_data->action |= GET_SETTINGS;
  int wait_loops = 10;
  while (shared_data->action & GET_SETTINGS) {
    if (wait_loops--) {
      std::this_thread::sleep_for(Milliseconds(100));
    } else {
      Warning("Timed out waiting to get colour");
      return -1;
    }
  }
  return shared_data->colour;
} // end int Monitor::actionColour(int p_colour)

bool Monitor::DumpZoneImage(const char *zone_string) {
  unsigned int exclude_id = 0;
  int extra_colour = 0;
  Polygon extra_zone;

  if ( zone_string ) {
    if ( !Zone::ParseZoneString(zone_string, exclude_id, extra_colour, extra_zone) ) {
      Error("Failed to parse zone string, ignoring");
    }
  }

  Image *zone_image = nullptr;
  if ( ( (!staticConfig.SERVER_ID) || ( staticConfig.SERVER_ID == server_id ) ) && mem_ptr ) {
    Debug(3, "Trying to load from local zmc");
    int index = shared_data->last_write_index;
    std::shared_ptr<ZMPacket>packet = getSnapshot(index);
    if (!packet) {
      Error("Unable to load an image for monitor %d", id);
      return false;
    }
    zone_image = new Image(*packet->image);
  } else {
    Debug(3, "Trying to load from event");
    // Grab the most revent event image
    std::string sql = stringtf("SELECT MAX(`Id`) FROM `Events` WHERE `MonitorId`=%d AND `Frames` > 0", id);
    zmDbRow eventid_row;
    if (eventid_row.fetch(sql) && eventid_row[0]) {
      uint64_t event_id = atoll(eventid_row[0]);

      Debug(3, "Got event %" PRIu64, event_id);
      EventStream *stream = new EventStream();
      stream->setStreamStart(event_id, (unsigned int)1);
      zone_image = stream->getImage();
      delete stream;
      stream = nullptr;
    } else {
      Error("Unable to load an event for monitor %d", id);
      return false;
    }
  }

  if (zone_image->PixFormat() == AV_PIX_FMT_GRAY8) {
    zone_image->Colourise(ZM_COLOUR_RGB24, ZM_SUBPIX_ORDER_RGB);
  }

  extra_zone.Clip(Box(
  {0, 0},
  {static_cast<int32>(zone_image->Width()), static_cast<int32>(zone_image->Height())}
                  ));

  for (const Zone &zone : zones) {
    if (exclude_id && (!extra_colour || !extra_zone.GetVertices().empty()) && zone.Id() == exclude_id) {
      continue;
    }

    Rgb colour;
    if (exclude_id && extra_zone.GetVertices().empty() && zone.Id() == exclude_id) {
      colour = extra_colour;
    } else {
      if (zone.IsActive()) {
        colour = kRGBRed;
      } else if (zone.IsInclusive()) {
        colour = kRGBOrange;
      } else if (zone.IsExclusive()) {
        colour = kRGBPurple;
      } else if (zone.IsPreclusive()) {
        colour = kRGBBlue;
      } else {
        colour = kRGBWhite;
      }
    }
    zone_image->Fill(colour, 2, zone.GetPolygon());
    zone_image->Outline(colour, zone.GetPolygon());
  }

  if (!extra_zone.GetVertices().empty()) {
    zone_image->Fill(extra_colour, 2, extra_zone);
    zone_image->Outline(extra_colour, extra_zone);
  }

  std::string filename = stringtf("Zones%u.jpg", id);
  bool written = zone_image->WriteJpeg(filename);
  delete zone_image;
  return written;
} // end bool Monitor::DumpZoneImage(const char *zone_string)

void Monitor::DumpImage(Image *dump_image) const {
  if (shared_data->image_count && !(shared_data->image_count % 10)) {

    std::string filename = stringtf("Monitor%u.jpg", id);
    std::string new_filename = stringtf("Monitor%u-new.jpg", id);

    if (dump_image->WriteJpeg(new_filename)) {
      rename(new_filename.c_str(), filename.c_str());
    }
  }
} // end void Monitor::DumpImage(Image *dump_image)

bool Monitor::CheckSignal(const Image *image) {
  if (signal_check_points <= 0)
    return true;

  const uint8_t *buffer = image->Buffer();
  int pixels = image->Pixels();
  int width = image->Width();
  int linesize = image->LineSize();
  AVPixelFormat pix_fmt = image->PixFormat();

  // 1 byte per pixel: the picture matches when every point holds the luma of
  // the colour (either range), or its low byte, which is what this compared
  // before and what GRAY8 setups were told to store (#000023).
  bool luma_match = true, luma_full_match = true, low_byte_match = true;

  int index = 0;
  for (int i = 0; i < signal_check_points; i++) {
    while (true) {
      // Why the casting to long long?
      index = (int)(((long long)rand()*(long long)(pixels-1))/RAND_MAX);
      if (!config.timestamp_on_capture || !label_format[0])
        break;
      // Avoid sampling the rows with timestamp in
      if (
        index < (label_coord.y_ * width)
        ||
        index >= (label_coord.y_ + Image::LINE_HEIGHT) * width
      ) {
        break;
      }
    }

    // `index` is a pixel index in [0, width*height). Convert to (x, y) and
    // use linesize for the row stride — buffer+index would read into per-row
    // padding (or the wrong row) whenever linesize > width*bytes_per_pixel.
    const int y = index / width;
    const int x = index % width;

    if (zm_bytes_per_pixel(pix_fmt) == 1) {
      // GRAY8 plus all planar YUV variants we transport (420P/J420P/422P/J422P).
      // For planar formats the Y plane is the first byte at each pixel index.
      const uint8_t value = *(buffer + y * linesize + x);
      if (value != luma_val) luma_match = false;
      if (value != luma_full_val) luma_full_match = false;
      if (value != grayscale_val) low_byte_match = false;
      if (!luma_match && !luma_full_match && !low_byte_match)
        return true;

    } else if (zm_is_rgb24(pix_fmt)) {
      const uint8_t *ptr = buffer + y * linesize + x * 3;

      if (pix_fmt == AV_PIX_FMT_BGR24) {
        if ((RED_PTR_BGRA(ptr) != red_val) || (GREEN_PTR_BGRA(ptr) != green_val) || (BLUE_PTR_BGRA(ptr) != blue_val))
          return true;
      } else {
        /* Assume RGB24 */
        if ((RED_PTR_RGBA(ptr) != red_val) || (GREEN_PTR_RGBA(ptr) != green_val) || (BLUE_PTR_RGBA(ptr) != blue_val))
          return true;
      }

    } else if (zm_is_rgb32(pix_fmt)) {
      const Rgb *ptr = (const Rgb *)(buffer + y * linesize + x * 4);
      if (pix_fmt == AV_PIX_FMT_ARGB || pix_fmt == AV_PIX_FMT_ABGR) {
        if (ARGB_ABGR_ZEROALPHA(*ptr) != ARGB_ABGR_ZEROALPHA(colour_val))
          return true;
      } else {
        /* Assume RGBA or BGRA */
        if (RGBA_BGRA_ZEROALPHA(*ptr) != RGBA_BGRA_ZEROALPHA(colour_val))
          return true;
      }
    }
  } // end for < signal_check_points
  Debug(1, "SignalCheck: %d points, colour_val(%d)", signal_check_points, colour_val);
  return false;
} // end bool Monitor::CheckSignal(const Image *image)

int Monitor::AnalysisFrameSkip(double capture_fps, double analysis_fps_limit) {
  if (analysis_fps_limit <= 0) return 0;
  // Every Nth frame is analysed, which is a skip of N-1. Round so a measured
  // rate a little under or over the nominal one picks the same N.
  int every_nth = static_cast<int>(std::lround(capture_fps / analysis_fps_limit));
  return every_nth > 1 ? every_nth - 1 : 0;
}

bool Monitor::TimeSectionCrossed(int64_t prev_sec, int64_t cur_sec, int64_t section_length_sec) {
  if (prev_sec < 0 or section_length_sec < 1) return false;
  return (cur_sec / section_length_sec) != (prev_sec / section_length_sec);
}

bool Monitor::TimeSectionEnded(SystemTimePoint now) const {
  return TimeSectionCrossed(event_section_sec_,
                            std::chrono::duration_cast<Seconds>(now.time_since_epoch()).count(),
                            Seconds(section_length).count());
}

std::string Monitor::EventCauseForOpen(const std::string &cause, const std::string &alarm_cause, State state) {
  if (!cause.empty()) return cause;
  if (state == ALARM and !alarm_cause.empty()) return alarm_cause;
  return "Continuous";
}

void Monitor::ClearAlarmTracking() {
  EmptyPreAlarmFrames();
  alarm_cause_.clear();
  alert_to_alarm_frame_count = alarm_frame_count;
}

bool Monitor::DecoderChecksSignal(DecodingOption decoding, int signal_check_points, bool has_viewers) {
  if (signal_check_points <= 0) return false;
  switch (decoding) {
    case DECODING_ALWAYS:
    case DECODING_KEYFRAMES:
    case DECODING_KEYFRAMESONDEMAND:
      return true;
    case DECODING_ONDEMAND:
      return has_viewers;
    default:
      return false;
  }
}

void Monitor::CheckAction() {

  if (shared_data->action) {
    // Can there be more than 1 bit set in the action?  Shouldn't these be elseifs?
    if (shared_data->action & RELOAD) {
      Info("Received reload indication at count %d", shared_data->image_count.load());
      shared_data->action &= ~RELOAD;
      // Not Reload() here: this runs on zmc's capture thread while the
      // decoder and analysis threads read the settings Load() rewrites. Ask
      // for the reload SIGHUP does instead; zmc runs it after Close() has
      // stopped those threads. refs #5239
      zm_reload = true;
    }
    if (shared_data->action & SUSPEND) {
      if (shared_data->analysing > ANALYSING_NONE) {
        Info("Received suspend indication at count %d", shared_data->image_count.load());
        shared_data->analysing = ANALYSING_NONE;
      } else {
        Info("Received suspend indication at count %d, but wasn't active", shared_data->image_count.load());
      }
      if (config.max_suspend_time) {
        SystemTimePoint now = std::chrono::system_clock::now();
        auto_resume_time = now + Seconds(config.max_suspend_time);
      }
      shared_data->action &= ~SUSPEND;
    } else if (shared_data->action & RESUME) {
      if (shared_data->capturing > CAPTURING_NONE && shared_data->analysing == ANALYSING_NONE) {
        Info("Received resume indication at count %d", shared_data->image_count.load());
        shared_data->analysing = analysing;
        // Analysis thread owns ref_image; ask it to drop the pre-suspend
        // reference rather than freeing the buffer under it here (refs #4983).
        ref_image_reset_ = true;
        shared_data->alarm_x = shared_data->alarm_y = -1;
      }
      auto_resume_time = {};
      shared_data->action &= ~RESUME;
    }
  } // end if shared_data->action

  if (auto_resume_time.time_since_epoch() != Seconds(0)) {
    SystemTimePoint now = std::chrono::system_clock::now();
    if (now >= auto_resume_time) {
      Info("Auto resuming at count %d", shared_data->image_count.load());
      auto_resume_time = {};
      shared_data->analysing = analysing;
      // See RESUME above: defer the reference-image reset to the analysis thread.
      ref_image_reset_ = true;
    }
  }
}

void Monitor::UpdateFPS() {
  TimePoint now = std::chrono::steady_clock::now();
  FPSeconds elapsed = now - last_fps_time;

  // If we are too fast, we get div by zero. This seems to happen in the case of audio packets.
  // Also only do the update at most 1/sec
  if (elapsed > Seconds(1)) {
    // # of images per interval / the amount of time it took
    double new_capture_fps = (shared_data->image_count - last_capture_image_count) / elapsed.count();
    uint32 new_camera_bytes = camera->Bytes();
    uint32 new_capture_bandwidth =
      static_cast<uint32>((new_camera_bytes - last_camera_bytes) / elapsed.count());
    double new_analysis_fps = (motion_frame_count - last_motion_frame_count) / elapsed.count();

    Debug(4, "FPS: capture count %d - last capture count %d = %d now:%lf, last %lf, elapsed %lf = capture: %lf fps analysis: %lf fps",
        shared_data->image_count.load(),
        last_capture_image_count,
        shared_data->image_count.load() - last_capture_image_count,
        FPSeconds(now.time_since_epoch()).count(),
        FPSeconds(last_fps_time.time_since_epoch()).count(),
        elapsed.count(),
        new_capture_fps,
        new_analysis_fps);

    // Report once promptly after a (re)connect, then every fps_report_interval frames
    if ( fps_report_interval and
        ( !fps_reported or (shared_data->image_count - last_fps_report_count >= fps_report_interval) )
       ) {
      fps_reported = true;
      last_fps_report_count = shared_data->image_count;
      Info("%s: %d - Capturing at %.2lf fps, capturing bandwidth %ubytes/sec Analysing at %.2lf fps",
          name.c_str(), shared_data->image_count.load(), new_capture_fps, new_capture_bandwidth, new_analysis_fps);

#if MOSQUITTOPP_FOUND
      if (mqtt) mqtt->send(stringtf("Capturing at %.2lf fps, capturing bandwidth %ubytes/sec Analysing at %.2lf fps",
            new_capture_fps, new_capture_bandwidth, new_analysis_fps));
#endif

    }  // end if fps_report_interval
    shared_data->capture_fps = new_capture_fps;
    last_capture_image_count = shared_data->image_count;
    shared_data->analysis_fps = new_analysis_fps;
    last_motion_frame_count = motion_frame_count;
    last_camera_bytes = new_camera_bytes;
    last_fps_time = now;

    FPSeconds db_elapsed = now - last_status_time;
    if (db_elapsed > kStatusUpdateInterval) {
      std::string sql = stringtf(
		      "INSERT INTO Monitor_Status (MonitorId, Status,CaptureFPS,CaptureBandwidth, AnalysisFPS, UpdatedOn) VALUES (%u, 'Connected',%.2lf, %u, %.2lf, NOW()) ON DUPLICATE KEY "
          "UPDATE Status='Connected', CaptureFPS = %.2lf, CaptureBandwidth=%u, AnalysisFPS = %.2lf, UpdatedOn=NOW()",
	  id, new_capture_fps, new_capture_bandwidth, new_analysis_fps,
          new_capture_fps, new_capture_bandwidth, new_analysis_fps);
      dbQueue.push(std::move(sql));
      last_status_time = now;
    }
  } // now != last_fps_time
}  // void Monitor::UpdateFPS()

// Time spent connecting and priming is not capture time: count from here
void Monitor::ResetFPSBaseline() {
  last_fps_time = std::chrono::steady_clock::now();
  last_capture_image_count = shared_data->image_count;
  last_motion_frame_count = motion_frame_count;
  last_camera_bytes = camera->Bytes();
  last_status_time = last_fps_time - Seconds(id % kStatusUpdateInterval.count());
}

//Thread where ONVIF polling, and other similar status polling can happen.
//Since these can be blocking, run here to avoid intefering with other processing.
//PollThread::Run() calls this every 10 seconds.
bool Monitor::Poll() {
  if (use_Amcrest_API) {
    if (Amcrest_Manager->isHealthy()) {
      Amcrest_Manager->WaitForMessage();
    } else {
      delete Amcrest_Manager;
      Amcrest_Manager = new AmcrestAPI(this);
    }
  }

  if (RTSP2Web_Manager) {
    Debug(1, "Trying to check RTSP2Web in Poller");
    if (RTSP2Web_Manager->check_RTSP2Web() == 0) {
      Debug(1, "Trying to add stream to RTSP2Web");
      RTSP2Web_Manager->add_to_RTSP2Web();
    }
  }

  if (Go2RTC_Manager) {
    if (Go2RTC_Manager->check_Go2RTC() == 0) {
      Go2RTC_Manager->add_to_Go2RTC();
    }
  }

  if (Janus_Manager) {
    if (Janus_Manager->check_janus() == 0) {
      Janus_Manager->add_to_janus();
    }
  }
  return true;
} //end Poll

// Would be nice if this JUST did analysis
// This idea is that we should be analysing as close to the capture frame as possible.
// This method should process as much as possible before returning
//
// If there is an event, the we should do our best to empty the queue.
// If there isn't then we keep pre-event + alarm frames. = pre_event_count
bool Monitor::Analyse() {
  // if have event, send frames until we find a video packet, at which point do analysis. Adaptive skip should only affect which frames we do analysis on.

  // get_analysis_packet will lock the packet and may wait if analysis_it is at the end
  ZMPacketLock packet_lock = packetqueue.get_packet(analysis_it);

  if (!packet_lock.packet_) {
    Debug(4, "No packet lock, returning false");
    return false;
  }
  std::shared_ptr<ZMPacket> packet = packet_lock.packet_;

  // The capture thread requested that we drop the pre-suspend reference image.
  // Do it here, on the thread that owns ref_image, so the buffer is never freed
  // out from under an in-flight Delta/Blend (refs #4983). The subsequent
  // !ref_image.Buffer() checks re-seed it from the next frame.
  if (ref_image_reset_.exchange(false)) {
    Debug(1, "Resetting reference image on resume");
    ResetReference();
  }

  // Is it possible for packet->score to be ! -1 ? Not if everything is working correctly
  if (packet->score != -1) {
    Error("Packet score was %d at index %d, should always be -1!", packet->score, packet->image_index);
  }

  // signal is set by capture
  bool signal = shared_data->signal;
  bool signal_change = (signal != last_signal);
  last_signal = signal;

  Debug(3, "Motion detection is enabled?(%d) signal(%d) signal_change(%d) trigger state(%s) image index %d",
        shared_data->analysing.load(), signal, signal_change, TriggerState_Strings[trigger_data->trigger_state].c_str(), packet->image_index);

  {
    // scope for event lock
    // Need to guard around event creation/deletion from Reload()
    std::lock_guard<std::mutex> lck(event_mutex);
    int score = 0;
#ifdef WITH_GSOAP
    // Whether the ONVIF alarm was sampled for this packet. The latch is only
    // released once the packet is committed (packet->score set), not here,
    // because Analyse() can return early at the decode gate and retry the same
    // packet (refs #5301).
    bool onvif_alarmed = false;
#endif
    // A link wake (see CheckOndemand) counted on this packet, cleared once the
    // packet's score has been applied.
    bool linked_wake = false;
    // Track this separately as alarm_frame_count messes with the logic
    int motion_score = -1;

    // if we have been told to be OFF, then we are off and don't do any processing.
    if (trigger_data->trigger_state != TriggerState::TRIGGER_OFF) {
      Debug(4, "Trigger not OFF state is (%d)", int(trigger_data->trigger_state));

      std::string cause;
      Event::StringSetMap noteSetMap;
      Event::StringSet onvif_tags;
      SystemTimePoint counting_boundary;

#ifdef WITH_GSOAP
      if (onvif and onvif->isAlarmed()) {
        score += 9;
        Debug(4, "Triggered on ONVIF");
        Event::StringSet noteSet;
        noteSet.insert("ONVIF");
        // What the camera detected goes in the tags when they are on, so the
        // note does not repeat it.
        if (onvif_event_tags) {
          onvif->setTags(onvif_tags);
        } else {
          onvif->setNotes(noteSet);
        }
        noteSetMap[MOTION_CAUSE] = noteSet;
        if (!cause.empty()) cause += ", ";
        cause += "ONVIF";
        // Remember that we sampled the alarm, but do not release the latch here.
        // For a video packet that is not yet decoded, Analyse() returns below at
        // the decode gate before this packet's score is committed, and the same
        // packet is retried. Releasing here would spend a momentary DetectedSound
        // pulse on a frame that is never recorded, so the decoded retry sees no
        // alarm and the event gets no alarm frame (refs #5301). Release only once
        // the packet is actually scored, below.
        onvif_alarmed = true;
      }  // end ONVIF_Trigger
#endif

      if (Amcrest_Manager and Amcrest_Manager->isAlarmed()) {
        score += 9;
        Debug(4, "Triggered on AMCREST");
        Event::StringSet noteSet;
        noteSet.insert("AMCREST");
        Amcrest_Manager->setNotes(noteSet);
        noteSetMap[MOTION_CAUSE] = noteSet;
        if (!cause.empty()) cause += ", ";
        cause += "AMCREST";
      }

      // Audio is scored from the capture thread's most recent reading rather
      // than per audio packet: the score belongs to a video frame, and audio
      // packets do not arrive in step with them.
      if (audio_detection and shared_data->audio_alarm) {
        score += audio_alarm_score;
        Debug(4, "Triggered on AUDIO level %d >= %d, score += %d",
              shared_data->audio_level.load(), audio_threshold, audio_alarm_score);
        Event::StringSet noteSet;
        // A constant, like the ONVIF and Amcrest notes above. Event::updateNotes
        // only ever inserts into the set and rewrites the Notes column on each
        // new string, so a live measurement here added a fresh entry - and a
        // database write - on nearly every alarmed frame, and the event ended up
        // carrying "level 10, level 11, level 12, ..." for every value it passed
        // through. The reading belongs in the log line above, which has it.
        noteSet.insert(AUDIO_CAUSE);
        noteSetMap[AUDIO_CAUSE] = noteSet;
        if (!cause.empty()) cause += ", ";
        cause += AUDIO_CAUSE;
      }

      // Specifically told to be on.  Setting the score here is not enough to trigger the alarm. Must jump directly to ALARM
      if (trigger_data->trigger_state == TriggerState::TRIGGER_ON) {
        score += trigger_data->trigger_score;
        Debug(1, "Triggered on score += %d => %d", trigger_data->trigger_score, score);
        if (!cause.empty()) cause += ", ";
        cause += trigger_data->trigger_cause;
        Event::StringSet noteSet;
        noteSet.insert(trigger_data->trigger_text);
        noteSetMap[trigger_data->trigger_cause] = noteSet;
      }  // end if trigger_on

      // FIXME this packet might not be the one that caused the signal change.  Need to store that in the packet.
      if (signal_change) {
        Debug(2, "Signal change, new signal is %d", signal);
        if (!signal) {
          if (event) {
            event->addNote(SIGNAL_CAUSE, "Lost");
            Info("%s: %03d - Closing event %" PRIu64 ", signal loss", name.c_str(), analysis_image_count, event->Id());
            closeEvent();
          }
        } else {
          if (shared_data->recording == RECORDING_ALWAYS) {
            if (!event) {
              if (!cause.empty()) cause += ", ";
              cause += SIGNAL_CAUSE + std::string(": Reacquired");
            } else {
              event->addNote(SIGNAL_CAUSE, "Reacquired");
            }
          }
          if (ReacquireNeedsRefReset(shared_data->analysing)) {
            ResetReference();
            if  (analysis_image == ANALYSISIMAGE_YCHANNEL) {
              Image *y_image = packet->get_y_image();
              if (y_image) {
                Debug(1, "assigning refimage from y-channel");
                ref_image.Assign(*y_image);
              }
            } else if (packet->image) {
              Debug(1, "assigning refimage from packet->image");
              ref_image.Assign(*(packet->image));
            }  // end if y-image or full image
          }  // end if doing analysing
        }
        SetState(IDLE);
        ClearAlarmTracking();
        EndAlarmActions();
      }  // end if signal change

      if (signal) {
        // Check to see if linked monitors are triggering.
# if 0
        if (n_linked_monitors > 0) {
          Debug(1, "Checking linked monitors");
          // FIXME improve logic here
          bool first_link = true;
          Event::StringSet noteSet;
          for (int i = 0; i < n_linked_monitors; i++) {
            // TODO: Shouldn't we try to connect?
            if (linked_monitors[i]->isConnected()) {
              Debug(1, "Linked monitor %d %s is connected",
                    linked_monitors[i]->Id(), linked_monitors[i]->Name());
              if (linked_monitors[i]->hasAlarmed()) {
                Debug(1, "Linked monitor %d %s is alarmed score will be %d",
                      linked_monitors[i]->Id(), linked_monitors[i]->Name(), linked_monitors[i]->lastFrameScore());
                if (!event) {
                  if (first_link) {
                    if (cause.length())
                      cause += ", ";
                    cause += LINKED_CAUSE;
                    first_link = false;
                  }
                }
                noteSet.insert(linked_monitors[i]->Name());
                score += linked_monitors[i]->lastFrameScore(); // 50;
              } else {
                Debug(1, "Linked monitor %d %s is not alarmed",
                      linked_monitors[i]->Id(), linked_monitors[i]->Name());
              }
            } else {
              Debug(1, "Linked monitor %d %d is not connected. Connecting.", i, linked_monitors[i]->Id());
              linked_monitors[i]->connect();
            }
          } // end foreach linked_monitor
          if (noteSet.size() > 0)
            noteSetMap[LINKED_CAUSE] = noteSet;
        } // end if linked_monitors
#else
        if (linked_monitors) {
          //bool eval = linked_monitors->evaluate();
          MonitorLinkExpression::Result result = linked_monitors->result();
          Debug(1, "Linked_monitor score %d", result.score);

          int link_score = result.score;
          // Woken from an on-demand pause by a link whose alarm may have ended
          // while the camera reopened: count it as alarmed until acted on.
          linked_wake = LinkedWakePending();
          if (linked_wake and link_score <= 0) {
            Debug(1, "Counting the linked alarm that woke this monitor");
            link_score = 1;
          }
          if (link_score > 0) {
            if (cause.length())
              cause += ", ";
            cause += LINKED_CAUSE;
            //Event::StringSet noteSet;
            //noteSet.insert(linked_monitors[i]->Name());
            score += link_score;
          }
        } else {
          Debug(4, "Not linked_monitors");
        }
#endif
        if (packet->codec_type == AVMEDIA_TYPE_VIDEO) {
          /* try to stay behind the decoder. */
          if (decoding != DECODING_NONE) {
            if (!packet->decoded) {
              // We no longer wait because we need to be checking the triggers and other inputs.
              // Also the logic is too hairy.  capture process can delete the packet that we have here.
              Debug(2, "Not decoded, waiting for decode");
              return false;
            }
          }  // end if decoding enabled

          // With Analysis Source = Secondary, motion detection runs on the
          // secondary stream while it delivers frames. The lease keeps it open.
          const FeedState feed_state = GetFeedState();
          if (feed_state != FeedState::None)
            analysis_feed->Lease(std::chrono::steady_clock::now());
          const bool use_feed = feed_state == FeedState::Healthy;
          if (use_feed != feed_analysis.active) {
            // Another stream, frame size and set of zones: start the reference
            // image again from the next frame.
            Debug(1, "Motion detection now on the %s stream", use_feed ? "secondary" : "main");
#ifdef ZM_VULKAN
            if (use_feed && vk_selected) LogVulkanSkip("analysis uses the secondary stream");
#endif
            feed_analysis.active = use_feed;
            feed_analysis.match_note_at = std::chrono::steady_clock::now() + Seconds(10);
            feed_analysis.match_noted = false;
            ResetReference();
          }

          // Ready means that we have captured the warmup # of frames
          if ((shared_data->analysing > ANALYSING_NONE) && Ready()) {
            Debug(3, "signal and capturing and doing motion detection %d", shared_data->analysing.load());

            if (analysis_fps_limit and !use_feed) {
              double capture_fps = get_capture_fps();
              int new_skip = AnalysisFrameSkip(capture_fps, analysis_fps_limit);
              if (new_skip != motion_frame_skip) {
                motion_frame_skip = new_skip;
                packetqueue.setPreEventVideoPackets(PreEventWalkBack());
              }
              Debug(1, "Recalculating motion_frame_skip (%d) = capture_fps(%f) / analysis_fps(%f)",
                    motion_frame_skip, capture_fps, analysis_fps_limit);
            }

            Event::StringSet zoneSet;

            if (use_feed) {
              motion_score = AnalyseFeedFrame(packet, zoneSet);
              if (motion_score > 0) {
                if (!cause.empty()) cause += ", ";
                cause += MOTION_CAUSE;
                cause += ':';
                cause += packet->alarm_cause;
                noteSetMap[MOTION_CAUSE] = zoneSet;
                score += motion_score;
              }
            } else if (packet->image) {
              // decoder may not have been able to provide an image
              if (!ref_image.Buffer()) {
                Debug(1, "Assigning instead of Detecting");

                if (analysis_image == ANALYSISIMAGE_YCHANNEL) {
                  // If not decoding, y_image can be null
                  Image *y_image = packet->get_y_image();
                  if (y_image) ref_image.Assign(*y_image);
                } else if (packet->image) {
                  ref_image.Assign(*(packet->image));
                } else {
                  Debug(1, "No image to ref yet");
                }
                WriteAlarmImage(*(packet->image));
              } else {
                const Image *frame = analysis_image == ANALYSISIMAGE_YCHANNEL ? packet->get_y_image() : packet->image;
                if (!(analysis_image_count % (motion_frame_skip+1))) {
                  motion_score = frame ? AnalyseFrame(*frame, zoneSet) : 0;

                  // Instead of showing a greyscale image, let's use the full colour
                  // Only allocate it when this frame actually has motion score,
                  // so that Event::AddFrame doesn't save analysis jpegs for
                  // every analysed frame (refs #4996). Only Event::AddFrame
                  // (SaveJPEGs analysis images) and WriteAlarmImage (analysis
                  // viewers) read it, so skip the full-frame copy otherwise.
                  if (motion_score and !packet->analysis_image and ((savejpegs & 2) or hasAnalysisViewers()))
                    packet->analysis_image = new Image(*(packet->image));

                  // lets construct alarm cause. It will contain cause + names of zones alarmed
                  packet->zone_stats.reserve(zones.size());
                  int zone_index = 0;
                  for (const Zone &zone : zones) {
                    const ZoneStats &stats = zone.GetStats();
                    packet->zone_stats.push_back(stats);
                    if (zone.Alarmed()) {
                      if (!packet->alarm_cause.empty()) packet->alarm_cause += ",";
                      packet->alarm_cause += zone.Label();
                      // analysis_image is only allocated when the frame scored
                      // (refs #4996). A preclusive zone alarms and is left marked
                      // Alarmed() while DetectMotion deliberately zeroes the score,
                      // so this loop is reachable with no analysis_image at all.
                      // Overlaying then dereferences null. Nothing consumes an
                      // analysis image for a zero-score frame anyway.
                      if (packet->analysis_image and zone.AlarmImage())
                        packet->analysis_image->Overlay(*(zone.AlarmImage()));
                    }
                    Debug(4, "Setting score for zone %d to %d", zone_index, zone.Score());
                    zone_scores[zone_index] = zone.Score();
                    zone_index ++;
                  }
                  Debug(3, "After motion detection, score:%d last_motion_score(%d), new motion score(%d)",
                        score, last_motion_score, motion_score);
                  motion_frame_count += 1;
                  last_motion_score = motion_score;

                  if (motion_score) {
                    if (!cause.empty()) cause += ", ";
                    cause += MOTION_CAUSE;
                    cause += ':';
                    cause += packet->alarm_cause;
                    noteSetMap[MOTION_CAUSE] = zoneSet;
                    score += motion_score;
                  } // end if motion_score
                } else {
                  Debug(1, "Skipped motion detection last motion score was %d", last_motion_score);
                  if (frame) BlendReference(*frame);
                }

                if (hasAnalysisViewers()) {
                  // These extra copies are expensive, so only do it if we have viewers.
                  WriteAlarmImage(*(packet->analysis_image ? packet->analysis_image : packet->image));
                }
              } // end if had ref_image_buffer or not
            } else {
              Debug(1, "no image so skipping motion detection");
            }  // end if has image
          } else {
            Debug(1, "Not analysing %d", shared_data->analysing.load());
          } // end if active and doing motion detection

        } // end if videostream

        if (score > 255) score = 255;
        // Set this before any state changes so that it's value is picked up immediately by linked monitors
        shared_data->last_frame_score = score;
        if (linked_wake and packet->codec_type == AVMEDIA_TYPE_VIDEO) linked_wake_until_ = 0;

        if (packet->codec_type != AVMEDIA_TYPE_VIDEO) {
          // Alarm frame counts and state changes are in video frames
          Debug(3, "Audio packet, not changing state");
        } else if (score) {
          if ((state == IDLE) || (state == PREALARM)) {
            if (PreAlarmCount() >= alarm_frame_count-1) {
              Info("%s: %03d - Gone into alarm state PreAlarmCount: %u > AlarmFrameCount:%u Cause:%s",
                   name.c_str(), packet->image_index, PreAlarmCount(), alarm_frame_count, cause.c_str());
              SetState(ALARM);
              // Only the genuine entry into alarm fires actions. The
              // ALERT->ALARM path below is a re-trigger within one alarm and
              // would sound a speaker repeatedly through a single incident.
              alarm_actions_fired = true;
              RunActions(EventAction::ALARM);
            } else if (state != PREALARM) {
              Info("%s: %03d - Gone into prealarm state", name.c_str(), analysis_image_count);
              SetState(PREALARM);
              // incremement pre alarm image count
              AddPreAlarmFrame();
            } else { // PREALARM
              // incremement pre alarm image count
              AddPreAlarmFrame();
            }
          } else if (state == ALERT) {
            alert_to_alarm_frame_count--;
            Debug(1, "%s: %03d - Alarmed frame while in alert state. Consecutive alarmed frames left to return to alarm state: %03d",
                  name.c_str(), analysis_image_count, alert_to_alarm_frame_count);
            if (alert_to_alarm_frame_count == 0) {
              Info("%s: %03d - ExtAlm - Gone back into alarm state", name.c_str(), analysis_image_count);
              SetState(ALARM);
            }
          } else {
            Debug(1, "Staying in %s", State_Strings[state].c_str());
          }
          if (state == ALARM) {
            last_alarm_count = analysis_image_count;
          } // This is needed so post_event_count counts after last alarmed frames while in ALARM not single alarmed frames while ALERT
        } else {
          Debug(1, "!score state=%s, packet->score %d", State_Strings[state].c_str(), packet->score);
          // We only go out of alarm if we actually did motion detection or aren't doing any.
          if ((motion_score >= 0) or (shared_data->analysing != ANALYSING_ALWAYS)) {
            alert_to_alarm_frame_count = alarm_frame_count; // load same value configured for alarm_frame_count

            if (state == ALARM) {
              Info("%s: %03d - Gone into alert state", name.c_str(), analysis_image_count);
              SetState(ALERT);
            } else if (state == ALERT) {
              if ((analysis_image_count - last_alarm_count) > post_event_count) {
                SetState(IDLE);
                Info("%s: %03d - Left alert state", name.c_str(), analysis_image_count);
                EndAlarmActions();
              }
            } else if (state == PREALARM) {
              // Back to IDLE
              SetState(IDLE);
            }
            Debug(1,
                  "State %d %s because analysis_image_count(%d)-last_alarm_count(%d) = %d > post_event_count(%d) and timestamp.tv_sec(%" PRIi64 ") - recording.tv_src(%" PRIi64 ") >= min_section_length(%" PRIi64 ")",
                  state,
                  State_Strings[state].c_str(),
                  analysis_image_count,
                  last_alarm_count,
                  analysis_image_count - last_alarm_count,
                  post_event_count,
                  static_cast<int64>(std::chrono::duration_cast<Seconds>(packet->timestamp.time_since_epoch()).count()),
                  static_cast<int64>(std::chrono::duration_cast<Seconds>(GetVideoWriterStartTime().time_since_epoch()).count()),
                  static_cast<int64>(Seconds(min_section_length).count()));

            if (PreAlarmCount())
              EmptyPreAlarmFrames();
          } // end if packet->score meaning did motion detection
        } // end if score or not

        if (state == ALARM and !cause.empty()) alarm_cause_ = cause;

        if (event) {
          Debug(1, "Event %" PRIu64 ", alarm frames %d <? alarm_frame_count %d duration:%.2f close mode %d",
                event->Id(), event->AlarmFrames(), alarm_frame_count,
                std::chrono::duration_cast<FPSeconds>(event->Duration()).count(),
                event_close_mode
               );
          if (event->Duration() >= min_section_length) {
            // If doing record, check to see if we need to close the event or not.

            if (section_length_warn and (event->Duration() >= section_length) and (event->Frames() < Seconds(min_section_length).count())) {
              /* This is a detection for the case where huge keyframe
               * intervals cause a huge time gap between the first
               * frame and second frame */
              Warning("%s: event %" PRIu64 ", has exceeded desired section length. %" PRIi64 " - %" PRIi64 " = %" PRIi64 " >= %" PRIi64,
                      name.c_str(), event->Id(),
                      static_cast<int64>(std::chrono::duration_cast<Seconds>(packet->timestamp.time_since_epoch()).count()),
                      static_cast<int64>(std::chrono::duration_cast<Seconds>(event->StartTime().time_since_epoch()).count()),
                      static_cast<int64>(std::chrono::duration_cast<Seconds>(event->Duration()).count()),
                      static_cast<int64>(Seconds(section_length).count()));
            }

            if (shared_data->recording == RECORDING_ALWAYS) {
              if (event_close_mode == CLOSE_ALARM) {
                Debug(1, "CLOSE_MODE Alarm");
                if (state == ALARM) {
                  // If we should end the previous continuous event and start a new non-continuous event
                  if (event->AlarmFrames() < alarm_frame_count) {
                    Info("%s: %03d - Closing event %" PRIu64 ", continuous end, alarm begins. Event alarm frames %d < alarm_frame_count %d",
                         name.c_str(), packet->image_index, event->Id(), event->AlarmFrames(), alarm_frame_count);
                    closeEvent();
                    // If we should end the event and start a new event because the current event is longer than the request section length
                  } else if (event->Duration() > section_length) {
                    Info("%s: %03d - Closing event %" PRIu64 ", section end forced still alarmed %" PRIi64 " - %" PRIi64 " = %" PRIi64 " >= %" PRIi64,
                         name.c_str(),
                         packet->image_index,
                         event->Id(),
                         static_cast<int64>(std::chrono::duration_cast<Seconds>(packet->timestamp.time_since_epoch()).count()),
                         static_cast<int64>(std::chrono::duration_cast<Seconds>(event->StartTime().time_since_epoch()).count()),
                         static_cast<int64>(std::chrono::duration_cast<Seconds>(packet->timestamp - event->StartTime()).count()),
                         static_cast<int64>(Seconds(section_length).count()));
                    counting_boundary = packet->timestamp;
                    event->DrainUntil(packet->timestamp);
                    closeEvent();
                  } else {
                    Debug(1, "Not Closing event %" PRIu64 ". Event alarm frames %d < alarm_frame_count %d",
                          event->Id(), event->AlarmFrames(), alarm_frame_count);
                  }
                } else if (state == IDLE) {
                  if (event->AlarmFrames() >= alarm_frame_count and (analysis_image_count - last_alarm_count > post_event_count)) {
                    Info("%s: %03d - Closing event %" PRIu64 ", alarm end", name.c_str(), analysis_image_count, event->Id());
                    closeEvent();
                  } else if (event->Duration() > section_length) {
                    Info("%s: %03d - Closing event %" PRIu64 ", section end forced %" PRIi64 " - %" PRIi64 " = %" PRIi64 " >= %" PRIi64,
                         name.c_str(),
                         packet->image_index,
                         event->Id(),
                         static_cast<int64>(std::chrono::duration_cast<Seconds>(packet->timestamp.time_since_epoch()).count()),
                         static_cast<int64>(std::chrono::duration_cast<Seconds>(event->StartTime().time_since_epoch()).count()),
                         static_cast<int64>(std::chrono::duration_cast<Seconds>(packet->timestamp - event->StartTime()).count()),
                         static_cast<int64>(Seconds(section_length).count()));
                    closeEvent();
                  }
                } else {
                  Debug(1, "Not closing event because state==%s and event AlarmFrames %d >= %d",
                        State_Strings[state].c_str(), event->AlarmFrames(), alarm_frame_count);
                }
              } else if (event_close_mode == CLOSE_TIME) {
                Debug(1, "CLOSE_MODE Time");
                if (TimeSectionEnded(packet->timestamp)) {
                  Info("%s: %03d - Closing event %" PRIu64 ", section end forced %" PRIi64 " %% %" PRIi64 " = 0",
                       name.c_str(),
                       packet->image_index,
                       event->Id(),
                       static_cast<int64>(std::chrono::duration_cast<Seconds>(packet->timestamp.time_since_epoch()).count()),
                       static_cast<int64>(Seconds(section_length).count())
                       );
                  if (state == ALARM) {
                    counting_boundary = packet->timestamp;
                    event->DrainUntil(packet->timestamp);
                  }
                  closeEvent();
                }
              } else if (event_close_mode == CLOSE_IDLE) {
                Debug(1, "CLOSE_MODE Idle");
                if (state == IDLE) {
                  if (event->Duration() >= section_length) {
                    Info("%s: %03d - Closing event %" PRIu64 ", section end forced %" PRIi64 " - %" PRIi64 " = %" PRIi64 " >= %" PRIi64,
                         name.c_str(),
                         packet->image_index,
                         event->Id(),
                         static_cast<int64>(std::chrono::duration_cast<Seconds>(packet->timestamp.time_since_epoch()).count()),
                         static_cast<int64>(std::chrono::duration_cast<Seconds>(event->StartTime().time_since_epoch()).count()),
                         static_cast<int64>(std::chrono::duration_cast<Seconds>(packet->timestamp - event->StartTime()).count()),
                         static_cast<int64>(Seconds(section_length).count()));
                    closeEvent();
                  }
                }  // end if IDLE
              } else if (event_close_mode == CLOSE_DURATION) {
                Debug(1, "CLOSE_MODE Duration");
                if (event->Duration() >= section_length) {
                  Info("%s: %03d - Closing event %" PRIu64 ", duration reached %" PRIi64 " >= %" PRIi64,
                       name.c_str(),
                       packet->image_index,
                       event->Id(),
                       static_cast<int64>(std::chrono::duration_cast<Seconds>(event->Duration()).count()),
                       static_cast<int64>(Seconds(section_length).count()));
                  if (state == ALARM) {
                    counting_boundary = packet->timestamp;
                    event->DrainUntil(packet->timestamp);
                  }
                  closeEvent();
                }
              } else {
                Warning("CLOSE_MODE Unknown %d", event_close_mode);
              }  // end if event_close_mode
            } else if (shared_data->recording == RECORDING_ONMOTION) {
              if (event->Duration() > section_length or (IDLE==state and (analysis_image_count - last_alarm_count > post_event_count))) {
                Info("%s: %03d - Closing event %" PRIu64 " %" PRIi64 " - %" PRIi64 " = %" PRIi64 " >= %" PRIi64,
                     name.c_str(),
                     packet->image_index,
                     event->Id(),
                     static_cast<int64>(std::chrono::duration_cast<Seconds>(packet->timestamp.time_since_epoch()).count()),
                     static_cast<int64>(std::chrono::duration_cast<Seconds>(event->StartTime().time_since_epoch()).count()),
                     static_cast<int64>(std::chrono::duration_cast<Seconds>(packet->timestamp - event->StartTime()).count()),
                     static_cast<int64>(Seconds(section_length).count()));
                if (state == ALARM && event->Duration() > section_length) {
                  counting_boundary = packet->timestamp;
                  event->DrainUntil(packet->timestamp);
                }
                closeEvent();
              } else {
                Debug(1, "Not Closing event %" PRIu64 ", continuous end, alarm begins. Event alarm frames %d < alarm_frame_count %d",
                      event->Id(), event->AlarmFrames(), alarm_frame_count);
              }
            } else {
              Warning("Recording mode unknown %d", shared_data->recording.load());
            }
          }  // end if event->Duration > min_section_length
        }  // end if event

        if (!event) {
          if (
            (shared_data->recording == RECORDING_ALWAYS)
            or
            ((shared_data->recording == RECORDING_ONMOTION) and (state == ALARM))
          ) {
            Info("%s: %03d - Opening event timestamp %" PRIi64 " %% %" PRIi64,
                 name.c_str(),
                 packet->image_index,
                 static_cast<int64>(std::chrono::duration_cast<Seconds>(packet->timestamp.time_since_epoch()).count()),
                 static_cast<int64>(std::chrono::duration_cast<Seconds>(packet->timestamp.time_since_epoch() % section_length).count())
                );
            const std::string open_cause = EventCauseForOpen(cause, alarm_cause_, state);
            if ((event = openEvent(&packet_lock, open_cause, noteSetMap, counting_boundary)) != nullptr) {
              Info("Opened new event %" PRIu64 " %s", event->Id(), open_cause.c_str());
            }
          }
        } else if (noteSetMap.size() > 0) {
          event->updateNotes(noteSetMap);
        } // end if ! event
        if (event) {
          for (const std::string &tag : onvif_tags) event->AddTag(tag, packet->timestamp);
        }
      } // end if signal

      packet->score = score;
#ifdef WITH_GSOAP
      // Release the latch only once a video packet is committed with its score,
      // because alarm_frames counts video frames. Releasing at the isAlarmed()
      // check above would spend a momentary pulse on a packet that Analyse()
      // discards and retries at the decode gate, or on an audio packet that is
      // never counted as an alarm frame, leaving the event with none (refs #5301).
      if (onvif and onvif_alarmed and packet->codec_type == AVMEDIA_TYPE_VIDEO)
        onvif->observeAlarm();
#endif
    } else {
      Debug(3, "trigger == off");
      if (event) {
        Info("%s: %03d - Closing event %" PRIu64 ", trigger off", name.c_str(), analysis_image_count, event->Id());
        closeEvent();
      }
      SetState(IDLE);
      ClearAlarmTracking();
      EndAlarmActions();
    } // end if ( trigger_data->trigger_state != TRIGGER_OFF )

    if (packet->codec_type == AVMEDIA_TYPE_VIDEO) {
      if (packetqueue.should_try_clear(packet->keyframe)) {
        packetqueue.clearPackets(packet);
      }
      packetqueue.releaseDecoded();
      // Only do these if it's a video packet.
      shared_data->last_read_index = packet->image_index;
      analysis_image_count++;
    } else {
      Debug(3, "Not video, not clearing packets");
    }

    if (!event) {
      // In the case where people have pre-alarm frames, the web ui will generate the frame images
      // from the mp4. So no one will notice anyways.
      if (packet->image) {
        if ((videowriter == PASSTHROUGH) || shared_data->recording == RECORDING_NONE) {
          // Retain images on keyframes so that when an event opens, the pre-event
          // packets still in the queue have at least one image to source
          // snapshot.jpg / alarm.jpg from, and on scored packets since the event
          // starts back at them. Other non-keyframes get freed as before.
          if (!savejpegs && !packet->keyframe && packet->score <= 0) {
            Debug(1, "Deleting image data for %d", packet->image_index);
            // Don't need raw images anymore
            delete packet->image;
            packet->image = nullptr;
          }
        }
      }
      // From the secondary stream there can be an analysis image without a
      // decoded main image
      if (packet->analysis_image and !(savejpegs & 2)) {
        Debug(1, "Deleting analysis image data for %d", packet->image_index);
        delete packet->analysis_image;
        packet->analysis_image = nullptr;
      }
      // Free up the decoded frame as well, we won't be using it for anything at this time.
      //packet->out_frame = nullptr;
    }

    // The decoded frame has been written to shm and analysed (y_image points
    // into it). From here on everything reads packet->image, so the frame is
    // only still needed by an encoder that has no image to work from. Keeping
    // it holds a decoder pool buffer for every queued packet (refs #4860).
    if (packet->in_frame and (packet->image or videowriter == PASSTHROUGH
                              or shared_data->recording == RECORDING_NONE)) {
      packet->release_frames();
    }
  }  // end scope for event_lock
  packet->analyzed = true;
  packet->notify_all();  // Wake up event thread waiting for analyzed

  shared_data->last_read_time = std::chrono::system_clock::to_time_t(std::chrono::system_clock::now());
  packetqueue.increment_it(analysis_it, false);

  return true;
} // end Monitor::Analyse

void Monitor::Reload() {
  Debug(1, "Reloading monitor %s", name.c_str());

  // Access to the event needs to be protected.  Either thread could call Reload.  Either thread could close the event.
  // Need a mutex on it I guess.  FIXME
  // Need to guard around event creation/deletion This will prevent event creation until new settings are loaded
  {
    std::lock_guard<std::mutex> lck(event_mutex);
    if (event) {
      Info("%s: %03d - Closing event %" PRIu64 ", reloading", name.c_str(), shared_data->image_count.load(), event->Id());
      closeEvent();
    }
  }

  std::string sql = load_monitor_sql + stringtf(" WHERE Id=%d", id);
  zmDbRow *row = zmDbFetchOne(sql);
  if (!row) {
    Error("Can't run query: %s", mysql_error(&dbconn));
  } else if (MYSQL_ROW dbrow = row->mysql_row()) {
    Load(dbrow, true /*load zones */, purpose);
    RebuildResizedCamera();  // Load() keeps the camera there is

    delete row;
  }  // end if row

  // Actions are otherwise only read during setup, so an action added or edited
  // in the web UI would not fire until the monitor's daemon was restarted.
  // Zones are already re-read by Load() above; actions have the same lifetime.
  LoadActions();
  UpdateFeedSettings();
}  // end void Monitor::Reload()

void Monitor::ReloadZones() {
  Debug(3, "Reloading zones for monitor %s have %zu", name.c_str(), zones.size());
  std::vector<Zone::Spec> loaded_zone_specs = Zone::LoadSpecs(shared_from_this());
  zones = Zone::Build(shared_from_this(), loaded_zone_specs, Zone::MonitorDimensions(shared_from_this()));
  {
    // The analysis thread builds its zones at the secondary stream's size from these
    std::lock_guard<std::mutex> lock(zone_specs_mutex);
    zone_specs = std::move(loaded_zone_specs);
    ++zone_specs_version;
  }
  Debug(1, "Reloading zones for monitor %s have %zu", name.c_str(), zones.size());
  this->AddPrivacyBitmask();
  //DumpZoneImage();
} // end void Monitor::ReloadZones()

void Monitor::ReloadLinkedMonitors() {
  Debug(1, "Reloading linked monitors for monitor %s, '%s'",
        name.c_str(), linked_monitors_string.c_str());
  delete linked_monitors;
  linked_monitors = nullptr;

  n_linked_monitors = 0;
  if (!linked_monitors_string.empty()) {
#if 0
    StringVector link_strings = Split(linked_monitors_string, ',');
    int n_link_ids = link_strings.size();
    if (n_link_ids > 0) {
      Debug(1, "Linking to %d monitors", n_link_ids);
      linked_monitors = new MonitorLink *[n_link_ids];

      int count = 0;
      for (std::string link : link_strings) {
        auto colon_position = link.find(':');
        unsigned int monitor_id = 0;
        unsigned int zone_id = 0;
        std::string monitor_name;
        std::string zone_name;

        if (colon_position != std::string::npos) {
          // Has a zone specification
          monitor_id = std::stoul(link.substr(0, colon_position));
          zone_id = std::stoul(link.substr(colon_position+1, std::string::npos));
        } else {
          monitor_id = std::stoul(link);
        }
        Debug(1, "Checking linked monitor %d zone %d", monitor_id, zone_id);

        std::shared_ptr<Monitor> linked_monitor = Load(monitor_id, false, QUERY);
        linked_monitors[count++] = new MonitorLink(linked_monitor, zone_id);
      }  // end foreach link_id
      n_linked_monitors = count;
    }  // end if has link_ids
  } else {
    // Logical expression
    booleval::evaluator evaluator { booleval::make_field( "field", &Monitor::MonitorLink::hasAlarmed ) };
  }
#endif
  linked_monitors = new MonitorLinkExpression(linked_monitors_string);
  if (!linked_monitors->parse()) {
    Warning("Failed parsing linked_monitors");
    delete linked_monitors;
    linked_monitors = nullptr;
  }
}  // end if p_linked_monitors
}  // end void Monitor::ReloadLinkedMonitors()

Monitor::OndemandStep Monitor::DecideOndemand(bool viewed, bool has_image, bool primed, bool busy,
                                              const std::function<bool()> &link_alarmed) {
  if (viewed or !has_image) return primed ? OndemandStep::CAPTURE : OndemandStep::PLAY;
  // Nobody is watching. Finish an alarm and its post-event frames first, as
  // the event they belong to is still being recorded.
  if (primed) return busy ? OndemandStep::CAPTURE : OndemandStep::PAUSE;
  return link_alarmed() ? OndemandStep::PLAY : OndemandStep::SLEEP;
}

Monitor::OndemandStep Monitor::CheckOndemand() {
  const SystemTimePoint now = std::chrono::system_clock::now();
  const int64 last_viewed = getLastViewed();
  const int64 since_last_view =
    static_cast<int64>(std::chrono::duration_cast<Seconds>(now.time_since_epoch()).count()) - last_viewed;
  Debug(1, "Last view %" PRId64 " = %" PRId64 " seconds since last view", last_viewed, since_last_view);

  const bool viewed = last_viewed and (since_last_view <= 10);
  const bool busy = (GetState() != IDLE) or LinkedWakePending();
  return DecideOndemand(viewed, GetLastWriteIndex() != -1, camera->isPrimed(), busy, [this]() {
    // Paused, so the analysis thread that evaluates the links is stopped and
    // reading them here does not race it.
    if (!linked_monitors or linked_monitors->result().score <= 0) return false;
    Info("%s: woken by a linked monitor's alarm", name.c_str());
    linked_wake_until_ = std::chrono::duration_cast<std::chrono::nanoseconds>(
                           (std::chrono::steady_clock::now() + kLinkedWakeTimeout).time_since_epoch()).count();
    return true;
  });
}

bool Monitor::LinkedWakePending() const {
  const int64_t until = linked_wake_until_;
  return until and (std::chrono::duration_cast<std::chrono::nanoseconds>(
                      std::chrono::steady_clock::now().time_since_epoch()).count() < until);
}

std::string Monitor::RtspUrlFromRemote(
    const std::string &host, const std::string &port,
    const std::string &path, const std::string &user, const std::string &pass) {
  std::string url = "rtsp://";
  if (!user.empty()) {
    // Credentials are percent-encoded: a password containing @ or : would
    // otherwise split the authority in the wrong place.
    url += UriEncode(user);
    if (!pass.empty()) url += ":" + UriEncode(pass);
    url += "@";
  }
  url += UrlHost(host);
  // The stored port is kept even when it is the default, so the operator can
  // paste the result without having to know what the default is.
  if (!port.empty()) url += ":" + port;
  if (path.empty()) {
    url += "/";
  } else {
    if (path[0] != '/') url += "/";
    url += path;
  }
  return url;
}

const char *Monitor::ActionCommandName(const std::string &action_type) {
  // Deliberately a whitelist keyed off the DB enum rather than passing the
  // stored string through: nothing out of the database reaches the control
  // daemon without being recognised here first.
  if (action_type == "LightOn") return "lightOn";
  if (action_type == "LightOff") return "lightOff";
  if (action_type == "IndicatorLightOn") return "indicatorLightOn";
  if (action_type == "IndicatorLightOff") return "indicatorLightOff";
  if (action_type == "AudioPlay") return "audioPlay";
  if (action_type == "AudioStop") return "audioStop";
  return nullptr;
}

const char *Monitor::ActionTriggerName(EventAction::TriggerOn trigger) {
  switch (trigger) {
    case EventAction::EVENT_START: return "EventStart";
    case EventAction::EVENT_END:   return "EventEnd";
    case EventAction::ALARM:       return "Alarm";
    case EventAction::ALARM_END:   return "AlarmEnd";
    case EventAction::MANUAL:      return "Manual";
  }
  return "";
}

// zmcontrol.pl reads one line of JSON from its socket and calls the named
// method on the Control object, so this is the whole wire format.
std::string Monitor::ActionMessage(const EventAction &action) {
  const char *command = ActionCommandName(action.action_type);
  if (!command) return "";

  std::string message = std::string("{\"command\":\"") + command + "\"";
  // Only audioPlay takes a file; -1 means the action does not carry one.
  if (action.audio_file >= 0 && action.action_type == "AudioPlay")
    message += ",\"file\":" + std::to_string(action.audio_file);
  message += "}";
  return message;
}

void Monitor::LoadActions() {
  actions.clear();

  std::string sql = stringtf(
      "SELECT `TriggerOn`, `ActionType`, `TargetMonitorId`, `AudioFile`"
      " FROM `MonitorActions` WHERE `MonitorId`=%u AND `Enabled`=1"
      " ORDER BY `Sequence`, `Id`", id);

  MYSQL_RES *result = zmDbFetch(sql);
  if (!result) {
    Error("Can't load actions for monitor %u: %s", id, mysql_error(&dbconn));
    return;
  }

  while (MYSQL_ROW dbrow = mysql_fetch_row(result)) {
    EventAction action;
    const std::string trigger = dbrow[0] ? dbrow[0] : "";
    if (trigger == "EventStart") action.trigger = EventAction::EVENT_START;
    else if (trigger == "EventEnd") action.trigger = EventAction::EVENT_END;
    else if (trigger == "Alarm") action.trigger = EventAction::ALARM;
    else if (trigger == "AlarmEnd") action.trigger = EventAction::ALARM_END;
    else if (trigger == "Manual") action.trigger = EventAction::MANUAL;
    else if (trigger == "Schedule") {
      // Run by cron, which calls zmcontrol.pl the same way the web ui does
      // for a manual action. Recognised here only so that having one does not
      // warn on every reload; it is never fired from this process.
      Debug(1, "Monitor %u: skipping scheduled action, cron owns it", id);
      continue;
    }
    else {
      Warning("Monitor %u: ignoring action with unknown trigger '%s'", id, trigger.c_str());
      continue;
    }

    action.action_type = dbrow[1] ? dbrow[1] : "";
    if (!ActionCommandName(action.action_type)) {
      Warning("Monitor %u: ignoring action with unknown type '%s'",
              id, action.action_type.c_str());
      continue;
    }

    action.target_monitor_id = dbrow[2] ? atoi(dbrow[2]) : 0;
    if (!action.target_monitor_id) {
      Warning("Monitor %u: ignoring %s action with no target monitor",
              id, action.action_type.c_str());
      continue;
    }
    action.audio_file = dbrow[3] ? atoi(dbrow[3]) : -1;

    actions.push_back(action);
  }
  mysql_free_result(result);
  Debug(1, "Monitor %u loaded %zu actions", id, actions.size());
}

// Actions are fire-and-forget: a speaker that is offline must never hold up
// event handling, so a failed connect is logged and skipped rather than
// retried. Manual actions are driven from the web ui and are never run here.
void Monitor::EndAlarmActions() {
  // Every path out of the alarm condition calls this, including the abnormal
  // ones. A light switched on by an alarm must not stay on because the camera
  // lost signal or the trigger was turned off.
  if (!alarm_actions_fired) return;
  alarm_actions_fired = false;
  RunActions(EventAction::ALARM_END);
}

void Monitor::RunActions(EventAction::TriggerOn trigger) {
  for (const EventAction &action : actions) {
    if (action.trigger != trigger) continue;

    const std::string message = ActionMessage(action);
    if (message.empty()) continue;

    std::string sock_path = stringtf("%s/zmcontrol-%u.sock",
        staticConfig.PATH_SOCKS.c_str(), action.target_monitor_id);

    int sd = ::socket(AF_UNIX, SOCK_STREAM, 0);
    if (sd < 0) {
      Error("Can't create socket for action %s: %s",
            action.action_type.c_str(), strerror(errno));
      continue;
    }

    struct sockaddr_un addr = {};
    addr.sun_family = AF_UNIX;
    if (sock_path.length() >= sizeof(addr.sun_path)) {
      Error("Control socket path too long: %s", sock_path.c_str());
      ::close(sd);
      continue;
    }
    strncpy(addr.sun_path, sock_path.c_str(), sizeof(addr.sun_path)-1);

    if (::connect(sd, (struct sockaddr *)&addr, sizeof(addr)) < 0) {
      // Usually means no zmcontrol daemon is running for the target.
      Warning("Monitor %u: %s action on monitor %u skipped, can't connect to %s: %s",
              id, action.action_type.c_str(), action.target_monitor_id,
              sock_path.c_str(), strerror(errno));
      ::close(sd);
      continue;
    }

    // zmcontrol.pl reads a line, so the newline is required.
    const std::string line = message + "\n";
    if (::write(sd, line.c_str(), line.length()) < 0) {
      Error("Monitor %u: failed writing %s action to monitor %u: %s",
            id, action.action_type.c_str(), action.target_monitor_id, strerror(errno));
    } else {
      Debug(1, "Monitor %u ran %s action on monitor %u: %s",
            id, ActionTriggerName(trigger), action.target_monitor_id, message.c_str());
    }
    ::close(sd);
  }  // end foreach action
}  // end void Monitor::RunActions(EventAction::TriggerOn)

std::vector<std::shared_ptr<Monitor>> Monitor::LoadMonitors(const std::string &where, Purpose purpose) {
  std::string sql = load_monitor_sql + " WHERE " + where;
  Debug(1, "Loading Monitors with %s", sql.c_str());

  MYSQL_RES *result = zmDbFetch(sql);
  if (!result) {
    Error("Can't load local monitors: %s", mysql_error(&dbconn));
    return {};
  }
  int n_monitors = mysql_num_rows(result);
  Debug(1, "Got %d monitors", n_monitors);

  std::vector<std::shared_ptr<Monitor>> monitors;
  monitors.reserve(n_monitors);

  while(MYSQL_ROW dbrow = mysql_fetch_row(result)) {
    monitors.emplace_back(std::make_shared<Monitor>());
    monitors.back()->Load(dbrow, true, purpose);
  }

  if (mysql_errno(&dbconn)) {
    Error("Can't fetch row: %s", mysql_error(&dbconn));
    mysql_free_result(result);
    return {};
  }
  mysql_free_result(result);

  return monitors;
}

#if ZM_HAS_V4L2
std::vector<std::shared_ptr<Monitor>> Monitor::LoadLocalMonitors
(const char *device, Purpose purpose) {

  std::string where = "`Capturing` != 'None' AND `Type` = 'Local'";

  if (device[0])
    where += " AND `Device`='" + zmDbEscapeString(device) + "'";
  if (staticConfig.SERVER_ID)
    where += stringtf(" AND `ServerId`=%d", staticConfig.SERVER_ID);
  return LoadMonitors(where, purpose);
}
#endif // ZM_HAS_V4L2

std::string Monitor::RemoteMonitorFilter(const char *protocol, const char *host, const char *port, const char *path,
                                         const std::function<std::string(const std::string &)> &escape) {
  std::string where;
  if (protocol and protocol[0])
    where += " AND `Protocol` = '" + escape(protocol) + "'";
  if (host and host[0])
    where += " AND `Host` = '" + escape(host) + "'";
  if (port and port[0])
    where += " AND `Port` = '" + escape(port) + "'";
  if (path and path[0])
    where += " AND `Path` = '" + escape(path) + "'";
  return where;
}

std::vector<std::shared_ptr<Monitor>> Monitor::LoadRemoteMonitors
(const char *protocol, const char *host, const char *port, const char *path, Purpose purpose) {
  std::string where = "`Capturing` != 'None' AND `Type` = 'Remote'";
  if (staticConfig.SERVER_ID)
    where += stringtf(" AND `ServerId`=%d", staticConfig.SERVER_ID);
  where += RemoteMonitorFilter(protocol, host, port, path, zmDbEscapeString);
  return LoadMonitors(where, purpose);
}

std::vector<std::shared_ptr<Monitor>> Monitor::LoadFileMonitors(const char *file, Purpose purpose) {
  std::string where = "`Capturing` != 'None' AND `Type` = 'File'";
  if (file[0])
    where += " AND `Path`='" + zmDbEscapeString(file) + "'";
  if (staticConfig.SERVER_ID)
    where += stringtf(" AND `ServerId`=%d", staticConfig.SERVER_ID);
  return LoadMonitors(where, purpose);
}

std::vector<std::shared_ptr<Monitor>> Monitor::LoadFfmpegMonitors(const char *file, Purpose purpose) {
  std::string where = "`Capturing` != 'None' AND `Type` = 'Ffmpeg'";
  if (file[0])
    where += " AND `Path` = '" + zmDbEscapeString(file) + "'";
  if (staticConfig.SERVER_ID)
    where += stringtf(" AND `ServerId`=%d", staticConfig.SERVER_ID);
  return LoadMonitors(where, purpose);
}

/* Returns 0 on success, even if no new images are available (transient error)
 * Returns -1 on failure.
 */
bool Monitor::AudioLevelWanted(SystemTimePoint now) const {
  // The editor's meter writes a deadline a few seconds out and keeps pushing
  // it forward while it is on screen, so closing the page stops the decoding
  // on its own. A clock step backwards costs at most that much extra work.
  return AudioDetector::LevelWanted(
      audio_detection,
      shared_data->audio_level_until,
      static_cast<uint32_t>(std::chrono::system_clock::to_time_t(now)));
}

// Keeps a camera's timestamps going forward across a jump back in its clock (an
// NTP sync or a clock reset), the way ffmpeg's demuxer does with its timestamp
// offset: when a stream's dts steps back by more than kDtsStepBack, the offset
// shared by all the camera's streams moves so that the stream carries on one
// frame after where it was, and every packet gets the offset from then on. The
// queue, the event's choice of first keyframe and the video store then see one
// continuous timeline, with nothing to split or patch (refs #4242). Smaller
// steps are reordering jitter, left to the video store's reorder queue; steps of
// 10 s or more never get here, FfmpegCamera drops them.
int64_t Monitor::KeepDtsContinuous(AVPacket *packet, AVRational time_base) {
  if (packet->dts == AV_NOPTS_VALUE) return dts_offset_;

  int64_t dts = av_rescale_q(packet->dts, time_base, AV_TIME_BASE_Q) + dts_offset_;
  auto last = last_dts_.find(packet->stream_index);
  if (last != last_dts_.end()) {
    int64_t step = dts - last->second;
    if (step < -kDtsStepBack) {
      // One frame on from the last packet: this packet's duration, else the
      // stream's last step.
      int64_t frame = (packet->duration > 0) ? av_rescale_q(packet->duration, time_base, AV_TIME_BASE_Q)
                                             : last_dts_step_[packet->stream_index];
      if (frame <= 0) frame = 1;
      int64_t shift = last->second + frame - dts;
      dts_offset_ += shift;
      dts += shift;
      Info("%s: stream %d timestamps jumped back %.3f seconds, continuing them from where they were",
           name.c_str(), packet->stream_index, -step / 1000000.0);
    } else if (step > 0) {
      last_dts_step_[packet->stream_index] = step;
    }
  }
  last_dts_[packet->stream_index] = dts;

  if (dts_offset_) {
    int64_t shift = av_rescale_q(dts_offset_, AV_TIME_BASE_Q, time_base);
    packet->dts += shift;
    if (packet->pts != AV_NOPTS_VALUE) packet->pts += shift;
  }
  return dts_offset_;
}

int Monitor::Capture() {
  if (shared_data->capturing == CAPTURING_NONE) {
    Debug(1, "Not capturing");
    return 0;
  }
  unsigned int index = shared_data->image_count % image_buffer_count;
  if (image_buffer.empty() or (index >= image_buffer.size())) {
    Error("Image Buffer is invalid. Check ImageBufferCount. size is %zu", image_buffer.size());
    return -1;
  }

  std::shared_ptr<ZMPacket> packet = std::make_shared<ZMPacket>();
  packet->image_index = shared_data->image_count;
  packet->timestamp = std::chrono::system_clock::now();
  shared_data->heartbeat_time = std::chrono::system_clock::to_time_t(packet->timestamp);
  int captureResult = decoded_size_changed ? -1 : camera->Capture(packet);
  Debug(4, "Back from capture result=%d image count %d timestamp %" PRId64, captureResult, shared_data->image_count.load(),
      static_cast<int64>(std::chrono::duration_cast<Microseconds>(packet->timestamp.time_since_epoch()).count())
      );

  if (captureResult < 0) {
    // Unable to capture image. zmc closes the monitor and reconnects, and
    // connect() clears the image ring.
    shared_data->signal = false;
    // With a decoder thread running, it is the ring's only writer: it picks
    // its slot from last_write_index, this thread from image_count, so both
    // could write the same slot or move last_write_index backwards. Viewers
    // keep its last frame until the reconnect. refs #5237
    if (decoding != DECODING_NONE) return -1;

    // Fake a signal loss image
    Rgb signalcolor;
    /* HTML colour code is actually BGR in memory, we want RGB */
    signalcolor = rgb_convert(signal_check_colour, ZM_SUBPIX_ORDER_BGR);
    Image *capture_image = new Image(width, height, camera->Colours(), camera->SubpixelOrder());
    capture_image->Fill(signalcolor);
    // Publish in dependency order: slot bytes, then per-slot timestamp,
    // then last_write_time (fresh from packet->timestamp, not the stale
    // tv_sec the slot held from its previous occupant), then
    // last_write_index as the commit step. Readers gate on
    // last_write_index, so every piece of per-slot state they consume
    // must be visible before this final assignment.
    WriteShmFrame(index, capture_image);
    shared_timestamps[index] = zm::chrono::duration_cast<timeval>(packet->timestamp.time_since_epoch());
    shared_data->last_write_time = std::chrono::system_clock::to_time_t(packet->timestamp);
    shared_data->last_write_index = index;
    delete capture_image;
    shared_data->image_count++;
    // Don't want to do analysis on it, but we won't due to signal
    return -1;
  } else if (captureResult > 0) {
    // Before anything else sees the packet: a jump back in the camera's clock is
    // taken out of the timestamps here, so the queue, the event and the video
    // store all see one continuous timeline (refs #4242).
    if (packet->stream) {
      int64_t offset = KeepDtsContinuous(packet->packet.get(), packet->stream->time_base);
      if (offset and (packet->packet->pts != AV_NOPTS_VALUE)) packet->pts += offset;
    }
    // Getting packets: assume signal unless the decoder measures it
    // (SignalCheckPoints). Writing true here as well made a lost-signal
    // picture flip back to "signal" between decoded frames.
    if (assume_signal_on_next_packet
        or !DecoderChecksSignal(EffectiveDecoding(decoding, GetFeedState()), signal_check_points, hasViewers())) {
      shared_data->signal = true;
      assume_signal_on_next_packet = false;
    }
    if (decoding == DECODING_NONE) {
      shared_data->last_write_index = index;
      shared_data->last_write_time = std::chrono::system_clock::to_time_t(packet->timestamp);
      packet->decoded = true;
      packet->notify_all();
    }
    Debug(2, "Have packet stream_index:%d ?= videostream_id: %d q.vpktcount %d event? %d image_count %d",
          packet->packet->stream_index, video_stream_id, packetqueue.packet_count(video_stream_id), ( event ? 1 : 0 ), shared_data->image_count.load());

    if (packet->codec_type == AVMEDIA_TYPE_VIDEO) {
      packet->packet->stream_index = video_stream_id; // Convert to packetQueue's index
      // The reading is only as fresh as the last audio packet; with the audio gone it would keep scoring frames.
      if ((shared_data->audio_alarm or shared_data->audio_level) and
          (packet->timestamp - last_audio_packet_time > Seconds(AUDIO_STALE_SECONDS))) {
        Debug(2, "No audio packet for %d seconds, clearing the audio level", AUDIO_STALE_SECONDS);
        shared_data->audio_level = 0;
        shared_data->audio_alarm = 0;
      }
      if (stream_socket)
        stream_socket->SendMedia(packet->packet.get(), zm::stream_socket::StreamId::Video,
                                 packet->keyframe, packet->pts);
      // The main stream's camera time, for matching secondary frames to packets
      if (analysis_feed)
        analysis_feed->MainPacket(packet->timestamp, packet->camera_time_us());
    } else if (packet->codec_type == AVMEDIA_TYPE_AUDIO) {
      if (stream_socket)
        stream_socket->SendMedia(packet->packet.get(), zm::stream_socket::StreamId::Audio,
                                 false, packet->pts);

      // Decoding audio to measure it is not free, and most monitors never
      // need the number, so it only runs when something is going to use it:
      // the monitor scores on audio, or the editor's level meter has asked
      // for a reading. See AudioLevelWanted.
      //
      // This is the capture thread, which runs on whatever Analysing is set
      // to, so a continuously recording monitor with motion detection off
      // still gets a level on every frame row.
      if (AudioLevelWanted(packet->timestamp)) {
        // Opened here rather than at camera setup because a stream can gain
        // audio on a reconnect, and because until now there may have been
        // nobody to decode for.
        if (!audio_detector.IsOpen()) {
          AVStream *audio_stream = camera->getAudioStream();
          if (audio_stream) audio_detector.Open(audio_stream->codecpar);
        }
        if (audio_detector.IsOpen()) {
          const int level = audio_detector.Process(packet->packet.get());
          const bool alarm = audio_detection and AudioDetector::IsAlarm(level, audio_threshold);
          last_audio_packet_time = packet->timestamp;
          shared_data->audio_level = static_cast<uint8_t>(level);
          shared_data->audio_alarm = alarm ? 1 : 0;
          if (alarm)
            Debug(3, "Audio level %d over threshold %d", level, audio_threshold);
        }
      } else if (audio_detector.IsOpen()) {
        // The meter closed, or detection was turned off by a reload. Drop the
        // decoder rather than keep paying for it, and clear the reading so a
        // stale number is not left looking current. The accumulated peak goes
        // too, or it would land on whatever frame row is written next.
        Debug(2, "Audio level no longer wanted, closing the decoder");
        audio_detector.Close();
        audio_detector.TakePeak();
        shared_data->audio_level = 0;
        shared_data->audio_alarm = 0;
      }

      // Only queue if we have some video packets in there. Should push this logic into packetqueue
      if (record_audio and (packetqueue.packet_count(video_stream_id) or event)) {
        packet->image_index=-1;
        Debug(2, "Queueing audio packet");
        packet->packet->stream_index = audio_stream_id; // Convert to packetQueue's index
        packetqueue.queuePacket(packet);
      } else {
        Debug(4, "Not Queueing audio packet");
      }
      return 1;
    } else {
      Debug(1, "Unknown codec type %d %s", packet->codec_type, av_get_media_type_string(packet->codec_type));
      return 1;
    } // end if audio

    shared_data->image_count++;

    // Will only be queued if there are iterators allocated in the queue.
    packetqueue.queuePacket(packet);
  } else { // result == 0
    // Question is, do we update last_write_index etc?
    return 0;
  } // end if result

  // Icon: I'm not sure these should be here. They have nothing to do with capturing
  if ( shared_data->action & GET_SETTINGS ) {
    shared_data->brightness = camera->Brightness();
    shared_data->hue = camera->Hue();
    shared_data->colour = camera->Colour();
    shared_data->contrast = camera->Contrast();
    shared_data->action &= ~GET_SETTINGS;
  }
  if ( shared_data->action & SET_SETTINGS ) {
    camera->Brightness(shared_data->brightness);
    camera->Hue(shared_data->hue);
    camera->Colour(shared_data->colour);
    camera->Contrast(shared_data->contrast);
    shared_data->action &= ~SET_SETTINGS;
  }
  return captureResult;
} // end Monitor::Capture

bool Monitor::setupConvertContext(const AVFrame *input_frame, const Image *image) {
  AVPixelFormat origImagePixFormat = image->AVPixFormat();
  AVPixelFormat imagePixFormat = fix_deprecated_pix_fmt(origImagePixFormat);
  AVPixelFormat origPixFormat = (AVPixelFormat)input_frame->format;
  AVPixelFormat inputPixFormat = fix_deprecated_pix_fmt(origPixFormat);

  // Called for every decoded frame: keeps the context while the frame's size and
  // format are unchanged and rebuilds it when the stream changes them.
  convert_context = sws_getCachedContext(
                      convert_context,
                      input_frame->width,
                      input_frame->height,
                      inputPixFormat,
                      image->Width(), image->Height(),
                      imagePixFormat, SWS_BICUBIC,
                      nullptr, nullptr, nullptr);
  if (convert_context == nullptr) {
    Error("Unable to create conversion context from %s to %s",
          av_get_pix_fmt_name(inputPixFormat),
          av_get_pix_fmt_name(imagePixFormat)
         );
  } else {
    Debug(3, "Setup conversion context for %dx%d %s to %dx%d %s",
          input_frame->width, input_frame->height,
          av_get_pix_fmt_name(inputPixFormat),
          image->Width(), image->Height(),
          av_get_pix_fmt_name(imagePixFormat)
         );
    // Mark either side as full range when it was a YUVJ* format so the
    // conversion maths doesn't crush full-range luma into limited range.
    zm_sws_set_ranges(convert_context, origPixFormat, origImagePixFormat);
  }
  return (convert_context != nullptr);
}

void Monitor::WriteShmFrame(unsigned int index, Image *capture_image) {
  // No conversion at the SHM-write side. zmc records the format the bytes
  // were actually written in via image_pixelformats[index]; consumers in
  // other processes (zms etc.) sync image_buffer[index] from that array
  // before reading via ReadShmFrame, so the SHM transports any format
  // Image can represent without a sws_scale step. This is the central
  // no-conversion promise of the AVPixelFormat migration.
  //
  // Record imagePixFormat directly via PixFormat() — AVPixFormat() re-derives
  // from the deprecated (colours, subpixelorder) pair and could propagate
  // stale metadata.
  //
  // Only publish image_pixelformats[index] if Assign actually adopted the
  // source format. Image::Assign returns void and silently leaves the
  // destination untouched on failure (held-buffer undersize, unknown src
  // format, etc.); publishing a new format whose bytes never landed in the
  // slot would make readers misinterpret the previous slot contents.
  const AVPixelFormat src_fmt = capture_image->PixFormat();
  image_buffer[index]->Assign(*capture_image);
  if (image_buffer[index]->PixFormat() == src_fmt) {
    image_pixelformats[index] = src_fmt;
  } else {
    Warning("WriteShmFrame: slot %u assign failed (dst fmt %s != src fmt %s); "
            "keeping previously published pixelformat",
            index, zm_get_pix_fmt_name(image_buffer[index]->PixFormat()),
            zm_get_pix_fmt_name(src_fmt));
  }
}

Image *Monitor::ReadShmFrame(unsigned int index) {
  // Adopt the per-slot format zmc recorded into image_pixelformats[]. zms
  // (and zma, etc.) construct image_buffer[i] at attach time with whatever
  // initial format was convenient; the actual bytes the capture daemon
  // wrote into the slot can be in any AVPixelFormat that zm_pixformat
  // supports, varying per-slot and across reconnections. AVPixFormat()
  // updates imagePixFormat, colours, subpixelorder, size and linesize
  // together so the Image object consistently interprets the SHM bytes.
  // No-op when the slot's format already matches.
  //
  // image_pixelformats[] lives in SHM and is written by another process —
  // treat it as untrusted: an uninitialised slot, a torn write, or a
  // mismatched zmc/zms build could leave an arbitrary enum value here.
  // Two checks before applying:
  //   1. The format must be in our supported set; av_image_get_buffer_size
  //      returns negative for unrecognised formats and would wrap into
  //      Image's unsigned size/linesize.
  //   2. The format's required buffer size must fit shm_slot_size; even a
  //      supported format (e.g. RGBA at a larger width than expected) could
  //      otherwise let subsequent reads/writes run past the held slot.
  AVPixelFormat fmt = image_pixelformats[index];
  if (fmt == AV_PIX_FMT_NONE || image_buffer[index]->PixFormat() == fmt) {
    return image_buffer[index];
  }
  unsigned int probe_colours, probe_subpix;
  if (!zm_colours_from_pixformat(fmt, probe_colours, probe_subpix)) {
    Warning("ReadShmFrame: ignoring unsupported pixelformat %d in slot %u; keeping current %s",
            fmt, index, zm_get_pix_fmt_name(image_buffer[index]->PixFormat()));
    return image_buffer[index];
  }
  int required = av_image_get_buffer_size(fmt, width, height, 32);
  if (required < 0 || static_cast<size_t>(required) > shm_slot_size) {
    Warning("ReadShmFrame: format %s requires %d bytes but slot %u capacity is %zu; "
            "keeping current %s to avoid overrun",
            zm_get_pix_fmt_name(fmt), required, index, shm_slot_size,
            zm_get_pix_fmt_name(image_buffer[index]->PixFormat()));
    return image_buffer[index];
  }
  image_buffer[index]->AVPixFormat(fmt);
  return image_buffer[index];
}

void Monitor::applyOrientation(Image *image) {
  if (orientation == ROTATE_0) return;

  if (orientation == ROTATE_90 || orientation == ROTATE_180 || orientation == ROTATE_270) {
    image->Rotate((orientation - 1) * 90);
  } else if (orientation == FLIP_HORI || orientation == FLIP_VERT) {
    image->Flip(orientation == FLIP_HORI);
  }
}

bool Monitor::applyDeinterlacing(std::shared_ptr<ZMPacket> &packet, Image *capture_image) {
  Debug(1, "Doing deinterlacing, value=%d", deinterlacing_value);

  switch (deinterlacing_value) {
    case 1:
      capture_image->Deinterlace_Discard();
      break;
    case 2:
      capture_image->Deinterlace_Linear();
      break;
    case 3:
      capture_image->Deinterlace_Blend();
      break;
    case 4:
      // 4-field deinterlacing requires next frame
      while (!zm_terminate) {
        ZMPacketLock deinterlace_packet_lock = packetqueue.get_packet(decoder_it);
        std::shared_ptr<ZMPacket> deinterlace_packet = deinterlace_packet_lock.packet_;
        if (!deinterlace_packet) {
          return false;
        }
        if (deinterlace_packet->codec_type == packet->codec_type) {
          if (!deinterlace_packet->image) {
            Error("Can't de-interlace when we have to decode. De-interlacing should only be useful on old low res local cams");
          } else {
            capture_image->Deinterlace_4Field(deinterlace_packet->image, (deinterlacing >> 8) & 0xff);
          }
          break;
        }
        packetqueue.increment_it(decoder_it, true);
      }
      if (zm_terminate) {
        return false;
      }
      break;
    case 5:
      capture_image->Deinterlace_Blend_CustomRatio((deinterlacing >> 8) & 0xff);
      break;
    default:
      Warning("Unknown deinterlacing value: %d", deinterlacing_value);
      break;
  }
  return true;
}

void Monitor::flushDecoderQueue() {
  // Called on the decoder thread (as it exits, and from Decode() when the
  // queue is full), so no concurrent access to decoder_queue.
  decoder_requires_next_packet = false;
  if (decoder_queue.empty()) return;
  Debug(1, "Flushing %zu in-flight entries from decoder_queue", decoder_queue.size());
  for (auto &lock : decoder_queue) {
    if (lock.packet_) {
      lock.packet_->decoded = true;
      lock.packet_->notify_all();
    }
  }
  decoder_queue.clear();
  packetqueue.notify_all();  // wake the analysis thread if it's waiting
}

// The codec can consume packets without ever returning a frame for them: after
// lost or corrupt slices (RTP over UDP) H.264 drops pictures until it has one it
// can reference again. Pairing each frame with the oldest entry would leave those
// entries in decoder_queue for good, pair every later frame with an older packet,
// and once the queue passes the throttle in Decode() stop decoding altogether.
// Returns the entry whose packet has frame_pts, after releasing the entries before
// it with an earlier pts (decoded, no image). end() when the frame is older than
// every entry; begin() when there is no pts to go by or no entry has it.
std::list<ZMPacketLock>::iterator Monitor::MatchDecodedFrame(int64_t frame_pts) {
  if (frame_pts == AV_NOPTS_VALUE) return decoder_queue.begin();

  auto match = std::find_if(decoder_queue.begin(), decoder_queue.end(),
      [frame_pts](const ZMPacketLock &lock) {
        return lock.packet_ && lock.packet_->packet->pts == frame_pts;
      });
  if (match == decoder_queue.end()) {
    bool older_than_all = std::all_of(decoder_queue.begin(), decoder_queue.end(),
        [frame_pts](const ZMPacketLock &lock) {
          return lock.packet_ && lock.packet_->packet->pts != AV_NOPTS_VALUE &&
                 lock.packet_->packet->pts > frame_pts;
        });
    return older_than_all ? decoder_queue.end() : decoder_queue.begin();
  }

  size_t released = 0;
  for (auto it = decoder_queue.begin(); it != match;) {
    if (it->packet_->packet->pts != AV_NOPTS_VALUE && it->packet_->packet->pts < frame_pts) {
      it->packet_->decoded = true;
      it->packet_->notify_all();
      it = decoder_queue.erase(it);
      released++;
    } else {
      ++it;  // reordered (B-frame) reference still to come out
    }
  }
  if (released) {
    Debug(1, "Codec returned no frame for %zu packets before pts %" PRId64 ", released them, decoder queue size=%zu",
          released, frame_pts, decoder_queue.size());
    packetqueue.notify_all();
  }
  return match;
}

// 2 x the keyframe interval, plus the frames the codec holds back before it
// returns one: reordering (B-frames) and one per extra frame thread. Without the
// delay, an all-intra stream (keyframe interval 1) decoded with frame threads
// would pass the limit with nothing wrong and be flushed every few frames.
size_t Monitor::DecoderQueueLimit(int max_keyframe_interval, const AVCodecContext *context) {
  size_t delay = 0;
  if (context) {
    if (context->has_b_frames > 0) delay += context->has_b_frames;
    if ((context->active_thread_type & FF_THREAD_FRAME) && (context->thread_count > 1))
      delay += context->thread_count - 1;
  }
  return 2 * static_cast<size_t>(max_keyframe_interval) + delay;
}

bool Monitor::CanPassthroughFormat(AVPixelFormat format, Orientation orientation) {
  switch (format) {
    case AV_PIX_FMT_YUV422P:
    case AV_PIX_FMT_YUVJ422P:
      return orientation != ROTATE_90 && orientation != ROTATE_270;
    case AV_PIX_FMT_YUV420P:
    case AV_PIX_FMT_YUVJ420P:
    case AV_PIX_FMT_GRAY8:
      return true;
    default:
      return zm_is_rgb24(format) || zm_is_rgb32(format);
  }
}

bool Monitor::SkipUntilKeyframe(bool keyframe) {
  if (!decoder_needs_keyframe) return false;
  if (!keyframe) return true;
  decoder_needs_keyframe = false;
  return false;
}

bool Monitor::SendToDecoder(DecodingOption mode, bool keyframe, const DecodeDemand &demand) {
  if (!PacketDecodeWanted(mode, keyframe, demand)) {
    decoder_needs_keyframe = true;
    return false;
  }
  return !SkipUntilKeyframe(keyframe);
}

bool Monitor::Decode() {
  // Taken once, so every phase below works to the same mode
  const DecodingOption effective_decoding = EffectiveDecoding(decoding, GetFeedState());
  AVCodecContext *context = GetVideoCodecContext();
  ZMPacketLock packet_lock;
  std::shared_ptr<ZMPacket> packet;

  // ===========================================================================
  // PHASE 1: Try to receive a decoded frame from the decoder
  // ===========================================================================
  // We do receive BEFORE send (reverse of normal libavcodec workflow) because
  // we need to maintain packet locks on packets while they're in the decoder.
  // Packets in decoder_queue have been sent but not yet received.

  if (!decoder_queue.empty()) {
    // If decoding is on-demand and no longer needed, flush rather than
    // trying to receive stale frames from the decoder.
    bool needs_decoding = DecoderOutputWanted(effective_decoding, GetDecodeDemand());

    if (!needs_decoding) {
      Debug(1, "Flushing decoder in phase 1: %zu packets queued but decoding no longer needed",
            decoder_queue.size());
      avcodec_flush_buffers(context);
      for (auto &lock : decoder_queue) {
        if (lock.packet_) {
          lock.packet_->decoded = true;
          lock.packet_->notify_all();
        }
      }
      decoder_queue.clear();
      decoder_needs_keyframe = true;
      packetqueue.notify_all();
      // Fall through to Phase 2 which will skip decoding for the current packet
    } else {
      Debug(2, "Decoder queue has %zu packets, trying receive_frame", decoder_queue.size());
      auto &front_lock = decoder_queue.front();
      auto front_packet = front_lock.packet_;

      int ret = front_packet->receive_frame(context);
      if (ret > 0) {
        // Success - got a decoded frame; hand it to the packet it came from
        av_frame_ptr frame = std::move(front_packet->in_frame);
        auto match = MatchDecodedFrame(frame->pts);
        if (match == decoder_queue.end()) {
          Debug(1, "Dropping decoded frame pts %" PRId64 ", older than every packet in the decoder queue", frame->pts);
          return true;
        }
        packet_lock = std::move(*match);
        decoder_queue.erase(match);
        packet = packet_lock.packet_;
        packet->in_frame = std::move(frame);
        Debug(2, "Received frame for packet %d, decoder queue pop size=%zu", packet->image_index, decoder_queue.size());
        // Continue to PHASE 3 (frame processing)
      } else if (ret < 0) {
        // Decoder error
        return false;
      } else {
        // EAGAIN - no frame available yet.
        // The decoder still requires additional input packets.
        Debug(2, "Decoder needs additional input after packet %d (EAGAIN)", front_packet->image_index);
      }
    }  // end if needs_decoding
  }

  // ===========================================================================
  // PHASE 2: Get a new packet and send it to decoder (if needed)
  // ===========================================================================
  // Only if we didn't receive a frame above

  if (!packet) {
    // Throttle: don't queue too many packets in the decoder
    int max_keyframe = packetqueue.get_max_keyframe_interval();
    if ((max_keyframe > 0) &&
        (decoder_queue.size() > DecoderQueueLimit(max_keyframe, context))) {
      // Only reached when receiving above came back EAGAIN: the codec waits for
      // input, so holding it back would stop decoding for good. Start over from
      // the next keyframe.
      Warning("Decoder queue full (%zu packets) and the codec wants more input, flushing it", decoder_queue.size());
      avcodec_flush_buffers(context);
      flushDecoderQueue();
      decoder_needs_keyframe = true;
    }

    // Get next packet from the main packet queue
    packet_lock = packetqueue.get_packet(decoder_it);
    packet = packet_lock.packet_;
    if (!packet) {
      Debug(2, "No packet available");
      return false;
    }

    // Audio packets don't need video decoding
    if (packet->codec_type != AVMEDIA_TYPE_VIDEO) {
      Debug(3, "Audio packet %d, marking decoded", packet->image_index);
      packet->decoded = true;
      packet->notify_all();
      packetqueue.notify_all();  // Wake up analysis thread
      packetqueue.increment_it(decoder_it, !decoder_queue.empty());
      return true;
    }

    // Check if this packet needs to be sent to the decoder
    bool already_decoded = packet->image || packet->in_frame || !packet->packet->size;
    bool should_decode = !already_decoded
      && SendToDecoder(effective_decoding, packet->keyframe, GetDecodeDemand());

    if (!should_decode && !decoder_queue.empty()) {
      // Viewer stopped (or decoding no longer needed) while packets were
      // queued in the decoder.  Flush the codec so we don't carry stale
      // state, and release all queued packet locks.
      Debug(1, "Flushing decoder: %zu packets queued but decoding no longer needed",
            decoder_queue.size());
      avcodec_flush_buffers(context);
      for (auto &lock : decoder_queue) {
        if (lock.packet_) {
          lock.packet_->decoded = true;
          lock.packet_->notify_all();
        }
      }
      decoder_queue.clear();
      packetqueue.notify_all();
    }

    if (should_decode) {
      Debug(2,
        "Sending packet=%d to decoder "
        "key=%d, "
        "flags=0x%x, "
        "pts=%lld, "
        "dts=%lld, "
        "decoder queue size=%zu",
        packet->image_index,
        packet->keyframe,
        packet->packet->flags,
        (long long)packet->packet->pts,
        (long long)packet->packet->dts,
        decoder_queue.size()
      );
      SystemTimePoint starttime = std::chrono::system_clock::now();
      int ret = packet->send_packet(context);
      SystemTimePoint endtime = std::chrono::system_clock::now();

      // Warn if send_packet is taking too long
      int fps = static_cast<int>(get_capture_fps());
      if (ret >= 0 && packet->keyframe && (effective_decoding == DECODING_KEYFRAMES || (effective_decoding == DECODING_KEYFRAMESONDEMAND && !hasViewers()))) {
        decoder_requires_next_packet = true;
        Debug(2, "Decoder requires follow-up packets after keyframe %d (EAGAIN=%s). Capture fps=%d, decoder queue size=%zu, duration=%.3f, ret=%d", packet->image_index, (ret == 0) ? "true" : "false", fps, decoder_queue.size(), FPSeconds(endtime - starttime).count(), ret);
      }

      Milliseconds warning_threshold;
      if (decoder_requires_next_packet) {
        // Decoder may legitimately require additional packets
        // before producing the first decoded frame.
        warning_threshold = Milliseconds(500);
      } else if (fps > 0) {
        warning_threshold = Milliseconds(1000 / fps);
      } else {
        warning_threshold = Milliseconds(1000);
      }

      if ((endtime - starttime > warning_threshold) && Logger::fetch()->debugOn()) {
        Warning(
            "Decode cycle for packet %d took %.3f seconds%s. "
            "Capture fps=%d, queue size=%zu, keyframe interval=%d, ret=%d",
            packet->image_index,
            FPSeconds(endtime - starttime).count(),
            decoder_requires_next_packet
                ? " (keyframe startup / decoder latency)"
                : "",
            fps,
            decoder_queue.size(),
            packetqueue.get_max_keyframe_interval(),
            ret);
      } else {
        Debug(3, "send_packet took: %.3f seconds. Capture fps is %d", FPSeconds(endtime - starttime).count(), fps);
      }

      if (ret == 0) {
        // EAGAIN - decoder's input buffer is full, need to drain first
        // Return false to let caller wait before retrying
        Debug(2, "send_packet returned EAGAIN, waiting before retry");
        return false;
      } else if (ret < 0) {
        // Warn at the start of a run of rejected packets; a corrupt stream can
        // fail on every packet, so the rest of the run stays at Debug.
        if (decode_send_failures++ == 0) {
          Warning("Monitor %u %s: decoder rejected packet %d: %s (%d)",
              id, name.c_str(), packet->image_index, av_make_error_string(ret).c_str(), ret);
        } else {
          Debug(1, "Monitor %u: decoder rejected packet %d: %s (%d)",
              id, packet->image_index, av_make_error_string(ret).c_str(), ret);
        }
        return false;
      }

      if (decode_send_failures) {
        Info("Monitor %u %s: decoder accepting packets again after %u rejected",
            id, name.c_str(), decode_send_failures);
        decode_send_failures = 0;
      }

      // Success - packet sent to decoder, queue it for receive later
      decoder_queue.push_back(std::move(packet_lock));
      packetqueue.increment_it(decoder_it, false);
      return true;  // Frame will be received on a future call
    }

    // Packet doesn't need decoding (or already has frame/image)
    Debug(2, "Packet %d doesn't need decoding: %s%s", packet->image_index, Decoding_Strings[effective_decoding].c_str(),
          decoder_needs_keyframe ? ", the decoder needs a keyframe next" : "");
    packetqueue.increment_it(decoder_it, !decoder_queue.empty());

    // Update last_write_time even when not decoding so that zmwatch
    // doesn't think the monitor has stalled.  This matters for modes
    // like KEYFRAMESONDEMAND where non-keyframe packets are skipped
    // between keyframe decodes.
    if (packet->codec_type == AVMEDIA_TYPE_VIDEO) {
      shared_data->last_write_time = std::chrono::system_clock::to_time_t(std::chrono::system_clock::now());
    }
  }

  // ===========================================================================
  // PHASE 3: Convert decoded frame to Image
  // ===========================================================================

  if (packet->in_frame) {
    // Handle hardware-accelerated frames
    int hw_ret = packet->transfer_hwframe(context);
    if (hw_ret < 0) {
      // Hardware transfer failed - frame is unusable
      Debug(1, "Hardware frame transfer failed for packet %d", packet->image_index);
      packet->decoded = true;
      packet->notify_all();
      packetqueue.notify_all();
      if (decoder_requires_next_packet ) {
        decoder_requires_next_packet = false;
      }
      return false;
    }

    CheckDecodedSize({packet->in_frame->width, packet->in_frame->height});

    if (!packet->image) {
      // Pick the most pipeline-friendly format Image can represent. If the
      // decoder's native format is one Image supports, capture into that
      // directly so sws_scale becomes a no-op identity copy via av_image_copy
      // (Image::Assign(AVFrame*) takes that fast path on src_fmt == format).
      // Otherwise fall back to YUV420P, which is universally supported and
      // the smallest planar option.
      //
      // Cross-process consistency with zms is maintained per-slot via
      // image_pixelformats[index] (written by WriteShmFrame, read on the
      // zms side before each frame is consumed) — not by pinning the SHM
      // to a single format here.
      unsigned int native_colours, native_subpixelorder;
      AVPixelFormat native_fmt = static_cast<AVPixelFormat>(packet->in_frame->format);
      const char *native_fmt_name = av_get_pix_fmt_name(native_fmt);
      if (!native_fmt_name) native_fmt_name = "unknown";

      if (CanPassthroughFormat(native_fmt, orientation) && zm_colours_from_pixformat(native_fmt, native_colours, native_subpixelorder)) {
        Debug(1, "Using native frame format %s", native_fmt_name);
      } else {
        Debug(1, "Converting %s to yuv420p for pipeline", native_fmt_name);
        native_colours = ZM_COLOUR_GRAY8;
        native_subpixelorder = ZM_SUBPIX_ORDER_YUV420P;
      }

      packet->image = new Image(camera_width, camera_height, native_colours, native_subpixelorder);

      bool have_converter = setupConvertContext(packet->in_frame.get(), packet->image);
      if (have_converter) {
        if (!packet->image->Assign(packet->in_frame.get(), convert_context)) {
          delete packet->image;
          packet->image = nullptr;
        }
      } else {
        delete packet->image;
        packet->image = nullptr;
      }
    }

    // ===========================================================================
    // PHASE 4: Prepare Y-channel image for analysis (if needed)
    // ===========================================================================

    if ((shared_data->analysing != ANALYSING_NONE) && (analysis_image == ANALYSISIMAGE_YCHANNEL)) {
      Image *y_image = packet->get_y_image();
      if (y_image) {
        if (packet->in_frame->width != camera_width || packet->in_frame->height != camera_height) {
          y_image->Scale(camera_width, camera_height);
        }
        applyOrientation(y_image);
      } else if (effective_decoding == DECODING_ALWAYS) {
        Error("Want to use y-channel, but no in_frame or wrong format");
      }
    }
  }  // end if packet->in_frame

  // ===========================================================================
  // PHASE 5: Process the RGB image (deinterlace, rotate, privacy, timestamp)
  // ===========================================================================

  if (packet->image) {
    Image *capture_image = packet->image;
    if (decoder_requires_next_packet ) {
      decoder_requires_next_packet = false;
    }

    // Deinterlacing
    if (deinterlacing_value) {
      if (!applyDeinterlacing(packet, capture_image)) {
        packet->decoded = true;
        packet->notify_all();
        packetqueue.notify_all();  // Wake up analysis thread
        return false;
      }
    }

    // Rotation/flip
    applyOrientation(capture_image);

    // Privacy masking
    if (privacy_bitmask) {
      capture_image->MaskPrivacy(privacy_bitmask);
    }

    // Timestamp overlay
    if (config.timestamp_on_capture) {
      TimestampImage(capture_image, packet->timestamp);
    }

    // Write to shared image buffer.
    unsigned int index = (shared_data->last_write_index + 1) % image_buffer_count;
    decoding_image_count++;
    Debug(5, "SHM WRITE packet=%d index=%u", packet->image_index, index);
    WriteShmFrame(index, capture_image);
    shared_timestamps[index] = zm::chrono::duration_cast<timeval>(packet->timestamp.time_since_epoch());
    shared_data->signal = signal_check_points ? CheckSignal(capture_image) : true;
    shared_data->last_write_index = index;
    shared_data->last_write_time = std::chrono::system_clock::to_time_t(std::chrono::system_clock::now());

    // Warn if falling behind
    auto lag = std::chrono::system_clock::now() - packet->timestamp;
    if (lag > Seconds(static_cast<int>(config.watch_max_delay))) {
      Warning("Decoding is not keeping up. %.2f seconds behind capture.", FPSeconds(lag).count());
    }
  }

  // Capture paths that deliver a raw Image without an ffmpeg decode (e.g.
  // LocalCamera/V4L2) leave packet->in_frame null even though the pixels are
  // already present. Wrap the image's planes in an AVFrame — no copy, just
  // pointers via PopulateFrame — so in_frame consumers work without a real
  // decode step. Any format the Image supports is fine; consumers that need a
  // specific layout check for themselves (get_y_image, for instance, rejects
  // RGB with a precise "no Y plane" message rather than "no frame").
  //
  // Done here, after PHASE 5, so the frame reflects the oriented/masked image
  // (we don't re-run orientation on a shared Y plane), and after the codec
  // phases so transfer_hwframe is never called with a null codec context.
  // videostore is unaffected: it prefers packet->image for frame data and
  // always derives pts from packet->timestamp, never in_frame->pts.
  if (packet->image && !packet->in_frame) {
    av_frame_ptr synth{av_frame_alloc()};
    if (synth && (packet->image->PopulateFrame(synth.get()) >= 0)) {
      packet->in_frame = std::move(synth);
      Debug(2, "Synthesized in_frame from image for packet %d (%s)",
            packet->image_index, av_get_pix_fmt_name(packet->image->PixFormat()));
    }
  }

  packet->decoded = true;
  packet->notify_all();
  packetqueue.notify_all();  // Wake up analysis thread waiting for decoded packets
  return true;
}

std::string Monitor::Substitute(const std::string &format, SystemTimePoint ts_time) const {
  if (format.empty()) return "";

  // Expand our own codes (%N, %Q, %f) before strftime. strftime copies unknown
  // conversions through on glibc but drops the % on BSD/macOS, so they have to
  // be gone before it runs. A literal % in an inserted value is doubled so
  // strftime prints it as is, whichever character marks the codes.
  const char code_char = config.timestamp_code_char[0];
  const bool escape = (code_char == '%');
  auto append_value = [&](std::string &out, const std::string &value) {
    for (char c : value) {
      if (c == '%') out.push_back('%');
      out.push_back(c);
    }
  };

  std::string pre;
  pre.reserve(format.size() + 64);
  for (size_t i = 0; i < format.size(); i++) {
    if (format[i] == code_char) {
      if (i + 1 >= format.size()) {
        // A trailing code character is kept as a literal.
        pre.push_back(code_char);
        if (escape) pre.push_back('%');
        continue;
      }
      const char next = format[i+1];
      if (next == 'N') {
        append_value(pre, name);
        i++;
        continue;
      } else if (next == 'Q') {
        if (trigger_data) append_value(pre, trigger_data->trigger_showtext);
        i++;
        continue;
      } else if (next == 'f') {
        typedef std::chrono::duration<int64, std::centi> Centiseconds;
        Centiseconds centi_sec = std::chrono::duration_cast<Centiseconds>(
                                   ts_time.time_since_epoch() - std::chrono::duration_cast<Seconds>(ts_time.time_since_epoch()));
        char centi_buf[16];
        snprintf(centi_buf, sizeof(centi_buf), "%02lld", static_cast<long long int>(centi_sec.count()));
        pre.append(centi_buf);
        i++;
        continue;
      } else if (escape && next == '%') {
        // %% stays %% for strftime, so %%N is a literal %N.
        pre.append("%%");
        i++;
        continue;
      }
    }
    pre.push_back(format[i]);
  }

  // Expand the strftime macros. strftime returns 0 when the result does not
  // fit, so grow the buffer and retry before giving up.
  std::vector<char> time_buf(256);
  tm ts_tm = {};
  time_t ts_time_t = std::chrono::system_clock::to_time_t(ts_time);
  bool time_expanded = false;
  while (true) {
    time_buf[0] = 0;
    if (strftime(time_buf.data(), time_buf.size(), pre.c_str(), localtime_r(&ts_time_t, &ts_tm))) {
      time_expanded = true;
      break;
    }
    if (time_buf.size() >= 8192) {
      break;
    }
    time_buf.resize(std::min<size_t>(time_buf.size() * 2, 8192));
  }

  // If even the largest buffer was too small, fall back to the substituted
  // format rather than returning an empty label.
  std::string text = time_expanded ? std::string(time_buf.data()) : pre;

  if (text.size() > 1024) {
    text.resize(1024);
    // Don't leave a UTF-8 character cut in half at the end.
    size_t s = text.size();
    while (s > 0 && (static_cast<unsigned char>(text[s-1]) & 0xC0) == 0x80) s--;
    if (s > 0) {
      const unsigned char lead = static_cast<unsigned char>(text[s-1]);
      size_t len = 1;
      if ((lead & 0xE0) == 0xC0) len = 2;
      else if ((lead & 0xF0) == 0xE0) len = 3;
      else if ((lead & 0xF8) == 0xF0) len = 4;
      if (text.size() - (s-1) < len) text.resize(s-1);
    }
  }
  return text;
}

void Monitor::TimestampImage(Image *ts_image, SystemTimePoint ts_time) const {
  if (!label_format[0])
    return;
  const std::string label_text = Substitute(label_format, ts_time);

  ts_image->Annotate(label_text.c_str(), label_coord, label_size);
  Debug(2, "done annotating %s", label_text.c_str());
} // end void Monitor::TimestampImage

Event * Monitor::openEvent(
  ZMPacketLock *packet_lock,
  const std::string &cause,
  const Event::StringSetMap &noteSetMap,
  SystemTimePoint counting_boundary) {

  // The packet opening the event, not the event's start: passthrough starts
  // the event on an earlier keyframe, which can lie in the previous section.
  event_section_sec_ = std::chrono::duration_cast<Seconds>(packet_lock->packet_->timestamp.time_since_epoch()).count();
  // FIXME this iterator is not protected from invalidation
  packetqueue_iterator *start_it = packetqueue.get_event_start_packet_it(
      *analysis_it,
      (cause == "Continuous" ? 0 : PreEventWalkBack())
      );

  if (*start_it != *analysis_it) {
    ZMPacketLock starting_packet = packetqueue.get_packet(start_it);

    if (!starting_packet.packet_) {
      Warning("Unable to get starting packet lock");
      // Every other path out of here hands start_it to the Event, which frees
      // it in ~Event. Leaking it leaves a registered iterator pinned to the
      // front of the queue, which stops clearPackets() removing anything for
      // the life of the process.
      packetqueue.free_it(start_it);
      return nullptr;
    }
    packet_lock->unlock();
    ZM_DUMP_PACKET(starting_packet.packet_->packet, "First packet from start");
    event = new Event(this, start_it, starting_packet.packet_->timestamp, cause, noteSetMap, counting_boundary);
    float start_duration = FPSeconds(packet_lock->packet_->timestamp - starting_packet.packet_->timestamp).count();
    Debug(1, "Event duration at start: %.2f", start_duration);
    if (start_duration >= Seconds(min_section_length).count()) {
      Warning("Starting keyframe packet is more than %" PRId64 " seconds ago.  Keyframe interval must be larger than that. "
          "Either increase min_section_length or decrease keyframe interval. Automatically increasing min_section_length to %d seconds",
          static_cast<int64>(Seconds(min_section_length).count()), static_cast<int>(ceil(start_duration)));
      min_section_length = Seconds(static_cast<int>(ceil(start_duration)) + 1);
    }
    SetVideoWriterStartTime(starting_packet.packet_->timestamp);
  } else {
    ZM_DUMP_PACKET(packet_lock->packet_->packet, "First packet from alarm");
    event = new Event(this, start_it, packet_lock->packet_->timestamp, cause, noteSetMap, counting_boundary);
    SetVideoWriterStartTime(packet_lock->packet_->timestamp);
  }

  shared_data->last_event_id = event->Id();
  strncpy(shared_data->alarm_cause, cause.c_str(), sizeof(shared_data->alarm_cause)-1);

#if MOSQUITTOPP_FOUND
  if (mqtt) mqtt->send(stringtf("event start: %" PRId64, event->Id()));
#endif

  RunActions(EventAction::EVENT_START);

  if (!event_start_command.empty()) {
    fflush(nullptr);
    if (fork() == 0) {
      Logger *log = Logger::fetch();
      std::string log_id = log->id();
      logTerm();
      int fdlimit = (int)sysconf(_SC_OPEN_MAX);
      for (int i = 0; i < fdlimit; i++) close(i);
      if (event_start_command.find('%') != std::string::npos) {
        std::string cmd = ReplaceAll(ReplaceAll(
            ReplaceAll(event_start_command, "%EID%", std::to_string(event->Id())),
            "%MID%", std::to_string(event->MonitorId())),
            "%EC%", ShellEscape(cause));
        execl("/bin/sh", "sh", "-c", cmd.c_str(), nullptr);
        logInit(log_id.c_str());
        Error("Error execing %s: %s", cmd.c_str(), strerror(errno));
      } else {
        execlp(event_start_command.c_str(),
               event_start_command.c_str(),
               std::to_string(event->Id()).c_str(),
               std::to_string(event->MonitorId()).c_str(),
               nullptr);
        logInit(log_id.c_str());
        Error("Error execing %s: %s", event_start_command.c_str(), strerror(errno));
      }
      _exit(0);
    }
  }

  return event;
}

bool Monitor::WaitForEventClose() {
  std::lock_guard<std::mutex> close_lck(close_event_thread_mutex);
  if (close_event_thread.joinable()) {
    Debug(1, "WaitForEventClose: joining in-progress event close");
    close_event_thread.join();
    return true;
  }
  return false;
}

/* Caller must hold the event lock */
void Monitor::closeEvent() {
  if (!event) return;

  {
    std::lock_guard<std::mutex> close_lck(close_event_thread_mutex);
    if (close_event_thread.joinable()) {
      Debug(1, "close event thread is joinable");
      close_event_thread.join();
    } else {
      Debug(1, "close event thread is not joinable");
    }
  }
#if MOSQUITTOPP_FOUND
  if (mqtt) mqtt->send(stringtf("event end: %" PRId64, event->Id()));
#endif
  // Run on this thread, before the event is handed to the closing thread: the
  // lambda below does not capture `this` and the Monitor may outlive it.
  RunActions(EventAction::EVENT_END);

  Debug(1, "Starting thread to close event");
  std::lock_guard<std::mutex> close_lck(close_event_thread_mutex);
  close_event_thread = std::thread([](Event *e, const std::string &command) {
    int64_t event_id = e->Id();
    int monitor_id = e->MonitorId();
    Debug(1, "close_event_thread: deleting event %" PRId64, event_id);
    delete e;
    Debug(1, "close_event_thread: event %" PRId64 " deleted", event_id);

    if (!command.empty()) {
      // The event's frame and stats rows are inserted through dbQueue; wait for
      // them so the command finds every record of the finished event.
      if (!dbQueue.drain(std::chrono::seconds(30)))
        Warning("Event %" PRId64 ": database writes still pending, running EventEndCommand anyway", event_id);
      fflush(nullptr);
      if (fork() == 0) {
        Logger *log = Logger::fetch();
        std::string log_id = log->id();
        logTerm();
        int fdlimit = (int)sysconf(_SC_OPEN_MAX);
        for (int i = 0; i < fdlimit; i++) close(i);
        if (command.find('%') != std::string::npos) {
          std::string cmd = ReplaceAll(
              ReplaceAll(command, "%EID%", std::to_string(event_id)),
              "%MID%", std::to_string(monitor_id));
          execl("/bin/sh", "sh", "-c", cmd.c_str(), nullptr);
          logInit(log_id.c_str());
          Error("Error execing %s: %s", cmd.c_str(), strerror(errno));
        } else {
          execlp(command.c_str(),
                 command.c_str(),
                 std::to_string(event_id).c_str(),
                 std::to_string(monitor_id).c_str(),
                 nullptr);
          logInit(log_id.c_str());
          Error("Error execing %s: %s", command.c_str(), strerror(errno));
        }
        _exit(0);
      }
    }
  }, event, event_end_command);
  Debug(1, "Nulling event");
  event = nullptr;
  if (shared_data) video_store_data->recording = {};
} // end bool Monitor::closeEvent()

#ifdef ZM_VULKAN
void Monitor::LoadVulkanSelection() {
  const char *selected = std::getenv("ZM_VK_MONITOR");
  vk_selected = selected && (!std::strcmp(selected, "all") || std::to_string(id) == selected);
}

void Monitor::LogVulkanSkip(const char *reason) {
  if (vk_skip_reason == reason) return;
  vk_skip_reason = reason;
  Info("Skipping Vulkan for monitor %u: %s. Using CPU motion detection", id, reason);
}

bool Monitor::AdvanceVulkan(const Image &frame, MotionMask *result) {
  if (vk_failed || (!vk_selected && !vk_stream)) return false;
  size_t pixels = size_t(width) * height;
  MotionConfig cfg{width, height, 0, 0, 0, 0};
  auto compatible = [&](const Image &im) {
    auto fmt = im.PixFormat();
    return im.Buffer() && im.Width() == width && im.Height() == height &&
           (fmt == AV_PIX_FMT_YUV420P || fmt == AV_PIX_FMT_YUVJ420P || fmt == AV_PIX_FMT_YUV422P ||
            fmt == AV_PIX_FMT_YUVJ422P || fmt == AV_PIX_FMT_GRAY8) &&
           im.LineSize() == width && im.Size() >= pixels;
  };
  auto skipReason = [&]() -> const char * {
    if (zones.size() != 1) return "requires exactly one zone";
    // sse2_fastblend rounds integer rates from 5 through 9 to the shader's 6.25%.
    if (ref_blend_perc < 5 || ref_blend_perc > 9 || alarm_ref_blend_perc < 5 || alarm_ref_blend_perc > 9)
      return "both reference blend rates must be between 5% and 9%";
    if (!config.fast_image_blends || !config.cpu_extensions || sse_version < 20)
      return "requires fast image blends and SSE2 CPU extensions";
    if (config.record_diag_images || config.record_diag_images_fifo) return "diagnostic images are enabled";
    if (!zmvk::Stream::supportsSize(width, height)) return "unsupported frame dimensions";
    if (!compatible(frame) || !compatible(ref_image)) return "requires a tightly packed 8-bit luma plane";
    if (frame.PixFormat() != ref_image.PixFormat()) return "frame and reference pixel formats differ";
    return zones[0].PrepareMotionConfig(cfg);
  };
  const char *reason = vk_selected ? skipReason() : nullptr;
  if (reason)
    LogVulkanSkip(reason);
  else
    vk_skip_reason.clear();
  const bool supported = vk_selected && !reason;
  try {
    if (vk_stream && (!supported || !vk_stream->matches(cfg))) {
      if (vk_stream->hasReference()) {
        auto saved = vk_stream->reference();
        if (compatible(ref_image) && saved.size() == pixels)
          std::memcpy(ref_image.Buffer(), saved.data(), pixels);
        else
          ref_image.Assign(frame);
      }
      vk_stream.reset();
    }
    if (!supported) return false;
    if (!vk_stream) {
      vk_stream = std::make_unique<zmvk::Stream>(cfg);
      Info("Vulkan luma analysis monitor %u on %s", id, vk_stream->device().c_str());
    }
    if (!vk_stream->hasReference()) vk_stream->seed(ref_image.Buffer());
    auto r = vk_stream->process(frame.Buffer(), result != nullptr);
    if (result) *result = std::move(r);
    return true;
  } catch (const std::exception &ex) {
    const bool reset = vk_stream && vk_stream->hasReference();
    if (reset) ref_image.Assign(frame);
    Warning("Disabling Vulkan for monitor %u (%s): %s",
            id,
            reset ? "reference reset" : "reference retained",
            ex.what());
    vk_stream.reset();
    vk_failed = true;
    return false;
  }
}
#endif

void Monitor::ResetReference() {
#ifdef ZM_VULKAN
  if (vk_stream) vk_stream->resetReference();
#endif
  ref_image.DumpImgBuffer();
}

void Monitor::BlendReference(const Image &frame) {
#ifdef ZM_VULKAN
  if (AdvanceVulkan(frame, nullptr)) return;
#endif
  ref_image.Blend(frame, state == ALARM ? alarm_ref_blend_perc : ref_blend_perc);
}

unsigned int Monitor::DetectMotion(const Image &comp_image, Event::StringSet &zoneSet) {
  return DetectMotion(comp_image, zoneSet, zones);
}

unsigned int Monitor::DetectMotion(const Image &comp_image,
                                   Event::StringSet &zoneSet,
                                   std::vector<Zone> &zone_set,
                                   const MotionMask *prepared) {
  bool alarm = false;
  unsigned int score = 0;

  if (zone_set.empty()) {
    if (!no_zones_warned) {
      Warning("No zones to check!");
      no_zones_warned = true;
    }
    return 0;
  }
  no_zones_warned = false;

  if (!prepared && !ref_image.Delta(comp_image, &delta_image)) {
    return 0;
  }

  if (config.record_diag_images) {
    ref_image.WriteJpeg(diag_path_ref, config.record_diag_images_fifo);
    delta_image.WriteJpeg(diag_path_delta, config.record_diag_images_fifo);
  }

  // Blank out all exclusion zones
  for (Zone &zone : zone_set) {
    // need previous alarmed state for preclusive zone, so don't clear just yet
    if (!zone.IsPreclusive()) {
      zone.ClearAlarm();
      // Not every zone is checked each frame, so drop last frame's scores and boxes.
      zone.ClearStats();
    }
    if (!zone.IsInactive())
      continue;
    Debug(3, "Blanking inactive zone %s", zone.Label());
    delta_image.Fill(kRGBBlack, zone.GetPolygon());
    delta_image.Outline(kRGBBlack, zone.GetPolygon());
  } // end foreach zone

  // Check preclusive zones first
  for (Zone &zone : zone_set) {
    if (!zone.IsPreclusive())
      continue;
    int old_zone_score = zone.Score();
    bool old_zone_alarmed = zone.Alarmed();
    Debug(3, "Checking preclusive zone %s - old score: %d, state: %s",
          zone.Label(),old_zone_score, zone.Alarmed()?"alarmed":"quiet");
    if (zone.CheckAlarms(&delta_image)) {
      alarm = true;
      score += zone.Score();
      zone.SetAlarm();
      Debug(3, "Zone is alarmed, zone score = %d", zone.Score());
      zoneSet.insert(zone.Label());
    } else {
      // check if end of alarm
      if (old_zone_alarmed) {
        Debug(3, "Preclusive Zone %s alarm Ends. Previous score: %d",
              zone.Label(), old_zone_score);
        if (old_zone_score > 0) {
          zone.SetExtendAlarmCount(zone.GetExtendAlarmFrames());
        }
        if (zone.CheckExtendAlarmCount()) {
          alarm = true;
          zone.SetAlarm();
        } else {
          zone.ClearAlarm();
        }
      }  // end if zone WAS alarmed
    } // end if CheckAlarms
  } // end foreach zone

  Vector2 alarm_centre;
  int top_score = -1;

  if (alarm) {
    alarm = false;
    score = 0;
  } else {
    // Find all alarm pixels in active zones
    for (Zone &zone : zone_set) {
      if (!zone.IsActive() || zone.IsPreclusive()) {
        continue;
      }
      Debug(3, "Checking active zone %s", zone.Label());
      if (zone.CheckAlarms(&delta_image, prepared)) {
        alarm = true;
        score += zone.Score();
        zone.SetAlarm();
        Debug(3, "Zone is alarmed, zone score = %d", zone.Score());
        zoneSet.insert(zone.Label());
        if (config.opt_control && track_motion) {
          if ((int)zone.Score() > top_score) {
            top_score = zone.Score();
            alarm_centre = zone.GetAlarmCentre();
          }
        }
      }
    } // end foreach zone

    if (alarm) {
      for (Zone &zone : zone_set) {
        if (!zone.IsInclusive()) {
          continue;
        }
        Debug(3, "Checking inclusive zone %s", zone.Label());
        if (zone.CheckAlarms(&delta_image)) {
          score += zone.Score();
          zone.SetAlarm();
          Debug(3, "Zone is alarmed, zone score = %d", zone.Score());
          zoneSet.insert(zone.Label());
          if (config.opt_control && track_motion) {
            if (zone.Score() > (unsigned int)top_score) {
              top_score = zone.Score();
              alarm_centre = zone.GetAlarmCentre();
            }
          }
        } // end if CheckAlarm
      } // end foreach zone
    } else {
      // Find all alarm pixels in exclusive zones
      for (Zone &zone : zone_set) {
        if (!zone.IsExclusive()) {
          continue;
        }
        Debug(3, "Checking exclusive zone %s", zone.Label());
        if (zone.CheckAlarms(&delta_image)) {
          alarm = true;
          score += zone.Score();
          zone.SetAlarm();
          Debug(3, "Zone is alarmed, zone score = %d", zone.Score());
          zoneSet.insert(zone.Label());
        }
      } // end foreach zone
    } // end if alarm or not
  } // end if alarm

  if (shared_data) {
    if (top_score > 0) {
      shared_data->alarm_x = alarm_centre.x_;
      shared_data->alarm_y = alarm_centre.y_;

      Info("Got alarm centre at %d,%d, at count %d",
           shared_data->alarm_x.load(), shared_data->alarm_y.load(), analysis_image_count);
    } else {
      shared_data->alarm_x = shared_data->alarm_y = -1;
    }
  }

  // This is a small and innocent hack to prevent scores of 0 being returned in alarm state
  return score ? score : alarm;
} // end DetectMotion

bool Monitor::AnalysesSecondaryStream(CameraType type, AnalysisSourceOption source,
                                      const std::string &second_path) {
  return source == ANALYSIS_SECONDARY and type == FFMPEG and !second_path.empty();
}

Monitor::FeedState Monitor::GetFeedState() const {
  if (!analysis_feed or analysis_source != ANALYSIS_SECONDARY or !shared_data
      or shared_data->analysing == ANALYSING_NONE)
    return FeedState::None;
  return analysis_feed->Healthy() ? FeedState::Healthy : FeedState::Unhealthy;
}

Monitor::DecodeDemand Monitor::GetDecodeDemand() {
  DecodeDemand demand;
  demand.viewers = hasViewers();
  demand.no_image_yet = shared_data->last_write_index == image_buffer_count;
  demand.next_packet = decoder_requires_next_packet;
  return demand;
}

bool Monitor::DecoderOutputWanted(DecodingOption mode, const DecodeDemand &demand) {
  switch (mode) {
    case DECODING_ALWAYS:
    case DECODING_KEYFRAMES:
      return true;
    case DECODING_ONDEMAND:
      return demand.viewers or demand.no_image_yet;
    case DECODING_KEYFRAMESONDEMAND:
      return demand.viewers or demand.next_packet;
    default:
      return false;
  }
}

bool Monitor::PacketDecodeWanted(DecodingOption mode, bool keyframe, const DecodeDemand &demand) {
  switch (mode) {
    case DECODING_ALWAYS:
      return true;
    case DECODING_ONDEMAND:
      return demand.viewers or demand.no_image_yet;
    case DECODING_KEYFRAMES:
      return keyframe or demand.next_packet;
    case DECODING_KEYFRAMESONDEMAND:
      return demand.viewers or keyframe or demand.next_packet;
    default:
      return false;
  }
}

Monitor::DecodingOption Monitor::EffectiveDecoding(DecodingOption configured, FeedState feed) {
  switch (feed) {
    case FeedState::Healthy:
      // Motion comes from the secondary stream. Keyframes still give
      // full-size snapshot and alarm images, signal checks, and a clean place
      // to resume a full decode if the secondary stream fails.
      return configured == DECODING_ONDEMAND ? DECODING_KEYFRAMESONDEMAND : configured;
    case FeedState::Unhealthy:
      // The secondary stream is not delivering: decode the main stream so
      // motion detection carries on.
      if (configured == DECODING_ONDEMAND or configured == DECODING_KEYFRAMESONDEMAND)
        return DECODING_ALWAYS;
      return configured;
    case FeedState::None:
      break;
  }
  return configured;
}

int Monitor::FeedFramesDecoded() const {
  if (!analysis_feed)
    return 0;
  return static_cast<int>(std::min<uint64_t>(analysis_feed->FramesDecoded(), INT_MAX));
}

void Monitor::UpdateFeedSettings() {
  if (!analysis_feed)
    return;
  AnalysisFeed::Settings settings;
  settings.monitor_width = width;
  settings.monitor_height = height;
  switch (orientation) {
    case ROTATE_90: settings.orientation = AnalysisFeed::Orientation::Rotate90; break;
    case ROTATE_180: settings.orientation = AnalysisFeed::Orientation::Rotate180; break;
    case ROTATE_270: settings.orientation = AnalysisFeed::Orientation::Rotate270; break;
    case FLIP_HORI: settings.orientation = AnalysisFeed::Orientation::FlipHorizontal; break;
    case FLIP_VERT: settings.orientation = AnalysisFeed::Orientation::FlipVertical; break;
    default: settings.orientation = AnalysisFeed::Orientation::None; break;
  }
  analysis_feed->SetSettings(settings);
}

void Monitor::BuildFeedZones(Zone::Dimensions size) {
  std::vector<Zone::Spec> zone_specs_now;
  uint64_t version;
  {
    std::lock_guard<std::mutex> lock(zone_specs_mutex);
    zone_specs_now = zone_specs;
    version = zone_specs_version;
  }
  feed_analysis.zones = Zone::Build(shared_from_this(), zone_specs_now, size);
  feed_analysis.size = size;
  feed_analysis.zones_version = version;

  // Privacy zones mask the analysis frames as they mask the main picture, so
  // nothing in them scores or shows in analysis images. A packed width*height
  // mask, as MaskPrivacy reads it.
  feed_analysis.privacy_mask.clear();
  std::unique_ptr<Image> mask;
  for (const Zone &zone : feed_analysis.zones) {
    if (!zone.IsPrivacy())
      continue;
    if (!mask) {
      mask = zm::make_unique<Image>(size.width, size.height, ZM_COLOUR_GRAY8, ZM_SUBPIX_ORDER_NONE);
      mask->Clear();
    }
    mask->Fill(0xff, zone.GetPolygon());
    mask->Outline(0xff, zone.GetPolygon());
  }
  if (mask) {
    feed_analysis.privacy_mask.resize(static_cast<size_t>(size.width) * size.height);
    for (unsigned int y = 0; y < size.height; y++)
      memcpy(&feed_analysis.privacy_mask[static_cast<size_t>(y) * size.width], mask->Buffer(0, y), size.width);
  }
  Debug(1, "Monitor %u: %zu zones set up for %ux%u secondary stream frames", id,
        feed_analysis.zones.size(), size.width, size.height);
}

int Monitor::AnalyseFeedFrame(const std::shared_ptr<ZMPacket> &packet, Event::StringSet &zoneSet) {
  // The newest frame not scored yet that was read by this packet's time, give
  // or take a main frame. The streams arrive with their own delays; the
  // pre-event buffer covers the difference.
  double fps = get_capture_fps();
  Microseconds slack = fps > 0 ? Microseconds(static_cast<int64>(1000000 / fps)) : Microseconds(100000);
  // When both streams carry the camera's clock, a frame counts as read when a
  // main packet captured at the same moment was
  const FeedClockMatch::Decision match = analysis_feed->MatchMode(std::chrono::system_clock::now());
  if (match.changed) {
    Info("Monitor %u: matching secondary stream frames to main stream packets by %s: %s", id,
         match.camera_time ? "camera time" : "arrival time", match.reason.c_str());
    feed_analysis.match_noted = true;
  } else if (!match.camera_time and !feed_analysis.match_noted
             and std::chrono::steady_clock::now() >= feed_analysis.match_note_at) {
    // A camera that sends no RTCP sender reports never leaves arrival time,
    // so there is no change to log: say once why.
    feed_analysis.match_noted = true;
    Debug(1, "Monitor %u: matching secondary stream frames to main stream packets by arrival time: %s",
          id, analysis_feed->MatchReason().c_str());
  }
  std::optional<Microseconds> camera_offset;
  if (match.camera_time)
    camera_offset = Microseconds(match.main_offset_us);
  std::shared_ptr<const AnalysisFeed::Frame> frame =
    analysis_feed->Select(packet->timestamp + slack, feed_analysis.last_seq, camera_offset);
  if (!frame)
    return -1;
  if (camera_offset and frame->camera_us > 0) {
    Debug(2, "Secondary frame %" PRIu64 " matched by camera time, %+" PRId64 " ms from its arrival time",
          frame->seq, static_cast<int64>((frame->camera_us + match.main_offset_us
                                          - std::chrono::duration_cast<Microseconds>(frame->ts.time_since_epoch()).count()) / 1000));
  }
  if (analysis_fps_limit > 0 and feed_analysis.last_seq) {
    // Negative when the system clock was set back: the frame is due, or none
    // would be scored until the clock caught up
    const auto since_last = frame->ts - feed_analysis.last_scored_ts;
    if (since_last >= SystemTimePoint::duration::zero()
        and since_last < std::chrono::duration<double>(1.0 / analysis_fps_limit))
      return -1;
  }
  feed_analysis.last_seq = frame->seq;
  feed_analysis.last_scored_ts = frame->ts;

  Zone::Dimensions size = {frame->width, frame->height};
  uint64_t version;
  {
    std::lock_guard<std::mutex> lock(zone_specs_mutex);
    version = zone_specs_version;
  }
  if (size.width != feed_analysis.size.width or size.height != feed_analysis.size.height
      or version != feed_analysis.zones_version) {
    BuildFeedZones(size);
    ResetReference();
  }

  // Kept in the decoder's own format when the pipeline handles it, as the
  // main stream's frames are in Decode()
  unsigned int colours, subpixelorder;
  const AVPixelFormat format = static_cast<AVPixelFormat>(frame->frame->format);
  if (!CanPassthroughFormat(format, orientation) or !zm_colours_from_pixformat(format, colours, subpixelorder)) {
    colours = ZM_COLOUR_GRAY8;
    subpixelorder = ZM_SUBPIX_ORDER_YUV420P;
  }
  const bool luma = analysis_image == ANALYSISIMAGE_YCHANNEL;
  std::unique_ptr<Image> comp = luma ? analysis_feed->LumaImage(*frame)
                                     : analysis_feed->ColourImage(*frame, colours, subpixelorder);
  if (!comp)
    return -1;
  if (!feed_analysis.privacy_mask.empty())
    comp->MaskPrivacy(feed_analysis.privacy_mask.data());

  if (!ref_image.Buffer() or ref_image.Width() != comp->Width() or ref_image.Height() != comp->Height()
      or ref_image.PixFormat() != comp->PixFormat()) {
    Debug(1, "Assigning instead of Detecting on secondary stream frame %" PRIu64, frame->seq);
    ref_image.Assign(*comp);
    return -1;
  }

  int motion_score = DetectMotion(*comp, zoneSet, feed_analysis.zones);

  if (motion_score and !packet->analysis_image
      and ((savejpegs & 2) or hasAnalysisViewers() or !packet->image)) {
    // In colour, at the frame's own size, for the event's analysis images,
    // for analysis viewers, and for the event's alarm image when the main
    // frame was not decoded. Nothing else reads it, as on the main stream.
    if (luma) {
      std::unique_ptr<Image> colour = analysis_feed->ColourImage(*frame, colours, subpixelorder);
      if (colour and !feed_analysis.privacy_mask.empty())
        colour->MaskPrivacy(feed_analysis.privacy_mask.data());
      packet->analysis_image = colour.release();
    } else {
      packet->analysis_image = new Image(*comp);
    }
  }

  // Stats and the alarm centre are kept in the monitor's own coordinates, as
  // the web pages and motion tracking expect.
  const Zone::Dimensions full = {width, height};
  packet->zone_stats.reserve(feed_analysis.zones.size());
  size_t zone_index = 0;
  for (const Zone &zone : feed_analysis.zones) {
    packet->zone_stats.push_back(Zone::ScaleStats(zone.GetStats(), size, full));
    if (zone.Alarmed()) {
      if (!packet->alarm_cause.empty()) packet->alarm_cause += ",";
      packet->alarm_cause += zone.Label();
      if (packet->analysis_image and zone.AlarmImage())
        packet->analysis_image->Overlay(*(zone.AlarmImage()));
    }
    if (zone_scores and zone_index < zones.size())
      zone_scores[zone_index] = zone.Score();
    zone_index++;
  }
  if (shared_data->alarm_x >= 0 and size.width and size.height) {
    shared_data->alarm_x = shared_data->alarm_x * static_cast<int>(width) / static_cast<int>(size.width);
    shared_data->alarm_y = shared_data->alarm_y * static_cast<int>(height) / static_cast<int>(size.height);
  }
  motion_frame_count += 1;
  last_motion_score = motion_score;

  if (hasAnalysisViewers()) {
    // The shared memory ring holds frames of the monitor's size. Scaling up
    // costs, so a few frames a second is enough for a viewer.
    auto now = std::chrono::steady_clock::now();
    if (now - feed_analysis.last_alarm_image_write >= std::chrono::milliseconds(200)) {
      Image shown(packet->analysis_image ? *packet->analysis_image : *comp);
      shown.Scale(width, height);
      WriteAlarmImage(shown);
      feed_analysis.last_alarm_image_write = now;
    }
  }

  ref_image.Blend(*comp, (state == ALARM ? alarm_ref_blend_perc : ref_blend_perc));
  return motion_score;
}

unsigned int Monitor::AnalyseFrame(const Image &frame_image, Event::StringSet &zoneSet) {
  if (!ref_image.Buffer()) {
    ref_image.Assign(frame_image);
    return 0;
  }

#ifdef ZM_VULKAN
  // The shader compares and blends in one pass. Only the CPU path needs a separate blend.
  MotionMask mask;
  if (AdvanceVulkan(frame_image, &mask)) return DetectMotion(frame_image, zoneSet, zones, &mask);
#endif
  unsigned int score = DetectMotion(frame_image, zoneSet);
  ref_image.Blend(frame_image, state == ALARM ? alarm_ref_blend_perc : ref_blend_perc);

  return score;
} // end AnalyseFrame

unsigned int Monitor::AnalyseFrame(const Image &frame_image, Event::StringSet &zoneSet, Image *analysis_image) {
  unsigned int score = AnalyseFrame(frame_image, zoneSet);

  if (analysis_image && score) {
    analysis_image->Assign(frame_image);
    for (const Zone &zone : zones) {
      if (zone.Alarmed() && zone.AlarmImage()) {
        analysis_image->Overlay(*(zone.AlarmImage()));
      }
    }
  }

  return score;
} // end AnalyseFrame with analysis_image

// TODO: Move the camera specific things to the camera classes and avoid these casts.
bool Monitor::DumpSettings(char *output, bool verbose) {
  // Use std::string for safe concatenation, then copy to output buffer
  std::string result;
  result.reserve(8192);

  result += stringtf("Id : %u\n", id);
  result += stringtf("Name : %s\n", name.c_str());
  result += stringtf("Type : %s\n", CameraType_Strings[type].c_str());
#if ZM_HAS_V4L2
  if ( camera->IsLocal() ) {
    LocalCamera* cam = static_cast<LocalCamera*>(camera.get());
    result += stringtf("Device : %s\n", cam->Device().c_str());
    result += stringtf("Channel : %d\n", cam->Channel());
    result += stringtf("Standard : %d\n", cam->Standard());
  } else
#endif // ZM_HAS_V4L2
    if ( camera->IsRemote() ) {
      RemoteCamera* cam = static_cast<RemoteCamera*>(camera.get());
      result += stringtf("Protocol : %s\n", cam->Protocol().c_str());
      result += stringtf("Host : %s\n", cam->Host().c_str());
      result += stringtf("Port : %s\n", cam->Port().c_str());
      result += stringtf("Path : %s\n", cam->Path().c_str());
    } else if ( camera->IsFile() ) {
      FileCamera* cam = static_cast<FileCamera*>(camera.get());
      result += stringtf("Path : %s\n", cam->Path().c_str());
    } else if ( camera->IsFfmpeg() ) {
      FfmpegCamera* cam = static_cast<FfmpegCamera*>(camera.get());
      result += stringtf("Path : %s\n", cam->Path().c_str());
    }
  result += stringtf("Width : %u\n", camera->Width());
  result += stringtf("Height : %u\n", camera->Height());
#if ZM_HAS_V4L2
  if ( camera->IsLocal() ) {
    LocalCamera* cam = static_cast<LocalCamera*>(camera.get());
    result += stringtf("Palette : %d\n", cam->Palette());
  }
#endif  // ZM_HAS_V4L2
  result += stringtf("Colours : %u\n", camera->Colours());
  result += stringtf("Subpixel Order : %u\n", camera->SubpixelOrder());
  result += stringtf("Event Prefix : %s\n", event_prefix.c_str());
  result += stringtf("Label Format : %s\n", label_format.c_str());
  result += stringtf("Label Coord : %d,%d\n", label_coord.x_, label_coord.y_);
  result += stringtf("Label Size : %d\n", label_size);
  result += stringtf("Image Buffer Count : %d\n", image_buffer_count);
  result += stringtf("Warmup Count : %d\n", warmup_count);
  result += stringtf("Pre Event Count : %d\n", pre_event_count);
  result += stringtf("Post Event Count : %d\n", post_event_count);
  result += stringtf("Stream Replay Buffer : %d\n", stream_replay_buffer);
  result += stringtf("Alarm Frame Count : %d\n", alarm_frame_count);
  result += stringtf("Section Length : %" PRIi64 "\n",
          static_cast<int64>(Seconds(section_length).count()));
  result += stringtf("Min Section Length : %" PRIi64 "\n",
          static_cast<int64>(Seconds(min_section_length).count()));
  result += stringtf("Maximum FPS : %.2f\n",
      capture_delay != Seconds(0) ? 1 / FPSeconds(capture_delay).count() : 0.0);
  result += stringtf("Alarm Maximum FPS : %.2f\n",
          alarm_capture_delay != Seconds(0)
              ? 1 / FPSeconds(alarm_capture_delay).count()
              : 0.0);
  result += stringtf("Reference Blend %%ge : %d\n", ref_blend_perc);
  result += stringtf("Alarm Reference Blend %%ge : %d\n", alarm_ref_blend_perc);
  result += stringtf("Track Motion : %d\n", track_motion);
  result += stringtf("Capturing %d - %s\n", capturing,
          Capturing_Strings[shared_data->capturing].c_str());
  result += stringtf("Analysing %d - %s\n", analysing,
          Analysing_Strings[analysing].c_str());
  result += stringtf("Recording %d - %s\n", recording,
          Recording_Strings[recording].c_str());
  result += stringtf("Zones : %zu\n", zones.size());
  for (const Zone &zone : zones) {
    result += zone.DumpSettings(verbose);
  }
  result += stringtf("Capturing Enabled? %s\n",
          (shared_data->capturing != CAPTURING_NONE) ? "enabled" : "disabled");
  result += stringtf("Motion Detection Enabled? %s\n",
          (shared_data->analysing != ANALYSING_NONE) ? "enabled" : "disabled");
  result += stringtf("Recording Enabled? %s\n",
          (shared_data->recording != RECORDING_NONE) ? "enabled" : "disabled");
  result += stringtf("Events Enabled (!TRIGGER_OFF)? %s\n",
          (trigger_data->trigger_state == TRIGGER_OFF) ? "disabled" : "enabled");

  // Copy to output buffer (caller provides 16KB buffer)
  strncpy(output, result.c_str(), 16382 - 1);
  output[16382 - 1] = '\0';
  return true;
} // bool Monitor::DumpSettings(char *output, bool verbose)

unsigned int Monitor::Colours() const { return camera ? camera->Colours() : colours; }
unsigned int Monitor::SubpixelOrder() const { return camera ? camera->SubpixelOrder() : 0; }

namespace {
std::string StateName(Monitor::State s) {
  // State_Strings is indexed UNKNOWN..ALERT; guard out-of-range defensively.
  size_t index = static_cast<size_t>(s);
  size_t count = sizeof(State_Strings) / sizeof(State_Strings[0]);
  return index < count ? State_Strings[index] : std::string();
}
}  // namespace

void Monitor::RefreshStreamSnapshot() {
  if (!stream_socket)
    return;
  // State changes come from the analysis thread and health changes from the
  // capture thread. Build and publish under one lock, from the mirrored state
  // rather than the analysis thread's own member, so each snapshot is a
  // consistent view and a slower thread cannot publish an older view last.
  std::lock_guard<std::mutex> lock(stream_event_mutex);
  zm::stream_socket::MonitorEvent ev;
  ev.code = zm::stream_socket::kEventSnapshot;
  ev.wall_clock_us = SystemClockMicros();
  ev.has_wall_clock = true;
  ev.state_id = static_cast<uint32_t>(stream_snapshot_state);
  ev.has_state_id = true;
  ev.state_name = StateName(stream_snapshot_state);
  if (stream_health_code != 0) {
    ev.health_code = stream_health_code;
    ev.has_health_code = true;
    ev.message = stream_health_message;
  }
  stream_socket->SetSnapshotEvent(zm::stream_socket::BuildEvent(ev));
}

void Monitor::SetState(State new_state) {
  State prev_state = state;
  shared_data->state = state = new_state;
  {
    std::lock_guard<std::mutex> lock(stream_event_mutex);
    stream_snapshot_state = new_state;
  }
  if (new_state == prev_state or !stream_socket)
    return;

  zm::stream_socket::MonitorEvent ev;
  ev.code = zm::stream_socket::kEventStateChanged;
  ev.wall_clock_us = SystemClockMicros();
  ev.has_wall_clock = true;
  ev.state_id = static_cast<uint32_t>(new_state);
  ev.has_state_id = true;
  ev.prev_state_id = static_cast<uint32_t>(prev_state);
  ev.has_prev_state_id = true;
  ev.state_name = StateName(new_state);
  stream_socket->SendMonitorEvent(zm::stream_socket::BuildEvent(ev));
  RefreshStreamSnapshot();
}

void Monitor::StartStreamSocket() {
  if (stream_socket)
    return;
  stream_socket = zm::make_unique<StreamSocket>(
      id,
      stringtf("%s/stream_%u.sock", staticConfig.PATH_SOCKS.c_str(), id),
      StreamSocket::ConfigFromStatic());
  if (!stream_socket->Start()) {
    Error("Unable to start stream socket for monitor %u", id);
    stream_socket.reset();
    return;
  }
  // Publish an initial snapshot so a consumer that connects before the first
  // successful prime learns current state and any fault already recorded.
  {
    std::lock_guard<std::mutex> lock(stream_event_mutex);
    stream_snapshot_state = state;  // no analysis thread yet at this point
  }
  RefreshStreamSnapshot();
}

void Monitor::StartSecondaryStream() {
  // Only the capture daemon relays
  if (purpose != CAPTURE)
    return;
  SecondaryStream::Config config;
  config.path = second_path;
  config.user = user;
  config.pass = pass;
  if (!method.empty())
    config.method = method;

  const bool feeds_analysis = AnalysesSecondaryStream(type, analysis_source, second_path);
  if (analysis_source == ANALYSIS_SECONDARY and !feeds_analysis) {
    if (!analysis_source_warned) {
      Warning("Monitor %u: Analysis Source is Secondary but %s, so motion detection uses the main stream",
              id, type != FFMPEG ? "the source type is not FFmpeg" : "no SourceSecondPath is set");
      analysis_source_warned = true;
    }
  } else {
    analysis_source_warned = false;
  }

  if (secondary_stream) {
    const SecondaryStream::Config &running = secondary_stream->GetConfig();
    const bool same_stream = type == FFMPEG and running.path == config.path and running.user == config.user
                             and running.pass == config.pass and running.method == config.method;
    if (same_stream and (!feeds_analysis or secondary_stream->HasSink()))
      return;
    // A reload changed what the relay opens, took it away, or set Analysis
    // Source to Secondary on a relay that feeds no analysis
    secondary_stream->Stop();
    secondary_stream.reset();
    // For the same stream the socket stays, and its consumers with it: they
    // see the relay start again as they see a camera reconnect
    if (!same_stream)
      secondary_stream_socket.reset();
  }

  // Only a stream FfmpegCamera could open
  if (type != FFMPEG or second_path.empty())
    return;
  // The feed is made here and kept: on zmc's first call, or on the one after
  // a reload, both made while no capture, decode or analysis thread runs.
  // Without a relay it gets no frames, and without a lease it decodes none,
  // so motion detection stays on the main stream.
  if (!analysis_feed and feeds_analysis) {
    Info("Monitor %u: motion detection will use the secondary stream", id);
    analysis_feed = std::make_shared<AnalysisFeed>(id);
    UpdateFeedSettings();
  }
  if (!secondary_stream_socket) {
    secondary_stream_socket = zm::make_unique<StreamSocket>(
        id,
        stringtf("%s/stream_%u_secondary.sock", staticConfig.PATH_SOCKS.c_str(), id),
        StreamSocket::ConfigFromStatic());
    if (!secondary_stream_socket->Start()) {
      Error("Unable to start secondary stream socket for monitor %u", id);
      secondary_stream_socket.reset();
      return;
    }
  }
  secondary_stream = zm::make_unique<SecondaryStream>(id, config, secondary_stream_socket.get(),
                                                     analysis_feed);
  secondary_stream->Start();
}

void Monitor::SendStreamHealthEvent(uint16_t code, const std::string &message, int detail) {
  // A *_failed code records the active fault; any other (restored/resumed)
  // clears it for the snapshot. Recorded even when the socket is not up yet so
  // its first snapshot reflects a fault seen during startup.
  bool is_failure = (code == zm::stream_socket::kEventConnectionFailed
                     or code == zm::stream_socket::kEventPrimeCaptureFailed
                     or code == zm::stream_socket::kEventCaptureFailed);
  {
    std::lock_guard<std::mutex> lock(stream_event_mutex);
    if (is_failure) {
      stream_health_code = code;
      stream_health_message = message;
    } else {
      stream_health_code = 0;
      stream_health_message.clear();
    }
  }

  if (!stream_socket)
    return;  // health recorded above; a later snapshot will carry it

  zm::stream_socket::MonitorEvent ev;
  ev.code = code;
  ev.wall_clock_us = SystemClockMicros();
  ev.has_wall_clock = true;
  if (!message.empty())
    ev.message = message;
  if (detail != 0) {
    ev.detail = static_cast<uint32_t>(detail);
    ev.has_detail = true;
  }
  stream_socket->SendMonitorEvent(zm::stream_socket::BuildEvent(ev));
  RefreshStreamSnapshot();
}

int Monitor::OpenDecoder() {
  // Always a fresh decoder, which is also how hardware decoding gets retried.
  // A transient failure -- a GPU still resetting, a driver that finished
  // initialising after zmc started, a render node not yet permissioned --
  // would otherwise pin the monitor to software for the life of the process,
  // long after the hardware is healthy. Reconnects call PrimeCapture(), so
  // they are the natural retry point.
  CloseDecoder();

  if (!camera) return 0;

  AVStream *stream = camera->getVideoStream();
  if (!stream) {
    // Cameras that hand over images rather than packets -- LocalCamera, vlc,
    // vnc -- have nothing to decode.
    Debug(1, "No video stream to decode");
    return 0;
  }

  mVideoCodecContext = open_video_decoder(
      stream,
      decoder_name,
      decoder_hwaccel_name,
      decoder_hwaccel_device,
      options,
      name,
      decoder_hw_pix_fmt,
      decoder_hw_device_ctx);

  if (!mVideoCodecContext) {
    Error("Failed to open a decoder for monitor %s", name.c_str());
    return -1;
  }
  return 1;
}  // end int Monitor::OpenDecoder()

void Monitor::CloseDecoder() {
  // Order matters: the context holds a reference to the device, and its opaque
  // points at decoder_hw_pix_fmt. Free the context first so nothing can read
  // either afterwards.
  if (mVideoCodecContext) {
    avcodec_free_context(&mVideoCodecContext);
    mVideoCodecContext = nullptr;
  }
  if (decoder_hw_device_ctx) {
    av_buffer_unref(&decoder_hw_device_ctx);
    decoder_hw_device_ctx = nullptr;
  }
  decoder_hw_pix_fmt = AV_PIX_FMT_NONE;
}  // end void Monitor::CloseDecoder()

#if HAVE_LIBAVUTIL_HWCONTEXT_H && LIBAVCODEC_VERSION_CHECK(57, 107, 0, 107, 0)
AVBufferRef *Monitor::GetEncoderHWDeviceContext(AVHWDeviceType type, const std::string &device) {
  if (type == AV_HWDEVICE_TYPE_NONE) return nullptr;

  std::lock_guard<std::mutex> lck(encoder_hw_device_ctx_mutex);

  // One cached context per (type, device). A failed probe of another encoder
  // type never drops the one a previous probe created, so the device survives
  // for the monitor's life and is not reopened per event (refs #5300).
  auto key = std::make_pair(static_cast<int>(type), device);
  auto it = encoder_hw_device_ctxs.find(key);
  if (it == encoder_hw_device_ctxs.end()) {
    AVBufferRef *ctx = nullptr;
    int ret = av_hwdevice_ctx_create(&ctx, type,
        device.empty() ? nullptr : device.c_str(), nullptr, 0);
    if (ret < 0) {
      Error("Failed to create encoder hwdevice_ctx %s", av_make_error_string(ret).c_str());
      return nullptr;
    }
    Debug(1, "Created shared encoder hwdevice_ctx type %d device %s",
        static_cast<int>(type), device.c_str());
    it = encoder_hw_device_ctxs.emplace(key, ctx).first;
  }

  // Hand out a reference the caller owns; the cached context stays with us.
  return av_buffer_ref(it->second);
}  // end AVBufferRef *Monitor::GetEncoderHWDeviceContext()
#endif

int Monitor::PrimeCapture() {
  // Stop the decoder before tearing the codec context down. The decoder thread
  // holds a raw AVCodecContext* that CloseDecoder() below frees, and running it
  // against a dying context is unsafe. Equally important, on exit the decoder
  // thread releases the in-flight packet locks in decoder_queue (see
  // DecoderThread::Run). Without that, stale entries survive the reconnect and
  // create a permanent latency offset against the new codec context — the
  // analysis thread blocks on !packet->decoded for those packets and the
  // packetqueue fills to max_video_packet_count and stays there.
  if (decoder) {
    decoder->Stop();
    packetqueue.notify_all();  // wake the thread if it's blocked on wait_for
    decoder->Join();
  }
  // Safe now that the only thread holding this pointer has been joined.
  CloseDecoder();
  decoded_size = {};
  decoded_size_changed = false;

  // The new stream may carry a different audio codec, which the old decoder would reject.
  audio_detector.Close();
  audio_detector.TakePeak();

  int ret = camera->PrimeCapture();
  if (ret <= 0) return ret;
  if (SourceSizeChanged()) return -1;

  // After the camera, which is what produces the stream to decode from.
  if (OpenDecoder() < 0) return -1;

  if ( -1 != camera->getVideoStreamId() ) {
    video_stream_id = packetqueue.addStream();
  }

  if ( -1 != camera->getAudioStreamId() ) {
    audio_stream_id = packetqueue.addStream();
    packetqueue.addStream();
    shared_data->audio_frequency = camera->getFrequency();
    shared_data->audio_channels = camera->getChannels();
  } else {
    audio_stream_id = -1;
  }

  Debug(2, "Video stream id is %d, audio is %d, minimum_packets to keep in buffer %d",
        video_stream_id, audio_stream_id, pre_event_count);

  // The stream socket is served for every monitor; consumers connect on
  // demand and an idle socket costs nothing. The listener survives camera
  // reconnects - re-priming only refreshes stream parameters, which bumps
  // the protocol generation when they actually changed. zmc normally starts
  // it before the first connect (so startup faults are observable); this is
  // the fallback for the first successful prime.
  StartStreamSocket();
  StartSecondaryStream();
  if (stream_socket) {
    // Apply both streams in one step so a re-prime that changes audio and
    // video costs a single generation, and no consumer ever sees (or is handed
    // on connect) new audio paired with old video.
    //
    // Audio is announced whenever the camera has a decodable audio stream, not
    // only when record_audio is set: Capture() forwards audio packets to the
    // socket unconditionally, so a consumer needs the matching HELLO regardless
    // of whether ZM writes the audio to events. A stream the re-prime no longer
    // sees is passed as null and drops out of the announcement. Cameras that
    // hand us decoded images (V4L2, MJPEG over HTTP, VNC) have a video stream
    // with no codec id and produce no encoded packets; SetStreams treats that
    // as "no stream", so their socket carries lifecycle events only.
    AVStream *audioStream = (audio_stream_id >= 0) ? camera->getAudioStream() : nullptr;
    AVStream *videoStream = (video_stream_id >= 0) ? camera->getVideoStream() : nullptr;
    AVRational frame_rate = {0, 0};
    if (videoStream)
      frame_rate = videoStream->avg_frame_rate.num ? videoStream->avg_frame_rate
                                                   : videoStream->r_frame_rate;
    stream_socket->SetStreams(videoStream ? videoStream->codecpar : nullptr, frame_rate,
                              audioStream ? audioStream->codecpar : nullptr);
    // Priming succeeded: capture is healthy. Cache a current-status snapshot so
    // the first consumer to connect learns the state without waiting for a
    // transition.
    {
      std::lock_guard<std::mutex> lock(stream_event_mutex);
      stream_health_code = 0;
      stream_health_message.clear();
    }
    RefreshStreamSnapshot();
  }

  //Poller Thread
  if (onvif_event_listener || janus_enabled || RTSP2Web_enabled || use_Amcrest_API || Go2RTC_enabled) {
    if (!Poller) {
      Debug(1, "Creating unique poller thread");
      Poller = zm::make_unique<PollThread>(this);
    } else {
      Debug(1, "Starting existing poller thread");
      Poller->Start();
    }
  }

  if (decoding != DECODING_NONE) {
    if (!decoder_it) decoder_it = packetqueue.get_video_it(false);
    if (!decoder) {
      Debug(1, "Creating decoder thread");
      decoder = zm::make_unique<DecoderThread>(this);
    } else {
      Debug(1, "Restarting decoder thread");
      decoder->Start();
    }
  }

  Debug(1, "Done restarting decoder");
  if (!analysis_it) {
    Debug(1, "getting analysis_it");
    analysis_it = packetqueue.get_video_it(false);
  } else {
    Debug(1, "haveing analysis_it");
  }
  if (!analysis_thread) {
    Debug(1, "Starting an analysis thread for monitor (%d)", id);
    analysis_thread = zm::make_unique<AnalysisThread>(this);
  } else {
    Debug(1, "Restarting analysis thread for monitor (%d)", id);
    analysis_thread->Start();
  }
  return ret;
}  // end int Monitor::PrimeCapture()

int Monitor::PreCapture() const { return camera->PreCapture(); }
int Monitor::PostCapture() const { return camera->PostCapture(); }

int Monitor::Pause() {

  // Because the stream indexes may change we have to clear out the packetqueue
  if (decoder) decoder->Stop();

  if (analysis_thread) {
    analysis_thread->Stop();
    Debug(1, "Analysis stopped");
  }

  Debug(1, "Stopping packetqueue");
  // Wake everyone up
  packetqueue.stop();

  if (decoder) {
    Debug(1, "Joining decode");
    decoder->Join();

    if (convert_context) {
      sws_freeContext(convert_context);
      convert_context = nullptr;
    }
    // Do not reset last_write_index: the last captured image stays in shm so
    // that mode=single/thumbnails can still be served while paused.
  }
  if (analysis_thread) {
    Debug(1, "Joining analysis");
    analysis_thread->Join();
  }
  // After both joins: Ready() on the analysis thread reads it.
  if (decoder) decoding_image_count = 0;

  // Must close event before closing camera because it uses in_streams
  {
    std::lock_guard<std::mutex> close_lck(close_event_thread_mutex);
    if (close_event_thread.joinable()) {
      Debug(1, "Joining event thread");
      close_event_thread.join();
      Debug(1, "Joined event thread");
    }
  }
  {
    std::lock_guard<std::mutex> lck(event_mutex);
    if (event) {
      Info("%s: image_count:%d - Closing event %" PRIu64 ", shutting down", name.c_str(), shared_data->image_count.load(), event->Id());
      closeEvent();
      {
        std::lock_guard<std::mutex> close_lck(close_event_thread_mutex);
        if (close_event_thread.joinable()) close_event_thread.join();
      }
    }
  }
  // The decoder thread was joined at the top of Pause(), so nothing is using
  // the context any more. Release it with the camera rather than carrying a
  // decoder for a stream that is gone.
  CloseDecoder();

  if (camera) {
    camera->Close();
  }

  packetqueue.clear();
  // The next capture session's timestamps start over.
  dts_offset_ = 0;
  last_dts_.clear();
  last_dts_step_.clear();
  return 1;
} // end int Monitor::Pause()

int Monitor::Play() {
  int ret = camera->PrimeCapture();
  if (ret <= 0) return ret;
  if (SourceSizeChanged()) return -1;

  // Pause() released the decoder, so resuming has to open another. This is the
  // on-demand path: an unwatched monitor is paused and played again when
  // somebody looks at it, without ever going back through PrimeCapture().
  if (OpenDecoder() < 0) return -1;

  if ( -1 != camera->getVideoStreamId() ) {
    video_stream_id = packetqueue.addStream();
  }

  if ( -1 != camera->getAudioStreamId() ) {
    audio_stream_id = packetqueue.addStream();
    packetqueue.addStream();
    shared_data->audio_frequency = camera->getFrequency();
    shared_data->audio_channels = camera->getChannels();
  } else {
    audio_stream_id = -1;
  }

  Debug(2, "Video stream id is %d, audio is %d, minimum_packets to keep in buffer %d",
        video_stream_id, audio_stream_id, pre_event_count);
  if (decoding != DECODING_NONE) {
    Debug(1, "Starting decoder thread");
    decoder->Start();
  }
  Debug(1, "Restarting analysis thread");
  analysis_thread->Start();
  return 1;
} // end int Monitor::Play()

// Close can be called multiple times, for example before object delete, and then in the destructor.
int Monitor::Close() {
  Pause();

  if (Poller) {
    Poller->Stop();
    Debug(1, "Poller stopped");
  }
  if (onvif) {
    delete onvif;
    onvif = nullptr;
    if (shared_data) shared_data->onvif_status = 0;
  }

  // RTSP2Web teardown
  if (RTSP2Web_Manager) {
    delete RTSP2Web_Manager;
    RTSP2Web_Manager = nullptr;
  }

  // Go2RTC teardown
  if (Go2RTC_Manager) {
    delete Go2RTC_Manager;
    Go2RTC_Manager = nullptr;
  }

  // Janus Teardown
  if (Janus_Manager) {
    delete Janus_Manager;
    Janus_Manager = nullptr;
  }

  // stream_socket deliberately survives Close(): consumers keep their
  // connection across camera reconnects and observe them via generation
  // bumps when PrimeCapture() re-applies stream parameters. The cached
  // keyframe belongs to the capture session that just ended (its pts may be
  // ahead of what the next session produces), so drop it now rather than
  // prime a consumer that connects mid-reconnect with it.
  if (stream_socket)
    stream_socket->InvalidateKeyframe();
  // The next capture session brings its own camera time
  if (analysis_feed)
    analysis_feed->MainReset();

  return 1;
} // end Monitor::Close()

Monitor::Orientation Monitor::getOrientation() const { return orientation; }

// Wait for camera to get an image, and then assign it as the base reference image.
// So this should be done as the first task in the analysis thread startup.
// This function is deprecated.
void Monitor::get_ref_image() {
  Warning("get_ref_image is deprecated");

  if ( !analysis_it )
    analysis_it = packetqueue.get_video_it(true);

  ZMPacketLock packet_lock;
  while (
    (
      !( packet_lock = packetqueue.get_packet(analysis_it))
      or
      ( packet_lock.packet_->codec_type != AVMEDIA_TYPE_VIDEO )
      or
      ! packet_lock.packet_->image
    )
    and !zm_terminate) {

    Debug(1, "Waiting for capture daemon lastwriteindex(%d) lastwritetime(%" PRIi64 ")",
          shared_data->last_write_index.load(), static_cast<int64>(shared_data->last_write_time));
    if (packet_lock.packet_ and ! packet_lock.packet_->image) {
      packet_lock.unlock();
      // can't analyse it anyways, incremement
      packetqueue.increment_it(analysis_it, true);
    }
  }
  if (zm_terminate)
    return;

  std::shared_ptr<ZMPacket> packet = packet_lock.packet_;

  Debug(1, "get_ref_image: packet.stream %d ?= video_stream %d, packet image id %d packet image %p",
        packet->packet->stream_index, video_stream_id, packet->image_index, packet->image );
  // Might not have been decoded yet FIXME
  if (packet->image) {
    ref_image.Assign(width, height, camera->Colours(),
                     camera->SubpixelOrder(), packet->image->Buffer(), camera->ImageSize());
    Debug(2, "Have ref image about to unlock");
  } else {
    Debug(2, "Have no ref image about to unlock");
  }
}  // get_ref_image

std::vector<Group *> Monitor::Groups() {
  // At the moment, only load groups once.
  if (!groups.size()) {
    std::string sql = stringtf(
                        "SELECT `Id`, `ParentId`, `Name` FROM `Groups` WHERE `Groups`.`Id` IN "
                        "(SELECT `GroupId` FROM `Groups_Monitors` WHERE `MonitorId`=%d)", id);
    MYSQL_RES *result = zmDbFetch(sql);
    if (!result) {
      Error("Can't load groups: %s", mysql_error(&dbconn));
      return groups;
    }
    int n_groups = mysql_num_rows(result);
    Debug(1, "Got %d groups", n_groups);
    groups.reserve(n_groups);
    while (MYSQL_ROW dbrow = mysql_fetch_row(result)) {
      groups.push_back(new Group(dbrow));
    }
    if (mysql_errno(&dbconn)) {
      Error("Can't fetch row: %s", mysql_error(&dbconn));
    }
    mysql_free_result(result);
  }
  return groups;
} // end Monitor::Groups()

StringVector Monitor::GroupNames() {
  StringVector groupnames;
  for ( Group * g : Groups() ) {
    groupnames.push_back(g->Name());
    Debug(1, "Groups: %s", g->Name().c_str());
  }
  return groupnames;
} // end Monitor::GroupNames()

