#include "zm_websocket.h"
#include "zm_websocket_image.h"

#include "zm_crypt.h"
#include "zm_ffmpeg.h"
#include "zm_image.h"
#include "zm_monitor.h"
#include "zm_user.h"
#include "zm_utils.h"

#include <algorithm>
#include <array>
#include <cerrno>
#include <cinttypes>
#include <climits>
#include <csignal>
#include <cstdint>
#include <cstring>
#include <arpa/inet.h>
#include <fcntl.h>
#include <netdb.h>
#include <netinet/in.h>
#include <sstream>
#include <string_view>
#include <poll.h>
#include <pthread.h>
#include <sys/socket.h>
#include <unistd.h>

namespace {

static constexpr const char *kWebSocketMagic = "258EAFA5-E914-47DA-95CA-C5AB0DC85B11";
static constexpr size_t kMaxHandshakeSize = 16384;
using zm::websocket::kMaxMessageSize;
// How long a client that sent CLOSE gets for our close reply to drain.
static constexpr Milliseconds kCloseDrainTimeout = Milliseconds(2000);
static constexpr size_t kMaxClientsPerMonitor = 32;
static constexpr int kPollTimeoutMs = 100;
// Read-and-decode passes handleRead() makes for one client per loop, each of up
// to kMaxRecvBuffer bytes, so a client that keeps sending can't hold up others.
static constexpr int kReadPassesPerLoop = 4;
// Shortest gap between change-driven status pushes to one client, so rapid
// state flapping cannot flood it. A client's keepalive interval shorter than
// this caps the floor instead (refs #2875).
static constexpr Milliseconds kStatusCoalesceFloor = Milliseconds(100);
// A peer that opens a socket and then says nothing would otherwise hold its slot
// against kMaxClientsPerMonitor forever, so 32 idle connections could deny the
// service to everyone. Generous enough for a slow TLS handshake over a bad link.
static constexpr Seconds kHandshakeTimeout = Seconds(30);
// A client that stops reading stops at the soft send limit, where status and
// MJPEG output wait for the backlog to drain, so it would hold its buffer and
// slot forever. Output that moves at all, however slowly, resets the timer.
static constexpr Seconds kWriteStallTimeout = Seconds(30);

bool setNonBlocking(int fd) {
  int flags = fcntl(fd, F_GETFL, 0);
  if (flags < 0) {
    Error("fcntl(F_GETFL) failed for websocket socket %d: %s", fd, strerror(errno));
    return false;
  }

  if (fcntl(fd, F_SETFL, flags | O_NONBLOCK) < 0) {
    Error("fcntl(F_SETFL) failed for websocket socket %d: %s", fd, strerror(errno));
    return false;
  }

  return true;
}
bool writeFully(int fd, const std::string &payload) {
  size_t offset = 0;
  while (offset < payload.size()) {
    const ssize_t bytes_sent = ::send(fd, payload.data() + offset, payload.size() - offset, MSG_NOSIGNAL);
    if (bytes_sent < 0) {
      if (errno == EINTR) {
        continue;
      }
      if ((errno == EAGAIN) || (errno == EWOULDBLOCK)) {
        // Socket is non-blocking; wait briefly for it to drain. This path is
        // only used for short error/close responses on a connection that is
        // about to be closed, so a bounded wait is acceptable.
        struct pollfd pfd = {fd, POLLOUT, 0};
        if (poll(&pfd, 1, 200) <= 0) {
          return false;
        }
        continue;
      }
      return false;
    }
    if (bytes_sent == 0) {
      return false;
    }
    offset += static_cast<size_t>(bytes_sent);
  }
  return true;
}

std::string statusAckJson(const std::string &topic, int interval_ms) {
  return stringtf(
      "{\"type\":\"ack\",\"topic\":\"%s\",\"interval_ms\":%d}",
      escape_json_string(topic).c_str(),
      interval_ms);
}

std::string metadataJson(unsigned int monitor_id, const Monitor::WebSocketPayload &payload, const std::string &request_id) {
  return stringtf(
      "{\"type\":\"%s\",\"request_id\":\"%s\",\"format\":\"%s\",\"content_type\":\"%s\","
      "\"monitor_id\":%u,\"width\":%u,\"height\":%u,\"line_size\":%u,\"colours\":%u,\"subpixel_order\":%u,"
      "\"image_count\":%u,\"sequence\":%" PRIu64 ",\"keyframe\":%s,\"payload_bytes\":%zu}",
      escape_json_string(payload.type).c_str(),
      escape_json_string(request_id).c_str(),
      escape_json_string(payload.format).c_str(),
      escape_json_string(payload.content_type).c_str(),
      monitor_id,
      payload.width,
      payload.height,
      payload.line_size,
      payload.colours,
      payload.subpixel_order,
      payload.image_count,
      payload.sequence,
      payload.keyframe ? "true" : "false",
      payload.payload.size());
}

std::string errorJson(const std::string &message) {
  return stringtf(
      "{\"type\":\"error\",\"message\":\"%s\"}",
      escape_json_string(message).c_str());
}

// The error for a passthrough request that can't be served: the Privacy zones
// reason when that is why, otherwise fallback.
std::string passthroughUnavailableMessage(zm::websocket::VideoStreamInfo::Availability availability,
                                          const std::string &fallback) {
  if (availability == zm::websocket::VideoStreamInfo::Availability::kPrivacyMasked) {
    return "This monitor has Privacy zones, which passthrough would not hide; use mjpeg";
  }
  return fallback;
}

std::string httpResponse(const char *status_line, const char *body = nullptr) {
  if (!body || !*body) {
    return std::string(status_line) + "\r\n\r\n";
  }

  return stringtf(
      "%s\r\nContent-Type: text/plain\r\nContent-Length: %zu\r\n\r\n%s",
      status_line,
      strlen(body),
      body);
}

bool validateStreamAccess(User *user, unsigned int monitor_id) {
  if (user->getStream() < User::PERM_VIEW) {
    Warning(
        "Insufficient websocket privileges for user %d %s on monitor %u: stream permission required",
        user->Id(),
        user->getUsername(),
        monitor_id);
    return false;
  }

  if (!user->canAccess(monitor_id)) {
    Warning(
        "Insufficient websocket privileges for user %d %s on monitor %u: monitor access denied",
        user->Id(),
        user->getUsername(),
        monitor_id);
    return false;
  }

  return true;
}

// The id of the user credentials name, if they may view monitor_id; else 0
// with *http_status 401 (bad credentials) or 403 (no access to this monitor).
int authenticateWebSocketCredentials(const zm::websocket::Credentials &credentials, unsigned int monitor_id,
                                     const std::string &peer_addr, const std::string &forwarded_for,
                                     int *http_status) {
  *http_status = 401;
  User *user = nullptr;
  if (credentials.token_given) {
    user = zmLoadTokenUser(credentials.token, false);
  } else {
    // Deliberately no AUTH_RELAY=none shortcut here. zms and zmu accept a bare
    // username under that relay mode because the web server has already
    // authenticated the request before proxying to them. This listener is a
    // plain socket on its own port with nothing in front of it, so the
    // assumption that makes the shortcut safe does not hold, and honouring it
    // would let anyone who can reach the port name any account they like.
    if (!credentials.auth_hash.empty()) {
      // zmc has no CGI REMOTE_ADDR, so pass the peer address accept() gave
      // us (and any X-Forwarded-For from the handshake, resolved against the
      // trusted proxies) for an IP-bound hash to validate against (refs #2875).
      user = zmLoadAuthUser(credentials.auth_hash, credentials.username, config.auth_hash_ips, peer_addr,
                            forwarded_for);
    }
    // The password must be non-empty and actually verified. zmLoadUser
    // returns the user for an empty password whenever AUTH_RELAY is none,
    // which is the same relayed-trust assumption, so an empty one would be
    // a bypass rather than a failed login.
    if (!user && checkUser(credentials.username) && !credentials.password.empty()) {
      user = zmLoadUser(credentials.username, credentials.password);
    }
  }

  if (!user) {
    return 0;
  }
  if (!validateStreamAccess(user, monitor_id)) {
    delete user;
    *http_status = 403;
    return 0;
  }
  const int user_id = user->Id();
  delete user;
  return user_id;
}

// Whether user_id, authenticated at since (unix seconds), may still view
// monitor_id: still enabled, no token revocation since (a password change or
// "revoke all tokens" raises TokenMinExpiry), and still has stream view and
// this monitor. A failed query counts as no, as in zm-api.
bool websocketViewerAllowed(int user_id, int64_t since, unsigned int monitor_id) {
  std::unique_ptr<User> user(User::find(user_id));
  if (!user) {
    return false;
  }
  MYSQL_RES *result = zmDbFetch(stringtf("SELECT `TokenMinExpiry` FROM `Users` WHERE `Id` = %d", user_id));
  if (!result) {
    return false;
  }
  MYSQL_ROW row = mysql_fetch_row(result);
  const int64_t min_issued_at = (row && row[0]) ? strtoll(row[0], nullptr, 10) : 0;
  mysql_free_result(result);
  if (min_issued_at > since) {
    return false;
  }
  return validateStreamAccess(user.get(), monitor_id);
}

std::string authOkJson(const std::string &request_id, int64_t expires_in) {
  return stringtf("{\"type\":\"auth\",\"request_id\":\"%s\",\"status\":\"ok\",\"expires_in\":%" PRId64 "}",
                  escape_json_string(request_id).c_str(), expires_in);
}

std::string authFailedJson(const std::string &request_id, int http_status) {
  return stringtf("{\"type\":\"auth\",\"request_id\":\"%s\",\"status\":\"%s\"}",
                  escape_json_string(request_id).c_str(), (http_status == 403) ? "forbidden" : "denied");
}

std::string authExpiringJson(int64_t expires_in) {
  return stringtf("{\"type\":\"auth\",\"status\":\"expiring\",\"expires_in\":%" PRId64 "}", expires_in);
}

}  // namespace

