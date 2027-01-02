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

#include "zm_crypt.h"
#include "zm_user.h"

TEST_CASE("JWT validation") {
  std::string key = "testsecret-at-least-32-bytes-long";

  SECTION("Valid token") {
    std::string token =
        "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJab25lTWluZGVyIiwidXNlciI6ImpvaG5kb2UiLCJ0eXBlIjoiYWNjZXNzIiwiaWF0IjoxMjM0fQ.hSW6iU0Y-IUNlYpJ0sRwjo0jKXWPZHoM3FVvNNLAE7U";
    std::pair<std::string, unsigned int> result = verifyToken(token, key);

    REQUIRE(result.first == "johndoe");
    REQUIRE(result.second == 1234);
  }

  SECTION("Invalid signature") {
    std::string token =
        "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJab25lTWluZGVyIiwidXNlciI6ImpvaG5kb2UiLCJ0eXBlIjoiYWNjZXNzIiwiaWF0IjoxMjM0fQ.LU8uZkxFND3E44mRz3m4Cm67aABFd8GRYk58tM5Yvww";
    std::pair<std::string, unsigned int> result = verifyToken(token, key);

    REQUIRE(result.first == "");
    REQUIRE(result.second == 0);
  }

  SECTION("Missing user claim") {
    std::string token =
        "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJab25lTWluZGVyIiwidHlwZSI6ImFjY2VzcyIsImlhdCI6MTIzNH0.f4gXwEyo-R--h0lDsZAUai8_Rgq3cw_7ajU5o7vhuEk";
    std::pair<std::string, unsigned int> result = verifyToken(token, key);

    REQUIRE(result.first == "");
    REQUIRE(result.second == 0);
  }

  SECTION("Missing type claim") {
    std::string token =
        "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJab25lTWluZGVyIiwidXNlciI6ImpvaG5kb2UiLCJpYXQiOjEyMzR9.0VZ2Pj8eL2q688kgZB8UsoEeq0Y-Uo544NPgOgFPYwE";
    std::pair<std::string, unsigned int> result = verifyToken(token, key);

    REQUIRE(result.first == "");
    REQUIRE(result.second == 0);
  }

  SECTION("Wrong type claim") {
    std::string token =
        "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJab25lTWluZGVyIiwidXNlciI6ImpvaG5kb2UiLCJ0eXBlIjoid3JvbmciLCJpYXQiOjEyMzR9.q04wqlXmKZ4obB4NqrEuFIM17C0EiM96UJEdN64GCc4";
    std::pair<std::string, unsigned int> result = verifyToken(token, key);

    REQUIRE(result.first == "");
    REQUIRE(result.second == 0);
  }

  // The key is HS256's; a token signed with it under another algorithm, or not signed
  // at all, must not pass. libjwt 1.x took the algorithm from the token's header.
  SECTION("Token signed with the key but as HS512") {
    std::string token =
        "eyJhbGciOiJIUzUxMiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJab25lTWluZGVyIiwidXNlciI6ImpvaG5kb2UiLCJ0eXBlIjoiYWNjZXNzIiwiaWF0IjoxMjM0fQ._BrNCpC62Z3xJnfv9fBTMwHeWVlr0bD7aMd6W2AqnpHTyMK-XgyqzLFNgfJR192cdw4j50o1vuxeRQK9fjDCow";
    std::pair<std::string, unsigned int> result = verifyToken(token, key);

    REQUIRE(result.first == "");
    REQUIRE(result.second == 0);
  }

  SECTION("Unsigned token (alg none)") {
    std::string token =
        "eyJhbGciOiJub25lIiwidHlwIjoiSldUIn0.eyJpc3MiOiJab25lTWluZGVyIiwidXNlciI6ImpvaG5kb2UiLCJ0eXBlIjoiYWNjZXNzIiwiaWF0IjoxMjM0fQ.";
    std::pair<std::string, unsigned int> result = verifyToken(token, key);

    REQUIRE(result.first == "");
    REQUIRE(result.second == 0);
  }

  // The token the web side puts on zmu's command line is for zmu alone.
  SECTION("zmu token") {
    std::string token =
        "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJab25lTWluZGVyIiwidXNlciI6ImpvaG5kb2UiLCJ0eXBlIjoiem11IiwiaWF0IjoxMjM0fQ._yX6ToUUsb_eEFC1rDvJR8eHmhISiakuuiGqsOqd_lw";
    std::pair<std::string, unsigned int> result = verifyToken(token, key);
    REQUIRE(result.first == "");
    REQUIRE(result.second == 0);

    result = verifyToken(token, key, true);
    REQUIRE(result.first == "johndoe");
    REQUIRE(result.second == 1234);
  }

  // libjwt 1.x checks only the signature, so expired tokens were let in.
  SECTION("Expired token") {
    std::string access =
        "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJab25lTWluZGVyIiwidXNlciI6ImpvaG5kb2UiLCJ0eXBlIjoiYWNjZXNzIiwiaWF0IjoxMjM0LCJleHAiOjEyMzV9.9ffUUwVUI01yp9mjTABOjvTjWF4IM6UjD-w2klhx0FA";
    std::pair<std::string, unsigned int> result = verifyToken(access, key);
    REQUIRE(result.first == "");
    REQUIRE(result.second == 0);

    std::string zmu =
        "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJab25lTWluZGVyIiwidXNlciI6ImpvaG5kb2UiLCJ0eXBlIjoiem11IiwiaWF0IjoxMjM0LCJleHAiOjEyMzV9.BRsMKJZLbclnMm1KwWPU59h70U_xd4adHmFolVbA1w8";
    result = verifyToken(zmu, key, true);
    REQUIRE(result.first == "");
    REQUIRE(result.second == 0);
  }

  // Before 2038, as libjwt 1.x gives the time as a long, which is 32 bits on some systems.
  SECTION("Token that expires in 2033") {
    std::string token =
        "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJab25lTWluZGVyIiwidXNlciI6ImpvaG5kb2UiLCJ0eXBlIjoiYWNjZXNzIiwiaWF0IjoxMjM0LCJleHAiOjIwMDAwMDAwMDB9.L5tTuGdN10LwtKREuFvqgwf6dw55cu8qaFRXAyJQFiw";
    std::pair<std::string, unsigned int> result = verifyToken(token, key);
    REQUIRE(result.first == "johndoe");
    REQUIRE(result.second == 1234);
  }

  SECTION("Missing iat claim") {
    std::string token =
        "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJab25lTWluZGVyIiwidXNlciI6ImpvaG5kb2UiLCJ0eXBlIjoid3JvbmcifQ.EmENxsHBJTZM6sb1N50-ekTJfwpoI-sgMvxNTLM4RFs";
    std::pair<std::string, unsigned int> result = verifyToken(token, key);

    REQUIRE(result.first == "");
    REQUIRE(result.second == 0);
  }
}

