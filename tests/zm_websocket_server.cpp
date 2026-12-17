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
#include "zm_monitor.h"
#include "zm_websocket.h"

#include <chrono>
#include <cstdint>
#include <fcntl.h>
#include <functional>
#include <string>
#include <sys/socket.h>
#include <thread>
#include <unistd.h>
#include <vector>

// Reaches the server's per-client read and write paths without a listening
// socket, monitor daemon or TLS: the client's fd is one end of a socketpair.
namespace zm {
class MonitorWebSocketServerTestPeer {
 public:
  using Client = MonitorWebSocketServer::Client;
  static bool HandleRead(MonitorWebSocketServer *server, Client *client) { return server->handleRead(client); }
  static void FlushQueued(MonitorWebSocketServer *server, std::vector<Client> *clients) {
    server->flushQueued(clients);
  }
  static void BroadcastStatus(MonitorWebSocketServer *server, std::vector<Client> *clients) {
    server->broadcastStatus(clients, std::chrono::steady_clock::now());
  }
  static void BroadcastStreams(MonitorWebSocketServer *server, std::vector<Client> *clients) {
    server->broadcastStreams(clients, std::chrono::steady_clock::now());
  }
  static void EnforceAuthentication(MonitorWebSocketServer *server, std::vector<Client> *clients,
                                    TimePoint now) {
    server->enforceAuthentication(clients, now);
  }
  // Accepts credentials whose token, auth hash or password is "good" as user
  // 42, refuses "forbidden" with 403, and anything else with 401.
  static void FakeCredentials(MonitorWebSocketServer *server) {
    server->authenticate_ = [](const websocket::Credentials &c, const std::string &, const std::string &,
                               int *http_status) {
      const std::string presented = c.token_given ? c.token : (!c.auth_hash.empty() ? c.auth_hash : c.password);
      if (presented == "good") return 42;
      *http_status = (presented == "forbidden") ? 403 : 401;
      return 0;
    };
  }
  static void DropStalledWriters(MonitorWebSocketServer *server, std::vector<Client> *clients, TimePoint now) {
    server->dropStalledWriters(clients, now);
  }
  static bool QueueRaw(MonitorWebSocketServer *server, Client *client, std::string payload) {
    return server->queueRaw(client, std::move(payload));
  }
  static void SetViewerAllowed(MonitorWebSocketServer *server, std::function<bool(int, int64_t)> check) {
    server->viewer_allowed_ = std::move(check);
  }
};
}  // namespace zm

namespace {
using Peer = zm::MonitorWebSocketServerTestPeer;
using zm::MonitorWebSocketServer;
using zm::websocket::kMaxMessageSize;
using zm::websocket::kMaxRecvBuffer;

// A masked client frame of any length: first byte (FIN, opcode), then payload.
std::string ClientFrame(uint8_t first, const std::string &payload) {
  static const char kMask[4] = {0x11, 0x22, 0x33, 0x44};
  std::string frame;
  frame.push_back(static_cast<char>(first));
  if (payload.size() < 126) {
    frame.push_back(static_cast<char>(0x80 | payload.size()));
  } else if (payload.size() <= 0xffff) {
    frame.push_back(static_cast<char>(0x80 | 126));
    frame.push_back(static_cast<char>(payload.size() >> 8));
    frame.push_back(static_cast<char>(payload.size() & 0xff));
  } else {
    frame.push_back(static_cast<char>(0x80 | 127));
    for (int shift = 56; shift >= 0; shift -= 8) {
      frame.push_back(static_cast<char>((static_cast<uint64_t>(payload.size()) >> shift) & 0xff));
    }
  }
  frame.append(kMask, 4);
  for (size_t i = 0; i < payload.size(); ++i) {
    frame.push_back(static_cast<char>(payload[i] ^ kMask[i % 4]));
  }
  return frame;
}

// One connected client: fds[0] is the server's non-blocking end, fds[1] the peer's.
struct Connection {
  int fds[2] = {-1, -1};
  Peer::Client client{-1};

