/*
 * This file is part of the ZoneMinder Project. See AUTHORS file for Copyright information
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation; either version 2 of the License, or (at your
 * option) any later version.
 */

#include "zm_catch2.h"

#include "zm_config.h"

#if HAVE_RTSP_SERVER

#include "xop/RtspMessage.h"
#include "xop/rtsp.h"

#include <algorithm>
#include <string>
#include <sys/socket.h>
#include <unistd.h>

namespace {

// Hands text to the parser the way the server does, read from a socket.
bool Parse(xop::RtspRequest &request, const std::string &text) {
  int fds[2];
  REQUIRE(socketpair(AF_UNIX, SOCK_STREAM, 0, fds) == 0);
  xop::BufferReader buffer;
  size_t sent = 0;
  while (sent < text.size()) {
    // One read takes at most 4096 bytes
    size_t len = std::min<size_t>(4096, text.size() - sent);
    REQUIRE(write(fds[1], text.data() + sent, len) == static_cast<ssize_t>(len));
    REQUIRE(buffer.Read(fds[0]) == static_cast<int>(len));
    sent += len;
  }
  close(fds[0]);
  close(fds[1]);
  return request.ParseRequest(&buffer);
}

std::string Describe(const std::string &url) {
  return "DESCRIBE " + url + " RTSP/1.0\r\nCSeq: 2\r\nAccept: application/sdp\r\n\r\n";
}

class TestRtsp : public xop::Rtsp {
 public:
  std::string Ip() const { return rtsp_url_info_.ip; }
  uint16_t Port() const { return rtsp_url_info_.port; }
  std::string Suffix() const { return rtsp_url_info_.suffix; }
};

}  // namespace

TEST_CASE("RTSP request url is split into address and stream", "[zm_rtsp_server]") {
  struct Case { std::string url, ip, suffix; };
  const Case c = GENERATE(
      Case{"rtsp://host:8554/cam1", "host", "cam1"},
      Case{"rtsp://host/cam1", "host", "cam1"},
      Case{"rtsp://host:8554/cam1/track0?token=a.b-c_d", "host", "cam1/track0?token=a.b-c_d"},
      Case{"rtsp://[::1]:8554/cam1", "[::1]:8554", "cam1"},
      // The colon belongs to the query, not to a port
      Case{"rtsp://host/cam1?username=a:5/b", "host", "cam1?username=a:5/b"});

  xop::RtspRequest request;
  REQUIRE(Parse(request, Describe(c.url)));
  REQUIRE(request.GotAll());
  REQUIRE(request.GetMethod() == xop::RtspRequest::DESCRIBE);
  REQUIRE(request.GetCSeq() == 2);
  REQUIRE(request.GetRtspUrl() == c.url);
  REQUIRE(request.GetIp() == c.ip);
  REQUIRE(request.GetRtspUrlSuffix() == c.suffix);
}

TEST_CASE("RTSP request without a usable url is refused", "[zm_rtsp_server]") {
  const std::string url = GENERATE("http://host/cam1", "rtsp://host", "rtsp://host:8554", "rtsp://host/", "rtsp:///cam1", "x");
  xop::RtspRequest request;
  REQUIRE_FALSE(Parse(request, Describe(url)));
}

// Each part of the request line used to be copied into a fixed size buffer on the
// stack with no length limit, before the client had logged in.
TEST_CASE("RTSP request keeps parts longer than the old fixed size buffers", "[zm_rtsp_server]") {
  const std::string url = GENERATE(
      "rtsp://host:8554/cam1?token=" + std::string(300, 'a'),
      "rtsp://host:8554/cam1?token=" + std::string(900, 'a'),
      "rtsp://host/cam1?token=" + std::string(100, 'a'),
      "rtsp://" + std::string(100, 'h') + ":8554/cam1");
  xop::RtspRequest request;
  REQUIRE(Parse(request, Describe(url)));
  REQUIRE(request.GotAll());
  REQUIRE(request.GetRtspUrl() == url);
}

TEST_CASE("RTSP request with an oversized request line is refused", "[zm_rtsp_server]") {
  const std::string text = GENERATE(
      Describe("rtsp://host:8554/cam1?token=" + std::string(1500, 'a')),
      std::string(3000, 'M') + " rtsp://host:8554/cam1 RTSP/1.0\r\nCSeq: 2\r\n\r\n",
      "OPTIONS rtsp://host:8554/cam1 " + std::string(3000, 'V') + "\r\nCSeq: 2\r\n\r\n",
      Describe("rtsp://" + std::string(20000, 'h') + "/cam1"));
  xop::RtspRequest request;
  REQUIRE_FALSE(Parse(request, text));
}

TEST_CASE("RTSP request with a long method or version does not overflow", "[zm_rtsp_server]") {
  xop::RtspRequest bad_method;
  REQUIRE_FALSE(Parse(bad_method, std::string(500, 'M') + " rtsp://host:8554/cam1 RTSP/1.0\r\nCSeq: 2\r\n\r\n"));

  xop::RtspRequest long_version;
  REQUIRE(Parse(long_version, "OPTIONS rtsp://host:8554/cam1 " + std::string(500, 'V') + "\r\nCSeq: 2\r\n\r\n"));
  REQUIRE(long_version.GetMethod() == xop::RtspRequest::OPTIONS);
}

TEST_CASE("RTSP push url is split without a length limit", "[zm_rtsp_server]") {
  TestRtsp rtsp;
  REQUIRE(rtsp.ParseRtspUrl("rtsp://host:8554/" + std::string(300, 's')));
  REQUIRE(rtsp.Ip() == "host");
  REQUIRE(rtsp.Port() == 8554);
  REQUIRE(rtsp.Suffix() == std::string(300, 's'));

  REQUIRE(rtsp.ParseRtspUrl("rtsp://" + std::string(300, 'h') + "/live"));
  REQUIRE(rtsp.Ip() == std::string(300, 'h'));
  REQUIRE(rtsp.Port() == 554);

  REQUIRE_FALSE(rtsp.ParseRtspUrl("rtsp"));
}

#endif  // HAVE_RTSP_SERVER
