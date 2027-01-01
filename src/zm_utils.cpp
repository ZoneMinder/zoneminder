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

#include "zm_utils.h"

#include "zm_config.h"
#include "zm_logger.h"
#include <array>
#include <cctype>
#include <cstdarg>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <fcntl.h> /* Definition of AT_* constants */
#include <unistd.h>
#include <fstream>
#include <mutex>
#include <regex>
#include <sstream>
#include <sys/stat.h>
#include <sched.h>

#if defined(__arm__)
#include <sys/auxv.h>
#endif

unsigned int sse_version = 0;
unsigned int neonversion = 0;
int our_cpu = -1;

// Parse a Linux cpu list such as "0-3,8,10-11" into CPU indices. Ill-formed
// tokens are skipped rather than aborting the whole list. Kept free of any
// platform API so it is unit testable everywhere.
std::vector<int> parse_cpu_list(const std::string &list) {
  std::vector<int> cpus;
  std::stringstream ss(list);
  std::string token;
  while (std::getline(ss, token, ',')) {
    const size_t begin = token.find_first_not_of(" \t\r\n");
    if (begin == std::string::npos) continue;
    const size_t end = token.find_last_not_of(" \t\r\n");
    token = token.substr(begin, end - begin + 1);

    const size_t dash = token.find('-');
    try {
      if (dash == std::string::npos) {
        cpus.push_back(std::stoi(token));
      } else {
        const int lo = std::stoi(token.substr(0, dash));
        const int hi = std::stoi(token.substr(dash + 1));
        for (int c = lo; c <= hi; c++) cpus.push_back(c);
      }
    } catch (const std::exception &) {
      // Skip a token that is not a number or range.
    }
  }
  return cpus;
}

std::vector<int> cpu_set_for_pinning(const std::vector<int> &shared_set) {
  if (shared_set.size() > 1) return shared_set;
  return {};
}

std::vector<int> capture_pin_cpus(const std::vector<int> &cache_cpus,
                                  const std::vector<int> &allowed_cpus) {
  std::vector<int> result;
  for (int c : cache_cpus) {
    bool allowed = false;
    for (int a : allowed_cpus) if (a == c) { allowed = true; break; }
    if (allowed) result.push_back(c);
  }
  // Fewer than two usable CPUs leaves no shared set worth exploiting (and pinning
  // to one core would only serialize the threads), so report a no-op.
  if (result.size() < 2) return {};
  return result;
}

// sched_getcpu, cpu_set_t and pthread_setaffinity_np are GNU extensions. On
// other platforms the threads are simply left wherever the scheduler puts them.
#if defined(__linux__)
int RecordCaptureCpu() {
  our_cpu = sched_getcpu();
  if (our_cpu < 0) {
    // sched_getcpu can fail (old kernels, restricted environments); leave CPU
    // affinity disabled rather than pinning to a bogus CPU number.
    Debug(1, "sched_getcpu failed; CPU affinity disabled");
    our_cpu = -1;
  } else {
    Debug(1, "Our CPU is %d", our_cpu);
  }
  return our_cpu;
}

namespace {
std::string read_first_line(const std::string &path) {
  std::ifstream f(path);
  std::string line;
  if (f.is_open()) std::getline(f, line);
  return line;
}

// The CPUs that share the capture CPU's last-level cache: pinning to this set
// keeps a monitor's threads cache-local without capping them on one core. The
// highest cache index for a CPU is its last level (usually L3, which on current
// CPUs is shared within a CCX / NUMA node). Returns empty (do not pin) when
// that cache is private to a single core, since there is no shared cache to
// exploit and pinning would only serialize the threads onto one core.
std::vector<int> capture_cpu_set_list() {
  if (our_cpu < 0) return {};
  // our_cpu is set once at startup and never changes afterwards, but this runs
  // on hot paths (the Event constructor pins the event thread), so compute the
  // cache-set CPU list once per capture CPU and reuse it instead of re-reading
  // the sysfs cache files on every call.
  static std::mutex cache_mutex;
  static int cached_cpu = -1;
  static std::vector<int> cached_set;
  std::lock_guard<std::mutex> lock(cache_mutex);
  if (cached_cpu == our_cpu) return cached_set;

  std::string shared;
  for (int index = 0; index < 16; index++) {
    const std::string v = read_first_line(stringtf(
        "/sys/devices/system/cpu/cpu%d/cache/index%d/shared_cpu_list", our_cpu, index));
    // Keep the highest readable level (usually L3). Don't stop at the first
    // unreadable index: a transiently missing intermediate entry would otherwise
    // cut the scan short and pin to a narrower set than the real last-level cache.
    if (!v.empty()) shared = v;
  }
  cached_set = cpu_set_for_pinning(parse_cpu_list(shared));
  cached_cpu = our_cpu;
  return cached_set;
}

bool pin_to_capture_cpu_set(pthread_t handle) {
  if (our_cpu < 0) return false;  // unknown capture CPU: do nothing, quietly

  // The thread's current affinity bounds where we may pin it, so pinning never
  // widens an administrator's restriction (taskset, systemd CPUAffinity=) onto
  // CPUs reserved for other workloads. If the query fails -- a fixed-size
  // cpu_set_t can return EINVAL on systems with more than CPU_SETSIZE CPUs -- we
  // cannot know the current mask, so leave the thread where it is rather than
  // risk widening it.
  cpu_set_t current;
  CPU_ZERO(&current);
  if (pthread_getaffinity_np(handle, sizeof(current), &current) != 0) {
    Debug(1, "pthread_getaffinity_np failed; leaving thread affinity unchanged");
    return false;
  }
  std::vector<int> allowed;
  for (int c = 0; c < CPU_SETSIZE; c++) if (CPU_ISSET(c, &current)) allowed.push_back(c);

  const std::vector<int> cpus = capture_pin_cpus(capture_cpu_set_list(), allowed);
  if (cpus.size() < 2) return false;  // nothing shared left worth pinning to

  cpu_set_t cpuset;
  CPU_ZERO(&cpuset);
  for (int c : cpus) if (c >= 0 && c < CPU_SETSIZE) CPU_SET(c, &cpuset);

  const int rc = pthread_setaffinity_np(handle, sizeof(cpu_set_t), &cpuset);
  if (rc != 0) {
    Error("Error calling pthread_setaffinity_np: %d", rc);
    return false;
  }
  Debug(1, "Pinned thread to %zu CPUs sharing CPU %d's last-level cache",
        cpus.size(), our_cpu);
  return true;
}
}  // namespace