TEST_CASE("zm::crypto::MD5") {
  using namespace zm::crypto;
  MD5 md5;

  REQUIRE(md5.GetDigest() == MD5::Digest());

  SECTION("hash from const char*") {
    md5.UpdateData("abcdefghijklmnopqrstuvwxyz");
    md5.Finalize();

    REQUIRE(md5.GetDigest() == MD5::Digest{0xc3, 0xfc, 0xd3, 0xd7, 0x61, 0x92, 0xe4, 0x00, 0x7d, 0xfb, 0x49, 0x6c, 0xca,
                                           0x67, 0xe1, 0x3b});
  }

  SECTION("hash from std::string") {
    md5.UpdateData(std::string("abcdefghijklmnopqrstuvwxyz"));
    md5.Finalize();

    REQUIRE(md5.GetDigest() == MD5::Digest{0xc3, 0xfc, 0xd3, 0xd7, 0x61, 0x92, 0xe4, 0x00, 0x7d, 0xfb, 0x49, 0x6c, 0xca,
                                           0x67, 0xe1, 0x3b});
  }
}

TEST_CASE("zm::crypto::MD5::GetDigestOf") {
  using namespace zm::crypto;
  std::array<uint8, 3> data = {'a', 'b', 'c'};

  SECTION("data and len") {
    MD5::Digest digest = MD5::GetDigestOf(reinterpret_cast<const uint8 *>(data.data()), data.size());

    REQUIRE(digest == MD5::Digest{0x90, 0x01, 0x50, 0x98, 0x3c, 0xd2, 0x4f, 0xb0, 0xd6, 0x96, 0x3f, 0x7d, 0x28, 0xe1,
                                  0x7f, 0x72});
  }

  SECTION("container") {
    MD5::Digest digest = MD5::GetDigestOf(data);

    REQUIRE(digest == MD5::Digest{0x90, 0x01, 0x50, 0x98, 0x3c, 0xd2, 0x4f, 0xb0, 0xd6, 0x96, 0x3f, 0x7d, 0x28, 0xe1,
                                  0x7f, 0x72});
  }

  SECTION("multiple containers") {
    MD5::Digest digest = MD5::GetDigestOf(data, data);

    REQUIRE(digest == MD5::Digest{0x44, 0x0a, 0xc8, 0x58, 0x92, 0xca, 0x43, 0xad, 0x26, 0xd4, 0x4c, 0x7a, 0xd9, 0xd4,
                                  0x7d, 0x3e});
  }
}

