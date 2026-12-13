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

#include <array>
#include <cstdio>
#include <fstream>
#include <unistd.h>
#include <atomic>
#include <sstream>
#include <thread>
#include <vector>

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

  const std::array<uint8, 3> binary = {{0x00, 0xff, 0x10}};
  REQUIRE(Base64Encode(nonstd::span<const uint8>(binary.data(), binary.size())) == "AP8Q");
}

// Base64Encode used to fill a static lookup table on first call under no lock,
// so concurrent first callers (per-monitor websocket handshakes) raced on it.
// Passes trivially in a normal build; its value is under ThreadSanitizer:
//
//   cmake -DTSAN=ON -DBUILD_TEST_SUITE=ON .. && cmake --build .
//   ./tests/tests "[races]"
TEST_CASE("Base64Encode is safe across threads", "[races]") {
  constexpr int kThreads = 8;
  std::atomic<bool> go{false};
  std::atomic<int> wrong{0};
  std::vector<std::thread> threads;
  for (int t = 0; t < kThreads; t++) {
    threads.emplace_back([&]() {
      while (!go.load(std::memory_order_acquire)) {
      }
      for (int i = 0; i < 2000; i++) {
        if (Base64Encode("foobar") != "Zm9vYmFy") {
          wrong.fetch_add(1, std::memory_order_relaxed);
        }
      }
    });
  }
  go.store(true, std::memory_order_release);
  for (auto &th : threads) th.join();
  REQUIRE(wrong.load() == 0);
}

TEST_CASE("JsonExtractQuotedField") {
  std::string value;
  REQUIRE(JsonExtractQuotedField("{\"command\":\"stream\",\"codec\":\"h264\"}", "command", &value));
  REQUIRE(value == "stream");
  REQUIRE(JsonExtractQuotedField("{\"message\":\"hello \\\"zm\\\"\"}", "message", &value));
  REQUIRE(value == "hello \"zm\"");
  REQUIRE_FALSE(JsonExtractQuotedField("{\"command\":123}", "command", &value));
}

TEST_CASE("JsonExtractQuotedField reads only the field's own value") {
  std::string value = "unchanged";
  // The next string belongs to another field: a numeric command is not a command.
  REQUIRE_FALSE(JsonExtractQuotedField("{\"command\":123,\"topic\":\"status\"}", "command", &value));
  REQUIRE_FALSE(JsonExtractQuotedField("{\"command\":null,\"x\":\"y\"}", "command", &value));
  REQUIRE(value == "unchanged");
  // A key's name inside another field's string value is not that key.
  REQUIRE(JsonExtractQuotedField("{\"request_id\":\"\\\"command\\\":\\\"x\\\"\",\"command\":\"stream\"}",
                                 "command", &value));
  REQUIRE(value == "stream");
  // Nor is a key of a nested object.
  REQUIRE(JsonExtractQuotedField("{\"opts\":{\"command\":\"inner\"},\"command\":\"outer\"}", "command", &value));
  REQUIRE(value == "outer");
  REQUIRE_FALSE(JsonExtractQuotedField("{\"opts\":{\"command\":\"inner\"}}", "command", &value));
  REQUIRE(JsonExtractQuotedField("{ \"command\" : \"stream\" }", "command", &value));
  REQUIRE(value == "stream");
  REQUIRE_FALSE(JsonExtractQuotedField("{\"command\":\"unterminated}", "command", &value));
  REQUIRE_FALSE(JsonExtractQuotedField("not json", "command", &value));
}