bool PinToCaptureCpuSet(std::thread &thread) {
  return pin_to_capture_cpu_set(thread.native_handle());
}

bool PinSelfToCaptureCpuSet() {
  return pin_to_capture_cpu_set(pthread_self());
}
#else
int RecordCaptureCpu() {
  return our_cpu;
}

bool PinToCaptureCpuSet(std::thread &) {
  Debug(1, "Thread cpu affinity is not supported on this platform");
  return false;
}

bool PinSelfToCaptureCpuSet() {
  return false;
}
#endif

std::string Utf8Sanitize(const std::string &str) {
  std::string out;
  out.reserve(str.size());
  size_t i = 0;
  while (i < str.size()) {
    unsigned char c = static_cast<unsigned char>(str[i]);
    size_t len = 0;
    unsigned int min_cp = 0;
    unsigned int cp = 0;
    if (c < 0x80) {
      out += static_cast<char>(c);
      i++;
      continue;
    } else if (c >= 0xC2 && c <= 0xDF) {
      len = 2; cp = c & 0x1F; min_cp = 0x80;
    } else if (c >= 0xE0 && c <= 0xEF) {
      len = 3; cp = c & 0x0F; min_cp = 0x800;
    } else if (c >= 0xF0 && c <= 0xF4) {
      len = 4; cp = c & 0x07; min_cp = 0x10000;
    }
    bool ok = len != 0 && i + len <= str.size();
    for (size_t j = 1; ok && j < len; j++) {
      unsigned char cc = static_cast<unsigned char>(str[i + j]);
      if ((cc & 0xC0) != 0x80) {
        ok = false;
      } else {
        cp = (cp << 6) | (cc & 0x3F);
      }
    }
    if (ok && (cp < min_cp || cp > 0x10FFFF || (cp >= 0xD800 && cp <= 0xDFFF))) ok = false;
    if (ok) {
      out.append(str, i, len);
      i += len;
    } else {
      out += '?';
      i++;
    }
  }
  return out;
}

// Trim Both leading and trailing sets
std::string Trim(const std::string &str, const std::string &char_set) {
  size_t start_pos = str.find_first_not_of(char_set);
  size_t end_pos = str.find_last_not_of(char_set);

  // if all spaces or empty return an empty string
  if ((start_pos == std::string::npos) || (end_pos == std::string::npos))
    return "";
  return str.substr(start_pos, end_pos - start_pos + 1);
}

std::string Utf8Truncate(const std::string &str, size_t max_chars) {
  size_t chars = 0;
  for (size_t i = 0; i < str.size(); i++) {
    // Count lead bytes; continuation bytes are 10xxxxxx
    if ((static_cast<unsigned char>(str[i]) & 0xC0) != 0x80 && ++chars > max_chars)
      return str.substr(0, i);
  }
  return str;
}

std::string ReplaceAll(std::string str, const std::string &old_value, const std::string &new_value) {
  if (old_value.empty())
    return str;
  size_t start_pos = 0;
  while ((start_pos = str.find(old_value, start_pos)) != std::string::npos) {
    str.replace(start_pos, old_value.length(), new_value);
    start_pos += new_value.length(); // In case 'new_value' contains 'old_value', like replacing 'x' with 'yx'
  }
  return str;
}

StringVector Split(const std::string &str, char delim) {
  std::vector<std::string> tokens;

  size_t start = 0;
  for (size_t end = str.find(delim); end != std::string::npos; end = str.find(delim, start)) {
    tokens.push_back(str.substr(start, end - start));
    start = end + 1;
  }

  tokens.push_back(str.substr(start));

  return tokens;
}

StringVector Split(const std::string &str, const std::string &delim, size_t limit) {
  StringVector tokens;
  size_t start = 0;

  do {
    size_t end = str.find_first_of(delim, start);
    if (end > 0) {
      tokens.push_back(str.substr(start, end - start));
    }
    if (end == std::string::npos) {
      break;
    }
    // Find non-delimiters
    start = str.find_first_not_of(delim, end);
    if (limit && (tokens.size() == limit - 1)) {
      tokens.push_back(str.substr(start));
      break;
    }
  } while (start != std::string::npos);

  return tokens;
}

std::pair<std::string, std::string> PairSplit(const std::string &str, char delim) {
  if (str.empty())
    return std::make_pair("", "");

  size_t pos = str.find(delim);

  if (pos == std::string::npos)
    return std::make_pair("", "");

  return std::make_pair(str.substr(0, pos), str.substr(pos + 1, std::string::npos));
}

