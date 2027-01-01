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

#include "zm_utils.h"
#include <future>
#include <sstream>

TEST_CASE("Trim") {
  REQUIRE(Trim("", "") == "");
  REQUIRE(Trim("test", "") == "test");
  REQUIRE(Trim(" ", "") == " ");

  REQUIRE(Trim("\"test", "\"") == "test");
  REQUIRE(Trim("test\"", "\"") == "test");
  REQUIRE(Trim("\"test\"", "\"") == "test");

  REQUIRE(Trim("te\"st", "\"") == "te\"st");
  REQUIRE(Trim("\"te\"st\"", "\"") == "te\"st");
}

TEST_CASE("Utf8Truncate") {
  REQUIRE(Utf8Truncate("", 2) == "");
  REQUIRE(Utf8Truncate("abc", 3) == "abc");
  REQUIRE(Utf8Truncate("abcd", 3) == "abc");
  REQUIRE(Utf8Truncate("abc", 0) == "");
  // \xc3\xa9 is one character (e acute), \xe4\xba\xba another (person)
  REQUIRE(Utf8Truncate("\xc3\xa9\xc3\xa9\xc3\xa9", 2) == "\xc3\xa9\xc3\xa9");
  REQUIRE(Utf8Truncate("a\xe4\xba\xba", 2) == "a\xe4\xba\xba");
  REQUIRE(Utf8Truncate("a\xe4\xba\xba" "b", 2) == "a\xe4\xba\xba");
}

TEST_CASE("TrimSpaces") {
  REQUIRE(TrimSpaces(" ") == "");

  REQUIRE(TrimSpaces("test") == "test");
  REQUIRE(TrimSpaces(" test ") == "test");
  REQUIRE(TrimSpaces("  test ") == "test");
  REQUIRE(TrimSpaces("  test  ") == "test");
  REQUIRE(TrimSpaces(" test") == "test");
  REQUIRE(TrimSpaces("\ttest") == "test");
  REQUIRE(TrimSpaces("test\t") == "test");
  REQUIRE(TrimSpaces("\ttest\t") == "test");
  REQUIRE(TrimSpaces(" test\t") == "test");
  REQUIRE(TrimSpaces("\ttest ") == "test");
  REQUIRE(TrimSpaces("\t test \t") == "test");

  REQUIRE(TrimSpaces("\t te st \t") == "te st");
}

TEST_CASE("ReplaceAll") {
  REQUIRE(ReplaceAll("", "", "") == "");

  REQUIRE(ReplaceAll("a", "", "b") == "a");
  REQUIRE(ReplaceAll("a", "a", "b") == "b");
  REQUIRE(ReplaceAll("a", "b", "c") == "a");

  REQUIRE(ReplaceAll("aa", "a", "b") == "bb");
  REQUIRE(ReplaceAll("aba", "a", "c") == "cbc");

  REQUIRE(ReplaceAll("aTOKENa", "TOKEN", "VAL") == "aVALa");
  REQUIRE(ReplaceAll("aTOKENaTOKEN", "TOKEN", "VAL") == "aVALaVAL");
}

TEST_CASE("StartsWith") {
  REQUIRE(StartsWith("", "") == true);

  REQUIRE(StartsWith("test", "test") == true);
  REQUIRE(StartsWith("test=abc", "test") == true);
  REQUIRE(StartsWith(" test=abc", "test") == false);
}

TEST_CASE("Split (char delimiter)") {
  std::vector<std::string> items = Split("", ' ');
  REQUIRE(items == std::vector<std::string>{""});

  items = Split("abc def ghi", ' ');
  REQUIRE(items == std::vector<std::string>{"abc", "def", "ghi"});

  items = Split("abc,def,,ghi", ',');
  REQUIRE(items == std::vector<std::string>{"abc", "def", "", "ghi"});
}

TEST_CASE("Split (string delimiter)") {
  std::vector<std::string> items;

  items = Split("", "");
  REQUIRE(items == std::vector<std::string>{""});

  items = Split("", " ");
  REQUIRE(items == std::vector<std::string>{""});

  items = Split("", " \t");
  REQUIRE(items == std::vector<std::string>{""});

  items = Split("", " \t");
  REQUIRE(items == std::vector<std::string>{""});

  items = Split(" ", " ");
  REQUIRE(items.size() == 0);

  items = Split("  ", " ");
  REQUIRE(items.size() == 0);

  items = Split(" ", " \t");
  REQUIRE(items.size() == 0);

  items = Split("a b", "");
  REQUIRE(items == std::vector<std::string>{"a b"});

  items = Split("a b", " ");
  REQUIRE(items == std::vector<std::string>{"a", "b"});

  items = Split("a \tb", " \t");
  REQUIRE(items == std::vector<std::string>{"a", "b"});

  items = Split(" a \tb ", " \t");
  REQUIRE(items == std::vector<std::string>{"a", "b"});

  items = Split(" a=b ", "=");
  REQUIRE(items == std::vector<std::string>{" a", "b "});

  items = Split(" a=b ", " =");
  REQUIRE(items == std::vector<std::string>{"a", "b"});

  items = Split("a b c", " ", 2);
  REQUIRE(items == std::vector<std::string>{"a", "b c"});

  // A monitor's Options field is a textarea, so an entry may be on its own
  // line rather than after a comma, and runs of separators (a blank line, or
  // crlf) must not become empty entries. Split() is no longer the reader of
  // that field, but this is the contract kOptionSeparators is chosen for.
  items = Split("--rate=1\n--no-audio", kOptionSeparators);
  REQUIRE(items == std::vector<std::string>{"--rate=1", "--no-audio"});

  items = Split("--rate=1,--no-audio", kOptionSeparators);
  REQUIRE(items == std::vector<std::string>{"--rate=1", "--no-audio"});

  items = Split("--rate=1\r\n\r\n--no-audio\n", kOptionSeparators);
  REQUIRE(items == std::vector<std::string>{"--rate=1", "--no-audio"});
}

TEST_CASE("Join") {
  REQUIRE(Join({}, "") == "");
  REQUIRE(Join({}, " ") == "");
  REQUIRE(Join({""}, "") == "");
  REQUIRE(Join({"a"}, "") == "a");
  REQUIRE(Join({"a"}, ",") == "a");
  REQUIRE(Join({"a", "b"}, ",") == "a,b");
  REQUIRE(Join({"a", "b"}, "") == "ab");
}

TEST_CASE("ByteArrayToHexString") {
  std::vector<uint8> bytes;

  REQUIRE(ByteArrayToHexString(bytes) == "");

  bytes = {0x00};
  REQUIRE(ByteArrayToHexString(bytes) == "00");

  bytes = {0x00, 0x01, 0x02, 0xff};
  REQUIRE(ByteArrayToHexString(bytes) == "000102ff");
}