TEST_CASE("JsonExtract refuses a request that is not one complete object") {
  // A WebSocket command is only run when the whole message parses: a truncated
  // or padded one is refused rather than acted on.
  std::string value;
  int number;
  REQUIRE_FALSE(JsonExtractQuotedField("{\"command\":\"status\"", "command", &value));
  REQUIRE_FALSE(JsonExtractQuotedField("{\"command\":\"status\",", "command", &value));
  REQUIRE_FALSE(JsonExtractQuotedField("{\"command\":\"status\",}", "command", &value));
  REQUIRE_FALSE(JsonExtractQuotedField("{\"command\":\"status\"}x", "command", &value));
  REQUIRE_FALSE(JsonExtractQuotedField("{\"command\":\"status\"}{}", "command", &value));
  REQUIRE_FALSE(JsonExtractQuotedField("{\"command\":\"status\",\"x\":{\"y\":[1,2}}", "command", &value));
  REQUIRE_FALSE(JsonExtractQuotedField("{\"command\":\"status\",\"x\":[1,2}", "command", &value));
  REQUIRE_FALSE(JsonExtractQuotedField("{\"command\":\"status\" \"topic\":\"x\"}", "command", &value));
  REQUIRE_FALSE(JsonExtractIntegerField("{\"interval_ms\":250", "interval_ms", &number));
  REQUIRE_FALSE(JsonExtractIntegerField("{\"interval_ms\":250,\"topic\":", "interval_ms", &number));

  REQUIRE(JsonExtractQuotedField("{\"command\":\"status\",\"x\":{\"y\":[1,{\"z\":2}]}}\n", "command", &value));
  REQUIRE(value == "status");
  REQUIRE(JsonExtractIntegerField(" {\"topic\":\"stream\",\"interval_ms\":250} ", "interval_ms", &number));
  REQUIRE(number == 250);
}

TEST_CASE("JsonExtract refuses a request with a malformed value anywhere in it") {
  // Members the server does not read are still checked, so a message that is
  // not JSON is not acted on.
  std::string value;
  for (const char *bad : {
           "{\"command\":\"status\",\"x\":undefined}",
           "{\"command\":\"status\",\"x\":tru}",
           "{\"command\":\"status\",\"x\":[1,,2]}",
           "{\"command\":\"status\",\"x\":[1,2,]}",
           "{\"command\":\"status\",\"x\":[,]}",
           "{\"command\":\"status\",\"x\":01}",
           "{\"command\":\"status\",\"x\":1.}",
           "{\"command\":\"status\",\"x\":.5}",
           "{\"command\":\"status\",\"x\":1e}",
           "{\"command\":\"status\",\"x\":+1}",
           "{\"command\":\"status\",\"x\":{\"a\"}}",
           "{\"command\":\"status\",\"x\":{1:2}}",
           "{\"command\":\"status\",\"x\":{\"a\":1,}}",
           "{\"command\":\"status\",\"x\":[\"a\" \"b\"]}"}) {
    CAPTURE(bad);
    REQUIRE_FALSE(JsonExtractQuotedField(bad, "command", &value));
  }
  // Nesting is limited, so a hostile message can't run the parser out of stack.
  const std::string deep = "{\"command\":\"status\",\"x\":" + std::string(100, '[') + std::string(100, ']') + "}";
  REQUIRE_FALSE(JsonExtractQuotedField(deep, "command", &value));

  REQUIRE(JsonExtractQuotedField(
      "{\"command\":\"status\",\"n\":-1.5e+3,\"z\":0,\"l\":[true,false,null,{\"k\":\"v\"}],\"e\":[],\"o\":{ }}",
      "command", &value));
  REQUIRE(value == "status");
}

TEST_CASE("JsonExtractQuotedField decodes escapes") {
  std::string value;
  REQUIRE(JsonExtractQuotedField("{\"v\":\"a\\nb\\tc\\\\d\\/e\"}", "v", &value));
  REQUIRE(value == "a\nb\tc\\d/e");
  REQUIRE(JsonExtractQuotedField("{\"v\":\"caf\\u00e9\"}", "v", &value));
  REQUIRE(value == "caf\xc3\xa9");
  REQUIRE(JsonExtractQuotedField("{\"v\":\"\\u20ac\"}", "v", &value));
  REQUIRE(value == "\xe2\x82\xac");
  // A surrogate pair is one code point.
  REQUIRE(JsonExtractQuotedField("{\"v\":\"\\ud83d\\ude00\"}", "v", &value));
  REQUIRE(value == "\xf0\x9f\x98\x80");
  REQUIRE_FALSE(JsonExtractQuotedField("{\"v\":\"\\ud83d\"}", "v", &value));
  REQUIRE_FALSE(JsonExtractQuotedField("{\"v\":\"\\u12\"}", "v", &value));
  REQUIRE_FALSE(JsonExtractQuotedField("{\"v\":\"\\q\"}", "v", &value));
}

TEST_CASE("JsonExtractIntegerField") {
  int value = 0;
  REQUIRE(JsonExtractIntegerField("{\"interval_ms\":1000}", "interval_ms", &value));
  REQUIRE(value == 1000);
  REQUIRE(JsonExtractIntegerField("{\"interval_ms\":-25}", "interval_ms", &value));
  REQUIRE(value == -25);
  REQUIRE_FALSE(JsonExtractIntegerField("{\"interval_ms\":\"fast\"}", "interval_ms", &value));
}

