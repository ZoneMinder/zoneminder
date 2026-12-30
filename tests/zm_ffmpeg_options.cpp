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

#include "zm_ffmpeg.h"

#include <map>

static std::map<std::string, std::string> parse(const std::string &text, int *ret = nullptr) {
  AVDictionary *opts = nullptr;
  int r = zm_parse_options(&opts, text, "#,\n");
  if (ret) *ret = r;
  std::map<std::string, std::string> out;
  const AVDictionaryEntry *e = nullptr;
  while ((e = av_dict_get(opts, "", e, AV_DICT_IGNORE_SUFFIX))) out[e->key] = e->value;
  av_dict_free(&opts);
  return out;
}

TEST_CASE("zm_parse_options reads key=value entries", "[ffmpeg]") {
  int ret = -1;
  auto o = parse("preset=fast\ncrf=23,g=30\r\n  profile = high  ", &ret);
  REQUIRE(ret == 0);
  REQUIRE(o.size() == 4);
  REQUIRE(o["preset"] == "fast");
  REQUIRE(o["crf"] == "23");
  REQUIRE(o["g"] == "30");
  REQUIRE(o["profile"] == "high");
}

TEST_CASE("zm_parse_options keeps '=' and quoted separators in values", "[ffmpeg]") {
  auto o = parse("x264-params=keyint=30:min-keyint=30\nvf='a,b'");
  REQUIRE(o["x264-params"] == "keyint=30:min-keyint=30");
  REQUIRE(o["vf"] == "a,b");
}

TEST_CASE("zm_parse_options skips an entry without '=' instead of merging it into the next", "[ffmpeg]") {
  auto o = parse("preset=fast\n# note\ncrf=45\nfoo\ng=5");
  REQUIRE(o.size() == 3);
  REQUIRE(o["preset"] == "fast");
  REQUIRE(o["crf"] == "45");
  REQUIRE(o["g"] == "5");
}

TEST_CASE("zm_parse_options skips an empty value instead of taking the next line as the value", "[ffmpeg]") {
  auto o = parse("crf=\ng=5\nbf=\r\nrefs=2\nlevel=");
  REQUIRE(o.size() == 2);
  REQUIRE(o["g"] == "5");
  REQUIRE(o["refs"] == "2");
}

TEST_CASE("zm_parse_options skips an entry without a name", "[ffmpeg]") {
  auto o = parse("=5\ng=30");
  REQUIRE(o.size() == 1);
  REQUIRE(o["g"] == "30");
}

TEST_CASE("zm_parse_options ignores a trailing comma and a movflags list", "[ffmpeg]") {
  auto o = parse("movflags=frag_keyframe,empty_moov,");
  REQUIRE(o.size() == 1);
  REQUIRE(o["movflags"] == "frag_keyframe");
}

TEST_CASE("zm_parse_options treats '#' as a comment to the end of the line", "[ffmpeg]") {
  int ret = -1;
  auto o = parse("# Lines beginning with # are a comment\n"
                 "# For changing quality, use the crf option\n"
                 "  # 1 is best, 51 is worst quality\n"
                 "#g=5\n"
                 "# set crf=23 here\n"
                 "crf=30 # balanced\n"
                 "preset=fast", &ret);
  REQUIRE(ret == 0);
  REQUIRE(o.size() == 2);
  REQUIRE(o.count("g") == 0);
  REQUIRE(o.count("set crf") == 0);
  REQUIRE(o["crf"] == "30");
  REQUIRE(o["preset"] == "fast");
}

TEST_CASE("zm_parse_options on empty text gives nothing", "[ffmpeg]") {
  REQUIRE(parse("").empty());
  REQUIRE(parse("\n\n,#").empty());
}

TEST_CASE("zm_parse_options drops passlogfile", "[ffmpeg]") {
  auto o = parse("passlogfile=/tmp/x\npreset=fast");
  REQUIRE(o.count("passlogfile") == 0);
  REQUIRE(o["preset"] == "fast");
}

TEST_CASE("zm_parse_options drops stats", "[ffmpeg]") {
  auto o = parse("stats=/tmp/s\ncrf=23");
  REQUIRE(o.count("stats") == 0);
  REQUIRE(o["crf"] == "23");
}

TEST_CASE("zm_parse_options drops pass flags but keeps other flags", "[ffmpeg]") {
  auto o = parse("flags=+pass1\ng=30");
  REQUIRE(o.count("flags") == 0);
  REQUIRE(o["g"] == "30");

  auto o2 = parse("flags=+pass2");
  REQUIRE(o2.count("flags") == 0);

  auto o3 = parse("flags=+global_header");
  REQUIRE(o3["flags"] == "+global_header");
}