TEST_CASE("Base64Encode") {
  REQUIRE(Base64Encode("") == "");
  REQUIRE(Base64Encode("f") == "Zg==");
  REQUIRE(Base64Encode("fo") == "Zm8=");
  REQUIRE(Base64Encode("foo") == "Zm9v");
  REQUIRE(Base64Encode("foob") == "Zm9vYg==");
  REQUIRE(Base64Encode("fooba") == "Zm9vYmE=");
  REQUIRE(Base64Encode("foobar") == "Zm9vYmFy");
  REQUIRE(Base64Encode("\xc3\xa9") == "w6k=");
  REQUIRE(Base64Encode("\xff\xfe\xfd") == "//79");
}

TEST_CASE("ZM::clamp") {
  REQUIRE(zm::clamp(1, 0, 2) == 1);
  REQUIRE(zm::clamp(3, 0, 2) == 2);
  REQUIRE(zm::clamp(-1, 0, 2) == 0);
}

TEST_CASE("UriDecode") {
  REQUIRE(UriDecode("abcABC123-_.~%21%28%29%26%3d%20") == "abcABC123-_.~!()&= ");
  REQUIRE(UriDecode("abcABC123-_.~%21%28%29%26%3d+") == "abcABC123-_.~!()&= ");
}

TEST_CASE("UriEncode") {
  // Basic alphanumeric and safe characters should not be encoded
  REQUIRE(UriEncode("abcABC123") == "abcABC123");
  REQUIRE(UriEncode("-_.~") == "-_.~");

  // Space should be encoded as %20
  REQUIRE(UriEncode(" ") == "%20");
  REQUIRE(UriEncode("hello world") == "hello%20world");
  REQUIRE(UriEncode("a b c") == "a%20b%20c");

  // Special characters should be percent-encoded
  REQUIRE(UriEncode("!") == "%21");
  REQUIRE(UriEncode("&") == "%26");
  REQUIRE(UriEncode("=") == "%3D");
  REQUIRE(UriEncode("?") == "%3F");

  // Empty string
  REQUIRE(UriEncode("") == "");

  // Round-trip test: encode then decode should return original
  std::string original = "hello world!";
  REQUIRE(UriDecode(UriEncode(original)) == original);

  // Non-ASCII bytes must each be escaped as a single %XX pair. A signed char
  // sign-extends here and yields "%FF" (truncated from "FFFFFFD0") instead.
  REQUIRE(UriEncode("\xD0\xB2") == "%D0%B2");
  REQUIRE(UriEncode("\xFF") == "%FF");
  REQUIRE(UriEncode("\x80") == "%80");

  // A Cyrillic name (U+0432 U+0445 U+043E U+0434) - the kind of name the
  // utf8mb4 switch made storable. Written as bytes so this file stays ASCII.
  REQUIRE(UriEncode("\xD0\xB2\xD1\x85\xD0\xBE\xD0\xB4") == "%D0%B2%D1%85%D0%BE%D0%B4");

  // Mixed ASCII and UTF-8, and a multi-byte round trip.
  REQUIRE(UriEncode("Cam \xC3\xA9") == "Cam%20%C3%A9");
  REQUIRE(UriDecode(UriEncode("\xD0\xB2\xD1\x85")) == "\xD0\xB2\xD1\x85");
}

TEST_CASE("escape_json_string") {
  // Nothing to do.
  REQUIRE(escape_json_string("") == "");
  REQUIRE(escape_json_string("Front Door") == "Front Door");

  // A quote must come out as one backslash then a quote. The previous
  // implementation escaped quotes before backslashes, so it emitted \\" here:
  // an escaped backslash followed by a bare quote, which closed the JSON
  // string it was embedded in.
  REQUIRE(escape_json_string("\"") == "\\\"");
  REQUIRE(escape_json_string("Front \"Door\"") == "Front \\\"Door\\\"");

  // A backslash doubles, and that doubling must not itself be re-doubled.
  REQUIRE(escape_json_string("\\") == "\\\\");
  REQUIRE(escape_json_string("back\\slash") == "back\\\\slash");

  // A backslash adjacent to a quote is where ordering errors surface.
  REQUIRE(escape_json_string("\\\"") == "\\\\\\\"");

  // Named control character escapes.
  REQUIRE(escape_json_string("\n") == "\\n");
  REQUIRE(escape_json_string("\r") == "\\r");
  REQUIRE(escape_json_string("\t") == "\\t");
  REQUIRE(escape_json_string("\b") == "\\b");
  REQUIRE(escape_json_string("\f") == "\\f");
  REQUIRE(escape_json_string("line\nbreak") == "line\\nbreak");

  // Control characters without a short form must still be escaped.
  REQUIRE(escape_json_string(std::string(1, '\a')) == "\\u0007");
  REQUIRE(escape_json_string(std::string(1, '\x01')) == "\\u0001");
  REQUIRE(escape_json_string(std::string(1, '\x1f')) == "\\u001f");

  // An embedded NUL is a control character like any other and must survive.
  REQUIRE(escape_json_string(std::string("a\0b", 3)) == "a\\u0000b");

  // 0x7f is not a JSON control character, and UTF-8 passes through intact.
  REQUIRE(escape_json_string(std::string(1, '\x7f')) == std::string(1, '\x7f'));
  REQUIRE(escape_json_string("\xD0\xB2\xD1\x85") == "\xD0\xB2\xD1\x85");

  // Escaping twice is not the same as escaping once. This is the double
  // escape the go2rtc credential path was hitting.
  const std::string once = escape_json_string("pa\\ss");
  REQUIRE(once == "pa\\\\ss");
  REQUIRE(escape_json_string(once) == "pa\\\\\\\\ss");
}