  Connection() {
    REQUIRE(socketpair(AF_UNIX, SOCK_STREAM, 0, fds) == 0);
    REQUIRE(fcntl(fds[0], F_SETFL, fcntl(fds[0], F_GETFL, 0) | O_NONBLOCK) == 0);
    client.fd = fds[0];
  }
  ~Connection() {
    if (client.fd >= 0) close(client.fd);
    if (fds[1] >= 0) close(fds[1]);
  }
  void PeerSend(const std::string &data) const {
    REQUIRE(::write(fds[1], data.data(), data.size()) == static_cast<ssize_t>(data.size()));
  }
};

bool QueuedTextContains(const Peer::Client &client, size_t index, const std::string &text) {
  if (index >= client.send_queue.size()) return false;
  const std::string &data = client.send_queue[index].data;
  return !data.empty() && (static_cast<uint8_t>(data[0]) == 0x81) && (data.find(text) != std::string::npos);
}
}  // namespace

TEST_CASE("Websocket handshake request is found ahead of pipelined frames") {
  using zm::websocket::HandshakeScan;
  using zm::websocket::ScanHandshakeRequest;
  const std::string request = "GET / HTTP/1.1\r\nHost: x\r\n\r\n";
  size_t size = 0;

  REQUIRE(ScanHandshakeRequest("GET / HTTP/1.1\r\nHost:", 16384, &size) == HandshakeScan::kIncomplete);
  REQUIRE(ScanHandshakeRequest(request, 16384, &size) == HandshakeScan::kComplete);
  REQUIRE(size == request.size());

  // Frames sent with the request may take the buffer past the limit.
  REQUIRE(ScanHandshakeRequest(request + std::string(20000, 'x'), 16384, &size) == HandshakeScan::kComplete);
  REQUIRE(size == request.size());

  // The request itself must end within the limit.
  REQUIRE(ScanHandshakeRequest(std::string(16384, 'x'), 16384, &size) == HandshakeScan::kTooLarge);
  REQUIRE(ScanHandshakeRequest(std::string(16380, 'x') + "\r\n\r\n", 16384, &size) == HandshakeScan::kComplete);
  REQUIRE(ScanHandshakeRequest(std::string(16381, 'x') + "\r\n\r\n", 16384, &size) == HandshakeScan::kTooLarge);
}

TEST_CASE("Websocket server handles a largest-size frame with a ping sent after it") {
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Connection conn;
  conn.client.handshake_complete = true;
  // A previous read stopped with one full frame buffered; the ping is still in the socket.
  conn.client.recv_buffer = ClientFrame(0x81, std::string(kMaxMessageSize, 'x'));
  REQUIRE(conn.client.recv_buffer.size() == kMaxRecvBuffer);
  conn.PeerSend(ClientFrame(0x89, "hi"));

  REQUIRE(Peer::HandleRead(&server, &conn.client));
  REQUIRE(conn.client.recv_buffer.empty());
  REQUIRE(conn.client.send_queue.size() == 2);
  REQUIRE(QueuedTextContains(conn.client, 0, "Missing command"));
  REQUIRE(conn.client.send_queue[1].data == std::string("\x8a\x02hi", 4));
}

TEST_CASE("Websocket server reassembles a largest-size message sent in fragments") {
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Connection conn;
  conn.client.handshake_complete = true;
  // Two fragments carry exactly kMaxMessageSize bytes, but with both headers
  // they are more than one frame's worth of input.
  conn.client.recv_buffer = ClientFrame(0x01, std::string(kMaxMessageSize - 16, 'x'));
  conn.PeerSend(ClientFrame(0x80, std::string(16, 'y')));

  REQUIRE(Peer::HandleRead(&server, &conn.client));
  REQUIRE(conn.client.recv_buffer.empty());
  REQUIRE(conn.client.send_queue.size() == 1);
  REQUIRE(QueuedTextContains(conn.client, 0, "Missing command"));
}

TEST_CASE("Websocket server rejects a frame larger than the message limit") {
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Connection conn;
  conn.client.handshake_complete = true;
  // A masked TEXT header with a 64-bit length of kMaxMessageSize + 1.
  std::string header("\x81\xff", 2);
  const uint64_t length = kMaxMessageSize + 1;
  for (int shift = 56; shift >= 0; shift -= 8) {
    header.push_back(static_cast<char>((length >> shift) & 0xff));
  }
  conn.PeerSend(header);
  REQUIRE_FALSE(Peer::HandleRead(&server, &conn.client));
}

