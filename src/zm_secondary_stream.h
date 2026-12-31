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

#ifndef ZM_SECONDARY_STREAM_H
#define ZM_SECONDARY_STREAM_H

#include "zm_ffmpeg.h"
#include "zm_time.h"

#include <atomic>
#include <chrono>
#include <condition_variable>
#include <memory>
#include <mutex>
#include <string>
#include <thread>

class StreamSocket;

// Receives the secondary stream's video as it is relayed, so zmc can decode it
// for motion detection (Analysis Source = Secondary). Called on the relay
// thread.
class SecondaryStreamSink {
 public:
  virtual ~SecondaryStreamSink() = default;
  // The relay opened the camera stream, or announced it again after the
  // camera's clock jumped. par is only valid during the call.
  virtual void StreamOpened(const AVCodecParameters *par, AVRational time_base) = 0;
  // A video packet and the wall-clock time it was read. Only valid during the
  // call; a sink that keeps it takes its own reference.
  virtual void StreamPacket(const AVPacket *packet, SystemTimePoint received) = 0;
  virtual void StreamClosed() = 0;
  // While true the relay keeps the camera stream open with no consumer
  // connected to the socket.
  virtual bool Wanted(std::chrono::steady_clock::time_point now) const = 0;
};

// A monitor's SecondPath (usually the camera's low-resolution sub stream),
// relayed as the camera sends it on a stream socket of its own, so a consumer
// that wants a smaller picture connects to that socket instead of the main
// one. The socket speaks the same protocol as the main one.
//
// The relay never touches the packet queue, events or recording, and decodes
// nothing. It opens the camera stream when the first consumer connects to the
// socket and closes it once the socket has had no consumer for `linger`, so a
// monitor nobody watches at low resolution costs no camera session.
//
// With a sink, the video goes to the sink as well, and the sink wanting it
// counts as demand just as a connected consumer does.
class SecondaryStream {
 public:
  struct Config {
    std::string path;            // Monitors.SecondPath
    std::string user;            // the monitor's, used when path has none
    std::string pass;
    std::string method = "rtpRtsp";  // the monitor's Method, for RTSP transport
    // Protocols FFmpeg may use. SecondPath is set by whoever can edit the
    // monitor, so this keeps zmc from opening file:, pipe: and the like.
    std::string protocol_whitelist = "rtsp,rtsps,rtp,srtp,udp,tcp,tls,http,https,httpproxy,crypto";
    std::chrono::milliseconds linger = std::chrono::seconds(30);
    std::chrono::milliseconds poll_interval = std::chrono::milliseconds(100);
    // Wait before the first retry of a stream that failed; doubles up to 30 s.
    std::chrono::milliseconds retry_delay = std::chrono::seconds(1);
    // A stream that delivers no packet for this long has failed.
    std::chrono::milliseconds read_timeout = std::chrono::seconds(10);
    // A stream that delivered packets for less than this before it failed is
    // retried with the growing delay, as one that will not open is.
    std::chrono::milliseconds stable_after = std::chrono::seconds(10);
  };

  // socket must outlive this object.
  SecondaryStream(unsigned int monitor_id, Config config, StreamSocket *socket,
                  std::shared_ptr<SecondaryStreamSink> sink = nullptr);
  ~SecondaryStream();
  SecondaryStream(const SecondaryStream &) = delete;
  SecondaryStream &operator=(const SecondaryStream &) = delete;

  void Start();
  // Interrupts a blocking open or read; returns once the thread has exited.
  void Stop();
  bool IsRunning() const { return thread_.joinable(); }
  const Config &GetConfig() const { return config_; }
  // Its video is handed to a sink as well as the socket.
  bool HasSink() const { return sink_ != nullptr; }

  // The camera stream is open and being relayed.
  bool IsOpen() const { return open_; }
  // Times the camera stream has been opened.
  uint64_t Opens() const { return opens_; }

  // pts in the stream's time base to AV_TIME_BASE_Q, keeping AV_NOPTS_VALUE.
  static int64_t RescalePts(int64_t pts, AVRational time_base);

 private:
  enum class Ended { Stopped, Idle, Failed };

  void Run();
  // A consumer is connected or the sink wants the stream.
  bool Wanted() const;
  bool Open();
  void Close();
  // Reads until an error, EOF, Stop() or the socket has been idle for linger.
  Ended Relay();
  // Publishes the snapshot new consumers get, and an EVENT for connected ones
  // when code is not 0.
  void Report(uint16_t code, const std::string &message);
  // Sleeps up to delay, returning early on Stop().
  void Wait(std::chrono::milliseconds delay);
  void SetDeadline(std::chrono::milliseconds from_now);
  // Nobody has been connected for linger. Looks at the socket at most once a
  // poll_interval. Relay thread only.
  bool IdleExpired();
  static int InterruptCallback(void *opaque);

  unsigned int monitor_id_;
  Config config_;
  std::string masked_path_;
  StreamSocket *socket_;
  std::shared_ptr<SecondaryStreamSink> sink_;

  std::thread thread_;
  std::atomic<bool> stop_{false};
  std::atomic<bool> open_{false};
  std::atomic<uint64_t> opens_{0};
  std::atomic<int64_t> deadline_ns_{0};  // steady_clock, for the interrupt callback
  std::atomic<bool> timed_out_{false};   // the callback ended a read at the deadline
  std::mutex wait_mutex_;
  std::condition_variable wait_cv_;

  AVFormatContext *format_context_ = nullptr;
  int video_index_ = -1;
  int audio_index_ = -1;
  int64_t last_video_pts_ = AV_NOPTS_VALUE;
  // Relay() state, also read by the interrupt callback, which FFmpeg calls on
  // the relay thread from inside a read
  bool relaying_ = false;
  bool idle_ = false;
  bool idle_expired_ = false;
  std::chrono::steady_clock::time_point idle_since_;
  std::chrono::steady_clock::time_point idle_checked_;
  // From the first packet of the last Relay() to its last
  std::chrono::steady_clock::duration delivered_for_{};
  uint16_t health_code_ = 0;       // 0 healthy, else the fault last reported
  std::string health_message_;
};

#endif  // ZM_SECONDARY_STREAM_H