TEST_CASE("QueryString") {
  SECTION("no value") {
    std::stringstream str("name1=");
    QueryString qs(str);

    REQUIRE(qs.size() == 1);
    REQUIRE(qs.has("name1") == true);

    const QueryParameter *p = qs.get("name1");
    REQUIRE(p != nullptr);
    REQUIRE(p->name() == "name1");
    REQUIRE(p->size() == 0);
    REQUIRE(p->firstValue().empty());
  }

  SECTION("no value and ampersand") {
    std::stringstream str("name1=&");
    QueryString qs(str);

    REQUIRE(qs.size() == 1);
    REQUIRE(qs.has("name1") == true);

    const QueryParameter *p = qs.get("name1");
    REQUIRE(p != nullptr);
    REQUIRE(p->name() == "name1");
    REQUIRE(p->size() == 0);
  }

  SECTION("one parameter, one value") {
    std::stringstream str("name1=value1");
    QueryString qs(str);

    REQUIRE(qs.size() == 1);
    REQUIRE(qs.has("name1") == true);

    const QueryParameter *p = qs.get("name1");
    REQUIRE(p != nullptr);
    REQUIRE(p->name() == "name1");
    REQUIRE(p->size() == 1);
    REQUIRE(p->values()[0] == "value1");
  }

  SECTION("one parameter, multiple values") {
    std::stringstream str("name1=value1&name1=value2");
    QueryString qs(str);

    REQUIRE(qs.size() == 1);
    REQUIRE(qs.has("name1") == true);

    const QueryParameter *p = qs.get("name1");
    REQUIRE(p != nullptr);
    REQUIRE(p->name() == "name1");
    REQUIRE(p->size() == 2);
    REQUIRE(p->values()[0] == "value1");
    REQUIRE(p->values()[1] == "value2");
  }

  SECTION("multiple parameters, multiple values") {
    std::stringstream str("name1=value1&name2=value2");
    QueryString qs(str);

    REQUIRE(qs.size() == 2);
    REQUIRE(qs.has("name1") == true);
    REQUIRE(qs.has("name2") == true);

    const QueryParameter *p1 = qs.get("name1");
    REQUIRE(p1 != nullptr);
    REQUIRE(p1->name() == "name1");
    REQUIRE(p1->size() == 1);
    REQUIRE(p1->values()[0] == "value1");

    const QueryParameter *p2 = qs.get("name2");
    REQUIRE(p2 != nullptr);
    REQUIRE(p2->name() == "name2");
    REQUIRE(p2->size() == 1);
    REQUIRE(p2->values()[0] == "value2");
  }
}

TEST_CASE("mask_authentication") {
  SECTION("no authentication") {
    std::string url("http://192.168.1.1");
    std::string result = mask_authentication(url);
    REQUIRE(url == result);
  }
  SECTION("has username no password has scheme") {
    std::string url("http://username@192.168.1.1");
    std::string result = mask_authentication(url);
    REQUIRE(result == "http://********@192.168.1.1");
  }
  SECTION("has username no password no scheme") {
    std::string url("username@192.168.1.1");
    std::string result = mask_authentication(url);
    REQUIRE(result == "********@192.168.1.1");
  }
  SECTION("has username has password no scheme") {
    std::string url("username:password@192.168.1.1");
    std::string result = mask_authentication(url);
    REQUIRE(result == "********:********@192.168.1.1");
  }
  SECTION("has username has password has scheme") {
    std::string url("http://username:password@192.168.1.1");
    std::string result = mask_authentication(url);
    REQUIRE(result == "http://********:********@192.168.1.1");
  }
}

TEST_CASE("remove_authentication") {
  SECTION("no authentication") {
    std::string url("http://192.168.1.1");
    std::string result = remove_authentication(url);
    REQUIRE(url == result);
  }
  SECTION("has username no password has scheme") {
    std::string url("http://username@192.168.1.1");
    std::string result = remove_authentication(url);
    REQUIRE(result == "http://192.168.1.1");
  }
  SECTION("has username no password no scheme") {
    std::string url("username@192.168.1.1");
    std::string result = remove_authentication(url);
    REQUIRE(result == "192.168.1.1");
  }
  SECTION("has username has password no scheme") {
    std::string url("username:password@192.168.1.1");
    std::string result = remove_authentication(url);
    REQUIRE(result == "192.168.1.1");
  }
  SECTION("has username has password has scheme") {
    std::string url("http://username:password@192.168.1.1");
    std::string result = remove_authentication(url);
    REQUIRE(result == "http://192.168.1.1");
  }
}

TEST_CASE("authentication with a raw /, ? or # in the password") {
  REQUIRE(remove_authentication("rtsp://admin:pa/ss@cam:554/live") == "rtsp://cam:554/live");
  REQUIRE(remove_authentication("rtsp://admin:pa#ss@cam/live") == "rtsp://cam/live");
  REQUIRE(remove_authentication("rtsp://admin:pa?ss@cam/live") == "rtsp://cam/live");
  REQUIRE(remove_authentication("s3fs://AKIAID:ab/cd+ef@host/bucket") == "s3fs://host/bucket");
  REQUIRE(remove_authentication("s3fs://AKIAID:ab/cd@https://s3.example.com/zm") == "s3fs://https://s3.example.com/zm");
  REQUIRE(remove_authentication("admin:pa/ss@cam:80") == "cam:80");
  REQUIRE(remove_authentication("rtsp://admin:/ss@cam/live") == "rtsp://cam/live");
  REQUIRE(remove_authentication("rtsp://admin:p/a@s@cam/live") == "rtsp://cam/live");
  REQUIRE(remove_authentication("rtsp://admin:pa/ss@cam/live?x=a@b") == "rtsp://cam/live?x=a@b");
  REQUIRE(remove_authentication("http://cam:80/a@b") == "http://cam:80/a@b");
  REQUIRE(remove_authentication("http://cam/a:b@c") == "http://cam/a:b@c");
  REQUIRE(remove_authentication("http://[fe80::1]/x@y") == "http://[fe80::1]/x@y");
  REQUIRE(remove_authentication("cam:80/path@x") == "cam:80/path@x");
  REQUIRE(remove_authentication("file:/tmp/a@b") == "file:/tmp/a@b");
  REQUIRE(url_for_log("rtsp://admin:pa?ss@cam/live?x=1") == "rtsp://cam/live?...");
}

TEST_CASE("zm_strncpy") {
  char buf[8];

  SECTION("fits, null-terminated") {
    zm_strncpy(buf, "abc", sizeof(buf));
    REQUIRE(std::string(buf) == "abc");
  }
  SECTION("oversize truncated to size-1 and terminated") {
    zm_strncpy(buf, "abcdefghijkl", sizeof(buf));
    REQUIRE(std::string(buf) == "abcdefg");   // 7 chars + '\0'
    REQUIRE(buf[7] == '\0');
  }
  SECTION("delimiter length n limits copy") {
    zm_strncpy(buf, "abcdef", sizeof(buf), 3); // src not null-terminated at field end
    REQUIRE(std::string(buf) == "abc");
  }
  SECTION("delimiter length also capped to buffer") {
    zm_strncpy(buf, "abcdefghij", sizeof(buf), 20);
    REQUIRE(std::string(buf) == "abcdefg");
    REQUIRE(buf[7] == '\0');
  }
  SECTION("empty source") {
    zm_strncpy(buf, "", sizeof(buf));
    REQUIRE(buf[0] == '\0');
  }
}

