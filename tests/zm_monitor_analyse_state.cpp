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

#include "zm_config.h"
#include "zm_image.h"
#include "zm_monitor.h"

#include <cstring>

namespace {

void EnsureConfig() {
  if (!config.font_file_location) config.font_file_location = "";
  if (!config.event_close_mode) config.event_close_mode = "idle";
}

class StateMonitor : public Monitor {
 public:
  using Data = SharedData;
  explicit StateMonitor(SharedData *data) : Monitor() { shared_data = data; }
  ~StateMonitor() { shared_data = nullptr; }
};

class MaxFpsMonitor : public Monitor {
 public:
  MaxFpsMonitor(const std::string &source, double analysis_limit = 0, int event_frames = 0) {
    EnsureConfig();
    type = FFMPEG;
    path = source;
    videowriter = PASSTHROUGH;
    capture_delay = alarm_capture_delay = Milliseconds(200);
    analysis_fps_limit = analysis_limit;
    alarm_frame_count = 1;
    pre_event_count = post_event_count = event_frames;
    shared_data = &data;
    data.capture_fps = 25;
    data.analysing = ANALYSING_ALWAYS;
    data.recording = RECORDING_NONE;
    data.state = IDLE;
    data.signal = last_signal = true;
    trigger_data = &trigger;
    trigger.trigger_state = TriggerState::TRIGGER_CANCEL;
    analysis_image = ANALYSISIMAGE_FULLCOLOUR;
    decoding = DECODING_ALWAYS;
    camera_width = camera_height = 16;
    image_buffer_count = 1;
    image_buffer.push_back(&capture_image);
    analysis_image_buffer.push_back(&alarm_image);
    image_pixelformats = &pixel_format;
    shared_timestamps = &timestamp;
    mVideoCodecContext = avcodec_alloc_context3(nullptr);
    REQUIRE(mVideoCodecContext);
    video_stream_id = packetqueue.addStream();
    packetqueue.setKeepKeyframes(true);
    decoder_it = packetqueue.get_video_it(false);
    analysis_it = packetqueue.get_video_it(false);
  }

  ~MaxFpsMonitor() {
    image_buffer.clear();
    analysis_image_buffer.clear();
    shared_data = nullptr;
    trigger_data = nullptr;
  }

  void QueueFrame(int index) {
    auto packet = std::make_shared<ZMPacket>();
    packet->image_index = index;
    packet->codec_type = AVMEDIA_TYPE_VIDEO;
    packet->packet->stream_index = video_stream_id;
    packet->keyframe = (index % 25 == 0);
    packet->timestamp = start + Milliseconds(index * 40);
    packet->in_frame.reset(av_frame_alloc());
    REQUIRE(packet->in_frame);
    packet->in_frame->format = AV_PIX_FMT_GRAY8;
    packet->in_frame->width = camera_width;
    packet->in_frame->height = camera_height;
    REQUIRE(av_frame_get_buffer(packet->in_frame.get(), 0) == 0);
    std::memset(packet->in_frame->data[0], 0, packet->in_frame->linesize[0] * camera_height);
    REQUIRE(packetqueue.queuePacket(packet));
    REQUIRE(Decode());
  }

  void SetPacketCount(int offset) { analysis_image_count = offset; }
  int PublishedFrames() const { return decoding_image_count; }
  int MotionDetections() const { return motion_frame_count; }
  void DisableMotionDetection() { data.analysing = ANALYSING_NONE; }

  SystemTimePoint PreEventStart() {
    auto *event_start = packetqueue.get_event_start_packet_it(*analysis_it, PreEventWalkBack());
    const auto result = (**event_start)->timestamp;
    packetqueue.free_it(event_start);
    return result;
  }

  const SystemTimePoint start = std::chrono::system_clock::now();