TEST_CASE("zm::crypto::SHA1::GetDigestOf") {
  using namespace zm::crypto;
  std::array<uint8, 3> data = {'a', 'b', 'c'};

  SHA1::Digest digest = SHA1::GetDigestOf(data);

  REQUIRE(digest == SHA1::Digest{0xa9, 0x99, 0x3e, 0x36, 0x47, 0x06, 0x81, 0x6a, 0xba, 0x3e, 0x25, 0x71, 0x78, 0x50,
                                 0xc2, 0x6c, 0x9c, 0xd0, 0xd8, 0x9d});
}

TEST_CASE("zm::crypto::SHA256::GetDigestOf") {
  using namespace zm::crypto;
  std::array<uint8, 3> data = {'a', 'b', 'c'};

  SHA256::Digest digest = SHA256::GetDigestOf(data);

  REQUIRE(digest == SHA256::Digest{0xba, 0x78, 0x16, 0xbf, 0x8f, 0x01, 0xcf, 0xea, 0x41, 0x41, 0x40, 0xde, 0x5d, 0xae,
                                   0x22, 0x23, 0xb0, 0x03, 0x61, 0xa3, 0x96, 0x17, 0x7a, 0x9c, 0xb4, 0x10, 0xff, 0x61,
                                   0xf2, 0x00, 0x15, 0xad});
}

TEST_CASE("zm::crypto::LogFingerprint") {
  using namespace zm::crypto;

  // First 8 hex digits of SHA-256("abc"); the web side's logFingerprint('abc')
  // must give the same tag so web and daemon log lines can be matched up.
  REQUIRE(LogFingerprint("abc") == "fp:ba7816bf");
  REQUIRE(LogFingerprint("") == "fp:none");

  std::string auth = "0123456789abcdef0123456789abcdef";
  std::string fp = LogFingerprint(auth);
  REQUIRE(fp.size() == 11);
  REQUIRE(fp.find(auth) == std::string::npos);
  REQUIRE(LogFingerprint(auth) == fp);
  REQUIRE(LogFingerprint(auth + "0") != fp);
}

TEST_CASE("checkPass accepts every password the web accepts") {
  // The web sets no upper limit; this is PHP 8.3 password_hash() of 100 'a's.
  std::string password(100, 'a');
  const char *web_hash = "$2y$10$.XGIdURsvqkfCio5YZaW6ecTBaOtT1jFS1eq.HucuBwb./CQ6EfP6";

  REQUIRE(checkPass(std::string(65, 'a')));
  REQUIRE(checkPass(password));
  REQUIRE(verifyPassword("user", password.c_str(), web_hash));
  REQUIRE_FALSE(verifyPassword("user", std::string(100, 'b').c_str(), web_hash));

  REQUIRE_FALSE(checkPass(""));
}

TEST_CASE("dummyBcryptHash is a bcrypt hash at the stored hash's cost that no password matches") {
  const std::string stored = "$2y$04$abcdefghijklmnopqrstuuJ4KrXlNIg0sTZTMgZx2BbFmT8ZzkQYe";
  const std::string dummy = dummyBcryptHash(stored);

  REQUIRE(dummy.size() == 60);
  REQUIRE(dummy.substr(0, 7) == "$2y$04$");
  REQUIRE(dummy != stored);
  // The same text as dummyPasswordHash() in web/includes/auth.php.
  REQUIRE(dummy.substr(7) == ".TdkDgbHzYUj8DnjPs.8n.WdtW/UYm0Mfdz3TQ8/21YEZjNolRmPG");
  REQUIRE_FALSE(verifyPassword("user", "", dummy.c_str()));
  REQUIRE_FALSE(verifyPassword("user", "admin", dummy.c_str()));
}