TEST_CASE("TimevalToString") {
  // tv_usec used to go to the format string as %ld. Under glibc's 64 bit time
  // ABI on a 32 bit platform (Debian trixie on armhf) tv_usec is
  // __suseconds64_t while long is still 32 bits, so %ld consumed half the
  // argument and every vararg after it was read from the wrong offset. zmc
  // crashed on armhf because this result is written into a buffer and then
  // used. See #4580 and Debian bug 1120447.
  //
  // amd64 cannot reproduce the mismatch (long is already 64 bits), so what
  // this pins is the rendering: six zero padded digits of microseconds, which
  // is what a wrong conversion would disturb.
  const char *tz = getenv("TZ");
  std::string saved_tz = tz ? tz : "";
  setenv("TZ", "UTC", 1);
  tzset();

  SECTION("pads microseconds to six digits") {
    REQUIRE(TimevalToString(timeval{0, 0}) == "1970-01-01 00:00:00.000000");
    REQUIRE(TimevalToString(timeval{0, 1}) == "1970-01-01 00:00:00.000001");
    REQUIRE(TimevalToString(timeval{0, 999999}) == "1970-01-01 00:00:00.999999");
  }

  SECTION("does not truncate or reorder the arguments") {
    // A conversion that mis-reads tv_usec tends to show up either as a wrong
    // number here or as the seconds field being wrong, since the bad read
    // shifts everything after it.
    REQUIRE(TimevalToString(timeval{1700000000, 123456}) == "2023-11-14 22:13:20.123456");
  }

  if (saved_tz.empty()) {
    unsetenv("TZ");
  } else {
    setenv("TZ", saved_tz.c_str(), 1);
  }
  tzset();
}

TEST_CASE("ClientAddress") {
  SECTION("X-Forwarded-For is ignored unless the peer is a trusted proxy") {
    REQUIRE(ClientAddress("203.0.113.9", "192.168.1.55", "") == "203.0.113.9");
    REQUIRE(ClientAddress("203.0.113.9", "192.168.1.55", "10.0.0.1") == "203.0.113.9");
    REQUIRE(ClientAddress("", "192.168.1.55", "").empty());
  }

  SECTION("a trusted proxy's X-Forwarded-For is used") {
    REQUIRE(ClientAddress("10.0.0.1", "192.168.1.55", "10.0.0.1") == "192.168.1.55");
    REQUIRE(ClientAddress("10.0.0.1", "", "10.0.0.1") == "10.0.0.1");
    REQUIRE(ClientAddress("10.0.0.1", " , ", "10.0.0.1") == "10.0.0.1");
  }

  SECTION("the right-most untrusted hop wins, not a spoofed left-most one") {
    REQUIRE(ClientAddress("10.0.0.1", "1.2.3.4, 192.168.1.55", "10.0.0.1") == "192.168.1.55");
    REQUIRE(ClientAddress("10.0.0.1", "1.2.3.4,  192.168.1.55 , 10.0.0.9 ", "10.0.0.1, 10.0.0.9")
            == "192.168.1.55");
    REQUIRE(ClientAddress("10.0.0.1", "1.2.3.4, 192.168.1.55, 10.0.0.9", "10.0.0.1 10.0.0.9")
            == "192.168.1.55");
  }

  SECTION("when every hop is trusted the left-most is the origin") {
    REQUIRE(ClientAddress("10.0.0.1", "10.0.0.9, 10.0.0.1", "10.0.0.1,10.0.0.9") == "10.0.0.9");
  }
}

// ZM_GO2RTC_PATH is the go2rtc API base. Its API lives under /api, but the
// natural thing to enter is the server address, so either form is accepted.
TEST_CASE("Go2RTCApiEndpoint", "[utils]") {
  REQUIRE(Go2RTCApiEndpoint("http://localhost:1984") == "http://localhost:1984/api");
  REQUIRE(Go2RTCApiEndpoint("http://localhost:1984/") == "http://localhost:1984/api");
  REQUIRE(Go2RTCApiEndpoint("http://localhost:1984/api") == "http://localhost:1984/api");
  REQUIRE(Go2RTCApiEndpoint("http://localhost:1984/api/") == "http://localhost:1984/api");
  REQUIRE(Go2RTCApiEndpoint("https://host/go2rtc") == "https://host/go2rtc/api");
  REQUIRE(Go2RTCApiEndpoint("https://host/go2rtc/api") == "https://host/go2rtc/api");
  REQUIRE(Go2RTCApiEndpoint("http://user:pass@cam:1984") == "http://user:pass@cam:1984/api");
  REQUIRE(Go2RTCApiEndpoint("") == "");
}

// go2rtc acts on a source's kind, so zmc gives it camera URLs only.
TEST_CASE("Go2RTCSourceAllowed", "[utils]") {
  REQUIRE(Go2RTCSourceAllowed("rtsp://192.168.1.10/stream?channel=1#backchannel=0"));
  REQUIRE(Go2RTCSourceAllowed("rtsps://cam/stream"));
  REQUIRE(Go2RTCSourceAllowed("RTSP://cam/stream"));
  REQUIRE(Go2RTCSourceAllowed("rtsp://user:p%40ss@cam/stream"));
  REQUIRE(Go2RTCSourceAllowed("rtmp://cam/live"));
  REQUIRE(Go2RTCSourceAllowed("http://cam/video.mjpg"));
  REQUIRE(Go2RTCSourceAllowed("https://cam/video.mjpg"));
  REQUIRE_FALSE(Go2RTCSourceAllowed(""));
  REQUIRE_FALSE(Go2RTCSourceAllowed("rtsp://"));
  REQUIRE_FALSE(Go2RTCSourceAllowed("ffmpeg:virtual?video=testsrc#video=h264"));
  REQUIRE_FALSE(Go2RTCSourceAllowed("ffmpeg:rtsp://cam/stream#video=h264"));
  REQUIRE_FALSE(Go2RTCSourceAllowed("exec:/bin/true"));
  REQUIRE_FALSE(Go2RTCSourceAllowed("echo:rtsp://cam/stream"));
  REQUIRE_FALSE(Go2RTCSourceAllowed("/dev/video0"));
  REQUIRE_FALSE(Go2RTCSourceAllowed("cam.example/stream"));
  REQUIRE_FALSE(Go2RTCSourceAllowed(" rtsp://cam/stream"));
}