TEST_CASE("Websocket server upgrades a request sent together with large frames") {
  const bool saved_auth = config.opt_use_auth;
  config.opt_use_auth = false;
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Connection conn;
  conn.client.recv_buffer =
      "GET / HTTP/1.1\r\n"
      "Host: localhost\r\n"
      "Upgrade: websocket\r\n"
      "Connection: Upgrade\r\n"
      "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
      "Sec-WebSocket-Version: 13\r\n"
      "\r\n" +
      ClientFrame(0x81, std::string(20000, 'x'));

  const bool ok = Peer::HandleRead(&server, &conn.client);
  config.opt_use_auth = saved_auth;
  REQUIRE(ok);
  REQUIRE(conn.client.handshake_complete);
  REQUIRE(conn.client.send_queue.size() == 2);
  REQUIRE(conn.client.send_queue[0].data.rfind("HTTP/1.1 101", 0) == 0);
  REQUIRE(QueuedTextContains(conn.client, 1, "Missing command"));
}

TEST_CASE("Websocket server closes a client whose queued write fails") {
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  int fds[2];
  REQUIRE(socketpair(AF_UNIX, SOCK_STREAM, 0, fds) == 0);
  close(fds[1]);
  std::vector<Peer::Client> clients;
  clients.emplace_back(fds[0]);
  clients[0].handshake_complete = true;
  clients[0].send_queue.push_back({"abc", 0});
  clients[0].queued_bytes = 3;

  // The server thread blocks SIGPIPE; do the same here without touching the test runner's mask.
  std::thread worker([&] {
    zm::websocket::BlockSigpipeInThisThread();
    Peer::FlushQueued(&server, &clients);
  });
  worker.join();

  REQUIRE(clients[0].fd == -1);
  REQUIRE(clients[0].send_queue.empty());
}

TEST_CASE("Websocket server decodes a buffer of many small frames and keeps a partial one") {
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Connection conn;
  conn.client.handshake_complete = true;
  const std::string ping = ClientFrame(0x89, "p");
  const size_t kPings = 5000;
  for (size_t i = 0; i < kPings; ++i) {
    conn.client.recv_buffer += ping;
  }
  conn.client.recv_buffer += ping.substr(0, 3);

  REQUIRE(Peer::HandleRead(&server, &conn.client));
  REQUIRE(conn.client.send_queue.size() == kPings);
  REQUIRE(conn.client.send_queue.back().data == std::string("\x8a\x01p", 3));
  REQUIRE(conn.client.recv_buffer == ping.substr(0, 3));
}

namespace {
// A connected, subscribed client whose backlog is queued_bytes.
void AddBackloggedClient(std::vector<Peer::Client> *clients, int fd, size_t queued_bytes) {
  clients->emplace_back(fd);
  Peer::Client &client = clients->back();
  client.handshake_complete = true;
  client.send_queue.push_back({std::string(16, 'x'), 0});
  client.queued_bytes = queued_bytes;
}
}  // namespace

TEST_CASE("Websocket server closes a status or MJPEG subscriber past the hard backlog limit") {
  using zm::websocket::kSendQueueHardLimit;
  using zm::websocket::kSendQueueSoftLimit;
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Connection over;
  Connection draining;
  std::vector<Peer::Client> clients;

  SECTION("status") {
    AddBackloggedClient(&clients, over.client.fd, kSendQueueHardLimit);
    AddBackloggedClient(&clients, draining.client.fd, kSendQueueSoftLimit);
    for (Peer::Client &client : clients) client.subscribe_status = true;
    Peer::BroadcastStatus(&server, &clients);
  }
  SECTION("mjpeg") {
    AddBackloggedClient(&clients, over.client.fd, kSendQueueHardLimit);
    AddBackloggedClient(&clients, draining.client.fd, kSendQueueSoftLimit);
    for (Peer::Client &client : clients) client.subscribe_stream = true;
    Peer::BroadcastStreams(&server, &clients);
  }

  // Past the hard limit: closed. Between the limits: kept, with nothing more queued.
  REQUIRE(clients[0].fd == -1);
  over.client.fd = -1;  // closed by the server
  REQUIRE(clients[1].fd == draining.client.fd);
  REQUIRE(clients[1].send_queue.size() == 1);
}

