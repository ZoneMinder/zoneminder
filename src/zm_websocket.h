#ifndef ZM_WEBSOCKET_H
#define ZM_WEBSOCKET_H

#include "zm_comms.h"
#include "zm_monitor.h"
#include "zm_tls.h"
#include "zm_time.h"
#include "zm_websocket_stream_info.h"

#include <sys/socket.h>

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <functional>
#include <memory>
#include <shared_mutex>
#include <string>
#include <string_view>
#include <thread>
#include <vector>

namespace zm {
namespace websocket {

enum class Opcode : uint8_t {
  CONTINUATION = 0x0,
  TEXT = 0x1,
  BINARY = 0x2,
  CLOSE = 0x8,
  PING = 0x9,
  PONG = 0xA
};

// Largest client frame or reassembled message accepted. Clients send only short JSON
// commands; the limit matches zm-api's MAX_SIGNALING_BYTES.
constexpr size_t kMaxMessageSize = 256 * 1024;
// Largest client frame header: 2 bytes, an 8-byte length and a 4-byte mask.
constexpr size_t kMaxFrameHeaderSize = 14;
// Bytes read from a client before the frames in them are decoded: one frame of
// the largest payload DecodeFrame() accepts. A client may send several frames
// at once, so reading stops here and resumes after decoding.
constexpr size_t kMaxRecvBuffer = kMaxMessageSize + kMaxFrameHeaderSize;

struct Frame {
  bool fin = true;
  bool masked = false;
  Opcode opcode = Opcode::TEXT;
  std::string payload;
};

enum class DecodeResult {
  OK,
  INCOMPLETE,
  ERROR
};

std::string ComputeAcceptKey(const std::string &client_key);
bool ExtractHandshakeKey(const std::string &request, std::string *client_key);
bool ExtractHandshakeRequestTarget(const std::string &request, std::string *target);
bool ExtractAuthorizationBearerToken(const std::string &request, std::string *token);
std::string BuildHandshakeResponse(const std::string &client_key);
std::string EncodeFrame(Opcode opcode, const std::string &payload, bool fin = true);
// Fails a frame with RSV bits set (no extension is negotiated) or a reserved
// opcode, as RFC 6455 5.2 requires, besides malformed and unmasked frames.
DecodeResult DecodeFrame(std::string_view buffer, Frame *frame, size_t *consumed);
// Checks the request line (GET, HTTP/x) and reads Sec-WebSocket-Key. False means
// the upgrade is refused with 400, whether or not authentication is on.
bool ParseHandshakeRequest(const std::string &request, std::string *client_key, std::string *target);

// Credentials a client presents in the upgrade request or an "auth" command.
struct Credentials {
  // Any credential was given, even an empty one; then it has to be good.
  bool supplied = false;
  // A JWT was given (Bearer, token or jwt_token); nothing else is then tried.
  bool token_given = false;
  std::string token;
  std::string auth_hash;
  std::string username;
  std::string password;
};
// From the upgrade request: an Authorization Bearer token, or the query
// string's jwt_token, token, auth (with username) or username and password.
Credentials HandshakeCredentials(const std::string &request, const std::string &target);
// From {"command":"auth",...}: its token, auth (with username), or username
// and password members.
Credentials AuthCommandCredentials(const std::string &message);
// How long an "auth" command's authentication lasts: ZM_AUTH_HASH_TTL hours,
// or 2 when that is not a positive number, as for auth hashes.
Seconds AuthLifetime(int ttl_hours);
// The body of a CLOSE frame: the status code, big endian, then the reason.
std::string ClosePayload(uint16_t code, const std::string &reason);
// RFC 6455 7.4.1: the message broke the server's policy.
constexpr uint16_t kClosePolicyViolation = 1008;
// How often a session's user is checked again: still enabled, tokens not
// revoked, and still allowed to view the monitor. zm-api uses the same.
constexpr Seconds kAccessRecheck = Seconds(60);
// How long before an "auth" command's authentication expires the client is
// told to send another.
constexpr Seconds kAuthRenewNotice = Seconds(300);

enum class HandshakeScan {
  kIncomplete,
  kComplete,
  kTooLarge
};
// Looks for the end of the HTTP upgrade request in the first max_size bytes of
// what a client sent; frames it sent straight after the request may follow.
// On kComplete, *request_size is the length of the request, blank line included.
HandshakeScan ScanHandshakeRequest(const std::string &buffer, size_t max_size, size_t *request_size);

// Reassembles a data message sent as a TEXT or BINARY frame with FIN clear and
// CONTINUATION frames after it (RFC 6455 5.4). Control frames may arrive between
// the fragments and are handed back to be handled at once.
class MessageAssembler {
 public:
  enum class Result {
    kIncomplete,  // a fragment was kept; wait for the rest
    kMessage,     // *opcode and *message hold a whole TEXT or BINARY message
    kControl,     // the frame is a control frame: handle it as it is
    kError        // out of sequence or too large: fail the connection
  };
  explicit MessageAssembler(size_t max_size) : max_size_(max_size) {}
  Result Add(const Frame &frame, Opcode *opcode, std::string *message);