TEST_CASE("authentication with a raw @ in the password") {
  // ffmpeg splits the authority at its last '@', so such a password works;
  // all of it must be removed, not just the part before the first '@'.
  SECTION("remove_authentication") {
    REQUIRE(remove_authentication("rtsp://admin:p@ss@192.168.1.1:554/s") == "rtsp://192.168.1.1:554/s");
    REQUIRE(remove_authentication("admin:p@ss@192.168.1.1") == "192.168.1.1");
    REQUIRE(remove_authentication("http://u:p@host:/x") == "http://host:/x");
    REQUIRE(remove_authentication("http://u:p@host:123456/x") == "http://host:123456/x");
    REQUIRE(remove_authentication("rtsp://admin:pw@cam:abc/s") == "rtsp://cam:abc/s");
  }
  SECTION("mask_authentication") {
    std::string masked = mask_authentication("rtsp://admin:p@ss@192.168.1.1:554/s");
    REQUIRE(masked.find("ss") == std::string::npos);
    REQUIRE(masked.find("@192.168.1.1:554/s") != std::string::npos);
    REQUIRE(mask_authentication("http://u:p@host:/x").find(":p@") == std::string::npos);
    REQUIRE(mask_authentication("http://u:p@host:123456/x").find(":p@") == std::string::npos);
    REQUIRE(mask_authentication("rtsp://admin:pw@cam:abc/s").find("pw") == std::string::npos);
  }
  SECTION("url_for_log") {
    REQUIRE(url_for_log("rtsp://admin:p@ss@192.168.1.1/s?x=1") == "rtsp://192.168.1.1/s?...");
  }
  SECTION("an @ in the path or query is not userinfo") {
    REQUIRE(remove_authentication("http://192.168.1.1/a@b") == "http://192.168.1.1/a@b");
    REQUIRE(remove_authentication("http://192.168.1.1/x?mail=a@b") == "http://192.168.1.1/x?mail=a@b");
    REQUIRE(mask_authentication("http://192.168.1.1/x?mail=a@b") == "http://192.168.1.1/x?mail=a@b");
  }
  SECTION("split_url_authentication") {
    std::string clean, user, pass;
    REQUIRE(split_url_authentication("http://user:p@ss:word@host:1984/api", clean, user, pass));
    REQUIRE(clean == "http://host:1984/api");
    REQUIRE(user == "user");
    REQUIRE(pass == "p@ss:word");

    REQUIRE(split_url_authentication("http://user:p#ss/w?rd%1@host:1984/api", clean, user, pass));
    REQUIRE(clean == "http://host:1984/api");
    REQUIRE(user == "user");
    REQUIRE(pass == "p#ss/w?rd%1");

    REQUIRE(split_url_authentication("http://user:p@ss:w#rd%1@host:1984/api", clean, user, pass));
    REQUIRE(clean == "http://host:1984/api");
    REQUIRE(user == "user");
    REQUIRE(pass == "p@ss:w#rd%1");

    REQUIRE(split_url_authentication("demo:demo@127.0.0.1:1984", clean, user, pass));
    REQUIRE(clean == "127.0.0.1:1984");
    REQUIRE(user == "demo");
    REQUIRE(pass == "demo");

    REQUIRE(split_url_authentication("http://user@host:1984/api", clean, user, pass));
    REQUIRE(clean == "http://host:1984/api");
    REQUIRE(user == "user");
    REQUIRE(pass.empty());

    REQUIRE_FALSE(split_url_authentication("http://host:1984/api", clean, user, pass));
    REQUIRE(clean == "http://host:1984/api");
    REQUIRE(user.empty());
    REQUIRE(pass.empty());
  }
}

TEST_CASE("request_for_log") {
  SECTION("Basic credentials and the query string are removed") {
    std::string req = "GET /snap.cgi?user=admin&pwd=CamPw1 HTTP/1.0\r\n"
                      "User-Agent: ZoneMinder\r\n"
                      "Host: 192.168.1.10\r\n"
                      "Authorization: Basic YWRtaW46Q2FtUHcx\r\n\r\n";
    REQUIRE(request_for_log(req) == "GET /snap.cgi?... HTTP/1.0\r\n"
                                    "User-Agent: ZoneMinder\r\n"
                                    "Host: 192.168.1.10\r\n"
                                    "Authorization: <not logged>\r\n\r\n");
  }
  SECTION("a Digest header and an RTSP request with userinfo") {
    std::string req = "DESCRIBE rtsp://u:pw@10.0.0.2:554/s RTSP/1.0\r\n"
                      "CSeq: 2\r\n"
                      "authorization: Digest username=\"u\", response=\"0123abcd\"\r\n\r\n";
    std::string out = request_for_log(req);
    REQUIRE(out == "DESCRIBE rtsp://10.0.0.2:554/s RTSP/1.0\r\nCSeq: 2\r\nauthorization: <not logged>\r\n\r\n");
  }
  SECTION("a request without credentials is unchanged") {
    std::string req = "GET /video.mjpg HTTP/1.1\r\nHost: cam\r\n\r\n";
    REQUIRE(request_for_log(req) == req);
    REQUIRE(request_for_log("") == "");
  }
}

TEST_CASE("options_for_log") {
  SECTION("a headers value is removed") {
    REQUIRE(options_for_log("headers=Authorization: Basic dXNlcjpwYXNz") == "headers=<not logged>");
  }
  SECTION("the separators around a removed value are kept") {
    REQUIRE(options_for_log("tls_verify=0,headers=Authorization: Bearer abc,timeout=5")
            == "tls_verify=0,headers=<not logged>,timeout=5");
  }
  SECTION("a newline separated options string") {
    REQUIRE(options_for_log("cookies=sid=abc\ntimeout=5000000")
            == "cookies=<not logged>\ntimeout=5000000");
  }
  SECTION("a proxy url carrying credentials is removed") {
    REQUIRE(options_for_log("http_proxy=http://u:p@host:3128") == "http_proxy=<not logged>");
  }
  SECTION("a command-line style authorization value without '=' is removed") {
    REQUIRE(options_for_log("-headers Authorization: Basic xyz") == "<not logged>");
  }
  SECTION("options without credentials are unchanged") {
    std::string opts = "tls_verify=0,rw_timeout=5000000";
    REQUIRE(options_for_log(opts) == opts);
  }
  SECTION("the empty string") {
    REQUIRE(options_for_log("") == "");
  }
}

TEST_CASE("url_for_log") {
  SECTION("plain url is unchanged") {
    REQUIRE(url_for_log("rtsp://127.0.0.1:8554/cam") == "rtsp://127.0.0.1:8554/cam");
  }
  SECTION("credentials are removed") {
    REQUIRE(url_for_log("rtsp://admin:secret@192.168.1.1/stream") == "rtsp://192.168.1.1/stream");
  }
  SECTION("the query string is removed") {
    REQUIRE(url_for_log("rtsp://127.0.0.1:8554/cam?auth=0123456789abcdef") == "rtsp://127.0.0.1:8554/cam?...");
    REQUIRE(url_for_log("rtsp://127.0.0.1:8554/cam?username=u&password=p") == "rtsp://127.0.0.1:8554/cam?...");
  }
  SECTION("a streaming server API endpoint (go2rtc, Janus, RTSP2Web)") {
    REQUIRE(url_for_log("http://admin:pa!ss@10.0.0.2:1984/api/streams?src=29")
            == "http://10.0.0.2:1984/api/streams?...");
    REQUIRE(url_for_log("http://admin:pa!ss@10.0.0.2:1984/api/streams?name=29&src=rtsp%3A%2F%2Fu%3Apw%4010.0.0.3")
            == "http://10.0.0.2:1984/api/streams?...");
    // The default go2rtc endpoint has no scheme.
    REQUIRE(url_for_log("demo:demo@127.0.0.1:1984/streams?src=1") == "127.0.0.1:1984/streams?...");
  }
  SECTION("an @ in the query does not cut the host") {
    REQUIRE(url_for_log("http://host/x?token=a@b") == "http://host/x?...");
  }
  SECTION("a request URI without scheme or host (zms REQUEST_URI)") {
    REQUIRE(url_for_log("/zm/cgi-bin/nph-zms?mode=single&monitor=1&user=u&pass=p")
            == "/zm/cgi-bin/nph-zms?...");
    REQUIRE(url_for_log("/zm/cgi-bin/nph-zms?monitor=1&auth=0123456789abcdef&user=a@b")
            == "/zm/cgi-bin/nph-zms?...");
    REQUIRE(url_for_log("/zm/cgi-bin/nph-zms") == "/zm/cgi-bin/nph-zms");
  }
  SECTION("both") {
    std::string out = url_for_log("rtsp://u:pw@10.0.0.2/s?token=eyJabc");
    REQUIRE(out == "rtsp://10.0.0.2/s?...");
    REQUIRE(out.find("pw") == std::string::npos);
    REQUIRE(out.find("eyJ") == std::string::npos);
  }
}