namespace zm {
namespace websocket {

std::string ComputeAcceptKey(const std::string &client_key) {
  const std::string input = client_key + kWebSocketMagic;
  const zm::crypto::SHA1::Digest digest = zm::crypto::SHA1::GetDigestOf(input);
  return Base64Encode(nonstd::span<const uint8>(digest.data(), digest.size()));
}

bool ExtractHandshakeKey(const std::string &request, std::string *client_key) {
  std::string upgrade_value;
  std::string connection_value;
  std::string version_value;
  if (!ExtractHeaderValue(request, "sec-websocket-key", client_key)) {
    return false;
  }
  if (!ExtractHeaderValue(request, "upgrade", &upgrade_value) ||
      (StringToLower(upgrade_value) != "websocket")) {
    return false;
  }
  if (!ExtractHeaderValue(request, "connection", &connection_value) ||
      !HeaderContainsToken(connection_value, "upgrade")) {
    return false;
  }
  if (!ExtractHeaderValue(request, "sec-websocket-version", &version_value) ||
      (version_value != "13")) {
    return false;
  }
  return !client_key->empty();
}

bool ExtractHandshakeRequestTarget(const std::string &request, std::string *target) {
  const size_t line_end = request.find("\r\n");
  const std::string request_line = request.substr(0, line_end);
  std::istringstream line_stream(request_line);
  std::string method;
  std::string version;
  if (!(line_stream >> method >> *target >> version)) {
    return false;
  }

  return (method == "GET") && StartsWith(version, "HTTP/");
}

bool ExtractAuthorizationBearerToken(const std::string &request, std::string *token) {
  std::string authorization;
  if (!ExtractHeaderValue(request, "authorization", &authorization)) {
    return false;
  }

  const std::string prefix = "bearer ";
  std::string lower = StringToLower(authorization);
  if (!StartsWith(lower, prefix)) {
    return false;
  }

  *token = Trim(authorization.substr(prefix.length()), " \t");
  return !token->empty();
}

std::string BuildHandshakeResponse(const std::string &client_key) {
  return
      "HTTP/1.1 101 Switching Protocols\r\n"
      "Upgrade: websocket\r\n"
      "Connection: Upgrade\r\n"
      "Sec-WebSocket-Accept: " + ComputeAcceptKey(client_key) + "\r\n"
      "\r\n";
}

std::string EncodeFrame(Opcode opcode, const std::string &payload, bool fin) {
  std::string frame;
  frame.reserve(payload.size() + 16);
  frame.push_back(static_cast<char>((fin ? 0x80 : 0x00) | static_cast<uint8_t>(opcode)));

  const uint64_t payload_size = payload.size();
  if (payload_size < 126) {
    frame.push_back(static_cast<char>(payload_size));
  } else if (payload_size <= 0xffff) {
    frame.push_back(126);
    frame.push_back(static_cast<char>((payload_size >> 8) & 0xff));
    frame.push_back(static_cast<char>(payload_size & 0xff));
  } else {
    frame.push_back(127);
    for (int shift = 56; shift >= 0; shift -= 8) {
      frame.push_back(static_cast<char>((payload_size >> shift) & 0xff));
    }
  }

  frame.append(payload);
  return frame;
}

DecodeResult DecodeFrame(std::string_view buffer, Frame *frame, size_t *consumed) {
  if (buffer.size() < 2) {
    return DecodeResult::INCOMPLETE;
  }

  const uint8_t first = static_cast<uint8_t>(buffer[0]);
  const uint8_t second = static_cast<uint8_t>(buffer[1]);
  const uint8_t opcode = first & 0x0f;
  const bool masked = (second & 0x80) != 0;
  uint64_t payload_len = (second & 0x7f);
  size_t pos = 2;

  // No extension is ever negotiated, so RSV1-3 must be clear.
  if ((first & 0x70) != 0) {
    Warning("Rejecting websocket frame with reserved bits 0x%02x set", first & 0x70);
    return DecodeResult::ERROR;
  }
  // 0x3-0x7 and 0xB-0xF are reserved.
  if ((opcode > 0x2 && opcode < 0x8) || opcode > 0xA) {
    Warning("Rejecting websocket frame with reserved opcode 0x%x", opcode);
    return DecodeResult::ERROR;
  }

  if (payload_len == 126) {
    if (buffer.size() < pos + 2) {
      return DecodeResult::INCOMPLETE;
    }
    payload_len = (static_cast<uint8_t>(buffer[pos]) << 8) | static_cast<uint8_t>(buffer[pos + 1]);
    pos += 2;
  } else if (payload_len == 127) {
    if (buffer.size() < pos + 8) {
      return DecodeResult::INCOMPLETE;
    }
    payload_len = 0;
    for (size_t i = 0; i < 8; ++i) {
      payload_len = (payload_len << 8) | static_cast<uint8_t>(buffer[pos + i]);
    }
    pos += 8;
  }

  if (payload_len > kMaxMessageSize) {
      Error("Websocket payload too large: %" PRIu64, payload_len);
    return DecodeResult::ERROR;
  }

  if ((opcode & 0x08) != 0) {
    if ((first & 0x80) == 0) {
      Warning("Rejecting fragmented websocket control frame");
      return DecodeResult::ERROR;
    }
    if (payload_len > 125) {
      Warning("Rejecting oversized websocket control frame payload: %" PRIu64, payload_len);
      return DecodeResult::ERROR;
    }
  }

  if (!masked) {
    Warning("Rejecting unmasked websocket client frame");
    return DecodeResult::ERROR;
  }

  std::array<uint8_t, 4> mask = {0, 0, 0, 0};
  if (buffer.size() < pos + mask.size()) {
    return DecodeResult::INCOMPLETE;
  }
  for (size_t i = 0; i < mask.size(); ++i) {
    mask[i] = static_cast<uint8_t>(buffer[pos + i]);
  }
  pos += mask.size();

  if (buffer.size() < pos + payload_len) {
    return DecodeResult::INCOMPLETE;
  }

  frame->fin = (first & 0x80) != 0;
  frame->masked = masked;
  frame->opcode = static_cast<Opcode>(opcode);
  frame->payload.assign(buffer.data() + pos, buffer.data() + pos + payload_len);

  if (masked) {
    for (size_t i = 0; i < frame->payload.size(); ++i) {
      frame->payload[i] ^= mask[i % mask.size()];
    }
  }

  *consumed = pos + payload_len;
  return DecodeResult::OK;
}

size_t JpegBufferSize(unsigned int width, unsigned int height) {
  const size_t padded_width = (static_cast<size_t>(width) + 15) / 16 * 16;
  const size_t padded_height = (static_cast<size_t>(height) + 15) / 16 * 16;
  const size_t worst = padded_width * padded_height * 6 + 64 * 1024;
  return std::max(worst, static_cast<size_t>(ZM_MAX_IMAGE_SIZE));
}

Credentials HandshakeCredentials(const std::string &request, const std::string &target) {
  Credentials credentials;
  if (ExtractAuthorizationBearerToken(request, &credentials.token)) {
    credentials.supplied = credentials.token_given = true;
    return credentials;
  }

  const size_t query_pos = target.find('?');
  if (query_pos == std::string::npos) {
    return credentials;
  }
  std::istringstream request_stream(target.substr(query_pos + 1));
  QueryString query(request_stream);
  for (const char *name : {"jwt_token", "token"}) {
    if (query.has(name)) {
      credentials.supplied = credentials.token_given = true;
      credentials.token = query.get(name)->firstValue();
      return credentials;
    }
  }
  if (query.has("auth")) {
    credentials.supplied = true;
    credentials.auth_hash = query.get("auth")->firstValue();
  }
  if (query.has("username")) {
    credentials.supplied = true;
    credentials.username = query.get("username")->firstValue();
  }
  if (query.has("password")) {
    credentials.supplied = true;
    credentials.password = query.get("password")->firstValue();
  }
  return credentials;
}

Credentials AuthCommandCredentials(const std::string &message) {
  Credentials credentials;
  if (JsonExtractQuotedField(message, "token", &credentials.token)) {
    credentials.supplied = credentials.token_given = true;
    return credentials;
  }
  const bool has_auth = JsonExtractQuotedField(message, "auth", &credentials.auth_hash);
  const bool has_username = JsonExtractQuotedField(message, "username", &credentials.username);
  const bool has_password = JsonExtractQuotedField(message, "password", &credentials.password);
  credentials.supplied = has_auth || has_username || has_password;
  return credentials;
}

Seconds AuthLifetime(int ttl_hours) {
  return std::chrono::duration_cast<Seconds>(Hours((ttl_hours > 0) ? ttl_hours : 2));
}

std::string ClosePayload(uint16_t code, const std::string &reason) {
  std::string payload;
  payload.push_back(static_cast<char>(code >> 8));
  payload.push_back(static_cast<char>(code & 0xff));
  // A control frame's payload is at most 125 bytes.
  payload.append(reason, 0, 123);
  return payload;
}

HandshakeScan ScanHandshakeRequest(const std::string &buffer, size_t max_size, size_t *request_size) {
  const size_t end = std::string_view(buffer).substr(0, max_size).find("\r\n\r\n");
  if (end != std::string_view::npos) {
    *request_size = end + 4;
    return HandshakeScan::kComplete;
  }
  return (buffer.size() >= max_size) ? HandshakeScan::kTooLarge : HandshakeScan::kIncomplete;
}

bool ParseHandshakeRequest(const std::string &request, std::string *client_key, std::string *target) {
  return ExtractHandshakeRequestTarget(request, target) && ExtractHandshakeKey(request, client_key);
}

MessageAssembler::Result MessageAssembler::Add(const Frame &frame, Opcode *opcode, std::string *message) {
  if ((static_cast<uint8_t>(frame.opcode) & 0x08) != 0) {
    return Result::kControl;
  }
  if (frame.opcode == Opcode::CONTINUATION) {
    if (!in_progress_) {
      return Result::kError;
    }
  } else {
    // A new TEXT or BINARY frame while a fragmented message is unfinished.
    if (in_progress_) {
      return Result::kError;
    }
    if (frame.fin) {
      *opcode = frame.opcode;
      *message = frame.payload;
      return Result::kMessage;
    }
    in_progress_ = true;
    opcode_ = frame.opcode;
    buffer_.clear();
  }

  if (frame.payload.size() > max_size_ - buffer_.size()) {
    in_progress_ = false;
    buffer_.clear();
    return Result::kError;
  }
  buffer_.append(frame.payload);
  if (!frame.fin) {
    return Result::kIncomplete;
  }
  in_progress_ = false;
  *opcode = opcode_;
  message->swap(buffer_);
  buffer_.clear();
  return Result::kMessage;
}

size_t DropUnstartedBuffers(std::deque<PendingBuffer> *queue, bool front_in_flight) {
  const bool keep_front = !queue->empty() && (front_in_flight || (queue->front().offset > 0));
  size_t dropped = 0;
  for (auto it = queue->begin() + (keep_front ? 1 : 0); it != queue->end(); ++it) {
    dropped += it->data.size();
  }
  queue->erase(queue->begin() + (keep_front ? 1 : 0), queue->end());
  return dropped;
}

unsigned int MonitorWebSocketPort(int base_port, unsigned int monitor_id) {
  static constexpr unsigned int kMaxPort = 65535;
  if (base_port <= 0 || static_cast<unsigned int>(base_port) > kMaxPort) {
    return 0;
  }
  if (monitor_id > kMaxPort - static_cast<unsigned int>(base_port)) {
    return 0;
  }
  return static_cast<unsigned int>(base_port) + monitor_id;
}

bool EncodeRawImage(const Image &image, AVPixelFormat dst_format, int dst_align,
                    std::string *output, uint32_t *line_size) {
  if (!output || !line_size || !image.Buffer() || !image.Width() || !image.Height()) {
    return false;
  }
  const int width = image.Width();
  const int height = image.Height();

  // PopulateFrame lays the planes out as Image does. An image wrapping a
  // caller's buffer can have a packed stride, so a single-plane image is read
  // by its own LineSize().
  av_frame_ptr src{av_frame_alloc()};
  if (!src || (image.PopulateFrame(src.get()) < 0)) {
    return false;
  }
  if (av_pix_fmt_count_planes(image.AVPixFormat()) == 1) {
    src->linesize[0] = image.LineSize();
  }

  // swscale's SIMD paths can write past the end of a row, so scale into a
  // frame, which FFmpeg pads, and copy that out at the alignment asked for.
  av_frame_ptr dst{av_frame_alloc()};
  if (!dst) {
    return false;
  }
  dst->format = dst_format;
  dst->width = width;
  dst->height = height;
  if (av_frame_get_buffer(dst.get(), 32) < 0) {
    Error("Can't allocate a %dx%d %s frame for a websocket payload", width, height, av_get_pix_fmt_name(dst_format));
    return false;
  }

  SwsContext *sws_ctx = sws_getContext(width, height, image.AVPixFormat(), width, height, dst_format,
                                       SWS_FAST_BILINEAR, nullptr, nullptr, nullptr);
  if (!sws_ctx) {
    Error("Can't convert %s to %s for a websocket payload",
          av_get_pix_fmt_name(image.AVPixFormat()), av_get_pix_fmt_name(dst_format));
    return false;
  }
  const int scaled = sws_scale(sws_ctx, src->data, src->linesize, 0, height, dst->data, dst->linesize);
  sws_freeContext(sws_ctx);
  if (scaled <= 0) {
    Error("Can't convert %s to %s for a websocket payload",
          av_get_pix_fmt_name(image.AVPixFormat()), av_get_pix_fmt_name(dst_format));
    return false;
  }

  const int size = av_image_get_buffer_size(dst_format, width, height, dst_align);
  if (size <= 0) {
    return false;
  }
  output->assign(static_cast<size_t>(size), '\0');
  if (av_image_copy_to_buffer(reinterpret_cast<uint8_t *>(&(*output)[0]), size, dst->data, dst->linesize,
                              dst_format, width, height, dst_align) < 0) {
    output->clear();
    return false;
  }
  *line_size = av_image_get_linesize(dst_format, width, 0);
  if (dst_align > 1) *line_size = FFALIGN(*line_size, static_cast<uint32_t>(dst_align));
  return true;
}

SendAction DecideSend(size_t queued_bytes, SendKind kind) {
  if (queued_bytes >= kSendQueueHardLimit) return SendAction::kClose;
  if (queued_bytes < kSendQueueSoftLimit) return SendAction::kQueue;
  switch (kind) {
    case SendKind::kResponse: return SendAction::kQueue;
    case SendKind::kPeriodic: return SendAction::kDefer;
    case SendKind::kLive: return SendAction::kClose;
  }
  return SendAction::kClose;
}

std::shared_mutex &ConfigReloadMutex() {
  static std::shared_mutex mutex;
  return mutex;
}

void BlockSigpipeInThisThread() {
  sigset_t set;
  sigemptyset(&set);
  sigaddset(&set, SIGPIPE);
  const int rc = pthread_sigmask(SIG_BLOCK, &set, nullptr);
  if (rc != 0) {
    Error("Unable to block SIGPIPE in the websocket thread: %s", strerror(rc));
  }
}

std::string PeerAddressString(const sockaddr_storage &addr, socklen_t addr_len) {
  if ((addr.ss_family != AF_INET) && (addr.ss_family != AF_INET6)) {
    return "";
  }

  char host[NI_MAXHOST] = {};
  const int rc = getnameinfo(reinterpret_cast<const sockaddr *>(&addr), addr_len,
                             host, sizeof(host), nullptr, 0, NI_NUMERICHOST);
  if (rc != 0) {
    return "";
  }

  std::string result(host);
  // getnameinfo keeps the scope id on a link-local address (fe80::1%eth0); the
  // hash was bound to the bare address, so drop it.
  const size_t scope = result.find('%');
  if (scope != std::string::npos) {
    result.erase(scope);
  }
  // Reduce an IPv4-mapped IPv6 address (::ffff:a.b.c.d) to its dotted form, so
  // it matches the REMOTE_ADDR the web server recorded for the same client.
  const std::string mapped_prefix = "::ffff:";
  if ((result.compare(0, mapped_prefix.size(), mapped_prefix) == 0) &&
      (result.find(':', mapped_prefix.size()) == std::string::npos) &&
      (result.find('.', mapped_prefix.size()) != std::string::npos)) {
    result.erase(0, mapped_prefix.size());
  }
  return result;
}

namespace {

const char kAnnexBStartCode[] = {0, 0, 0, 1};

bool readBigEndian(const std::string &s, size_t pos, size_t len, size_t *value) {
  if (pos + len > s.size()) return false;
  *value = 0;
  for (size_t i = 0; i < len; i++) *value = (*value << 8) | static_cast<uint8_t>(s[pos + i]);
  return true;
}

// Appends count NAL units, each behind a 2-byte length at *pos, as Annex-B.
bool appendParameterSets(const std::string &record, size_t *pos, size_t count, std::string *out) {
  for (size_t i = 0; i < count; i++) {
    size_t len;
    if (!readBigEndian(record, *pos, 2, &len) || (*pos + 2 + len > record.size())) return false;
    out->append(kAnnexBStartCode, sizeof(kAnnexBStartCode));
    out->append(record, *pos + 2, len);
    *pos += 2 + len;
  }
  return true;
}

}  // namespace

bool ExtradataToAnnexB(AVCodecID codec, const std::string &extradata, std::string *out, int *nal_length_size) {
  out->clear();
  *nal_length_size = 0;
  if (extradata.empty()) return true;

  if (codec == AV_CODEC_ID_AV1) {
    // av1C: marker and version (0x81), three bytes of fields, then the OBUs.
    if (static_cast<uint8_t>(extradata[0]) & 0x80) {
      if (extradata.size() < 4) return false;
      out->assign(extradata, 4, std::string::npos);
    } else {
      *out = extradata;
    }
    return true;
  }

  // Annex-B already (an RTSP source), or not a configuration record version 1.
  if (static_cast<uint8_t>(extradata[0]) != 1) {
    *out = extradata;
    return true;
  }

  size_t pos;
  if (codec == AV_CODEC_ID_H264) {
    // avcC: version, profile, compatibility, level, 6 bits + lengthSizeMinusOne,
    // 3 bits + SPS count, the SPSs, PPS count, the PPSs.
    if (extradata.size() < 7) return false;
    *nal_length_size = (static_cast<uint8_t>(extradata[4]) & 0x03) + 1;
    pos = 6;
    if (!appendParameterSets(extradata, &pos, static_cast<uint8_t>(extradata[5]) & 0x1f, out)) return false;
    if (pos >= extradata.size()) return false;
    const size_t pps_count = static_cast<uint8_t>(extradata[pos++]);
    return appendParameterSets(extradata, &pos, pps_count, out);
  }

  if (codec == AV_CODEC_ID_HEVC) {
    // hvcC: 21 bytes of fields, 6 bits + lengthSizeMinusOne, the array count,
    // then each array: NAL type, 2-byte NAL unit count, the NAL units.
    if (extradata.size() < 23) return false;
    *nal_length_size = (static_cast<uint8_t>(extradata[21]) & 0x03) + 1;
    const size_t arrays = static_cast<uint8_t>(extradata[22]);
    pos = 23;
    for (size_t i = 0; i < arrays; i++) {
      size_t count;
      if (!readBigEndian(extradata, pos + 1, 2, &count)) return false;
      pos += 3;
      if (!appendParameterSets(extradata, &pos, count, out)) return false;
    }
    return true;
  }

  *out = extradata;
  return true;
}

bool LengthPrefixedToAnnexB(const uint8_t *data, size_t size, int nal_length_size, std::string *out) {
  out->clear();
  if ((nal_length_size < 1) || (nal_length_size > 4)) return false;
  const size_t length_size = static_cast<size_t>(nal_length_size);
  size_t pos = 0;
  while (pos < size) {
    if (pos + length_size > size) return false;
    size_t len = 0;
    for (size_t i = 0; i < length_size; i++) len = (len << 8) | data[pos + i];
    pos += length_size;
    if (len > size - pos) return false;
    out->append(kAnnexBStartCode, sizeof(kAnnexBStartCode));
    out->append(reinterpret_cast<const char *>(data + pos), len);
    pos += len;
  }
  return true;
}

void VideoStreamInfo::Update(const AVCodecParameters *codecpar,
                             uint32_t fallback_width, uint32_t fallback_height) {
  Snapshot next;
  bool valid = false;
  if (codecpar && codecpar->codec_id != AV_CODEC_ID_NONE) {
    valid = true;
    next.codec_id = codecpar->codec_id;
    next.width = codecpar->width > 0 ? static_cast<uint32_t>(codecpar->width) : fallback_width;
    next.height = codecpar->height > 0 ? static_cast<uint32_t>(codecpar->height) : fallback_height;
    if (codecpar->extradata && codecpar->extradata_size > 0) {
      const std::string extradata(reinterpret_cast<const char *>(codecpar->extradata), codecpar->extradata_size);
      if (!ExtradataToAnnexB(next.codec_id, extradata, &next.extradata, &next.nal_length_size)) {
        Warning("Can't read the %s codec configuration for websocket passthrough; sending packets without it",
                avcodec_get_name(next.codec_id));
        next.extradata.clear();
        next.nal_length_size = 0;
      }
    }
  }

  std::lock_guard<std::mutex> lock(mutex_);
  valid_ = valid;
  snapshot_ = std::move(next);
  snapshot_.generation = ++generation_;
}

void VideoStreamInfo::Invalidate() {
  std::lock_guard<std::mutex> lock(mutex_);
  valid_ = false;
  snapshot_ = Snapshot();
  ++generation_;
}

uint64_t VideoStreamInfo::Generation() const {
  std::lock_guard<std::mutex> lock(mutex_);
  return generation_;
}

void LatestImage::MaskChanged() {
  std::lock_guard<std::mutex> lock(mutex_);
  ++mask_generation_;
  valid_ = false;
  wait_for_masked_ = true;
}

void LatestImage::Publish(const Image &image, uint64_t sequence, uint32_t mask_generation) {
  std::lock_guard<std::mutex> lock(mutex_);
  if (mask_generation != mask_generation_.load()) return;
  image_.Assign(image);
  sequence_ = sequence;
  valid_ = true;
  wait_for_masked_ = false;
}

LatestImage::Result LatestImage::Take(Image *image, uint64_t *sequence, bool stale) {
  std::lock_guard<std::mutex> lock(mutex_);
  if (stale) valid_ = false;
  if (valid_) {
    image->Assign(image_);
    *sequence = sequence_;
    return Result::kTaken;
  }
  return wait_for_masked_ ? Result::kWaitForMasked : Result::kNone;
}

void VideoStreamInfo::SetPrivacyMasked(bool masked) {
  std::lock_guard<std::mutex> lock(mutex_);
  privacy_masked_ = masked;
}

bool VideoStreamInfo::Get(AVCodecID requested_codec, Snapshot *out) const {
  std::lock_guard<std::mutex> lock(mutex_);
  if (privacy_masked_ || !valid_ || snapshot_.codec_id != requested_codec) {
    return false;
  }
  *out = snapshot_;
  return true;
}

VideoStreamInfo::Availability VideoStreamInfo::Check(AVCodecID requested_codec) const {
  std::lock_guard<std::mutex> lock(mutex_);
  if (privacy_masked_) return Availability::kPrivacyMasked;
  if (!valid_) return Availability::kNoStream;
  return snapshot_.codec_id == requested_codec ? Availability::kAvailable : Availability::kOtherCodec;
}

bool VideoStreamInfo::Valid() const {
  std::lock_guard<std::mutex> lock(mutex_);
  return valid_;
}

}  // namespace websocket

MonitorWebSocketServer::MonitorWebSocketServer(Monitor *p_monitor) :
  monitor(p_monitor),
  port(0),
  running(false) {
  authenticate_ = [this](const websocket::Credentials &credentials, const std::string &peer_addr,
                         const std::string &forwarded_for, int *http_status) {
    return authenticateWebSocketCredentials(credentials, monitor->Id(), peer_addr, forwarded_for, http_status);
  };
  viewer_allowed_ = [this](int user_id, int64_t since) {
    return websocketViewerAllowed(user_id, since, monitor->Id());
  };
}

MonitorWebSocketServer::~MonitorWebSocketServer() {
  Stop();
}

bool MonitorWebSocketServer::EnableTLS(const std::string &certificate_path, const std::string &key_path) {
  std::unique_ptr<zm::tls::ServerContext> context(new zm::tls::ServerContext());
  if (!context->Load(certificate_path, key_path)) {
    return false;
  }
  tls_context = std::move(context);
  return true;
}

bool MonitorWebSocketServer::Start(int p_port) {
  if (running) {
    return true;
  }

  port = p_port;
  if (!server.bind(port) || !server.listen() || !server.setBlocking(false)) {
    Error("Unable to start websocket server for monitor %u on port %d", monitor->Id(), port);
    server.close();
    return false;
  }

  running = true;
  server_thread = std::thread(&MonitorWebSocketServer::run, this);
  Info("Started websocket server for monitor %u on port %d", monitor->Id(), port);
  return true;
}

void MonitorWebSocketServer::Stop() {
  if (!running) {
    return;
  }

  // The worker uses the listening socket until it sees running go false (poll
  // times out every kPollTimeoutMs), so close it only once the worker is gone.
  running = false;
  if (server_thread.joinable()) {
    server_thread.join();
  }
  server.close();
}

void MonitorWebSocketServer::run() {
  websocket::BlockSigpipeInThisThread();
  std::vector<Client> clients;
  clients.reserve(8);

  while (running) {
    std::vector<pollfd> pollfds;
    pollfds.reserve(clients.size() + 1);
    pollfds.push_back({server.getReadDesc(), POLLIN, 0});

    bool read_pending = false;
    for (const Client &client : clients) {
      read_pending = read_pending || client.read_pending;
      // Always ready to read inbound frames and commands. Add POLLOUT only for
      // a direction that actually needs to write: an inbound TLS op waiting to
      // write, or a queued write that is not itself waiting for readability (if
      // it is, the always-on POLLIN wakes us to re-drive it - requesting POLLOUT
      // there would spin, since the socket stays writable).
      short events = POLLIN;
      if (client.tls_in_wants_write) {
        events |= POLLOUT;
      }
      if (!client.send_queue.empty() && !client.tls_out_wants_read) {
        events |= POLLOUT;
      }
      pollfds.push_back({client.fd, events, 0});
    }

    int poll_result = poll(pollfds.data(), pollfds.size(), read_pending ? 0 : kPollTimeoutMs);
    if (poll_result < 0) {
      if (errno == EINTR) {
        continue;
      }
      if (!running) {
        break;
      }
      Error("poll() failed in websocket server for monitor %u: %s", monitor->Id(), strerror(errno));
      break;
    }

    if (running && !pollfds.empty() && (pollfds[0].revents & POLLIN)) {
      acceptClients(&clients);
    }

    const size_t polled_client_count = pollfds.size() - 1;
    for (size_t i = 0; i < polled_client_count; ++i) {
      const short revents = pollfds[i + 1].revents;
      if (revents & (POLLERR | POLLHUP | POLLNVAL)) {
        closeClient(&clients[i]);
        continue;
      }
      Client &client = clients[i];
      // Drive the inbound side (handshake, then read) when readable, or when an
      // inbound TLS op that was waiting to write finally can: handleRead
      // re-attempts whichever operation stalled.
      if ((revents & POLLIN) || client.read_pending || ((revents & POLLOUT) && client.tls_in_wants_write)) {
        if (!handleRead(&client)) {
          closeClient(&client);
          continue;
        }
      }
      // Drive the outbound queue when writable, or when a queued write that was
      // waiting to read finally can.
      if (!client.send_queue.empty() &&
          ((revents & POLLOUT) || ((revents & POLLIN) && client.tls_out_wants_read))) {
        if (!flushWrites(&client)) {
          closeClient(&client);
        }
      }
    }

    const TimePoint now = std::chrono::steady_clock::now();
    enforceAuthentication(&clients, now);
    broadcastStatus(&clients, now);
    broadcastStreams(&clients, now);
    broadcastEvents(&clients);

    flushQueued(&clients);

    dropStalledHandshakes(&clients, now);
    dropStalledWriters(&clients, now);
    finishClosingClients(&clients, std::chrono::steady_clock::now());
    removeClosedClients(&clients);
  }

  for (Client &client : clients) {
    if (client.fd >= 0) {
      closeClient(&client);
    }
  }
}

bool MonitorWebSocketServer::acceptClients(std::vector<Client> *clients) {
  while (running) {
    sockaddr_storage addr = {};
    socklen_t addr_len = sizeof(addr);
    const int fd = ::accept(server.getReadDesc(), reinterpret_cast<sockaddr *>(&addr), &addr_len);
    if (fd < 0) {
      if ((errno == EAGAIN) || (errno == EWOULDBLOCK)) {
        return true;
      }
      Error("accept() failed in websocket server for monitor %u: %s", monitor->Id(), strerror(errno));
      return false;
    }

    if (clients->size() >= kMaxClientsPerMonitor) {
      Warning(
          "Rejecting websocket connection for monitor %u: client limit %zu reached",
          monitor->Id(),
          kMaxClientsPerMonitor);
      // With TLS there is no session yet to answer through, and a plaintext
      // reply to a client expecting a ServerHello is worse than silence.
      if (!tls_context) {
        writeFully(fd, httpResponse("HTTP/1.1 503 Service Unavailable", "Too many websocket clients"));
      }
      ::close(fd);
      continue;
    }

    if (!setNonBlocking(fd)) {
      ::close(fd);
      continue;
    }

    clients->emplace_back(fd);
    clients->back().peer_addr = websocket::PeerAddressString(addr, addr_len);
    if (tls_context) {
      clients->back().tls.reset(new zm::tls::Session(*tls_context, fd));
    }
  }

  return true;
}

bool MonitorWebSocketServer::handleTlsHandshake(Client *client, bool *done) {
  *done = false;
  const zm::tls::Result result = client->tls->Handshake();
  switch (result) {
  case zm::tls::Result::kOk:
    client->tls_in_wants_write = false;
    *done = true;
    return true;
  case zm::tls::Result::kWantRead:
    client->tls_in_wants_write = false;
    return true;
  case zm::tls::Result::kWantWrite:
    client->tls_in_wants_write = true;
    return true;
  default:
    Debug(1, "Dropping websocket client for monitor %u: TLS handshake failed", monitor->Id());
    return false;
  }
}

bool MonitorWebSocketServer::readAvailable(Client *client, bool *closed, bool *more) {
  char buffer[4096];
  *closed = false;
  *more = false;

  while (true) {
    if (client->recv_buffer.size() >= websocket::kMaxRecvBuffer) {
      *more = true;
      break;
    }
    const size_t want = std::min(sizeof(buffer), websocket::kMaxRecvBuffer - client->recv_buffer.size());
    size_t bytes_read = 0;

    if (client->tls) {
      const zm::tls::Result result = client->tls->Read(buffer, want, &bytes_read);
      if (result == zm::tls::Result::kWantRead) {
        client->tls_in_wants_write = false;
        break;
      }
      if (result == zm::tls::Result::kWantWrite) {
        // A renegotiation can make a read need the socket to be writable.
        client->tls_in_wants_write = true;
        break;
      }
      if (result == zm::tls::Result::kClosed) {
        *closed = true;
        return true;
      }
      if (result != zm::tls::Result::kOk) {
        return false;
      }
      client->tls_in_wants_write = false;
    } else {
      const ssize_t raw = ::recv(client->fd, buffer, want, 0);
      if (raw == 0) {
        *closed = true;
        return true;
      }
      if (raw < 0) {
        if ((errno == EAGAIN) || (errno == EWOULDBLOCK)) {
          break;
        }
        Error("recv() failed in websocket server for monitor %u: %s", monitor->Id(), strerror(errno));
        return false;
      }
      bytes_read = static_cast<size_t>(raw);
    }

    if (bytes_read == 0) {
      break;
    }

    client->recv_buffer.append(buffer, bytes_read);
  }

  return true;
}

bool MonitorWebSocketServer::handleRead(Client *client) {
  // TLS has to be established before there is any HTTP to look at.
  if (client->tls && !client->tls->HandshakeComplete()) {
    bool done = false;
    if (!handleTlsHandshake(client, &done)) {
      return false;
    }
    if (!done) {
      return true;
    }
  }

  client->read_pending = false;
  // Each pass reads up to kMaxRecvBuffer bytes and decodes the frames in them,
  // so several frames sent at once are handled however large they are together.
  for (int pass = 0; pass < kReadPassesPerLoop; ++pass) {
    bool closed = false;
    bool more = false;
    if (!readAvailable(client, &closed, &more)) {
      return false;
    }
    if (closed) {
      return false;
    }

    if (!client->handshake_complete) {
      if (!handleHandshake(client)) {
        return false;
      }
      // handleHandshake keeps any bytes the client pipelined after the request.
      // If the handshake is now complete, fall through to decode those frames in
      // this same call; a client that sent its first frame in the same segment
      // and then waits for our reply would otherwise stall until more data
      // arrives (which it will not).
      if (!client->handshake_complete) {
        return true;
      }
    }

    if (!decodeFrames(client)) {
      return false;
    }
    if (!more) {
      return true;
    }
    // What is left after decoding is part of one frame, and a frame DecodeFrame()
    // accepts fits in kMaxRecvBuffer, so a full buffer here can't be valid.
    if (client->recv_buffer.size() >= websocket::kMaxRecvBuffer) {
      Warning("Closing websocket client for monitor %u due to oversized message", monitor->Id());
      return false;
    }
  }
  client->read_pending = true;
  return true;
}

bool MonitorWebSocketServer::decodeFrames(Client *client) {
  // Decoded from an offset, with the consumed bytes erased once at the end:
  // erasing each frame shifts the rest of the buffer, which made a buffer of
  // many small frames quadratic to decode.
  size_t offset = 0;
  while (!client->closing && (offset < client->recv_buffer.size())) {
    websocket::Frame frame;
    size_t consumed = 0;
    const websocket::DecodeResult result =
      websocket::DecodeFrame(std::string_view(client->recv_buffer).substr(offset), &frame, &consumed);
    if (result == websocket::DecodeResult::INCOMPLETE) {
      break;
    }
    if (result == websocket::DecodeResult::ERROR) {
      return false;
    }

    offset += consumed;
    if (!handleFrame(client, frame)) {
      return false;
    }
  }
  // Whatever a closing client sends after its CLOSE is not acted on.
  if (client->closing) {
    client->recv_buffer.clear();
  } else {
    client->recv_buffer.erase(0, offset);
  }

  return true;
}

bool MonitorWebSocketServer::handleHandshake(Client *client) {
  size_t request_size = 0;
  switch (websocket::ScanHandshakeRequest(client->recv_buffer, kMaxHandshakeSize, &request_size)) {
  case websocket::HandshakeScan::kIncomplete:
    return true;
  case websocket::HandshakeScan::kTooLarge:
    return false;
  case websocket::HandshakeScan::kComplete:
    break;
  }

  const std::string request = client->recv_buffer.substr(0, request_size);
  client->recv_buffer.erase(0, request_size);

  // The request line is checked here, not only during authentication, so a
  // POST carrying upgrade headers gets 400 with auth off too.
  std::string client_key;
  std::string target;
  if (!websocket::ParseHandshakeRequest(request, &client_key, &target)) {
    writeImmediate(client, httpResponse("HTTP/1.1 400 Bad Request", "Bad websocket handshake"));
    return false;
  }

  // Authentication reads the auth options and user rows; hold off a config
  // reload in zmc until it is done.
  std::shared_lock<std::shared_mutex> config_lock(websocket::ConfigReloadMutex());
  const TimePoint now = std::chrono::steady_clock::now();
  if (config.opt_use_auth) {
    ExtractHeaderValue(request, "x-forwarded-for", &client->forwarded_for);
    const websocket::Credentials credentials = websocket::HandshakeCredentials(request, target);
    if (credentials.supplied) {
      int http_status = 401;
      const int user_id = authenticate_(credentials, client->peer_addr, client->forwarded_for, &http_status);
      if (!user_id) {
        if (http_status == 403) {
          writeImmediate(client, httpResponse("HTTP/1.1 403 Forbidden", "Forbidden"));
        } else {
          writeImmediate(client, httpResponse("HTTP/1.1 401 Unauthorized", "Authentication required"));
        }
        return false;
      }
      authenticateClient(client, user_id, false, now);
    } else {
      // A browser can't add a header to the upgrade request, so the client may
      // upgrade without credentials and send an "auth" command, within the
      // same time a handshake is allowed.
      client->auth_deadline = now + kHandshakeTimeout;
    }
  } else {
    client->authenticated = true;
  }
  config_lock.unlock();

  queueRaw(client, websocket::BuildHandshakeResponse(client_key));
  client->handshake_complete = true;
  client->next_status_at = now;
  client->next_stream_at = now;
  return true;
}

void MonitorWebSocketServer::authenticateClient(Client *client, int user_id, bool in_band, TimePoint now) {
  client->authenticated = true;
  client->user_id = user_id;
  client->auth_since = std::chrono::duration_cast<Seconds>(
      std::chrono::system_clock::now().time_since_epoch()).count();
  client->next_access_check = now + websocket::kAccessRecheck;
  client->auth_deadline = in_band ? (now + websocket::AuthLifetime(config.auth_hash_ttl)) : TimePoint();
  client->auth_notice_sent = false;
}

bool MonitorWebSocketServer::handleAuth(Client *client, const std::string &message, const std::string &request_id) {
  // zmc rewrites the auth options on a reload while this thread runs, so they
  // are read under the lock too.
  std::shared_lock<std::shared_mutex> config_lock(websocket::ConfigReloadMutex());
  if (!config.opt_use_auth) {
    return queueFrame(client, websocket::Opcode::TEXT, authOkJson(request_id, 0));
  }

  const websocket::Credentials credentials = websocket::AuthCommandCredentials(message);
  int http_status = 401;
  const int user_id =
    credentials.supplied ? authenticate_(credentials, client->peer_addr, client->forwarded_for, &http_status) : 0;
  if (!user_id) {
    Warning("Websocket authentication failed for monitor %u from %s", monitor->Id(), client->peer_addr.c_str());
    // One attempt per connection, as with credentials in the upgrade request.
    return queueFrame(client, websocket::Opcode::TEXT, authFailedJson(request_id, http_status)) &&
           startClose(client, websocket::ClosePayload(websocket::kClosePolicyViolation, "Authentication failed"));
  }
  authenticateClient(client, user_id, true, std::chrono::steady_clock::now());
  const Seconds lifetime = websocket::AuthLifetime(config.auth_hash_ttl);
  return queueFrame(client, websocket::Opcode::TEXT, authOkJson(request_id, lifetime.count()));
}

bool MonitorWebSocketServer::startClose(Client *client, const std::string &payload) {
  if (!queueFrame(client, websocket::Opcode::CLOSE, payload)) {
    return false;
  }
  client->closing = true;
  client->close_deadline = std::chrono::steady_clock::now() + kCloseDrainTimeout;
  client->subscribe_status = false;
  client->subscribe_stream = false;
  client->subscribe_events = false;
  freeClientResources(client);
  return true;
}

void MonitorWebSocketServer::enforceAuthentication(std::vector<Client> *clients, TimePoint now) {
  for (Client &client : *clients) {
    if ((client.fd < 0) || !client.handshake_complete || client.closing) {
      continue;
    }

    if (client.auth_deadline != TimePoint()) {
      if (now >= client.auth_deadline) {
        const char *reason = client.authenticated ? "Authentication expired" : "Authentication required";
        Debug(1, "Closing websocket client for monitor %u: %s", monitor->Id(), reason);
        if (!queueFrame(&client, websocket::Opcode::TEXT, errorJson(reason)) ||
            !startClose(&client, websocket::ClosePayload(websocket::kClosePolicyViolation, reason))) {
          closeClient(&client);
        }
        continue;
      }
      const Seconds remaining = std::chrono::duration_cast<Seconds>(client.auth_deadline - now);
      if (client.authenticated && !client.auth_notice_sent && (remaining <= websocket::kAuthRenewNotice)) {
        client.auth_notice_sent = true;
        if (!queueFrame(&client, websocket::Opcode::TEXT, authExpiringJson(remaining.count()))) {
          closeClient(&client);
          continue;
        }
      }
    }

    // The session outlives the login that opened it: as in zm-api, check the
    // user again, and end the session once they are disabled, have their
    // tokens revoked or lose this monitor.
    if (client.authenticated && client.user_id && (now >= client.next_access_check)) {
      client.next_access_check = now + websocket::kAccessRecheck;
      bool allowed;
      {
        std::shared_lock<std::shared_mutex> config_lock(websocket::ConfigReloadMutex());
        allowed = viewer_allowed_(client.user_id, client.auth_since);
      }
      if (!allowed) {
        Info("Ending websocket session of user %d on monitor %u: access has ended", client.user_id, monitor->Id());
        if (!queueFrame(&client, websocket::Opcode::TEXT, errorJson("Access to this stream has ended")) ||
            !startClose(&client, websocket::ClosePayload(websocket::kClosePolicyViolation, "Access ended"))) {
          closeClient(&client);
        }
      }
    }
  }
}

bool MonitorWebSocketServer::handleFrame(Client *client, const websocket::Frame &frame) {
  websocket::Opcode opcode = websocket::Opcode::TEXT;
  std::string message;
  switch (client->assembler.Add(frame, &opcode, &message)) {
  case websocket::MessageAssembler::Result::kIncomplete:
    return true;
  case websocket::MessageAssembler::Result::kError:
    Warning("Rejecting out of sequence or oversized websocket message for monitor %u", monitor->Id());
    return false;
  case websocket::MessageAssembler::Result::kControl:
    return handleControlFrame(client, frame);
  case websocket::MessageAssembler::Result::kMessage:
    break;
  }
  // Commands are JSON text; a binary message carries none.
  if (opcode != websocket::Opcode::TEXT) {
    return true;
  }
  return handleCommand(client, message);
}

bool MonitorWebSocketServer::handleControlFrame(Client *client, const websocket::Frame &frame) {
  switch (frame.opcode) {
  case websocket::Opcode::PING:
    return queueFrame(client, websocket::Opcode::PONG, frame.payload);
  case websocket::Opcode::CLOSE: {
    // Queued, not written straight to the socket: a video or image frame may be
    // part sent, and the reply's bytes would land inside its payload. Output not
    // yet started is dropped, since the client asked to stop.
    client->queued_bytes -= websocket::DropUnstartedBuffers(&client->send_queue, client->tls_write_in_flight);
    // A 1-byte close body is invalid (the code is 2 bytes), so echo none.
    const std::string reply = (frame.payload.size() == 1) ? std::string() : frame.payload.substr(0, 2);
    return startClose(client, reply);
  }
  default:
    return true;
  }
}

bool MonitorWebSocketServer::handleCommand(Client *client, const std::string &message) {
  std::string command;
  std::string request_id;
  JsonExtractQuotedField(message, "request_id", &request_id);
  if (!JsonExtractQuotedField(message, "command", &command)) {
    if (!queueFrame(client, websocket::Opcode::TEXT, errorJson("Missing command"))) {
      return false;
    }
    return true;
  }

  if (command == "auth") {
    return handleAuth(client, message, request_id);
  }
  if (!client->authenticated) {
    return queueFrame(client, websocket::Opcode::TEXT, errorJson("Authentication required"));
  }

  if (command == "status") {
    if (!queueFrame(client, websocket::Opcode::TEXT,
                    websocket::StatusReplyJson(monitor->GetWebSocketStatusJson(), request_id))) {
      return false;
    }
    return true;
  }

  if (command == "image") {
    std::string format;
    if (!JsonExtractQuotedField(message, "format", &format)) {
      format = "jpeg";
    }
    monitor->WebSocketSetLastViewed();
    Monitor::WebSocketPayload payload;
    if (!monitor->GetWebSocketImagePayload(format, &payload)) {
      if (!queueFrame(client, websocket::Opcode::TEXT, errorJson("Unable to fetch image payload"))) {
        return false;
      }
      return true;
    }
    if (!sendImagePayload(client, payload, request_id)) {
      return false;
    }
    return true;
  }

  if (command == "stream") {
    std::string codec;
    if (!JsonExtractQuotedField(message, "codec", &codec)) {
      codec = "mjpeg";
    }
    monitor->WebSocketSetLastViewed();

    Monitor::WebSocketPayload payload;
    if (codec == "mjpeg") {
      if (!monitor->GetWebSocketImagePayload("jpeg", &payload)) {
        if (!queueFrame(client, websocket::Opcode::TEXT, errorJson("Unable to fetch mjpeg stream payload"))) {
          return false;
        }
        return true;
      }
      payload.type = "stream";
      payload.format = "mjpeg";
    } else {
      packetqueue_iterator *it = monitor->CreateWebSocketVideoIterator(codec);
      if (!it) {
        if (!queueFrame(client, websocket::Opcode::TEXT, errorJson(passthroughUnavailableMessage(
                monitor->WebSocketVideoAvailability(codec), "Unsupported stream codec or payload unavailable")))) {
          return false;
        }
        return true;
      }
      const bool ok = monitor->GetNextWebSocketVideoPayload(it, codec, &payload);
      monitor->FreeWebSocketIterator(it);
      if (!ok) {
        if (!queueFrame(client, websocket::Opcode::TEXT, errorJson("Unsupported stream codec or payload unavailable"))) {
          return false;
        }
        return true;
      }
    }

    if (!sendImagePayload(client, payload, request_id)) {
      return false;
    }
    return true;
  }

  std::string topic;
  if (!JsonExtractQuotedField(message, "topic", &topic)) {
    if (!queueFrame(client, websocket::Opcode::TEXT, errorJson("Missing topic"))) {
      return false;
    }
    return true;
  }

  if (command == "subscribe") {
    if (topic == "status") {
      int interval_ms = 1000;
      if (JsonExtractIntegerField(message, "interval_ms", &interval_ms)) {
        interval_ms = std::max(100, std::min(interval_ms, 60000));
        client->status_interval = Milliseconds(interval_ms);
      }
      client->subscribe_status = true;
      // The first status goes out here with the ack, so record the generation
      // it reflects and schedule the keepalive a full interval out; the
      // coalesce floor also starts now so broadcastStatus does not send a
      // duplicate this same loop iteration (refs #2875).
      const TimePoint subscribe_now = std::chrono::steady_clock::now();
      client->status_generation = monitor->GetWebSocketStatusGeneration();
      client->next_status_at = subscribe_now + client->status_interval;
      client->status_coalesce_until =
          subscribe_now + std::min(client->status_interval, kStatusCoalesceFloor);
      if (!queueFrame(client, websocket::Opcode::TEXT, statusAckJson(topic, client->status_interval.count())) ||
          !queueFrame(client, websocket::Opcode::TEXT, monitor->GetWebSocketStatusJson())) {
        return false;
      }
    } else if (topic == "stream") {
      int interval_ms = 1000;
      if (JsonExtractIntegerField(message, "interval_ms", &interval_ms)) {
        interval_ms = std::max(100, std::min(interval_ms, 60000));
      }
      if (!JsonExtractQuotedField(message, "codec", &client->stream_codec)) {
        client->stream_codec = "mjpeg";
      }
      freeClientResources(client);
      client->subscribe_stream = true;
      monitor->WebSocketSetLastViewed();
      client->next_stream_at = std::chrono::steady_clock::now();
      if (client->stream_codec == "mjpeg") {
        client->stream_interval = Milliseconds(interval_ms);
        client->last_stream_sequence = 0;
        if (!queueFrame(client, websocket::Opcode::TEXT, statusAckJson(topic, client->stream_interval.count()))) {
          return false;
        }

        Monitor::WebSocketPayload payload;
        // Keep the image for the interval plus a margin, as broadcastStreams()
        // does, so it is still there when the first scheduled update is due.
        if (monitor->GetWebSocketImagePayload("jpeg", &payload, client->stream_interval + Milliseconds(5000))) {
          payload.type = "stream";
          payload.format = "mjpeg";
          client->last_stream_sequence = payload.sequence;
          if (!sendImagePayload(client, payload, request_id)) {
            return false;
          }
        }
        client->next_stream_at = std::chrono::steady_clock::now() + client->stream_interval;
      } else {
        client->stream_interval = Milliseconds(0);
        client->stream_it = monitor->CreateWebSocketVideoIterator(client->stream_codec);
        if (!client->stream_it) {
          using Availability = zm::websocket::VideoStreamInfo::Availability;
          const Availability availability = monitor->WebSocketVideoAvailability(client->stream_codec);
          if ((availability == Availability::kOtherCodec) || (availability == Availability::kPrivacyMasked)) {
            client->subscribe_stream = false;
            if (!queueFrame(client, websocket::Opcode::TEXT, errorJson(passthroughUnavailableMessage(
                    availability, "Unsupported stream codec or payload unavailable")))) {
              return false;
            }
            return true;
          }
          // No stream published yet, as while a paused on-demand monitor
          // resumes or the camera reconnects, or no keyframe yet: the
          // subscription waits, and broadcastStreams() starts it from the
          // first keyframe.
          Debug(1, "Monitor %u has no %s stream yet; the websocket subscription waits for it",
                monitor->Id(), client->stream_codec.c_str());
        }
        client->last_stream_sequence = 0;
        if (!queueFrame(client, websocket::Opcode::TEXT, statusAckJson(topic, 0))) {
          return false;
        }
      }
    } else if (topic == "events") {
      client->subscribe_events = true;
      client->events_subscribed_at = std::chrono::steady_clock::now();
      if (!queueFrame(client, websocket::Opcode::TEXT, statusAckJson(topic, 0))) {
        return false;
      }
    } else {
      if (!queueFrame(client, websocket::Opcode::TEXT, errorJson("Unsupported topic"))) {
        return false;
      }
    }
    return true;
  }

  if (command == "unsubscribe") {
    if (topic == "status") {
      client->subscribe_status = false;
    } else if (topic == "stream") {
      client->subscribe_stream = false;
      client->last_stream_sequence = 0;
      freeClientResources(client);
    } else if (topic == "events") {
      client->subscribe_events = false;
    } else {
      if (!queueFrame(client, websocket::Opcode::TEXT, errorJson("Unsupported topic"))) {
        return false;
      }
      return true;
    }
    if (!queueFrame(client, websocket::Opcode::TEXT, statusAckJson(topic, 0))) {
      return false;
    }
    return true;
  }

  if (!queueFrame(client, websocket::Opcode::TEXT, errorJson("Unsupported command"))) {
    return false;
  }
  return true;
}

void MonitorWebSocketServer::writeImmediate(Client *client, const std::string &payload) {
  if (!client->tls) {
    writeFully(client->fd, payload);
    return;
  }

  // The socket is non-blocking, so a bounded wait per chunk. This only runs on
  // paths that close the connection immediately afterwards, so giving up early
  // costs an error response, not correctness.
  size_t offset = 0;
  const int kDeadlineMs = 200;
  while (offset < payload.size()) {
    size_t written = 0;
    const zm::tls::Result result = client->tls->Write(payload.data() + offset, payload.size() - offset, &written);
    if (result == zm::tls::Result::kOk) {
      offset += written;
      continue;
    }
    if ((result == zm::tls::Result::kWantRead) || (result == zm::tls::Result::kWantWrite)) {
      struct pollfd pfd = {client->fd, static_cast<short>(result == zm::tls::Result::kWantWrite ? POLLOUT : POLLIN), 0};
      if (poll(&pfd, 1, kDeadlineMs) <= 0) {
        return;
      }
      continue;
    }
    return;
  }
}

bool MonitorWebSocketServer::flushWrites(Client *client) {
  while (!client->send_queue.empty()) {
    PendingBuffer &pending = client->send_queue.front();
    size_t bytes_sent = 0;

    if (client->tls) {
      const zm::tls::Result result = client->tls->Write(
          pending.data.data() + pending.offset, pending.data.size() - pending.offset, &bytes_sent);
      if (result == zm::tls::Result::kWantWrite) {
        client->tls_out_wants_read = false;
        client->tls_write_in_flight = true;
        return true;
      }
      if (result == zm::tls::Result::kWantRead) {
        // Mid-renegotiation the write needs readable data first; wait for
        // POLLIN rather than spinning on a writable socket.
        client->tls_out_wants_read = true;
        client->tls_write_in_flight = true;
        return true;
      }
      if (result == zm::tls::Result::kClosed) {
        return false;
      }
      if (result != zm::tls::Result::kOk) {
        return false;
      }
      client->tls_out_wants_read = false;
      client->tls_write_in_flight = false;
    } else {
      const ssize_t raw =
        ::send(client->fd, pending.data.data() + pending.offset, pending.data.size() - pending.offset, MSG_NOSIGNAL);
      if (raw < 0) {
        if ((errno == EAGAIN) || (errno == EWOULDBLOCK)) {
          return true;
        }
        Error("send() failed in websocket server for monitor %u: %s", monitor->Id(), strerror(errno));
        return false;
      }
      bytes_sent = static_cast<size_t>(raw);
    }

    if (bytes_sent == 0) {
      return true;
    }

    client->bytes_written += bytes_sent;
    pending.offset += bytes_sent;
    if (pending.offset >= pending.data.size()) {
      client->queued_bytes -= pending.data.size();
      client->send_queue.pop_front();
    }
  }

  return true;
}

void MonitorWebSocketServer::flushQueued(std::vector<Client> *clients) {
  for (Client &client : *clients) {
    if ((client.fd >= 0) && !client.send_queue.empty() && !flushWrites(&client)) {
      closeClient(&client);
    }
  }
}

void MonitorWebSocketServer::finishClosingClients(std::vector<Client> *clients, TimePoint now) {
  for (Client &client : *clients) {
    if ((client.fd >= 0) && client.closing && (client.send_queue.empty() || (now >= client.close_deadline))) {
      closeClient(&client);
    }
  }
}

void MonitorWebSocketServer::closeClient(Client *client) {
  if (client->tls) {
    client->tls->Shutdown();
    client->tls.reset();
  }
  freeClientResources(client);
  client->send_queue.clear();
  client->queued_bytes = 0;
  if (client->fd >= 0) {
    ::close(client->fd);
  }
  client->fd = -1;
}

bool MonitorWebSocketServer::sendImagePayload(
    Client *client,
    const Monitor::WebSocketPayload &payload,
    const std::string &request_id) {
  return
      queueFrame(client, websocket::Opcode::TEXT, metadataJson(monitor->Id(), payload, request_id)) &&
      queueFrame(client, websocket::Opcode::BINARY, payload.payload);
}

void MonitorWebSocketServer::freeClientResources(Client *client) {
  if (client->stream_it) {
    monitor->FreeWebSocketIterator(client->stream_it);
    client->stream_it = nullptr;
  }
}

bool MonitorWebSocketServer::queueRaw(Client *client, std::string payload) {
  if (websocket::DecideSend(client->queued_bytes, websocket::SendKind::kResponse) == websocket::SendAction::kClose) {
    Warning(
        "Closing websocket client for monitor %u: %zu bytes are waiting to be sent (limit %zu)",
        monitor->Id(),
        client->queued_bytes,
        websocket::kSendQueueHardLimit);
    return false;
  }
  client->queued_bytes += payload.size();
  client->send_queue.push_back({std::move(payload), 0});
  return true;
}

bool MonitorWebSocketServer::queueFrame(Client *client, websocket::Opcode opcode, const std::string &payload) {
  return queueRaw(client, websocket::EncodeFrame(opcode, payload));  // moved: temporary binds to by-value param
}

bool MonitorWebSocketServer::periodicSendAllowed(Client *client) {
  switch (websocket::DecideSend(client->queued_bytes, websocket::SendKind::kPeriodic)) {
  case websocket::SendAction::kQueue:
    return true;
  case websocket::SendAction::kDefer:
    return false;
  case websocket::SendAction::kClose:
    break;
  }
  // A response can take the backlog past the hard limit; a client that has
  // stopped reading would otherwise keep its slot and buffer forever.
  Warning("Closing websocket client for monitor %u: %zu bytes are waiting to be sent (limit %zu)",
          monitor->Id(), client->queued_bytes, websocket::kSendQueueHardLimit);
  closeClient(client);
  return false;
}

void MonitorWebSocketServer::broadcastStatus(std::vector<Client> *clients, TimePoint now) {
  const uint64_t generation = monitor->GetWebSocketStatusGeneration();
  std::string status;  // built on demand, reused across clients
  for (Client &client : *clients) {
    if ((client.fd < 0) || !client.handshake_complete || !client.subscribe_status) {
      continue;
    }
    // Keepalive: a status frame is due by next_status_at regardless of changes.
    const bool keepalive_due =
        (client.next_status_at.time_since_epoch().count() == 0) || (now >= client.next_status_at);
    // On change: push as soon as the monitor's generation moves past what this
    // client last saw, but no more often than the coalesce floor.
    const bool changed = generation != client.status_generation;
    const bool coalesce_ok = now >= client.status_coalesce_until;
    if (!keepalive_due && !(changed && coalesce_ok)) {
      continue;
    }
    // Still sending something large (a raw frame): send the then-current
    // status once it has drained.
    if (!periodicSendAllowed(&client)) {
      continue;
    }
    if (status.empty()) {
      status = monitor->GetWebSocketStatusJson();
    }
    if (!queueFrame(&client, websocket::Opcode::TEXT, status)) {
      closeClient(&client);
      continue;
    }
    client.status_generation = generation;
    client.next_status_at = now + client.status_interval;
    const Milliseconds floor = std::min(client.status_interval, kStatusCoalesceFloor);
    client.status_coalesce_until = now + floor;
  }
}

void MonitorWebSocketServer::broadcastStreams(std::vector<Client> *clients, TimePoint now) {
  for (Client &client : *clients) {
    if ((client.fd < 0) || !client.handshake_complete || !client.subscribe_stream) {
      continue;
    }
    monitor->WebSocketSetLastViewed();
    if (client.stream_codec == "mjpeg") {
      if ((client.next_stream_at.time_since_epoch().count() != 0) && (now < client.next_stream_at)) {
        continue;
      }
      // Skip this frame while earlier output drains; the next one is newer.
      if (!periodicSendAllowed(&client)) {
        continue;
      }

      Monitor::WebSocketPayload payload;
      if (monitor->GetWebSocketImagePayload("jpeg", &payload, client.stream_interval + Milliseconds(5000),
                                            client.last_stream_sequence)) {
        payload.type = "stream";
        payload.format = "mjpeg";
        if (!sendImagePayload(&client, payload, "")) {
          closeClient(&client);
          continue;
        }
        client.last_stream_sequence = payload.sequence;
      }
      client.next_stream_at = now + client.stream_interval;
      continue;
    }

    // An iterator holds back the packet queue's trimming, so a client must not
    // keep one while its codec is not being produced: the queue would grow for
    // as long as it stayed connected.
    using Availability = zm::websocket::VideoStreamInfo::Availability;
    const Availability availability = monitor->WebSocketVideoAvailability(client.stream_codec);
    if (availability != Availability::kAvailable) {
      freeClientResources(&client);
      if (availability == Availability::kOtherCodec || availability == Availability::kPrivacyMasked) {
        // The camera came back with another codec, which this client cannot
        // decode, or Privacy zones were added. Tell it, so it can subscribe
        // again with the new codec or with mjpeg.
        Debug(1, "Monitor %u can no longer send %s; ending a websocket stream subscription",
              monitor->Id(), client.stream_codec.c_str());
        client.subscribe_stream = false;
        client.last_stream_sequence = 0;
        if (!queueFrame(&client, websocket::Opcode::TEXT, errorJson(passthroughUnavailableMessage(availability,
                        "Stream codec " + client.stream_codec + " is no longer produced by this monitor")))) {
          closeClient(&client);
        }
      }
      // Otherwise the camera is reconnecting: start again from a keyframe of
      // the new stream once it is published.
      continue;
    }

    if (!client.stream_it) {
      // Waits for the first keyframe of a new stream.
      client.stream_it = monitor->CreateWebSocketVideoIterator(client.stream_codec);
      if (!client.stream_it) {
        continue;
      }
    }

    int packets_sent = 0;
    while (packets_sent < 64) {
      if (websocket::DecideSend(client.queued_bytes, websocket::SendKind::kLive) == websocket::SendAction::kClose) {
        Warning("Closing websocket client for monitor %u: it is not keeping up with the %s stream "
                "(%zu bytes waiting to be sent)", monitor->Id(), client.stream_codec.c_str(), client.queued_bytes);
        closeClient(&client);
        break;
      }
      Monitor::WebSocketPayload payload;
      if (!monitor->GetNextWebSocketVideoPayload(client.stream_it, client.stream_codec, &payload)) {
        break;
      }
      if (!sendImagePayload(&client, payload, "")) {
        closeClient(&client);
        break;
      }
      client.last_stream_sequence = payload.sequence;
      packets_sent++;
    }
  }
}

void MonitorWebSocketServer::broadcastEvents(std::vector<Client> *clients) {
  bool have_subscribers = false;
  for (const Client &client : *clients) {
    if ((client.fd >= 0) && client.handshake_complete && client.subscribe_events) {
      have_subscribers = true;
      break;
    }
  }
  if (!have_subscribers) {
    return;
  }

  const std::vector<websocket::QueuedEvent> events = monitor->DrainWebSocketMessages();
  if (events.empty()) {
    return;
  }

  for (Client &client : *clients) {
    if ((client.fd < 0) || !client.handshake_complete || !client.subscribe_events) {
      continue;
    }
    for (const websocket::QueuedEvent &event : events) {
      if (!websocket::EventIsNewTo(event, client.events_subscribed_at)) {
        continue;
      }
      if (!queueFrame(&client, websocket::Opcode::TEXT, event.json)) {
        closeClient(&client);
        break;
      }
    }
  }
}

void MonitorWebSocketServer::dropStalledHandshakes(std::vector<Client> *clients, TimePoint now) {
  for (Client &client : *clients) {
    if ((client.fd < 0) || client.handshake_complete) {
      continue;
    }
    if ((now - client.accepted_at) < kHandshakeTimeout) {
      continue;
    }
    Debug(1, "Closing websocket client for monitor %u that never completed its handshake", monitor->Id());
    closeClient(&client);
  }
}

void MonitorWebSocketServer::dropStalledWriters(std::vector<Client> *clients, TimePoint now) {
  for (Client &client : *clients) {
    // A closing client has its own deadline.
    if ((client.fd < 0) || client.closing) {
      continue;
    }
    if (client.send_queue.empty() || (client.bytes_written != client.stall_bytes_written)) {
      client.stall_bytes_written = client.bytes_written;
      client.write_stall_since = now;
      continue;
    }
    if ((now - client.write_stall_since) < kWriteStallTimeout) {
      continue;
    }
    Warning("Closing websocket client for monitor %u: %zu bytes queued and none sent for %d seconds",
            monitor->Id(), client.queued_bytes, static_cast<int>(kWriteStallTimeout.count()));
    closeClient(&client);
  }
}

void MonitorWebSocketServer::removeClosedClients(std::vector<Client> *clients) {
  clients->erase(
      std::remove_if(
          clients->begin(),
          clients->end(),
          [](const Client &client) { return client.fd < 0; }),
      clients->end());
}

}  // namespace zm