 private:
  size_t max_size_;
  bool in_progress_ = false;
  Opcode opcode_ = Opcode::TEXT;
  std::string buffer_;
};

struct PendingBuffer {
  std::string data;
  size_t offset = 0;
};

// Removes the queued output that has not started going out, keeping a buffer
// that is part sent so the peer still gets whole frames. Returns the bytes
// removed. Used before queueing a close reply. front_in_flight keeps the front
// buffer even at offset 0: a TLS write that returned want-read/write may have
// taken some of it already and must be retried with the same buffer.
size_t DropUnstartedBuffers(std::deque<PendingBuffer> *queue, bool front_in_flight);
// MIN_WEBSOCKET_PORT + monitor id, or 0 when that is not a TCP port (1-65535).
unsigned int MonitorWebSocketPort(int base_port, unsigned int monitor_id);

// Blocks SIGPIPE in the calling thread. Both TLS backends write to the socket
// without MSG_NOSIGNAL, so a peer that disconnects during TLS I/O would
// otherwise raise SIGPIPE, whose default action terminates zmc. The write fails
// with EPIPE instead. SIGPIPE from a write is directed at the writing thread,
// so blocking it here leaves the rest of the process alone.
void BlockSigpipeInThisThread();

// zmLoadStaticConfig() and zmLoadDBConfig() overwrite the option values and the
// strings behind them, which the WebSocket threads read while authenticating a
// handshake or encoding a JPEG. zmc holds this exclusively while it reloads the
// config, and a WebSocket thread holds it shared while it reads the config.
std::shared_mutex &ConfigReloadMutex();

// What to do with output for a client whose send queue holds queued_bytes.
// The limits are on the backlog already waiting, not on what is added: a raw
// rgba or yuv420p frame above about 1080p is by itself bigger than the soft
// limit, and must still go to a client that is keeping up, and a status update
// or reply queued behind it must not count against that client.
//   kResponse - a reply to the client's request, or an event: always queued
//   kPeriodic - a status keepalive or MJPEG frame: waits while over the soft
//               limit, and a later one goes out once the backlog drains
//   kLive     - passthrough video: a client over the soft limit is not keeping
//               up, and is closed, since its iterator holds back the packet queue
// Past the hard limit the client is not reading at all, and is closed.
enum class SendKind { kResponse, kPeriodic, kLive };
enum class SendAction { kQueue, kDefer, kClose };
constexpr size_t kSendQueueSoftLimit = 8 * 1024 * 1024;
constexpr size_t kSendQueueHardLimit = 64 * 1024 * 1024;
SendAction DecideSend(size_t queued_bytes, SendKind kind);

// Converts image to dst_format for a raw payload, with rows dst_align bytes
// apart, into *output, and sets *line_size to the first plane's row length.
// Works from the image's own pixel format, so planar YUV keeps its chroma.
bool EncodeRawImage(const Image &image, AVPixelFormat dst_format, int dst_align,
                    std::string *output, uint32_t *line_size);

// Bytes a JPEG of a width x height image can take in the worst case (4:4:4,
// incompressible content, as libjpeg-turbo's tjBufSize() works it out), plus
// room for markers, and never less than ZM_MAX_IMAGE_SIZE. The JPEG
// destination copies into the buffer without a capacity check.
size_t JpegBufferSize(unsigned int width, unsigned int height);

// Formats the numeric IP of an accepted peer (the sockaddr accept() filled in),
// or "" when it cannot be determined. An IPv4-mapped IPv6 address is reduced to
// its plain dotted form so it matches the REMOTE_ADDR the web server would have
// recorded when it generated an IP-bound auth hash.
std::string PeerAddressString(const sockaddr_storage &addr, socklen_t addr_len);

}  // namespace websocket

class MonitorWebSocketServer {
  friend class MonitorWebSocketServerTestPeer;