TEST_CASE("zm_parse_leb128", "[utils]") {
  uint32_t value;
  size_t n;

  SECTION("single byte") {
    static const unsigned char data[] = {0x05};
    n = zm_parse_leb128(data, sizeof(data), value);
    REQUIRE(n == 1);
    REQUIRE(value == 5);
  }

  SECTION("two bytes, 128") {
    static const unsigned char data[] = {0x80, 0x01};
    n = zm_parse_leb128(data, sizeof(data), value);
    REQUIRE(n == 2);
    REQUIRE(value == 128);
  }

  SECTION("max 5-byte 32-bit value") {
    static const unsigned char data[] = {0xFF, 0xFF, 0xFF, 0xFF, 0x0F};
    n = zm_parse_leb128(data, sizeof(data), value);
    REQUIRE(n == 5);
    REQUIRE(value == 4294967295u);
  }

  SECTION("padded 8-byte encoding of 1") {
    static const unsigned char data[] = {
      0x81, 0x80, 0x80, 0x80, 0x80, 0x80, 0x80, 0x00};
    n = zm_parse_leb128(data, sizeof(data), value);
    REQUIRE(n == 8);
    REQUIRE(value == 1);
  }

  SECTION("max_size truncation") {
    static const unsigned char data[] = {0xFF, 0xFF, 0xFF, 0xFF, 0x0F};
    // Only 3 bytes available: 0x7F | (0x7F << 7) | (0x7F << 14) = 0x1FFFFF,
    // and the third byte still has the continuation bit set, so it stops
    // without a terminator but still returns the bytes it consumed.
    n = zm_parse_leb128(data, 3, value);
    REQUIRE(n == 3);
    REQUIRE(value == 0x1FFFFFu);
  }

  SECTION("empty input") {
    static const unsigned char data[] = {0x05};
    n = zm_parse_leb128(data, 0, value);
    REQUIRE(n == 0);
  }
}

TEST_CASE("QueryString names", "[utils]") {
  SECTION("a name without a value ends at the ampersand") {
    std::stringstream str("flag&token=abc");
    QueryString qs(str);

    REQUIRE(qs.has("flag"));
    REQUIRE(qs.has("token"));
    REQUIRE(qs.get("token")->firstValue() == "abc");
  }

  SECTION("a url encoded name is decoded") {
    std::stringstream str("a%5B%5D=1");
    QueryString qs(str);

    REQUIRE(qs.has("a[]"));
    REQUIRE(qs.get("a[]")->firstValue() == "1");
  }
}

TEST_CASE("UrlHost") {
  REQUIRE(UrlHost("fd00::5") == "[fd00::5]");
  REQUIRE(UrlHost("[fd00::5]") == "[fd00::5]");
  REQUIRE(UrlHost("192.168.1.5") == "192.168.1.5");
  REQUIRE(UrlHost("zm.example.com") == "zm.example.com");
  REQUIRE(UrlHost("") == "");
}

TEST_CASE("parse_cpu_list") {
  REQUIRE(parse_cpu_list("0") == std::vector<int>{0});
  REQUIRE(parse_cpu_list("0,2,4") == std::vector<int>({0, 2, 4}));
  REQUIRE(parse_cpu_list("0-3") == std::vector<int>({0, 1, 2, 3}));
  REQUIRE(parse_cpu_list("0-2,8,10-11") == std::vector<int>({0, 1, 2, 8, 10, 11}));
  // sysfs lists carry a trailing newline and may have stray whitespace.
  REQUIRE(parse_cpu_list(" 0 - 1 ,  3 \n") == std::vector<int>({0, 1, 3}));
  REQUIRE(parse_cpu_list("").empty());
  // A malformed token is skipped, the rest still parse.
  REQUIRE(parse_cpu_list("0,x,2") == std::vector<int>({0, 2}));
}

TEST_CASE("cpu_set_for_pinning") {
  // A set that spans more than one CPU (a genuinely shared last-level cache)
  // is returned unchanged.
  REQUIRE(cpu_set_for_pinning({0, 1}) == std::vector<int>({0, 1}));
  REQUIRE(cpu_set_for_pinning({4, 5, 6, 7}) == std::vector<int>({4, 5, 6, 7}));
  // A single-CPU set means the cache is private to that core (e.g. AmpereOne,
  // where every cache level is per-core): there is nothing shared to exploit,
  // so do not pin rather than serialize the threads onto one core.
  REQUIRE(cpu_set_for_pinning({0}).empty());
  REQUIRE(cpu_set_for_pinning({}).empty());
}

TEST_CASE("capture_pin_cpus intersects the cache set with the allowed mask") {
  // The whole cache set is allowed: pin to all of it.
  REQUIRE(capture_pin_cpus({0, 1, 2, 3}, {0, 1, 2, 3, 4, 5}) ==
          std::vector<int>({0, 1, 2, 3}));
  // An administrator restricted the thread to a subset (taskset / systemd
  // CPUAffinity=): pin only to the intersection, never widening past it.
  REQUIRE(capture_pin_cpus({0, 1, 2, 3}, {2, 3}) == std::vector<int>({2, 3}));
  // Only the CPUs that are both in the cache set and allowed survive, in cache
  // order.
  REQUIRE(capture_pin_cpus({4, 5, 6, 7}, {0, 4, 6, 8}) ==
          std::vector<int>({4, 6}));

  // No-ops: the result must be empty, not a widened or single-CPU mask.
  // The restriction leaves only one eligible CPU -- nothing shared to exploit.
  REQUIRE(capture_pin_cpus({0, 1}, {1, 5}).empty());
  // The restriction is disjoint from the cache set.
  REQUIRE(capture_pin_cpus({0, 1}, {4, 5}).empty());
  // Nothing shared to begin with.
  REQUIRE(capture_pin_cpus({}, {0, 1, 2, 3}).empty());
  // No allowed CPUs at all.
  REQUIRE(capture_pin_cpus({0, 1, 2, 3}, {}).empty());
}