 private:
  SharedData data{};
  TriggerData trigger{};
  Image capture_image;
  Image alarm_image;
  AVPixelFormat pixel_format = AV_PIX_FMT_NONE;
  struct timeval timestamp{};
};

}  // namespace

// MotionFrameSkip is the number of frames skipped between detections, so
// analysis runs on every (skip+1)th frame. Using capture/limit as the skip
// analysed 30fps at 7.5fps for a 10fps limit.
TEST_CASE("Monitor::AnalysisFrameSkip analyses at the requested rate", "[Monitor][analyse]") {
  REQUIRE(Monitor::AnalysisFrameSkip(30.0, 10.0) == 2);
  REQUIRE(Monitor::AnalysisFrameSkip(10.0, 10.0) == 0);
  REQUIRE(Monitor::AnalysisFrameSkip(25.0, 5.0) == 4);
  // measured fps jitters around the nominal rate
  REQUIRE(Monitor::AnalysisFrameSkip(29.97, 10.0) == 2);
  REQUIRE(Monitor::AnalysisFrameSkip(30.4, 10.0) == 2);
  // asking for more than is captured, or no limit, never skips
  REQUIRE(Monitor::AnalysisFrameSkip(5.0, 10.0) == 0);
  REQUIRE(Monitor::AnalysisFrameSkip(0.0, 10.0) == 0);
  REQUIRE(Monitor::AnalysisFrameSkip(30.0, 0.0) == 0);
}

// The time based close fired for every frame in the boundary second, and not
// at all when no frame landed on that exact second (slow cameras).
TEST_CASE("Monitor::TimeSectionCrossed fires once per boundary", "[Monitor][analyse]") {
  REQUIRE(Monitor::TimeSectionCrossed(599, 600, 600));
  REQUIRE_FALSE(Monitor::TimeSectionCrossed(600, 600, 600));
  REQUIRE_FALSE(Monitor::TimeSectionCrossed(600, 601, 600));
  REQUIRE_FALSE(Monitor::TimeSectionCrossed(-1, 600, 600));
  // one frame every 5s skips over the boundary second
  REQUIRE(Monitor::TimeSectionCrossed(595, 605, 600));
  REQUIRE_FALSE(Monitor::TimeSectionCrossed(605, 610, 600));
}

// The pre-alarm count was a static of Event, shared by every monitor of a zmc
// process (a multi-input capture card runs several analysis threads).
TEST_CASE("Monitor pre-alarm count is per monitor", "[Monitor][analyse]") {
  EnsureConfig();
  StateMonitor::Data da = {}, db = {};
  StateMonitor a(&da), b(&db);
  a.EmptyPreAlarmFrames();
  b.EmptyPreAlarmFrames();

  a.AddPreAlarmFrame();
  a.AddPreAlarmFrame();
  REQUIRE(a.PreAlarmCount() == 2);
  REQUIRE(b.PreAlarmCount() == 0);

  b.EmptyPreAlarmFrames();
  REQUIRE(a.PreAlarmCount() == 2);
  a.EmptyPreAlarmFrames();
}

// A trigger turned off or a signal loss leaves PREALARM without emptying the
// count, so the first alarmed frame afterwards went straight to ALARM.
TEST_CASE("Monitor::ClearAlarmTracking drops partial alarm progress", "[Monitor][analyse]") {
  EnsureConfig();
  StateMonitor::Data d = {};
  StateMonitor m(&d);
  m.EmptyPreAlarmFrames();
  m.AddPreAlarmFrame();
  m.AddPreAlarmFrame();
  m.ClearAlarmTracking();
  REQUIRE(m.PreAlarmCount() == 0);
}

