/*
 * This file is part of the ZoneMinder Project.
 *
 * This file is free software; as a special exception the author gives
 * unlimited permission to copy and/or distribute it, with or without
 * modifications, as long as this notice is preserved.
 *
 * This program is distributed in the hope that it will be useful, but
 * WITHOUT ANY WARRANTY, to the extent permitted by law; without even the
 * implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 */

// Requests that anyone who can reach the RTSP port can send, against the server library
// that zm_rtsp_server uses. refs GHSA-7475-943v-c6h2

#include "zm_catch2.h"

#include "zm_config.h"

#if HAVE_RTSP_SERVER

#include "xop/H264Source.h"
#include "xop/RtspMessage.h"
#include "xop/RtspServer.h"

#include <arpa/inet.h>
#include <cstring>
#include <memory>
#include <netinet/in.h>
#include <string>
#include <sys/socket.h>
#include <sys/time.h>
#include <unistd.h>

namespace {

// Fills a buffer the way the server does, from a socket.
void Fill(xop::BufferReader &buffer, const std::string &text) {
  int fds[2];
  REQUIRE(socketpair(AF_UNIX, SOCK_STREAM, 0, fds) == 0);
  REQUIRE(write(fds[1], text.data(), text.size()) == static_cast<ssize_t>(text.size()));
  REQUIRE(buffer.Read(fds[0]) == static_cast<int>(text.size()));
  close(fds[0]);
  close(fds[1]);
}

class Client {
 public:
  explicit Client(uint16_t port) : fd_(socket(AF_INET, SOCK_STREAM, 0)) {
    timeval timeout = {5, 0};
    setsockopt(fd_, SOL_SOCKET, SO_RCVTIMEO, &timeout, sizeof(timeout));
    sockaddr_in addr = {};
    addr.sin_family = AF_INET;
    addr.sin_port = htons(port);
    addr.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    REQUIRE(connect(fd_, reinterpret_cast<sockaddr *>(&addr), sizeof(addr)) == 0);
  }
  ~Client() { close(fd_); }

  std::string Ask(const std::string &request) {
    REQUIRE(send(fd_, request.data(), request.size(), 0) == static_cast<ssize_t>(request.size()));
    char reply[8192];
    ssize_t size = recv(fd_, reply, sizeof(reply), 0);
    return size > 0 ? std::string(reply, size) : "";
  }

 private:
  int fd_;
};

bool Ok(const std::string &reply) { return reply.find("200 OK") != std::string::npos; }

const char kDescribe[] = "DESCRIBE rtsp://127.0.0.1/cam RTSP/1.0\r\nCSeq: 1\r\nAccept: application/sdp\r\n\r\n";

std::string Setup(const std::string &track, int cseq, const std::string &transport) {
  return "SETUP rtsp://127.0.0.1/cam/" + track + " RTSP/1.0\r\nCSeq: " + std::to_string(cseq)
         + "\r\nTransport: " + transport + "\r\n\r\n";
}

const char kUdp[] = "RTP/AVP;unicast;client_port=40000-40001";
const char kTcp[] = "RTP/AVP/TCP;unicast;interleaved=0-1";

}  // namespace

TEST_CASE("RTSP request with an Authorization header cut short", "[rtsp]") {
  // Each length of the text after "response=", up to a full one
  const std::string digest = "\"0123456789abcdef0123456789abcdef\"";
  for (size_t length = 0; length <= digest.size(); length++) {
    xop::BufferReader buffer;
    // No blank line at the end, so the header ends where the message does.
    Fill(buffer, "DESCRIBE rtsp://h/x RTSP/1.0\r\nCSeq: 1\r\nAuthorization: response="
         + digest.substr(0, length) + "\r\n");
    xop::RtspRequest request;
    INFO("length " << length);
    REQUIRE_NOTHROW(request.ParseRequest(&buffer));
    REQUIRE(request.GetAuthResponse() == (length >= 33 ? digest.substr(1, 32) : ""));
  }
}

TEST_CASE("RTSP track can be set up only once", "[rtsp]") {
  auto loop = std::make_shared<xop::EventLoop>();
  auto server = xop::RtspServer::Create(loop.get());
  uint16_t port = 0;
  for (uint16_t candidate = 28554; !port and candidate < 28654; candidate++) {
    if (server->Start("127.0.0.1", candidate)) port = candidate;
  }
  REQUIRE(port != 0);
  xop::MediaSession *session = xop::MediaSession::CreateNew("cam");
  session->AddSource(xop::channel_0, xop::H264Source::CreateNew());
  session->AddSource(xop::channel_1, xop::H264Source::CreateNew());
  server->AddSession(session);

  // The second one replaced the socket and the channel of the first, which the event loop
  // went on using after the connection was gone.
  for (const char *first : {kUdp, kTcp}) {
    for (const char *second : {kUdp, kTcp}) {
      INFO(first << " then " << second);
      Client client(port);
      REQUIRE(Ok(client.Ask(kDescribe)));
      REQUIRE(Ok(client.Ask(Setup("track0", 2, first))));
      REQUIRE_FALSE(Ok(client.Ask(Setup("track0", 3, second))));
      // The other track is still free
      REQUIRE(Ok(client.Ask(Setup("track1", 4, first))));
    }
  }
  server->Stop();
}

#endif  // HAVE_RTSP_SERVER