TEST_CASE("zm_parse_options drops x264-params file-writing entries", "[ffmpeg]") {
  auto o = parse("x264-params=stats=/tmp/s:pass=1:keyint=30");
  REQUIRE(o["x264-params"] == "keyint=30");
}

TEST_CASE("zm_parse_options drops x265-params csv entries", "[ffmpeg]") {
  auto o = parse("x265-params=csv=/tmp/c:csv-log-level=1:crf=20");
  REQUIRE(o["x265-params"] == "crf=20");
}

TEST_CASE("zm_parse_options drops x265-params when only csv is left", "[ffmpeg]") {
  auto o = parse("x265-params=csv=/tmp/c");
  REQUIRE(o.count("x265-params") == 0);
}

TEST_CASE("zm_parse_options keeps x264-params without file-writing entries", "[ffmpeg]") {
  auto o = parse("x264-params=keyint=30:min-keyint=30");
  REQUIRE(o["x264-params"] == "keyint=30:min-keyint=30");
}

TEST_CASE("zm_parse_options drops x265-params file-writing entries", "[ffmpeg]") {
  auto o = parse("x265-params=analysis-save=/tmp/a:analysis-load=/tmp/b:scaling-list=/tmp/l:recon=/tmp/r:no-open-gop=1");
  REQUIRE(o["x265-params"] == "no-open-gop=1");
}

TEST_CASE("zm_parse_options drops file-writing entries spelled with _ or a leading --", "[ffmpeg]") {
  auto o = parse("x264-params=dump_yuv=/tmp/d:keyint=30");
  REQUIRE(o["x264-params"] == "keyint=30");
  auto o2 = parse("x265-params=analysis_save=/tmp/a:--csv=/tmp/c:crf=20");
  REQUIRE(o2["x265-params"] == "crf=20");
}

TEST_CASE("zm_parse_options keeps a built-in scaling-list preset and drops a scaling-list file", "[ffmpeg]") {
  auto o = parse("x265-params=scaling-list=default:crf=20");
  REQUIRE(o["x265-params"] == "scaling-list=default:crf=20");
  o = parse("x264-params=scaling-list=flat:keyint=30");
  REQUIRE(o["x264-params"] == "scaling-list=flat:keyint=30");
  o = parse("x264-params=scaling-list=/etc/passwd:keyint=30");
  REQUIRE(o["x264-params"] == "keyint=30");
}

// The value of an encoder's own option list, read the way libavcodec will read it.
static std::map<std::string, std::string> parse_list(const std::string &text, const char *key) {
  std::map<std::string, std::string> out;
  auto o = parse(text);
  if (!o.count(key)) return out;
  AVDictionary *list = nullptr;
  REQUIRE(av_dict_parse_string(&list, o[key].c_str(), "=", ":", 0) >= 0);
  const AVDictionaryEntry *e = nullptr;
  while ((e = av_dict_get(list, "", e, AV_DICT_IGNORE_SUFFIX))) out[e->key] = e->value;
  av_dict_free(&list);
  return out;
}

typedef std::map<std::string, std::string> Options;

TEST_CASE("Encoder options: a file option in x264-params is dropped however it is written", "[ffmpeg]") {
  // libavcodec takes spaces, quotes and backslashes out of the list, so the name it sees is
  // not the text that is here. refs GHSA-c97m-v47p-8prc
  for (const char *item : {"stats=/tmp/s", " stats=/tmp/s", "stats =/tmp/s", "\tstats=/tmp/s", "_stats=/tmp/s",
        "\\\\stats=/tmp/s", "st\\\\ats=/tmp/s", "\\'stats\\'=/tmp/s", "st\\'\\'ats=/tmp/s", "--stats=/tmp/s",
        "nostats=/tmp/s", "no-stats=/tmp/s", "dump-yuv=/tmp/s", "dump_yuv=/tmp/s", "qpfile=/tmp/s", "cqmfile=/tmp/s",
        "opencl-clbin=/tmp/s", "opencl=1", "cqm=/tmp/s", "cqm=", "no-cqm=1", "cqm", "tcfile-out=/tmp/s", "output=/tmp/s", "log-file=/tmp/s", "pass=1"}) {
    INFO(item);
    REQUIRE(parse_list(std::string("x264-params=keyint=30:") + item + ":bframes=2", "x264-params")
            == Options({{"keyint", "30"}, {"bframes", "2"}}));
    REQUIRE(parse_list(std::string("x264opts=keyint=30:") + item, "x264opts") == Options({{"keyint", "30"}}));
  }
}

TEST_CASE("Encoder options: a quote does not hide the rest of the list", "[ffmpeg]") {
  auto o = parse_list("x264-params=keyint=\\'30:stats=/tmp/s\\':bframes=2", "x264-params");
  REQUIRE(o == Options({{"bframes", "2"}}));
}