// MaxFPS on a network camera: frames are dropped after decoding so the
// camera's own rate no longer backs up behind a sleep in zmc.
TEST_CASE("Monitor::FrameDue keeps MaxFPS frames of a faster source", "[Monitor][maxfps]") {
  const SystemTimePoint t0 = SystemTimePoint(Seconds(1000));
  const Microseconds delay = Microseconds(200000);  // 5 fps

  SECTION("no limit passes everything") {
    SystemTimePoint due{};
    for (int i = 0; i < 10; i++)
      REQUIRE(Monitor::FrameDue(t0 + Microseconds(i * 40000), due, Microseconds(0)));
  }
  SECTION("25 fps source at 5 fps keeps every fifth frame") {
    SystemTimePoint due{};
    int kept = 0;
    for (int i = 0; i < 250; i++)
      if (Monitor::FrameDue(t0 + Microseconds(i * 40000), due, delay)) kept++;
    REQUIRE(kept == 50);
  }
  SECTION("jitter on the source does not lose frames or drift") {
    SystemTimePoint due{};
    int kept = 0;
    for (int i = 0; i < 250; i++) {
      const int jitter = (i % 3 - 1) * 4000;  // +-4 ms
      if (Monitor::FrameDue(t0 + Microseconds(i * 40000 + jitter), due, delay)) kept++;
    }
    REQUIRE(kept == 50);
  }
  SECTION("a source slower than the limit keeps every frame") {
    SystemTimePoint due{};
    for (int i = 0; i < 20; i++)
      REQUIRE(Monitor::FrameDue(t0 + Microseconds(i * 500000), due, delay));
  }
  SECTION("a stall does not release a burst afterwards") {
    SystemTimePoint due{};
    REQUIRE(Monitor::FrameDue(t0, due, delay));
    const SystemTimePoint later = t0 + Seconds(10);
    REQUIRE(Monitor::FrameDue(later, due, delay));
    REQUIRE_FALSE(Monitor::FrameDue(later + Microseconds(40000), due, delay));
  }
  SECTION("a clock step back does not hold frames") {
    SystemTimePoint due{};
    REQUIRE(Monitor::FrameDue(t0 + Seconds(100), due, delay));
    REQUIRE(Monitor::FrameDue(t0, due, delay));
  }
}

TEST_CASE("Monitor::MaxFPSByDropping applies only to network Ffmpeg sources", "[Monitor][maxfps]") {
  const std::string url = "rtsp://camera/stream";
  REQUIRE(Monitor::MaxFPSByDropping(Monitor::FFMPEG, Monitor::PASSTHROUGH, url));
  REQUIRE(Monitor::MaxFPSByDropping(Monitor::FFMPEG, Monitor::DISABLED, "http://camera/mjpeg"));
  REQUIRE_FALSE(Monitor::MaxFPSByDropping(Monitor::FFMPEG, Monitor::ENCODE, url));
  REQUIRE_FALSE(Monitor::MaxFPSByDropping(Monitor::FFMPEG, Monitor::PASSTHROUGH, "v4l2:///dev/video0"));
  REQUIRE_FALSE(Monitor::MaxFPSByDropping(Monitor::FFMPEG, Monitor::PASSTHROUGH, "V4L2:///dev/video0"));
  REQUIRE_FALSE(Monitor::MaxFPSByDropping(Monitor::LOCAL, Monitor::PASSTHROUGH, "/dev/video0"));
  REQUIRE_FALSE(Monitor::MaxFPSByDropping(Monitor::FILE, Monitor::PASSTHROUGH, "/image.jpg"));
  REQUIRE_FALSE(Monitor::MaxFPSByDropping(Monitor::REMOTE, Monitor::PASSTHROUGH, url));
  REQUIRE_FALSE(Monitor::MaxFPSByDropping(Monitor::LIBCURL, Monitor::PASSTHROUGH, url));
  REQUIRE_FALSE(Monitor::MaxFPSByDropping(Monitor::VNC, Monitor::PASSTHROUGH, url));
}