std::string Join(const StringVector &values, const std::string &delim) {
  std::stringstream ss;

  for (size_t i = 0; i < values.size(); ++i) {
    if (i != 0)
      ss << delim;
    ss << values[i];
  }
  return ss.str();
}

std::string UrlHost(const std::string &host) {
  if (host.find(':') != std::string::npos && host[0] != '[')
    return "[" + host + "]";
  return host;
}

std::string ClientAddress(const std::string &remote_addr,
                          const std::string &forwarded_for,
                          const std::string &trusted_proxies) {
  const StringVector trusted = Split(trusted_proxies, " \t\r\n,");
  auto is_trusted = [&trusted](const std::string &addr) {
    return !addr.empty() && std::find(trusted.begin(), trusted.end(), addr) != trusted.end();
  };
  if (forwarded_for.empty() || !is_trusted(remote_addr))
    return remote_addr;

  StringVector hops;
  for (const std::string &hop : Split(forwarded_for, ',')) {
    std::string trimmed = TrimSpaces(hop);
    if (!trimmed.empty()) hops.push_back(trimmed);
  }
  for (auto it = hops.rbegin(); it != hops.rend(); ++it) {
    if (!is_trusted(*it)) return *it;
  }
  // Every hop is a trusted proxy; the left-most is the origin.
  return hops.empty() ? remote_addr : hops.front();
}

std::string stringtf(const char* format, ...) {
  va_list args;
  va_start(args, format);
  va_list args2;
  va_copy(args2, args);
  int size = vsnprintf(nullptr, 0, format, args);
  va_end(args);

  if (size < 0) {
    va_end(args2);
    throw std::runtime_error("Error during formatting.");
  }
  size += 1; // Extra space for '\0'

  std::unique_ptr<char[]> buf(new char[size]);
  vsnprintf(buf.get(), size, format, args2);
  va_end(args2);

  return std::string(buf.get(), buf.get() + size - 1); // We don't want the '\0' inside
}

std::string ByteArrayToHexString(nonstd::span<const uint8> bytes) {
  static constexpr char lowercase_table[] = "0123456789abcdef";
  std::string buf;
  buf.resize(2 * bytes.size());

  const uint8 *srcPtr = bytes.data();
  char *dstPtr = &buf[0];

  for (size_t i = 0; i < bytes.size(); ++i) {
    uint8 c = *srcPtr++;
    *dstPtr++ = lowercase_table[c >> 4];
    *dstPtr++ = lowercase_table[c & 0x0f];
  }

  return buf;
}

std::string Base64Encode(const std::string &str) {
  static char base64_table[64] = {'\0'};

  if (!base64_table[0]) {
    int i = 0;
    for (char c = 'A'; c <= 'Z'; c++)
      base64_table[i++] = c;
    for (char c = 'a'; c <= 'z'; c++)
      base64_table[i++] = c;
    for (char c = '0'; c <= '9'; c++)
      base64_table[i++] = c;
    base64_table[i++] = '+';
    base64_table[i++] = '/';
  }

  std::string outString;
  outString.reserve(2 * str.size());

  const unsigned char *inPtr = reinterpret_cast<const unsigned char *>(str.c_str());
  while (*inPtr) {
    unsigned char selection = *inPtr >> 2;
    unsigned char remainder = (*inPtr++ & 0x03) << 4;
    outString += base64_table[selection];

    if (*inPtr) {
      selection = remainder | (*inPtr >> 4);
      remainder = (*inPtr++ & 0x0f) << 2;
      outString += base64_table[selection];

      if (*inPtr) {
        selection = remainder | (*inPtr >> 6);
        outString += base64_table[selection];
        selection = (*inPtr++ & 0x3f);
        outString += base64_table[selection];
      } else {
        outString += base64_table[remainder];
        outString += '=';
      }
    } else {
      outString += base64_table[remainder];
      outString += '=';
      outString += '=';
    }
  }
  return outString;
}

std::string TimevalToString(timeval tv) {
  tm now = {};
  std::array<char, 26> tm_buf = {};

  localtime_r(&tv.tv_sec, &now);
  size_t tm_buf_len = strftime(tm_buf.data(), tm_buf.size(), "%Y-%m-%d %H:%M:%S", &now);
  if (tm_buf_len == 0) {
    return "";
  }

  // %jd/intmax_t, not %ld: under glibc's 64 bit time ABI (Debian trixie on
  // armhf, for one) tv_usec is __suseconds64_t while long is still 32 bits, so
  // %ld reads half the argument and misaligns the rest of the varargs. Harmless
  // enough on stdout, but this one lands in a buffer that gets used. refs #4580
  return stringtf("%s.%06jd", tm_buf.data(), static_cast<intmax_t>(tv.tv_usec));
}