TEST_CASE("Websocket credentials come from the upgrade request") {
  using zm::websocket::HandshakeCredentials;
  const std::string plain = "GET / HTTP/1.1\r\nHost: x\r\n\r\n";
  const std::string bearer = "GET / HTTP/1.1\r\nAuthorization: Bearer abc\r\n\r\n";

  auto c = HandshakeCredentials(bearer, "/?username=u&password=p");
  REQUIRE((c.supplied && c.token_given && c.token == "abc"));

  c = HandshakeCredentials(plain, "/?jwt_token=j&token=t");
  REQUIRE((c.token_given && c.token == "j"));
  c = HandshakeCredentials(plain, "/?token=t");
  REQUIRE((c.token_given && c.token == "t"));
  // Present but empty still has to be good: it is not "no credentials".
  c = HandshakeCredentials(plain, "/?token=");
  REQUIRE((c.supplied && c.token_given && c.token.empty()));

  c = HandshakeCredentials(plain, "/?auth=h&username=u");
  REQUIRE((c.supplied && !c.token_given && c.auth_hash == "h" && c.username == "u" && c.password.empty()));
  c = HandshakeCredentials(plain, "/?username=u&password=p");
  REQUIRE((c.supplied && c.username == "u" && c.password == "p"));

  REQUIRE_FALSE(HandshakeCredentials(plain, "/").supplied);
  REQUIRE_FALSE(HandshakeCredentials(plain, "/?monitor=1").supplied);
}

TEST_CASE("Websocket credentials come from an auth command") {
  using zm::websocket::AuthCommandCredentials;
  auto c = AuthCommandCredentials(R"({"command":"auth","token":"abc","password":"p"})");
  REQUIRE((c.supplied && c.token_given && c.token == "abc" && c.password.empty()));
  c = AuthCommandCredentials(R"({"command":"auth","auth":"h","username":"u"})");
  REQUIRE((c.supplied && !c.token_given && c.auth_hash == "h" && c.username == "u"));
  c = AuthCommandCredentials(R"({"command":"auth","username":"u","password":"a\"b\\c"})");
  REQUIRE((c.supplied && c.username == "u" && c.password == "a\"b\\c"));
  REQUIRE_FALSE(AuthCommandCredentials(R"({"command":"auth"})").supplied);
}

TEST_CASE("Websocket auth lifetime is ZM_AUTH_HASH_TTL hours") {
  using zm::websocket::AuthLifetime;
  REQUIRE(AuthLifetime(3) == Seconds(3 * 3600));
  REQUIRE(AuthLifetime(0) == Seconds(2 * 3600));
  REQUIRE(AuthLifetime(-1) == Seconds(2 * 3600));
}

TEST_CASE("Websocket close payload carries the code and a reason that fits a control frame") {
  using zm::websocket::ClosePayload;
  REQUIRE(ClosePayload(1008, "x") == std::string("\x03\xf0x", 3));
  REQUIRE(ClosePayload(1008, std::string(300, 'r')).size() == 125);
}

namespace {
const char kUpgrade[] =
    "Host: localhost\r\n"
    "Upgrade: websocket\r\n"
    "Connection: Upgrade\r\n"
    "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
    "Sec-WebSocket-Version: 13\r\n"
    "\r\n";

// Sets OPT_USE_AUTH and ZM_AUTH_HASH_TTL for one test.
struct AuthConfig {
  bool saved_auth = config.opt_use_auth;
  int saved_ttl = config.auth_hash_ttl;
  AuthConfig(bool use_auth, int ttl) {
    config.opt_use_auth = use_auth;
    config.auth_hash_ttl = ttl;
  }
  ~AuthConfig() {
    config.opt_use_auth = saved_auth;
    config.auth_hash_ttl = saved_ttl;
  }
};

bool QueuedClose(const Peer::Client &client, const std::string &reason) {
  const std::string expected = std::string("\x88", 1) + static_cast<char>(2 + reason.size()) +
                               zm::websocket::ClosePayload(1008, reason);
  return !client.send_queue.empty() && (client.send_queue.back().data == expected);
}
}  // namespace