TEST_CASE("Motion analysis follows the kept MaxFPS frames at every packet offset", "[Monitor][maxfps]") {
  for (const int offset : {0, 1, 2}) {
    for (const double analysis_limit : {5.0, 2.0}) {
      CAPTURE(offset, analysis_limit);
      MaxFpsMonitor monitor("rtsp://camera/stream", analysis_limit);
      monitor.SetPacketCount(offset);
      for (int index = 0; index <= 250; ++index) {
        monitor.QueueFrame(index);
        REQUIRE(monitor.Analyse());
      }
      CHECK(monitor.PublishedFrames() == 51);
      CHECK(monitor.MotionDetections() == (analysis_limit == 5 ? 50 : 17));
    }
  }
}

TEST_CASE("MaxFPS preserves the pre-event duration for a faster camera", "[Monitor][maxfps]") {
  MaxFpsMonitor monitor("rtsp://camera/stream", 0, 25);
  monitor.DisableMotionDetection();
  for (int index = 0; index < 250; ++index) {
    monitor.QueueFrame(index);
    REQUIRE(monitor.Analyse());
  }
  monitor.QueueFrame(250);
  CHECK(FPSeconds(monitor.PreEventStart() - monitor.start).count() == 5.0);
}

TEST_CASE("MaxFPS preserves the post-event duration for a faster camera", "[Monitor][maxfps]") {
  MaxFpsMonitor monitor("rtsp://camera/stream", 0, 25);
  monitor.DisableMotionDetection();
  monitor.ForceAlarmOn(1, "test", "");
  monitor.QueueFrame(0);
  REQUIRE(monitor.Analyse());
  REQUIRE(monitor.GetState() == Monitor::ALARM);
  monitor.CancelForced();

  int first_idle = 0;
  for (int index = 1; index <= 130; ++index) {
    monitor.QueueFrame(index);
    REQUIRE(monitor.Analyse());
    if (monitor.GetState() == Monitor::IDLE) {
      first_idle = index;
      break;
    }
  }
  CHECK(first_idle == 126);
}

TEST_CASE("MaxFPS keeps capture pacing for local Ffmpeg files", "[Monitor][maxfps]") {
  for (const auto *path : {"/var/videos/loop.mp4", "clips/loop.mp4", "file:///var/videos/loop.mp4"}) {
    CAPTURE(path);
    MaxFpsMonitor monitor(path);
    CHECK_FALSE(monitor.MaxFPSByDropping());
    monitor.QueueFrame(0);
    monitor.QueueFrame(1);
    CHECK(monitor.PublishedFrames() == 2);
  }
}

// An event that rolls over on a packet carrying no score (an audio packet, or
// a video frame skipped by the analysis fps limit) reopened as "Continuous"
// even though the alarm was still in progress.
TEST_CASE("Monitor::EventCauseForOpen keeps the alarm cause on a no-score packet", "[Monitor][analyse]") {
  REQUIRE(Monitor::EventCauseForOpen("Motion: Z1", "Motion: Z1", Monitor::ALARM) == "Motion: Z1");
  REQUIRE(Monitor::EventCauseForOpen("", "Motion: Z1", Monitor::ALARM) == "Motion: Z1");
  REQUIRE(Monitor::EventCauseForOpen("", "Motion: Z1", Monitor::IDLE) == "Continuous");
  REQUIRE(Monitor::EventCauseForOpen("", "", Monitor::ALARM) == "Continuous");
  REQUIRE(Monitor::EventCauseForOpen("Signal: Reacquired", "Motion: Z1", Monitor::ALARM) == "Signal: Reacquired");
}

// After signal loss the reference image is stale. It must be re-seeded on
// reacquire for every recording mode that analyses, not only Record.
TEST_CASE("Monitor::ReacquireNeedsRefReset follows analysing, not recording", "[Monitor][analyse]") {
  REQUIRE(Monitor::ReacquireNeedsRefReset(Monitor::ANALYSING_ALWAYS));
  REQUIRE_FALSE(Monitor::ReacquireNeedsRefReset(Monitor::ANALYSING_NONE));
}