/* Detect special hardware features, such as SIMD instruction sets */
void HwCapsDetect() {
  neonversion = 0;
  sse_version = 0;
#if (defined(__i386__) || defined(__x86_64__))
  __builtin_cpu_init();

  if (__builtin_cpu_supports("avx2")) {
    sse_version = 52; /* AVX2 */
    Debug(1, "Detected a x86\\x86-64 processor with AVX2");
  } else if (__builtin_cpu_supports("avx")) {
    sse_version = 51; /* AVX */
    Debug(1, "Detected a x86\\x86-64 processor with AVX");
  } else if (__builtin_cpu_supports("sse4.2")) {
    sse_version = 42; /* SSE4.2 */
    Debug(1, "Detected a x86\\x86-64 processor with SSE4.2");
  } else if (__builtin_cpu_supports("sse4.1")) {
    sse_version = 41; /* SSE4.1 */
    Debug(1, "Detected a x86\\x86-64 processor with SSE4.1");
  } else if (__builtin_cpu_supports("ssse3")) {
    sse_version = 35; /* SSSE3 */
    Debug(1, "Detected a x86\\x86-64 processor with SSSE3");
  } else if (__builtin_cpu_supports("sse3")) {
    sse_version = 30; /* SSE3 */
    Debug(1, "Detected a x86\\x86-64 processor with SSE3");
  } else if (__builtin_cpu_supports("sse2")) {
    sse_version = 20; /* SSE2 */
    Debug(1, "Detected a x86\\x86-64 processor with SSE2");
  } else if (__builtin_cpu_supports("sse")) {
    sse_version = 10; /* SSE */
    Debug(1, "Detected a x86\\x86-64 processor with SSE");
  } else {
    sse_version = 0;
    Debug(1, "Detected a x86\\x86-64 processor");
  }
#elif defined(__arm__)
  // ARM processor in 32bit mode
  // To see if it supports NEON, we need to get that information from the kernel
#ifdef __linux__
  unsigned long auxval = getauxval(AT_HWCAP);
  if (auxval & HWCAP_ARM_NEON) {
#elif defined(__FreeBSD__)
  unsigned long auxval = 0;
  elf_aux_info(AT_HWCAP, &auxval, sizeof(auxval));
  if (auxval & HWCAP_NEON) {
#else
  {
#error Unsupported OS.
#endif
    Debug(1,"Detected ARM (AArch32) processor with Neon");
    neonversion = 1;
  } else {
    Debug(1,"Detected ARM (AArch32) processor");
  }
#elif defined(__aarch64__)
  // ARM processor in 64bit mode
  // Neon is mandatory, no need to check for it
  neonversion = 1;
  Debug(1,"Detected ARM (AArch64) processor with Neon");
#else
  // Unknown processor
  Debug(1,"Detected unknown processor architecture");
#endif
}

/* SSE2 aligned memory copy. Useful for big copying of aligned memory like image buffers in ZM */
/* For platforms without SSE2 we will use standard x86 asm memcpy or glibc's memcpy() */
#if defined(__i386__) || defined(__x86_64__)
__attribute__((noinline, __target__("sse2")))
#endif
void *sse2_aligned_memcpy(void *dest, const void *src, size_t bytes) {
#if ((defined(__i386__) || defined(__x86_64__) || defined(ZM_KEEP_SSE)) && !defined(ZM_STRIP_SSE))
  if (bytes > 128) {
    unsigned int remainder = bytes % 128;
    const uint8_t *lastsrc = (uint8_t *) src + (bytes - remainder);

    __asm__ __volatile__(
      "sse2_copy_iter:\n\t"
      "movdqa (%0),%%xmm0\n\t"
      "movdqa 0x10(%0),%%xmm1\n\t"
      "movdqa 0x20(%0),%%xmm2\n\t"
      "movdqa 0x30(%0),%%xmm3\n\t"
      "movdqa 0x40(%0),%%xmm4\n\t"
      "movdqa 0x50(%0),%%xmm5\n\t"
      "movdqa 0x60(%0),%%xmm6\n\t"
      "movdqa 0x70(%0),%%xmm7\n\t"
      "movntdq %%xmm0,(%1)\n\t"
      "movntdq %%xmm1,0x10(%1)\n\t"
      "movntdq %%xmm2,0x20(%1)\n\t"
      "movntdq %%xmm3,0x30(%1)\n\t"
      "movntdq %%xmm4,0x40(%1)\n\t"
      "movntdq %%xmm5,0x50(%1)\n\t"
      "movntdq %%xmm6,0x60(%1)\n\t"
      "movntdq %%xmm7,0x70(%1)\n\t"
      "add $0x80, %0\n\t"
      "add $0x80, %1\n\t"
      "cmp %2, %0\n\t"
      "jb sse2_copy_iter\n\t"
      "test %3, %3\n\t"
      "jz sse2_copy_finish\n\t"
      "cld\n\t"
      "rep movsb\n\t"
      "sse2_copy_finish:\n\t"
      :
      : "S" (src), "D" (dest), "r" (lastsrc), "c" (remainder)
      : "%xmm0", "%xmm1", "%xmm2", "%xmm3", "%xmm4", "%xmm5", "%xmm6", "%xmm7", "cc", "memory"
    );

  } else {
    /* Standard memcpy */
    __asm__ __volatile__("cld; rep movsb"::"S"(src), "D"(dest), "c"(bytes) : "cc", "memory");
  }
#else
  /* Non x86\x86-64 platform, use memcpy */
  memcpy(dest,src,bytes);
#endif
  return dest;
}

void touch(const char *pathname) {
  int fd = open(pathname, O_WRONLY | O_CREAT | O_NOCTTY | O_NONBLOCK, 0666);
  if (fd < 0) {
    // Couldn't open that path.
    Error("Couldn't open() path %s in touch", pathname);
    return;
  }
  int rc = utimensat(AT_FDCWD, pathname, nullptr, 0);
  if (rc) {
    Error("Couldn't utimensat() path %s in touch", pathname);
  }
  close(fd);
}

size_t zm_get_rss_kb() {
  // /proc/self/statm reports memory in pages: field 2 is resident set size.
  FILE *fp = fopen("/proc/self/statm", "r");
  if (!fp) return 0;
  long rss_pages = 0;
  // First field (total program size) is skipped, second is resident pages.
  if (fscanf(fp, "%*s %ld", &rss_pages) != 1) {
    fclose(fp);
    return 0;
  }
  fclose(fp);
  long page_kb = sysconf(_SC_PAGESIZE) / 1024;
  if (page_kb <= 0) page_kb = 4;  // sane default if sysconf fails
  return static_cast<size_t>(rss_pages) * static_cast<size_t>(page_kb);
}

std::string UriDecode(const std::string &encoded) {
  const char *src = encoded.c_str();
  std::string retbuf;
  retbuf.reserve(encoded.length());
  while (*src) {
    char a, b;
    if ((*src == '%') && ((a = src[1]) && (b = src[2])) && (isxdigit(a) && isxdigit(b))) {
      if (a >= 'a')
        a -= 'a' - 'A';
      if (a >= 'A')
        a -= ('A' - 10);
      else
        a -= '0';
      if (b >= 'a')
        b -= 'a' - 'A';
      if (b >= 'A')
        b -= ('A' - 10);
      else
        b -= '0';
      retbuf.push_back(16 * a + b);
      src += 3;
    } else if (*src == '+') {
      retbuf.push_back(' ');
      src++;
    } else {
      retbuf.push_back(*src++);
    }
  }
  return retbuf;
}

std::string Go2RTCApiEndpoint(std::string path) {
  while (!path.empty() && path.back() == '/') path.pop_back();
  if (path.empty()) return path;
  const std::string api = "/api";
  if (path.size() < api.size() || path.compare(path.size() - api.size(), api.size(), api) != 0)
    path += api;
  return path;
}

bool Go2RTCSourceAllowed(const std::string &url) {
  static const char *const schemes[] = {"rtsp://", "rtsps://", "rtmp://", "rtmps://", "http://", "https://"};
  for (const char *scheme : schemes) {
    const size_t len = strlen(scheme);
    if (url.size() <= len) continue;
    size_t i = 0;
    while (i < len && std::tolower(static_cast<unsigned char>(url[i])) == scheme[i]) i++;
    if (i == len) return true;
  }
  return false;
}

std::string UriEncode(const std::string &value) {
  const char *src = value.c_str();
  std::string retbuf;
  retbuf.reserve(value.length() * 3); // at most all characters get replaced with the escape

  char tmp[4] = "";
  while (*src) {
    // Must be unsigned: a signed char sign-extends bytes >= 0x80 when promoted
    // for isalnum()/snprintf(), which mangles every non-ASCII UTF-8 byte.
    const unsigned char c = static_cast<unsigned char>(*src);
    if (c == ' ') {
      retbuf.append("%20");
    } else if ((c < 0x80) && (isalnum(c) || c == '-' || c == '_' || c == '.' || c == '~')) {
      // The unreserved set is ASCII-only, so bytes >= 0x80 are always escaped
      // rather than left to a locale-dependent isalnum().
      retbuf.push_back(static_cast<char>(c));
    } else {
      snprintf(tmp, sizeof(tmp), "%%%02X", c);
      retbuf.append(tmp);
    }
    src++;
  }
  return retbuf;
}

// Where the userinfo of url ends: the last '@' before the path, query or
// fragment, or npos if there is none. ffmpeg and cameras split the authority
// at its last '@', so a password with a raw '@' in it works; ending at the
// first one would leave the rest of that password in the masked url. An '@'
// in the path or query is not userinfo.
// A password can also hold a raw '/', '?' or '#'. That is assumed when there is
// no '@' before the first of them and user:... is not host:port, and the
// userinfo then runs to the following '@'.
static std::size_t userinfo_end(const std::string &url) {
  std::size_t scheme_at = url.find("://");
  std::size_t start = (scheme_at == std::string::npos) ? 0 : scheme_at + 3;
  std::size_t end = url.find_first_of("/?#", start);
  if (end == std::string::npos) end = url.size();
  if (end == start) return std::string::npos;
  std::size_t at_at = url.rfind('@', end - 1);
  std::size_t fallback_at = std::string::npos;
  if (at_at != std::string::npos and at_at >= start) {
    // A password may hold both a raw '@' and a raw '/', '?' or '#' (e.g.
    // "user:p@ss:w#rd@host:1984/api"). Only look past end when what follows
    // this '@' isn't a valid host:port; if no later '@' exists, keep at_at
    // so malformed ports (e.g. "host:/x", "host:123456/x", "cam:abc/s") still
    // mask their credentials.
    std::size_t candidate_colon = (at_at + 1 < end and url[at_at + 1] != '[')
        ? url.find(':', at_at + 1)
        : std::string::npos;
    bool invalid_port = false;
    if (candidate_colon != std::string::npos and candidate_colon < end) {
      const std::size_t port_len = end - candidate_colon - 1;
      invalid_port = (port_len == 0 or port_len > 5 or
                      url.find_first_not_of("0123456789", candidate_colon + 1) < end);
    }
    if (!invalid_port or end == url.size()) return at_at;
    fallback_at = at_at;
  }

  if (end == url.size() or url[start] == '[') return fallback_at;
  std::size_t colon_at = url.find(':', start);
  if (colon_at >= end) return fallback_at;
  const std::size_t port_length = end - colon_at - 1;
  if (scheme_at == std::string::npos and port_length == 0) return fallback_at;
  if (port_length >= 1 and port_length <= 5 and url.find_first_not_of("0123456789", colon_at + 1) >= end)
    return fallback_at;
  at_at = url.find('@', end);
  if (at_at == std::string::npos or url.find_first_of(" \t\r\n", start) < at_at) return fallback_at;
  // Further raw '@'s of the same password
  std::size_t authority_end = url.find_first_of("/?# \t\r\n", at_at + 1);
  if (authority_end == std::string::npos) authority_end = url.size();
  at_at = url.rfind('@', authority_end - 1);
  const unsigned char host = at_at + 1 < url.size() ? url[at_at + 1] : 0;
  return (std::isalnum(host) or host == '[') ? at_at : fallback_at;
}

std::string UrlWithCredentials(const std::string &url, const std::string &user, const std::string &pass) {
  // Reserved characters in the credentials would otherwise end the userinfo
  // early and leave a broken url.
  const std::string credentials = UriEncode(user) + ":" + UriEncode(pass) + "@";
  size_t scheme_end = url.find("://");
  if (scheme_end == std::string::npos) return "rtsp://" + credentials + url;
  // A url that already has credentials keeps them; inserting a second
  // userinfo would give something like rtsp://u:p@old:pw@cam/s.
  if (userinfo_end(url) != std::string::npos) return url;
  scheme_end += 3;
  return url.substr(0, scheme_end) + credentials + url.substr(scheme_end);
}

namespace {
const char kNeolinkScheme[] = "neolink://";
const std::size_t kNeolinkSchemeLength = sizeof(kNeolinkScheme) - 1;

// Digits only, no sign or space, at most max. -1 otherwise.
long NeolinkNumber(const std::string &text, long max) {
  if (text.empty() or text.size() > 5 or text.find_first_not_of("0123456789") != std::string::npos)
    return -1;
  const long value = std::stol(text);
  return value <= max ? value : -1;
}
}  // namespace

bool IsNeolinkUrl(const std::string &url) {
  if (url.size() < kNeolinkSchemeLength) return false;
  for (std::size_t i = 0; i < kNeolinkSchemeLength; i++) {
    if (std::tolower(static_cast<unsigned char>(url[i])) != kNeolinkScheme[i]) return false;
  }
  return true;
}

bool IsExecutableFile(const std::string &path) {
  struct stat st;
  if (path.empty() or stat(path.c_str(), &st) != 0 or !S_ISREG(st.st_mode)) return false;
  return access(path.c_str(), X_OK) == 0;
}

std::string NeolinkHelperUrl(const std::string &url, int helper_port) {
  if (!IsNeolinkUrl(url) or helper_port < 1 or helper_port > 65535) return "";

  // The authority ends at the first '/', '?' or '#', as in zmneolink.pl
  // (ZoneMinder::Neolink::parse_neolink_url): a password holding one of them
  // must be percent-encoded. userinfo_end() would guess past it, and zmc would
  // then read a port that zmneolink.pl, refusing the path, never serves.
  std::size_t start = kNeolinkSchemeLength;
  std::size_t authority_end = url.find_first_of("/?#", start);
  if (authority_end == std::string::npos) authority_end = url.size();
  const std::size_t at_at = url.rfind('@', authority_end - 1);
  if (at_at != std::string::npos and at_at >= start) start = at_at + 1;
  const std::string authority = url.substr(start, authority_end - start);

  std::string host;
  std::string port_text;
  if (!authority.empty() and authority[0] == '[') {
    const std::size_t close = authority.find(']');
    if (close == std::string::npos) return "";
    host = authority.substr(1, close - 1);
    if (close + 1 < authority.size()) {
      if (authority[close + 1] != ':') return "";
      port_text = authority.substr(close + 2);
      if (port_text.empty()) return "";
    }
  } else {
    const std::size_t colon = authority.find(':');
    host = authority.substr(0, colon);
    if (colon != std::string::npos) {
      port_text = authority.substr(colon + 1);
      if (port_text.empty()) return "";
    }
  }
  if (host.empty()) return "";
  long port = 9000;
  if (!port_text.empty()) {
    port = NeolinkNumber(port_text, 65535);
    if (port < 1) return "";
  }

  // The host becomes part of the camera's name in neolink's config and of the
  // RTSP path: letters, digits, '.' and '-' as they are, ':' (IPv6) as '_',
  // anything else is refused.
  std::string name;
  for (const char c : host) {
    const unsigned char u = static_cast<unsigned char>(c);
    if (std::isalnum(u) or c == '.' or c == '-') {
      name += static_cast<char>(std::tolower(u));
    } else if (c == ':') {
      name += '_';
    } else {
      return "";
    }
  }

  std::size_t path_end = url.find_first_of("?#", authority_end);
  if (path_end == std::string::npos) path_end = url.size();
  const std::string path = url.substr(authority_end, path_end - authority_end);
  std::string stream;
  if (path.empty() or path == "/" or path == "/main") {
    stream = "main";
  } else if (path == "/sub") {
    stream = "sub";
  } else if (path == "/extern") {
    stream = "extern";
  } else {
    return "";
  }

  long channel = 0;
  if (path_end < url.size() and url[path_end] == '?') {
    std::size_t query_end = url.find('#', path_end);
    if (query_end == std::string::npos) query_end = url.size();
    const std::string query = url.substr(path_end + 1, query_end - path_end - 1);
    const std::string key = "channel=";
    if (!query.empty()) {
      if (query.compare(0, key.size(), key) != 0) return "";
      channel = NeolinkNumber(query.substr(key.size()), 255);
      if (channel < 0) return "";
    }
  }

  return "rtsp://127.0.0.1:" + std::to_string(helper_port) + "/" + name + "_" + std::to_string(port)
         + "_" + std::to_string(channel) + "/" + stream + "Stream";
}

QueryString::QueryString(std::istream &input) {
  while (!input.eof() && input.peek() > 0) {
    //Should eat "param1="
    auto name = parseName(input);
    //Should eat value1&
    std::string value = parseValue(input);

    auto foundItr = parameters_.find(name);
    if (foundItr == parameters_.end()) {
      std::unique_ptr<QueryParameter> newParam = zm::make_unique<QueryParameter>(name);
      if (!value.empty()) {
        newParam->addValue(value);
      }
      parameters_.emplace(name, std::move(newParam));
    } else {
      foundItr->second->addValue(value);
    }
  }
}

std::vector<std::string> QueryString::names() const {
  std::vector<std::string> names;
  for (auto const &pair : parameters_)
    names.push_back(pair.second->name());

  return names;
}

const QueryParameter *QueryString::get(const std::string &name) const {
  auto itr = parameters_.find(name);
  return itr == parameters_.end() ? nullptr : itr->second.get();
}

std::string QueryString::parseName(std::istream &input) {
  std::string name;

  // A '&' ends a name that has no '=', and is left for parseValue to eat.
  while (!input.eof() && input.peek() != '=' && input.peek() != '&') {
    name.push_back(input.get());
  }

  //Eat the '='
  if (!input.eof() && input.peek() == '=') {
    input.get();
  }

  return UriDecode(name);
}

std::string QueryString::parseValue(std::istream &input) {
  std::string url_encoded_value;

  int c = input.get();
  while (c > 0 && c != '&') {
    url_encoded_value.push_back(c);
    c = input.get();
  }

  if (url_encoded_value.empty()) {
    return "";
  }

  return UriDecode(url_encoded_value);
}

std::string mask_authentication(const std::string &url) {
  std::string masked_url = url;
  std::size_t at_at = userinfo_end(masked_url);
  if (at_at == std::string::npos) {
    return masked_url;
  }
  std::size_t password_at = masked_url.rfind(":", at_at);

  if (password_at == std::string::npos) {
    // no : means no http:// either so something like username@192.168.1.1
    masked_url.replace(0, at_at, at_at, '*');
  } else if (masked_url[password_at+1] == '/') {
    // no password, something like http://username@192.168.1.1
    masked_url.replace(password_at+3, at_at-(password_at+3), at_at-(password_at+3), '*');
  } else {
    // have username and password, something like http://username:password@192.168.1.1/
    masked_url.replace(password_at+1, at_at - (password_at+1), at_at - (password_at+1), '*');
    std::size_t username_at = masked_url.rfind("/", password_at);
    if (username_at == std::string::npos) {
      // Something like username:password@192.168.1.1
      masked_url.replace(0, password_at, password_at, '*');
    } else {
      masked_url.replace(username_at+1, password_at-(username_at+1), password_at-(username_at+1), '*');
      // something like http://username:password@192.168.1.1/
    }
  }
  return masked_url;
}

std::string remove_authentication(const std::string &url) {
  std::size_t at_at = userinfo_end(url);
  if (at_at == std::string::npos) {
    return url;
  }
  // Keep the scheme and everything after the userinfo
  std::size_t scheme_at = url.find("://");
  std::size_t start = (scheme_at == std::string::npos) ? 0 : scheme_at + 3;
  return url.substr(0, start) + url.substr(at_at + 1);
}

bool split_url_authentication(const std::string &url, std::string &clean_url,
                              std::string &user, std::string &pass) {
  std::size_t at_at = userinfo_end(url);
  if (at_at == std::string::npos) {
    clean_url = url;
    user.clear();
    pass.clear();
    return false;
  }
  std::size_t scheme_at = url.find("://");
  std::size_t start = (scheme_at == std::string::npos) ? 0 : scheme_at + 3;
  const std::string userinfo = url.substr(start, at_at - start);
  std::size_t colon_at = userinfo.find(':');
  if (colon_at == std::string::npos) {
    user = userinfo;
    pass.clear();
  } else {
    user = userinfo.substr(0, colon_at);
    pass = userinfo.substr(colon_at + 1);
  }
  clean_url = url.substr(0, start) + url.substr(at_at + 1);
  return true;
}

std::string url_for_log(const std::string &url) {
  // The userinfo goes first: a password with a raw '?' in it would be split there
  const std::string bare = remove_authentication(url);
  std::size_t query_at = bare.find('?');
  if (query_at == std::string::npos) return bare;
  return bare.substr(0, query_at) + "?...";
}

std::string request_for_log(const std::string &request) {
  std::string out;
  out.reserve(request.size());
  std::size_t start = 0;
  bool first = true;
  while (start < request.size()) {
    std::size_t eol = request.find('\n', start);
    std::size_t next = (eol == std::string::npos) ? request.size() : eol + 1;
    std::size_t end = next;
    while (end > start and (request[end-1] == '\n' or request[end-1] == '\r')) end--;
    std::string line = request.substr(start, end - start);
    if (first) {
      // METHOD SP target SP version
      std::size_t sp1 = line.find(' ');
      std::size_t sp2 = (sp1 == std::string::npos) ? sp1 : line.find(' ', sp1 + 1);
      if (sp2 != std::string::npos)
        line = line.substr(0, sp1 + 1) + url_for_log(line.substr(sp1 + 1, sp2 - sp1 - 1)) + line.substr(sp2);
      first = false;
    } else {
      std::size_t colon = line.find(':');
      if (colon != std::string::npos) {
        std::string name = StringToLower(line.substr(0, colon));
        if (name == "authorization" or name == "proxy-authorization")
          line = line.substr(0, colon) + ": <not logged>";
      }
    }
    out += line + request.substr(end, next - end);
    start = next;
  }
  return out;
}

std::string message_for_log(const std::string &message) {
  // ffmpeg logs the whole HTTP request it sends, and at trace level the RTSP one
  for (const std::string request_prefix : {"request: ", "Sending:\n"}) {
    if (message.compare(0, request_prefix.size(), request_prefix) == 0)
      return request_prefix + request_for_log(message.substr(request_prefix.size()));
  }

  std::string out;
  std::size_t done = 0;
  std::size_t scheme_end;
  while ((scheme_end = message.find("://", done)) != std::string::npos) {
    std::size_t start = scheme_end;
    while (start > done and (isalnum(static_cast<unsigned char>(message[start-1]))
                             or strchr("+-.", message[start-1]))) start--;
    // A quoted URL ends at the quote that closes it, not at one inside a
    // password. Any other ends at white space.
    const char quote = start > 0 ? message[start-1] : '\0';
    std::size_t end = std::string::npos;
    if (quote == '\'' or quote == '"') {
      end = message.find(quote, scheme_end);
      while (end != std::string::npos and end + 1 < message.size() and !strchr(" \t\r\n,.:;)", message[end+1]))
        end = message.find(quote, end + 1);
    } else {
      end = message.find_first_of(" \t\r\n", scheme_end);
    }
    if (end == std::string::npos) end = message.size();
    out += message.substr(done, start - done) + url_for_log(message.substr(start, end - start));
    done = end;
  }
  return out + message.substr(done);
}

std::string options_for_log(const std::string &options) {
  std::string out;
  out.reserve(options.size());
  std::size_t start = 0;
  while (start < options.size()) {
    std::size_t sep = options.find_first_of(kOptionSeparators, start);
    std::size_t end = (sep == std::string::npos) ? options.size() : sep;
    std::string entry = options.substr(start, end - start);
    std::size_t eq = entry.find('=');
    std::string key = (eq == std::string::npos) ? "" : StringToLower(TrimSpaces(entry.substr(0, eq)));
    if (key == "headers" or key == "cookies" or key == "http_proxy") {
      out += entry.substr(0, eq + 1) + "<not logged>";
    } else if (StringToLower(entry).find("authorization") != std::string::npos) {
      out += "<not logged>";
    } else {
      out += entry;
    }
    if (sep == std::string::npos) break;
    out += options[sep];
    start = sep + 1;
  }
  return out;
}

std::string remove_newlines( std::string str ) {
  while (!str.empty() && str.find("\n") != std::string::npos)
    str.erase(std::remove(str.begin(), str.end(), '\n'), str.cend());
  return str;
}

std::string escape_json_string(std::string input) {
  // One pass over the input, so each byte produces its escape exactly once.
  // The previous implementation ran a chain of regex_replace calls with the
  // backslash pass last, which re-escaped the backslashes the earlier passes
  // had just introduced: a quote came out as \\" , an escaped backslash
  // followed by a bare quote, which terminates the JSON string it is sitting
  // in. It also left control characters other than \b \f \n \r \t unescaped,
  // which RFC 8259 does not allow.
  std::string output;
  output.reserve(input.size());

  for (unsigned char c : input) {
    switch (c) {
    case '"':  output += "\\\""; break;
    case '\\': output += "\\\\"; break;
    case '\b': output += "\\b"; break;
    case '\f': output += "\\f"; break;
    case '\n': output += "\\n"; break;
    case '\r': output += "\\r"; break;
    case '\t': output += "\\t"; break;
    default:
      if (c < 0x20) {
        // Control characters with no short form have to go out as \u00XX.
        char buffer[7];
        snprintf(buffer, sizeof(buffer), "\\u%04x", c);
        output += buffer;
      } else {
        // Bytes >= 0x80 are passed through so UTF-8 stays intact.
        output += static_cast<char>(c);
      }
      break;
    }
  }
  return output;
}

size_t zm_parse_leb128(const unsigned char *data, size_t max_size, uint32_t &value) {
  uint64_t result = 0;
  size_t bytes_read = 0;

  for (size_t i = 0; i < max_size && i < 8; i++) {
    uint8_t byte = data[i];
    result |= static_cast<uint64_t>(byte & 0x7F) << (7 * i);
    bytes_read++;

    if ((byte & 0x80) == 0) {
      break;
    }
  }

  value = static_cast<uint32_t>(result);
  return bytes_read;
}

// Parses a whole decimal number in [0, max]. A value that is not a plain
// non-negative integer, or that is out of range, returns false and leaves
// result untouched so the caller keeps its default.
bool ParseUint(const char *value, unsigned int max, unsigned int &result) {
  char *end = nullptr;
  const long long parsed = strtoll(value, &end, 10);
  if (end == value || *end != '\0' || parsed < 0
      || static_cast<unsigned long long>(parsed) > max) {
    return false;
  }
  result = static_cast<unsigned int>(parsed);
  return true;
}