 public:
  explicit MonitorWebSocketServer(Monitor *monitor);
  ~MonitorWebSocketServer();

  bool Start(int port);
  void Stop();

  // Enables TLS for subsequently accepted clients. Must be called before
  // Start(). Returns false if the certificate or key cannot be used, in which
  // case the caller should not start the listener at all rather than fall back
  // to plaintext.
  bool EnableTLS(const std::string &certificate_path, const std::string &key_path);

 private:
  using PendingBuffer = websocket::PendingBuffer;

  struct Client {
    explicit Client(int p_fd) : fd(p_fd) {}

    int fd;
    // Numeric IP of the peer, captured at accept(). Used to validate an
    // IP-bound auth hash, which zmc has no CGI REMOTE_ADDR for (refs #2875).
    std::string peer_addr;
    // When the connection was accepted, so a peer that never finishes the TLS
    // or HTTP handshake can be reaped instead of occupying a slot forever.
    TimePoint accepted_at = std::chrono::steady_clock::now();
    // Null when the listener is plaintext. When set, every byte to and from
    // this client goes through it. TLS can want the socket readable to write or
    // writable to read (handshake, renegotiation), so each direction records
    // which poll condition its pending operation is waiting on:
    //   tls_in_wants_write  - the handshake or a read is waiting to write
    //   tls_out_wants_read  - a queued write is waiting to read
    // The poll() request and the ready-event dispatch honour both, otherwise a
    // write blocked on readability spins on POLLOUT and an inbound op blocked on
    // writability is never re-driven.
    std::unique_ptr<zm::tls::Session> tls;
    bool tls_in_wants_write = false;
    bool tls_out_wants_read = false;
    // The front of send_queue was handed to a TLS write that has to be retried
    // (want-read/write); it may already be partly in a record.
    bool tls_write_in_flight = false;
    bool handshake_complete = false;
    bool subscribe_status = false;
    bool subscribe_events = false;
    bool subscribe_stream = false;
    // When this client subscribed to events; it is sent only events queued since.
    TimePoint events_subscribed_at = {};
    Milliseconds status_interval = Milliseconds(1000);
    Milliseconds stream_interval = Milliseconds(1000);
    // next_status_at is the keepalive deadline: a status frame goes out by then
    // even when nothing changed. status_generation is the monitor generation
    // last sent to this client; a status frame also goes out as soon as the
    // monitor's generation advances past it, bounded by status_coalesce_until so
    // a burst of changes cannot flood the client (refs #2875).
    uint64_t status_generation = 0;
    TimePoint status_coalesce_until = {};
    TimePoint next_status_at = {};
    TimePoint next_stream_at = {};
    std::string stream_codec = "mjpeg";
    uint64_t last_stream_sequence = 0;
    packetqueue_iterator *stream_it = nullptr;
    // X-Forwarded-For from the upgrade request, for an IP-bound auth hash sent
    // in an "auth" command later.
    std::string forwarded_for;
    // With OPT_USE_AUTH, nothing but "auth" is answered until the upgrade or an
    // "auth" command presented good credentials. Always set without it.
    bool authenticated = false;
    // Who authenticated, and when (unix seconds): rechecked every
    // kAccessRecheck, and tokens revoked after auth_since end the session.
    int user_id = 0;
    int64_t auth_since = 0;
    TimePoint next_access_check = {};
    // When an "auth" command is due: the deadline for the first one, when the
    // upgrade carried no credentials, or the end of an "auth" command's
    // authentication. Zero when none is needed.
    TimePoint auth_deadline = {};
    bool auth_notice_sent = false;
    std::string recv_buffer;
    // handleRead() stopped after its pass limit with input left to read. The
    // next loop polls without waiting and reads again: TLS may hold decrypted
    // bytes that poll() cannot report.
    bool read_pending = false;
    websocket::MessageAssembler assembler{websocket::kMaxMessageSize};
    // Set once the client sent CLOSE and the reply is queued: nothing more is
    // read or sent, and the connection closes when the reply has drained or at
    // close_deadline, whichever comes first.
    bool closing = false;
    TimePoint close_deadline = {};
    std::deque<PendingBuffer> send_queue;
    size_t queued_bytes = 0;
    // Bytes sent so far, and its value and the time when dropStalledWriters()
    // last saw it change or the queue empty: a queue that sends nothing for
    // kWriteStallTimeout belongs to a client that has stopped reading.
    uint64_t bytes_written = 0;
    uint64_t stall_bytes_written = 0;
    TimePoint write_stall_since = {};
  };

