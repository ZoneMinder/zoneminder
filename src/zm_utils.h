//
// ZoneMinder General Utility Functions, $Date$, $Revision$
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

#ifndef ZM_UTILS_H
#define ZM_UTILS_H

#include "zm_define.h"
#include <algorithm>
#include <chrono>
#include <ctime>
#include <functional>
#include <map>
#include <memory>
#include <thread>
#include "span.hpp"
#include <stdexcept>
#include <string>
#include <sys/time.h>
#include <vector>
#include <cstring>


#ifdef NDEBUG
#define ASSERT(x) do { (void) sizeof(x); } while (0)
#else
#include <cassert>
#define ASSERT(x) assert(x)
#endif

typedef std::vector<std::string> StringVector;

// Bounded string copy into a fixed-size buffer that ALWAYS null-terminates
// (unlike strcpy, which overflows, and strncpy, which skips the terminator on
// truncation). Copies at most n bytes from src when n >= 0 (for
// delimiter-bounded fields where src is not null-terminated at the field end),
// otherwise up to src's null terminator. dst holds `size` bytes.
inline void zm_strncpy(char *dst, const char *src, size_t size, ssize_t n = -1) {
  if (!size) return;
  size_t len = (n >= 0) ? static_cast<size_t>(n) : strlen(src);
  if (len >= size) len = size - 1;
  memcpy(dst, src, len);
  dst[len] = '\0';
}

std::string escape_json_string(std::string input);
std::string remove_newlines(std::string input);
std::string Trim(const std::string &str, const std::string &char_set);
// Replaces every byte that is not part of a well formed UTF-8 sequence with '?'
std::string Utf8Sanitize(const std::string &str);
inline std::string TrimSpaces(const std::string &str) { return Trim(str, " \t"); }
// The first max_chars UTF-8 characters of str, never splitting one.
std::string Utf8Truncate(const std::string &str, size_t max_chars);
std::string ReplaceAll(std::string str, const std::string &old_value, const std::string &new_value);
inline std::string ShellEscape(const std::string &str) {
  std::string result = "'";
  for (char c : str) {
    if (c == '\'')
      result += "'\\''";
    else
      result += c;
  }
  result += "'";
  return result;
}
inline std::string StringToUpper(std::string str) {
  std::transform(str.begin(), str.end(), str.begin(), ::toupper);
  return str;
}
inline std::string StringToLower(std::string str) {
  std::transform(str.begin(), str.end(), str.begin(), ::tolower);
  return str;
}

StringVector Split(const std::string &str, char delim);
StringVector Split(const std::string &str, const std::string &delim, size_t limit = 0);
std::pair<std::string, std::string> PairSplit(const std::string &str, char delim);

std::string Join(const StringVector &values, const std::string &delim = ",");

// The effective client address of a CGI request. X-Forwarded-For is only
// honoured when remote_addr is one of trusted_proxies (comma/space separated,
// exact match); the right-most hop that is not itself a trusted proxy is then
// the client. Must match getRemoteAddr() in web/includes/Network.php, which
// generates the IP-bound auth hashes this is used to validate.
std::string ClientAddress(const std::string &remote_addr,
                          const std::string &forwarded_for,
                          const std::string &trusted_proxies);

// The host part of a URL: an IPv6 literal (contains ':') is wrapped in
// brackets unless it already is, so a port can follow it. Matches
// Server::Url() in web/includes/Server.php.
std::string UrlHost(const std::string &host);

// Separator characters between entries in a monitor's Options field. The ui
// offers a textarea, so an option may be on its own line as well as after a
// comma. av_dict_parse_string() takes a set of separator characters and skips
// empty entries, so a blank line, crlf or a trailing newline all just work.
constexpr const char kOptionSeparators[] = ",\r\n";

inline bool StartsWith(const std::string &haystack, const std::string &needle) {
  return (haystack.substr(0, needle.length()) == needle);
}

__attribute__((format(printf, 1, 2)))
std::string stringtf(const char* format, ...);

std::string ByteArrayToHexString(nonstd::span<const uint8> bytes);

// Parses an AV1 LEB128 value (at most 8 bytes) and returns the bytes consumed.
size_t zm_parse_leb128(const unsigned char *data, size_t max_size, uint32_t &value);

std::string Base64Encode(const std::string &str);

std::string TimevalToString(timeval tv);

extern unsigned int sse_version;
extern unsigned int neonversion;