TEST_CASE("Websocket server takes an auth command after an upgrade without credentials") {
  AuthConfig auth(true, 3);
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Peer::FakeCredentials(&server);
  Connection conn;
  conn.client.recv_buffer = std::string("GET / HTTP/1.1\r\n") + kUpgrade +
                            ClientFrame(0x81, R"({"command":"status"})");

  REQUIRE(Peer::HandleRead(&server, &conn.client));
  REQUIRE(conn.client.handshake_complete);
  REQUIRE_FALSE(conn.client.authenticated);
  REQUIRE(conn.client.auth_deadline != TimePoint());
  REQUIRE(conn.client.send_queue.size() == 2);
  REQUIRE(conn.client.send_queue[0].data.rfind("HTTP/1.1 101", 0) == 0);
  // Nothing but auth is answered yet, and the client may still send it.
  REQUIRE(QueuedTextContains(conn.client, 1, "Authentication required"));
  REQUIRE_FALSE(conn.client.closing);

  SECTION("good credentials") {
    conn.client.recv_buffer = ClientFrame(0x81, R"({"command":"auth","token":"good","request_id":"r1"})");
    REQUIRE(Peer::HandleRead(&server, &conn.client));
    REQUIRE(conn.client.authenticated);
    REQUIRE(conn.client.user_id == 42);
    REQUIRE(QueuedTextContains(conn.client, 2,
                               R"({"type":"auth","request_id":"r1","status":"ok","expires_in":10800})"));
    const auto lifetime = conn.client.auth_deadline - std::chrono::steady_clock::now();
    REQUIRE(lifetime > Seconds(10790));
    REQUIRE(lifetime <= Seconds(10800));
    REQUIRE_FALSE(conn.client.closing);
  }
  SECTION("bad credentials close the connection") {
    conn.client.recv_buffer = ClientFrame(0x81, R"({"command":"auth","username":"u","password":"bad"})");
    REQUIRE(Peer::HandleRead(&server, &conn.client));
    REQUIRE_FALSE(conn.client.authenticated);
    REQUIRE(QueuedTextContains(conn.client, 2, R"("status":"denied")"));
    REQUIRE(QueuedClose(conn.client, "Authentication failed"));
    REQUIRE(conn.client.closing);
  }
  SECTION("no monitor access closes the connection") {
    conn.client.recv_buffer = ClientFrame(0x81, R"({"command":"auth","token":"forbidden"})");
    REQUIRE(Peer::HandleRead(&server, &conn.client));
    REQUIRE(QueuedTextContains(conn.client, 2, R"("status":"forbidden")"));
    REQUIRE(conn.client.closing);
  }
}

TEST_CASE("Websocket server authenticates credentials in the upgrade request for the connection") {
  AuthConfig auth(true, 3);
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Peer::FakeCredentials(&server);
  Connection conn;

  SECTION("good") {
    conn.client.recv_buffer = std::string("GET /?token=good HTTP/1.1\r\n") + kUpgrade;
    REQUIRE(Peer::HandleRead(&server, &conn.client));
    REQUIRE(conn.client.authenticated);
    REQUIRE(conn.client.user_id == 42);
    // No re-auth is due; the access recheck still applies.
    REQUIRE(conn.client.auth_deadline == TimePoint());
    REQUIRE(conn.client.next_access_check != TimePoint());
  }
  SECTION("bad credentials are refused, not treated as none") {
    conn.client.recv_buffer = std::string("GET /?token= HTTP/1.1\r\n") + kUpgrade;
    REQUIRE_FALSE(Peer::HandleRead(&server, &conn.client));
    REQUIRE_FALSE(conn.client.handshake_complete);
  }
}