TEST_CASE("Encoder options: x265 options that name a file are dropped", "[ffmpeg]") {
  for (const char *item : {"csv=/tmp/c", " csv=/tmp/c", "c\\\\sv=/tmp/c", "analysis-save=/tmp/c", "analysis-load=/tmp/c",
        "analysis-reuse-file=/tmp/c", "recon=/tmp/c", "recon-y4m-exec=id", "lambda-file=/tmp/c", "zonefile=/tmp/c",
        "dolby-vision-rpu=/tmp/c", "dhdr10-info=/tmp/c", "nalu-file=/tmp/c", "film-grain=/tmp/c", "aom-film-grain=/tmp/c",
        "scenecut-qp-config=/tmp/c", "abr-ladder=/tmp/c", "scaling-list=/tmp/c", " scaling-list = /tmp/c"}) {
    INFO(item);
    REQUIRE(parse_list(std::string("x265-params=crf=20:") + item + ":no-sao=1", "x265-params")
            == Options({{"crf", "20"}, {"no-sao", "1"}}));
  }
}

TEST_CASE("Encoder options: AV1 options that name a file are dropped", "[ffmpeg]") {
  for (const char *item : {"stat-file=/tmp/a", "stats=/tmp/a", "recon=/tmp/a", "fgs-table=/tmp/a", "roi-map-file=/tmp/a",
        "qpfile=/tmp/a", "errlog=/tmp/a", "config=/tmp/a"}) {
    INFO(item);
    REQUIRE(parse_list(std::string("svtav1-params=tune=0:") + item, "svtav1-params") == Options({{"tune", "0"}}));
  }
  for (const char *item : {"partition-info-path=/tmp/a", "film-grain-table=/tmp/a", "rate-distribution-info=/tmp/a",
        "vmaf-model-path=/tmp/a", "fpf=/tmp/a", "two-pass-output=/tmp/a"}) {
    INFO(item);
    REQUIRE(parse_list(std::string("aom-params=row-mt=1:") + item, "aom-params") == Options({{"row-mt", "1"}}));
  }
}

TEST_CASE("Encoder options: the option list of an encoder we do not know is dropped", "[ffmpeg]") {
  auto o = parse("rav1e-params=speed=5\nkvazaar-params=x=1\ncrf=30");
  REQUIRE(o == Options({{"crf", "30"}}));
}

TEST_CASE("Encoder options: other names the encoders give their tuning options are kept", "[ffmpeg]") {
  for (const char *item : {"interlaced=1", "deterministic=1", "nf=1", "no-deterministic=1", "cqm=flat", "cqm=jvt"}) {
    INFO(item);
    REQUIRE(parse(std::string("x264-params=") + item)["x264-params"] == item);
  }
  for (const char *item : {"numa-pools=2", "annexb=1", "eob=1", "eos=1", "single-sei=1", "hrd-concat=1",
        "no-slow-firstpass=1", "pb-factor=1.3", "ip-factor=1.4", "qblur=0.5", "cplxblur=20", "crop-rect=0,0,0,0", "cip=1",
        "lft=1", "hdr=1"}) {
    INFO(item);
    const std::string quoted = std::string("x265-params='") + item + "'";
    REQUIRE(parse(quoted)["x265-params"] == item);
  }
}

TEST_CASE("Encoder options: tuning options are kept", "[ffmpeg]") {
  REQUIRE(parse("x264-params=keyint=30:min_keyint=30:8x8dct=1:no-cabac=1:nomixed-refs=1:rc-lookahead=10:aq-mode=3:nal-hrd=cbr:cqm=jvt")["x264-params"]
          == "keyint=30:min_keyint=30:8x8dct=1:no-cabac=1:nomixed-refs=1:rc-lookahead=10:aq-mode=3:nal-hrd=cbr:cqm=jvt");
  REQUIRE(parse("x265-params=log-level=error:no-open-gop=1:pools=2:hdr10-opt=1:aq-mode=2:rd=3:frame-threads=1")["x265-params"]
          == "log-level=error:no-open-gop=1:pools=2:hdr10-opt=1:aq-mode=2:rd=3:frame-threads=1");
  REQUIRE(parse("svtav1-params=tune=0:film-grain=8:lp=2:scd=1:fast-decode=1")["svtav1-params"]
          == "tune=0:film-grain=8:lp=2:scd=1:fast-decode=1");
  REQUIRE(parse("aom-params=enable-cdef=1:tune=ssim:aq-mode=1:film-grain-test=1")["aom-params"]
          == "enable-cdef=1:tune=ssim:aq-mode=1:film-grain-test=1");
  REQUIRE(parse("x264opts=no-cabac:keyint=30")["x264opts"] == "no-cabac:keyint=30");
  // spaces that libavcodec would have ignored
  REQUIRE(parse("x264-params=keyint = 30 : bframes=2")["x264-params"] == "keyint=30:bframes=2");
}
