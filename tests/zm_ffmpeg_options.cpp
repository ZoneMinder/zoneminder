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

static std::map<std::string, std::string> parse(const std::string &text) {
  AVDictionary *opts = nullptr;
  zm_parse_encoder_options(&opts, text);
  std::map<std::string, std::string> out;
  const AVDictionaryEntry *e = nullptr;
  while ((e = av_dict_get(opts, "", e, AV_DICT_IGNORE_SUFFIX))) out[e->key] = e->value;
  av_dict_free(&opts);
  return out;
}

TEST_CASE("Encoder options: ordinary options are kept", "[ffmpeg]") {
  auto o = parse("preset=fast\ncrf=23,g=30");
  REQUIRE(o.size() == 3);
  REQUIRE(o["preset"] == "fast");
  REQUIRE(o["crf"] == "23");
  REQUIRE(o["g"] == "30");
}

TEST_CASE("Encoder options: bad text is an error and adds to what is there", "[ffmpeg]") {
  AVDictionary *opts = nullptr;
  av_dict_set(&opts, "movflags", "faststart", 0);
  REQUIRE(zm_parse_encoder_options(&opts, "crf=23") >= 0);
  REQUIRE(av_dict_count(opts) == 2);
  REQUIRE(zm_parse_encoder_options(&opts, "nonsense") < 0);
  av_dict_free(&opts);
}

TEST_CASE("Encoder options: options that write a file are dropped", "[ffmpeg]") {
  REQUIRE(parse("passlogfile=/tmp/x\nstats=/tmp/s\nflags=+pass1\npreset=fast").size() == 1);
  REQUIRE(parse("flags=+global_header")["flags"] == "+global_header");
}

TEST_CASE("Encoder options: a list with nothing left in it is dropped", "[ffmpeg]") {
  REQUIRE(parse("x265-params=csv=/tmp/c").empty());
}

TEST_CASE("Encoder options: a scaling-list preset is not a file", "[ffmpeg]") {
  REQUIRE(parse("x265-params=scaling-list=default:crf=20")["x265-params"] == "scaling-list=default:crf=20");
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