TEST_CASE("Websocket server answers commands without auth when OPT_USE_AUTH is off") {
  AuthConfig auth(false, 3);
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Connection conn;
  conn.client.recv_buffer = std::string("GET / HTTP/1.1\r\n") + kUpgrade +
                            ClientFrame(0x81, R"({"command":"auth","request_id":"r"})");
  REQUIRE(Peer::HandleRead(&server, &conn.client));
  REQUIRE(conn.client.authenticated);
  REQUIRE(QueuedTextContains(conn.client, 1, R"({"type":"auth","request_id":"r","status":"ok","expires_in":0})"));
}

TEST_CASE("Websocket server enforces the auth deadline") {
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Connection conn;
  std::vector<Peer::Client> clients;
  clients.emplace_back(conn.client.fd);
  Peer::Client &client = clients.back();
  client.handshake_complete = true;
  const auto now = std::chrono::steady_clock::now();

  SECTION("no auth command in time") {
    client.auth_deadline = now - Seconds(1);
    Peer::EnforceAuthentication(&server, &clients, now);
    REQUIRE(QueuedTextContains(client, 0, "Authentication required"));
    REQUIRE(QueuedClose(client, "Authentication required"));
    REQUIRE(client.closing);
  }
  SECTION("an auth command's authentication about to expire") {
    client.authenticated = true;
    client.auth_deadline = now + Seconds(240);
    Peer::EnforceAuthentication(&server, &clients, now);
    REQUIRE(client.send_queue.size() == 1);
    REQUIRE(QueuedTextContains(client, 0, R"({"type":"auth","status":"expiring","expires_in":240})"));
    // Said once.
    Peer::EnforceAuthentication(&server, &clients, now + Seconds(1));
    REQUIRE(client.send_queue.size() == 1);
    REQUIRE_FALSE(client.closing);
  }
  SECTION("not yet near expiry") {
    client.authenticated = true;
    client.auth_deadline = now + Seconds(3600);
    Peer::EnforceAuthentication(&server, &clients, now);
    REQUIRE(client.send_queue.empty());
  }
  SECTION("expired") {
    client.authenticated = true;
    client.auth_deadline = now;
    Peer::EnforceAuthentication(&server, &clients, now);
    REQUIRE(QueuedClose(client, "Authentication expired"));
    REQUIRE(client.closing);
  }
  conn.client.fd = clients[0].fd;  // the server may have closed it
}

TEST_CASE("Websocket server rechecks a session's user every minute") {
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Connection conn;
  std::vector<Peer::Client> clients;
  clients.emplace_back(conn.client.fd);
  Peer::Client &client = clients.back();
  client.handshake_complete = true;
  client.authenticated = true;
  client.user_id = 42;
  client.auth_since = 1000;
  const auto now = std::chrono::steady_clock::now();
  client.next_access_check = now + Seconds(1);

  int checks = 0;
  bool allowed = true;
  Peer::SetViewerAllowed(&server, [&](int user_id, int64_t since) {
    ++checks;
    REQUIRE(user_id == 42);
    REQUIRE(since == 1000);
    return allowed;
  });

  Peer::EnforceAuthentication(&server, &clients, now);
  REQUIRE(checks == 0);

  Peer::EnforceAuthentication(&server, &clients, now + Seconds(1));
  REQUIRE(checks == 1);
  REQUIRE(client.send_queue.empty());
  REQUIRE(client.next_access_check == now + Seconds(61));

  allowed = false;
  Peer::EnforceAuthentication(&server, &clients, now + Seconds(61));
  REQUIRE(checks == 2);
  REQUIRE(QueuedTextContains(client, 0, "Access to this stream has ended"));
  REQUIRE(QueuedClose(client, "Access ended"));
  REQUIRE(client.closing);
  REQUIRE_FALSE(client.subscribe_stream);
}

namespace {
// Queues more than the socketpair can hold and sends what fits, so the rest waits on the peer reading.
void FillSocket(MonitorWebSocketServer *server, std::vector<Peer::Client> *clients) {
  REQUIRE(Peer::QueueRaw(server, &clients->back(), std::string(4 * 1024 * 1024, 'x')));
  Peer::FlushQueued(server, clients);
  REQUIRE(clients->back().fd >= 0);
  REQUIRE(clients->back().bytes_written > 0);
  REQUIRE_FALSE(clients->back().send_queue.empty());
}
}  // namespace