// RecordCaptureCpu() records the calling thread's CPU in our_cpu, and
// PinToCaptureCpuSet() pins a thread to the set of CPUs sharing that CPU's
// last-level cache, so a monitor's workers stay cache-local to capture.
#if defined(__linux__)
TEST_CASE("PinToCaptureCpuSet pins a thread to the capture CPU's cache set") {
  const int cpu = RecordCaptureCpu();
  REQUIRE(cpu == our_cpu);
  REQUIRE(cpu >= 0);  // sched_getcpu should succeed in the test environment

  // Keep the worker blocked until we have pinned it and read its affinity back,
  // so the inspection never races the thread's exit.
  std::promise<void> release;
  std::future<void> released = release.get_future();
  std::thread t([&released] { released.wait(); });

  // The outcome depends on this machine's cache topology: where the capture
  // CPU's last-level cache is shared by more than one core it pins and returns
  // true; where that cache is private to the core (no shared cache to exploit)
  // it is a correct no-op returning false. Accept both, and check that a pin
  // that did happen is to a genuinely shared set that includes the capture CPU.
  // Collect the results into locals and assert only after the thread is joined:
  // a failing REQUIRE while t is joinable would unwind into std::terminate.
  const bool pinned = PinToCaptureCpuSet(t);
  bool got_affinity = false, includes_capture_cpu = false;
  int cpu_count = 0;
  if (pinned) {
    cpu_set_t cpuset;
    CPU_ZERO(&cpuset);
    got_affinity = pthread_getaffinity_np(t.native_handle(), sizeof(cpuset), &cpuset) == 0;
    if (got_affinity) {
      includes_capture_cpu = CPU_ISSET(our_cpu, &cpuset);
      cpu_count = CPU_COUNT(&cpuset);
    }
  }

  release.set_value();
  t.join();

  if (pinned) {
    REQUIRE(got_affinity);
    REQUIRE(includes_capture_cpu);
    REQUIRE(cpu_count > 1);
  }
}

TEST_CASE("PinToCaptureCpuSet is a no-op when the capture CPU is unknown") {
  const int saved = our_cpu;
  our_cpu = -1;
  std::thread t([] {});
  // Collect the result and join before asserting: a failing REQUIRE while t is
  // still joinable would unwind into std::terminate.
  const bool pinned = PinToCaptureCpuSet(t);
  t.join();
  our_cpu = saved;
  REQUIRE(pinned == false);
}
#else
TEST_CASE("PinToCaptureCpuSet reports failure where it is unsupported") {
  std::thread t([] {});
  const bool pinned = PinToCaptureCpuSet(t);
  t.join();
  REQUIRE(pinned == false);
}
#endif

TEST_CASE("IsNeolinkUrl") {
  REQUIRE(IsNeolinkUrl("neolink://192.168.1.60"));
  REQUIRE(IsNeolinkUrl("NEOLINK://cam"));
  REQUIRE_FALSE(IsNeolinkUrl("rtsp://192.168.1.60/neolink://x"));
  REQUIRE_FALSE(IsNeolinkUrl("neolink:/cam"));
  REQUIRE_FALSE(IsNeolinkUrl(""));
}

TEST_CASE("IsExecutableFile: neolink is used only when it is installed") {
  REQUIRE(IsExecutableFile("/bin/sh"));
  REQUIRE_FALSE(IsExecutableFile(""));
  REQUIRE_FALSE(IsExecutableFile("/nonexistent/neolink"));
  // A directory has the x bit and is not a program.
  REQUIRE_FALSE(IsExecutableFile("/bin"));
  REQUIRE_FALSE(IsExecutableFile("/etc/passwd"));
}

TEST_CASE("NeolinkHelperUrl: the neolink RTSP url for a neolink:// path") {
  // Defaults: port 9000, channel 0, the main stream.
  REQUIRE(NeolinkHelperUrl("neolink://192.168.1.60", 8654) == "rtsp://127.0.0.1:8654/192.168.1.60_9000_0/mainStream");
  REQUIRE(NeolinkHelperUrl("neolink://192.168.1.60/", 8654) == "rtsp://127.0.0.1:8654/192.168.1.60_9000_0/mainStream");
  REQUIRE(NeolinkHelperUrl("neolink://192.168.1.60/main", 8654) == "rtsp://127.0.0.1:8654/192.168.1.60_9000_0/mainStream");
  REQUIRE(NeolinkHelperUrl("neolink://192.168.1.60:9001/sub", 8654) == "rtsp://127.0.0.1:8654/192.168.1.60_9001_0/subStream");
  REQUIRE(NeolinkHelperUrl("neolink://nvr.example.com/extern?channel=3", 9554) == "rtsp://127.0.0.1:9554/nvr.example.com_9000_3/externStream");
  REQUIRE(NeolinkHelperUrl("Neolink://Cam-1.LAN?channel=0", 8654) == "rtsp://127.0.0.1:8654/cam-1.lan_9000_0/mainStream");
  REQUIRE(NeolinkHelperUrl("neolink://[fd00::5]:9000/sub", 8654) == "rtsp://127.0.0.1:8654/fd00__5_9000_0/subStream");
  REQUIRE(NeolinkHelperUrl("neolink://[fd00::5]", 8654) == "rtsp://127.0.0.1:8654/fd00__5_9000_0/mainStream");
}