// The CPU the capture process was running on when RecordCaptureCpu() was last
// called, or -1 if it could not be determined.
extern int our_cpu;
// Record the calling thread's current CPU in our_cpu and return it (-1 on
// failure, or where CPU affinity is unsupported).
int RecordCaptureCpu();
// Parse a Linux cpu list such as "0-3,8,10-11" into CPU indices. Exposed for
// testing.
std::vector<int> parse_cpu_list(const std::string &list);
// The subset of a last-level-cache CPU set that is worth pinning to. A set
// that spans more than one CPU is returned unchanged; a set of one CPU (or
// empty) means the capture CPU's last-level cache is private to that core, so
// there is no shared cache to exploit and pinning there would only serialize a
// monitor's threads onto one core. Returns empty in that case, i.e. "do not
// pin". Pure and exposed for testing. (On e.g. AmpereOne, where every cache
// level is per-core, this makes CPU affinity a correct no-op.)
std::vector<int> cpu_set_for_pinning(const std::vector<int> &shared_set);
// The CPUs to pin to: the cache-sharing set intersected with the CPUs the thread
// is already allowed to run on, so pinning never widens an administrator's
// restriction (taskset, systemd CPUAffinity=) onto CPUs reserved for other
// workloads. Returns empty (do not pin) when fewer than two CPUs remain, since a
// single core offers no shared cache to exploit and would only serialize the
// threads. Pure and exposed for testing.
std::vector<int> capture_pin_cpus(const std::vector<int> &cache_cpus,
                                  const std::vector<int> &allowed_cpus);
// Pin thread to the set of CPUs that share the capture CPU's last-level cache,
// so a monitor's worker threads stay cache-local to capture without being
// capped on a single core. No-op returning false when the capture CPU is
// unknown, when that cache is private to a single core (nothing shared to
// exploit), or on platforms without CPU affinity.
bool PinToCaptureCpuSet(std::thread &thread);
// As PinToCaptureCpuSet, but for the calling thread (the capture thread).
bool PinSelfToCaptureCpuSet();

void HwCapsDetect();
void *sse2_aligned_memcpy(void *dest, const void *src, size_t bytes);

void touch(const char *pathname);

// Current resident set size of this process in kilobytes, read from
// /proc/self/statm. Returns 0 if it can't be read (e.g. non-Linux). Cheap
// enough to call periodically from a stream loop to trace memory growth.
size_t zm_get_rss_kb();

namespace zm {
// C++14 std::make_unique (TODO: remove this once C++14 is supported)
template<typename T, typename ...Args>
inline auto make_unique(Args &&...args) ->
typename std::enable_if<!std::is_array<T>::value, std::unique_ptr<T>>::type {
  return std::unique_ptr<T>(new T(std::forward<Args>(args)...));
}
template<typename T>
inline auto make_unique(std::size_t size) ->
typename std::enable_if<std::is_array<T>::value && std::extent<T>::value == 0, std::unique_ptr<T>>::type {
  return std::unique_ptr<T>(new typename std::remove_extent<T>::type[size]());
}
template<typename T, typename... Args>
inline auto make_unique(Args &&...) ->
typename std::enable_if<std::extent<T>::value != 0, void>::type = delete;

// C++17 std::clamp (TODO: remove this once C++17 is supported)
template<class T, class Compare>
constexpr const T &clamp(const T &v, const T &lo, const T &hi, Compare comp) {
  return comp(v, lo) ? lo : comp(hi, v) ? hi : v;
}
template<class T>
constexpr const T &clamp(const T &v, const T &lo, const T &hi) {
  return zm::clamp(v, lo, hi, std::less<T> {});
}

// C++17 std::data (TODO: remove this once C++17 is supported)
template<typename C>
constexpr auto data(C &c) -> decltype(c.data()) { return c.data(); }

template<typename C>
constexpr auto data(C const &c) -> decltype(c.data()) { return c.data(); }

template<typename T, std::size_t N>
constexpr T *data(T(&a)[N]) noexcept { return a; }

template<typename T, std::size_t N>
constexpr T const *data(const T(&a)[N]) noexcept { return a; }

template<typename T>
constexpr T const *data(std::initializer_list<T> l) noexcept { return l.begin(); }

// C++17 std::size (TODO: remove this once C++17 is supported)
template<typename C>
constexpr auto size(const C &c) -> decltype(c.size()) { return c.size(); }

template<typename T, std::size_t N>
constexpr std::size_t size(const T(&)[N]) noexcept { return N; }
}

std::string mask_authentication(const std::string &url);
std::string remove_authentication(const std::string &url);
// Splits raw userinfo (user[:pass]@) from url using the same authority rules
// as remove_authentication(). Returns true when credentials were found.
bool split_url_authentication(const std::string &url, std::string &clean_url,
                              std::string &user, std::string &pass);