TEST_CASE("JsonExtractIntegerField reads only the field's own value") {
  int value = 7;
  // The digits belong to another field.
  REQUIRE_FALSE(JsonExtractIntegerField("{\"interval_ms\":\"fast\",\"request_id\":\"2000\"}", "interval_ms", &value));
  REQUIRE_FALSE(JsonExtractIntegerField("{\"interval_ms\":true,\"n\":5}", "interval_ms", &value));
  REQUIRE_FALSE(JsonExtractIntegerField("{\"interval_ms\":12abc}", "interval_ms", &value));
  REQUIRE_FALSE(JsonExtractIntegerField("{\"interval_ms\":1-2}", "interval_ms", &value));
  REQUIRE_FALSE(JsonExtractIntegerField("{\"interval_ms\":1.5}", "interval_ms", &value));
  REQUIRE_FALSE(JsonExtractIntegerField("{\"interval_ms\":99999999999}", "interval_ms", &value));
  REQUIRE(value == 7);
  REQUIRE(JsonExtractIntegerField("{\"request_id\":\"\\\"interval_ms\\\":5\",\"interval_ms\": 250 }",
                                  "interval_ms", &value));
  REQUIRE(value == 250);
}

TEST_CASE("ExtractHeaderValue and HeaderContainsToken") {
  const std::string request =
      "GET / HTTP/1.1\r\n"
      "Upgrade: websocket\r\n"
      "Connection: keep-alive, Upgrade\r\n"
      "Sec-WebSocket-Key: abc\r\n\r\n";

  std::string value;
  REQUIRE(ExtractHeaderValue(request, "upgrade", &value));
  REQUIRE(value == "websocket");
  REQUIRE(ExtractHeaderValue(request, "connection", &value));
  REQUIRE(HeaderContainsToken(value, "upgrade"));
  REQUIRE_FALSE(HeaderContainsToken(value, "close"));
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

TEST_CASE("authentication with a raw @ in the password") {
  // ffmpeg splits the authority at its last '@', so such a password works;
  // all of it must be removed, not just the part before the first '@'.
  SECTION("remove_authentication") {
    REQUIRE(remove_authentication("rtsp://admin:p@ss@192.168.1.1:554/s") == "rtsp://192.168.1.1:554/s");
    REQUIRE(remove_authentication("admin:p@ss@192.168.1.1") == "192.168.1.1");
  }
  SECTION("mask_authentication") {
    std::string masked = mask_authentication("rtsp://admin:p@ss@192.168.1.1:554/s");
    REQUIRE(masked.find("ss") == std::string::npos);
    REQUIRE(masked.find("@192.168.1.1:554/s") != std::string::npos);
  }
  SECTION("url_for_log") {
    REQUIRE(url_for_log("rtsp://admin:p@ss@192.168.1.1/s?x=1") == "rtsp://192.168.1.1/s?...");
  }
  SECTION("an @ in the path or query is not userinfo") {
    REQUIRE(remove_authentication("http://192.168.1.1/a@b") == "http://192.168.1.1/a@b");
    REQUIRE(remove_authentication("http://192.168.1.1/x?mail=a@b") == "http://192.168.1.1/x?mail=a@b");
    REQUIRE(mask_authentication("http://192.168.1.1/x?mail=a@b") == "http://192.168.1.1/x?mail=a@b");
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

TEST_CASE("FileIdentity changes when a file is replaced at the same path") {
  char dir_template[] = "/tmp/zm_file_identity_XXXXXX";
  REQUIRE(mkdtemp(dir_template) != nullptr);
  const std::string dir = dir_template;
  const std::string path = dir + "/cert.pem";
  const std::string renewed = dir + "/cert.pem.new";

  REQUIRE(FileIdentity(path).empty());
  { std::ofstream(path) << "old certificate"; }
  const std::string original = FileIdentity(path);
  REQUIRE_FALSE(original.empty());
  REQUIRE(FileIdentity(path) == original);

  // Renewal tools write the new file and rename it over the old one.
  { std::ofstream(renewed) << "new certificate"; }
  REQUIRE(rename(renewed.c_str(), path.c_str()) == 0);
  REQUIRE(FileIdentity(path) != original);

  unlink(path.c_str());
  rmdir(dir.c_str());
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