  Monitor *monitor;
  int port;
  // Checks credentials for this monitor: the user's id, or 0 with
  // *http_status set to 401 or 403. Tests, which have no database, replace it.
  std::function<int(const websocket::Credentials &credentials, const std::string &peer_addr,
                    const std::string &forwarded_for, int *http_status)> authenticate_;
  // Whether user_id, authenticated at since, may still view this monitor.
  // Tests replace it.
  std::function<bool(int user_id, int64_t since)> viewer_allowed_;
  std::unique_ptr<zm::tls::ServerContext> tls_context;
  std::atomic<bool> running;
  TcpInetServer server;
  std::thread server_thread;

  void run();
  bool acceptClients(std::vector<Client> *clients);
  bool handleRead(Client *client);
  // Drives the TLS handshake. Returns false if the client should be dropped.
  // Sets *done when the session is ready for application data.
  bool handleTlsHandshake(Client *client, bool *done);
  // Reads through TLS or the raw socket as appropriate, until there is nothing
  // more or recv_buffer holds kMaxRecvBuffer bytes; *more is set in the second
  // case. *closed is set when the peer went away.
  bool readAvailable(Client *client, bool *closed, bool *more);
  // Decodes and handles the complete frames in recv_buffer.
  bool decodeFrames(Client *client);
  // Writes a short payload immediately, through TLS when the client has it.
  // Only for responses on connections that are about to be closed.
  void writeImmediate(Client *client, const std::string &payload);
  bool handleHandshake(Client *client);
  bool handleFrame(Client *client, const websocket::Frame &frame);
  bool handleControlFrame(Client *client, const websocket::Frame &frame);
  bool handleCommand(Client *client, const std::string &message);
  bool handleAuth(Client *client, const std::string &message, const std::string &request_id);
  // Records a successful authentication. An "auth" command's lasts
  // AuthLifetime(); the upgrade's lasts the connection, subject to the recheck.
  void authenticateClient(Client *client, int user_id, bool in_band, TimePoint now);
  // Queues a CLOSE with payload and stops the client: no more input is acted
  // on, and it is closed once the queue drains or at close_deadline.
  bool startClose(Client *client, const std::string &payload);
  // Closes clients whose "auth" is overdue, warns those whose authentication
  // is about to expire, and rechecks each session's user every kAccessRecheck.
  void enforceAuthentication(std::vector<Client> *clients, TimePoint now);
  // Closes clients whose close reply has drained or whose close deadline passed.
  void finishClosingClients(std::vector<Client> *clients, TimePoint now);
  bool flushWrites(Client *client);
  // Writes what the broadcasts queued, closing a client whose write fails.
  void flushQueued(std::vector<Client> *clients);
  void closeClient(Client *client);
  bool sendImagePayload(Client *client, const Monitor::WebSocketPayload &payload, const std::string &request_id);
  void freeClientResources(Client *client);
  bool queueRaw(Client *client, std::string payload);
  bool queueFrame(Client *client, websocket::Opcode opcode, const std::string &payload);
  // For a status or MJPEG update: true to send now, false to skip it while
  // output drains. Closes the client when its backlog is past the hard limit.
  bool periodicSendAllowed(Client *client);
  void broadcastStatus(std::vector<Client> *clients, TimePoint now);
  void broadcastStreams(std::vector<Client> *clients, TimePoint now);
  void broadcastEvents(std::vector<Client> *clients);
  void removeClosedClients(std::vector<Client> *clients);
  // Closes clients that connected but never completed the websocket handshake.
  void dropStalledHandshakes(std::vector<Client> *clients, TimePoint now);
  // Closes clients whose queued output has not moved for kWriteStallTimeout.
  void dropStalledWriters(std::vector<Client> *clients, TimePoint now);
};

}  // namespace zm

#endif  // ZM_WEBSOCKET_H