TEST_CASE("NeolinkHelperUrl: credentials never reach the RTSP url") {
  REQUIRE(NeolinkHelperUrl("neolink://admin:secret@192.168.1.60/sub", 8654) == "rtsp://127.0.0.1:8654/192.168.1.60_9000_0/subStream");
  // A raw '@' in the password.
  REQUIRE(NeolinkHelperUrl("neolink://admin:p@ss@192.168.1.60", 8654) == "rtsp://127.0.0.1:8654/192.168.1.60_9000_0/mainStream");
  // A '/', '?' or '#' in the password must be percent-encoded, as zmneolink.pl reads it.
  REQUIRE(NeolinkHelperUrl("neolink://admin:p%2Fss@192.168.1.60", 8654) == "rtsp://127.0.0.1:8654/192.168.1.60_9000_0/mainStream");
  REQUIRE(NeolinkHelperUrl("neolink://admin:p/ss@192.168.1.60", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://admin:p?ss@192.168.1.60", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://admin:p#ss@192.168.1.60", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://admin@cam", 8654) == "rtsp://127.0.0.1:8654/cam_9000_0/mainStream");
}

TEST_CASE("NeolinkHelperUrl: anything else is refused") {
  REQUIRE(NeolinkHelperUrl("rtsp://192.168.1.60/main", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://cam", 0) == "");
  REQUIRE(NeolinkHelperUrl("neolink://cam", 65536) == "");
  REQUIRE(NeolinkHelperUrl("neolink://cam:0", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://cam:", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://cam:70000", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://cam:90a0", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://cam/other", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://cam/main/extra", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://cam?channel=256", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://cam?channel=-1", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://cam?channel=1&x=2", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://cam?stream=sub", 8654) == "");
  // The host goes into a config file and an RTSP path: no quotes, slashes or spaces.
  REQUIRE(NeolinkHelperUrl("neolink://ca\"m", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://ca m", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://ca_m", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://[fd00::5", 8654) == "");
  REQUIRE(NeolinkHelperUrl("neolink://[fd00::5]9000", 8654) == "");
}

TEST_CASE("Utf8Sanitize") {
  REQUIRE(Utf8Sanitize(std::string("")) == std::string(""));
  REQUIRE(Utf8Sanitize(std::string("abc")) == std::string("abc"));
  REQUIRE(Utf8Sanitize(std::string("caf" "\xC3\xA9")) == std::string("caf" "\xC3\xA9"));
  REQUIRE(Utf8Sanitize(std::string("\xE2\x82\xAC")) == std::string("\xE2\x82\xAC"));
  REQUIRE(Utf8Sanitize(std::string("\xF0\x9F\x98\x80")) == std::string("\xF0\x9F\x98\x80"));
  REQUIRE(Utf8Sanitize(std::string("ab\xE2\x82")) == std::string("ab??"));
  REQUIRE(Utf8Sanitize(std::string("ab\xE2")) == std::string("ab?"));
  REQUIRE(Utf8Sanitize(std::string("a\x80" "z")) == std::string("a?z"));
  REQUIRE(Utf8Sanitize(std::string("caf\xE9")) == std::string("caf?"));
  REQUIRE(Utf8Sanitize(std::string("\xC0\x80")) == std::string("??"));
  REQUIRE(Utf8Sanitize(std::string("\xED\xA0\x80")) == std::string("???"));
  REQUIRE(Utf8Sanitize(std::string("\xFF")) == std::string("?"));
}

TEST_CASE("ParseUint: bounded unsigned number", "[utils]") {
  constexpr unsigned int kMax = 1000000;
  unsigned int parsed = 7;

  SECTION("accepts a value in range") {
    REQUIRE(ParseUint("42", kMax, parsed));
    REQUIRE(parsed == 42);
  }

  SECTION("accepts zero") {
    REQUIRE(ParseUint("0", kMax, parsed));
    REQUIRE(parsed == 0);
  }

  SECTION("accepts the maximum") {
    REQUIRE(ParseUint("1000000", kMax, parsed));
    REQUIRE(parsed == kMax);
  }

  SECTION("rejects the maximum plus one and keeps the default") {
    REQUIRE_FALSE(ParseUint("1000001", kMax, parsed));
    REQUIRE(parsed == 7);
  }

  SECTION("rejects a negative value") {
    REQUIRE_FALSE(ParseUint("-1", kMax, parsed));
    REQUIRE(parsed == 7);
  }

  SECTION("rejects text") {
    REQUIRE_FALSE(ParseUint("abc", kMax, parsed));
    REQUIRE(parsed == 7);
  }

  SECTION("rejects trailing text") {
    REQUIRE_FALSE(ParseUint("42x", kMax, parsed));
    REQUIRE(parsed == 7);
  }

  SECTION("rejects an empty value") {
    REQUIRE_FALSE(ParseUint("", kMax, parsed));
    REQUIRE(parsed == 7);
  }

  SECTION("rejects an overflowing value") {
    REQUIRE_FALSE(ParseUint("99999999999", kMax, parsed));
    REQUIRE(parsed == 7);
  }
}

TEST_CASE("message_for_log") {
  SECTION("a message with no URL is unchanged") {
    REQUIRE(message_for_log("") == "");
    REQUIRE(message_for_log("non monotonically increasing dts: 5 >= 5") == "non monotonically increasing dts: 5 >= 5");
    REQUIRE(message_for_log("mail a@b, ratio 4:3") == "mail a@b, ratio 4:3");
  }
  SECTION("a quoted URL") {
    REQUIRE(message_for_log("Opening 'http://camuser:CamPw1@10.0.0.2/a' for reading")
            == "Opening 'http://10.0.0.2/a' for reading");
    REQUIRE(message_for_log("HLS request for url 'http://10.0.0.2/s.ts?user=u&password=p', offset 0, playlist 0")
            == "HLS request for url 'http://10.0.0.2/s.ts?...', offset 0, playlist 0");
  }
  SECTION("a password with a quote in it") {
    REQUIRE(message_for_log("Opening 'http://camuser:Cam'Pw1@10.0.0.2/a' for reading")
            == "Opening 'http://10.0.0.2/a' for reading");
  }
  SECTION("a URL with no quotes, and more than one") {
    REQUIRE(message_for_log("Connection to tcp://10.0.0.2:554?timeout=0 failed: Connection refused")
            == "Connection to tcp://10.0.0.2:554?... failed: Connection refused");
    REQUIRE(message_for_log("from rtsp://u:p1@10.0.0.2/a to rtsp://u:p2@10.0.0.3/b")
            == "from rtsp://10.0.0.2/a to rtsp://10.0.0.3/b");
  }
  SECTION("a URL cut off by the log buffer") {
    REQUIRE(message_for_log("Opening 'http://camuser:CamPw1@10.0.0.2/a?pass") == "Opening 'http://10.0.0.2/a?...");
    REQUIRE(message_for_log("://") == "://");
  }
  SECTION("the HTTP request ffmpeg sends") {
    REQUIRE(message_for_log("request: GET /a?user=camuser&password=CamPw1 HTTP/1.1\r\n"
                            "Host: 10.0.0.2\r\nAuthorization: Basic Y2FtdXNlcjpDYW1QdzE=\r\n\r\n")
            == "request: GET /a?... HTTP/1.1\r\nHost: 10.0.0.2\r\nAuthorization: <not logged>\r\n\r\n");
  }
  SECTION("the RTSP request ffmpeg sends") {
    REQUIRE(message_for_log("Sending:\nDESCRIBE rtsp://10.0.0.2:554/a?user=camuser&password=CamPw1 RTSP/1.0\r\n"
                            "CSeq: 2\r\nAuthorization: Basic Y2FtdXNlcjpDYW1QdzE=\r\n\r\n--\n")
            == "Sending:\nDESCRIBE rtsp://10.0.0.2:554/a?... RTSP/1.0\r\n"
               "CSeq: 2\r\nAuthorization: <not logged>\r\n\r\n--\n");
  }
}