// A URL as it may be logged: no user:password@ and no query string (which may
// carry an auth hash, a token or a password). "?..." marks a removed query.
std::string url_for_log(const std::string &url);
// An HTTP or RTSP request as it may be logged: the request target through
// url_for_log() and the value of any Authorization or Proxy-Authorization
// header (Basic carries user:password, only base64-encoded) replaced.
std::string request_for_log(const std::string &request);
// A message from a library such as ffmpeg as it may be logged: every URL in it
// through url_for_log(), and a whole HTTP request through request_for_log().
std::string message_for_log(const std::string &message);
// A monitor's Options string as it may be logged: the values of headers,
// cookies and http_proxy (which carry credentials) and any entry mentioning
// authorization are replaced with "<not logged>".
std::string options_for_log(const std::string &options);

// A monitor path for a Reolink camera that speaks only the vendor's Baichuan
// protocol (TCP 9000) and has no RTSP or ONVIF:
//   neolink://[user[:pass]@]host[:port][/main|/sub|/extern][?channel=N]
// zmneolink.pl runs a neolink for each such monitor, which serves the camera
// as RTSP on 127.0.0.1:helper_port (ZM_NEOLINK_PORT plus the monitor's Id).
// NeolinkHelperUrl() gives that RTSP url,
// or "" when url is not a valid neolink:// path or helper_port is not a port.
// The camera name in it must match camera_name() in ZoneMinder::Neolink.
bool IsNeolinkUrl(const std::string &url);
std::string NeolinkHelperUrl(const std::string &url, int helper_port);
// Whether path is a regular file this process may execute: neolink is
// optional, and used only when it is installed at ZM_PATH_NEOLINK.
bool IsExecutableFile(const std::string &path);

std::string UriEncode(const std::string &value);
// url with user:pass@ inserted after its scheme://, as stored (not encoded: a
// value already percent-encoded by the operator must reach the camera as is). A url without a scheme is taken to be RTSP. Any scheme is
// kept: "rtsps://host" must not become "rtsp://u:p@rtsps://host".
std::string UrlWithCredentials(const std::string &url, const std::string &user, const std::string &pass);
// The go2rtc API base for a ZM_GO2RTC_PATH. go2rtc serves its API under /api, so
// "http://host:1984" and "http://host:1984/api" both give the latter.
std::string Go2RTCApiEndpoint(std::string path);
// Whether url may be given to go2rtc as a stream source. go2rtc reads the part
// before the first ':' as the kind of source, and some kinds start programs, so
// only camera URLs pass: rtsp, rtsps, rtmp, rtmps, http and https.
bool Go2RTCSourceAllowed(const std::string &url);
std::string UriDecode(const std::string &encoded);

// Parses a whole decimal number in [0, max]. Anything else returns false and leaves result untouched.
bool ParseUint(const char *value, unsigned int max, unsigned int &result);

class QueryParameter {
 public:
  explicit QueryParameter(std::string name) : name_(std::move(name)) {}

  const std::string &name() const { return name_; }
  // A parameter given without a value ("?token=") has no values: answer with an empty string.
  const std::string &firstValue() const {
    static const std::string empty;
    return values_.empty() ? empty : values_[0];
  }

  const std::vector<std::string> &values() const { return values_; }
  size_t size() const { return values_.size(); }

  template<class T>
  void addValue(T &&value) { values_.emplace_back(std::forward<T>(value)); }
 private:
  std::string name_;
  std::vector<std::string> values_;
};

class QueryString {
 public:
  explicit QueryString(std::istream &input);

  size_t size() const { return parameters_.size(); }
  bool has(const char *name) const { return parameters_.find(std::string(name)) != parameters_.end(); }

  std::vector<std::string> names() const;

  const QueryParameter *get(const std::string &name) const;
  const QueryParameter *get(const char *name) const { return get(std::string(name)); };

 private:
  static std::string parseName(std::istream &input);
  static std::string parseValue(std::istream &input);

  std::map<std::string, std::unique_ptr<QueryParameter>> parameters_;
};

namespace utils {
/**
 * Finds the first element in the range [first, last) for
 * which the predicate returns true.
 *
 * @param first Beginning of the range
 * @param last  End of the range
 * @param p     Unary predicate which returns true for the required element
 *
 * @return Iterator to the first element satisfying the condition or
 *         last if no such element is found.
 */
template< typename InputIt, typename UnaryPredicate >
[[ nodiscard ]] constexpr InputIt find_if( InputIt first, InputIt last, UnaryPredicate p ) noexcept {
  for ( ; first != last; ++first ) {
    if ( p( *first ) ) { return first; }
  }
  return last;
}
};
#endif // ZM_UTILS_H