TEST_CASE("Websocket server closes a client whose queued output has not moved") {
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Connection conn;
  std::vector<Peer::Client> clients;
  clients.emplace_back(conn.client.fd);
  conn.client.fd = -1;  // the server closes it
  clients.back().handshake_complete = true;
  FillSocket(&server, &clients);

  const auto start = std::chrono::steady_clock::now();
  Peer::DropStalledWriters(&server, &clients, start);
  Peer::DropStalledWriters(&server, &clients, start + Seconds(29));
  REQUIRE(clients[0].fd >= 0);
  Peer::DropStalledWriters(&server, &clients, start + Seconds(30));
  REQUIRE(clients[0].fd == -1);
}

TEST_CASE("Websocket server keeps a slow client whose output keeps moving") {
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Connection conn;
  std::vector<Peer::Client> clients;
  clients.emplace_back(conn.client.fd);
  conn.client.fd = -1;  // the server closes it
  clients.back().handshake_complete = true;
  FillSocket(&server, &clients);

  const auto start = std::chrono::steady_clock::now();
  Peer::DropStalledWriters(&server, &clients, start);
  Peer::DropStalledWriters(&server, &clients, start + Seconds(29));
  // The peer reads a little, and the server sends a little more.
  std::string buffer(64 * 1024, '\0');
  REQUIRE(::read(conn.fds[1], &buffer[0], buffer.size()) > 0);
  const uint64_t written = clients[0].bytes_written;
  Peer::FlushQueued(&server, &clients);
  REQUIRE(clients[0].bytes_written > written);
  Peer::DropStalledWriters(&server, &clients, start + Seconds(31));
  REQUIRE(clients[0].fd >= 0);
  // Stalled again from there.
  Peer::DropStalledWriters(&server, &clients, start + Seconds(60));
  REQUIRE(clients[0].fd >= 0);
  Peer::DropStalledWriters(&server, &clients, start + Seconds(61));
  REQUIRE(clients[0].fd == -1);
}

TEST_CASE("Websocket server keeps an idle client with nothing queued") {
  Monitor monitor;
  MonitorWebSocketServer server(&monitor);
  Connection conn;
  std::vector<Peer::Client> clients;
  clients.emplace_back(conn.client.fd);
  clients.back().handshake_complete = true;

  const auto start = std::chrono::steady_clock::now();
  Peer::DropStalledWriters(&server, &clients, start);
  Peer::DropStalledWriters(&server, &clients, start + Seconds(3600));
  REQUIRE(clients[0].fd >= 0);
}

TEST_CASE("Websocket server keeps a passthrough subscription waiting for a stream") {
  AuthConfig auth(false, 2);
  Monitor monitor;  // nothing published: as an on-demand monitor before it resumes
  MonitorWebSocketServer server(&monitor);
  Connection conn;
  conn.client.handshake_complete = true;
  conn.client.authenticated = true;

  SECTION("a known codec is acknowledged and waits") {
    conn.PeerSend(ClientFrame(0x81, R"({"command":"subscribe","topic":"stream","codec":"h264"})"));
    REQUIRE(Peer::HandleRead(&server, &conn.client));
    REQUIRE(conn.client.subscribe_stream);
    REQUIRE(conn.client.stream_it == nullptr);
    REQUIRE(conn.client.send_queue.size() == 1);
    REQUIRE(QueuedTextContains(conn.client, 0, R"("type":"ack","topic":"stream")"));
  }
  SECTION("a codec the server doesn't produce is refused") {
    conn.PeerSend(ClientFrame(0x81, R"({"command":"subscribe","topic":"stream","codec":"vp9"})"));
    REQUIRE(Peer::HandleRead(&server, &conn.client));
    REQUIRE_FALSE(conn.client.subscribe_stream);
    REQUIRE(conn.client.send_queue.size() == 1);
    REQUIRE(QueuedTextContains(conn.client, 0, R"("type":"error")"));
  }
}
