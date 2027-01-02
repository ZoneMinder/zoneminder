#include "zm_crypt.h"

#include "zm_logger.h"
#include "zm_utils.h"
#include "BCrypt.hpp"
#include <algorithm>
#include <cstring>
#include <ctime>
#include <random>

#if HAVE_LIBJWT
#include <jwt.h>
#else
#include <jwt-cpp/jwt.h>
#endif

// Only zmu takes type zmu, the token the web side puts on its command line, where every
// local user can read it. refs GHSA-3qq8-fq8j-rx7j
static bool isAllowedTokenType(const std::string &type, bool allow_zmu) {
  return type == "access" || (allow_zmu && type == "zmu");
}

// returns username if valid, "" if not
#if HAVE_LIBJWT && JWT_VERSION_MAJOR >= 3
namespace {
struct TokenClaims {
  bool has_type = false;
  bool has_user = false;
  bool has_iat = false;
  std::string type;
  std::string user;
  decltype(jwt_value_t::int_val) iat = 0;
};

bool getClaim(jwt_t *jwt, const char *name, jwt_value_type_t type, jwt_value_t &value) {
  value = {};
  value.type = type;
  value.name = name;
  return jwt_claim_get(jwt, &value) == JWT_VALUE_ERR_NONE;
}

// Runs before the signature is checked, so it only copies the claims out.
int copyClaims(jwt_t *jwt, jwt_config_t *config) {
  TokenClaims *claims = static_cast<TokenClaims *>(config->ctx);
  jwt_value_t value;
  if ((claims->has_type = getClaim(jwt, "type", JWT_VALUE_STR, value)))
    claims->type = value.str_val;
  if ((claims->has_user = getClaim(jwt, "user", JWT_VALUE_STR, value)))
    claims->user = value.str_val;
  if ((claims->has_iat = getClaim(jwt, "iat", JWT_VALUE_INT, value)))
    claims->iat = value.int_val;
  return 0;
}
}  // namespace

std::pair <std::string, unsigned int> verifyToken(const std::string &jwt_token_str, const std::string &key, bool allow_zmu) {
  std::string k = Base64Encode(key);
  std::replace(k.begin(), k.end(), '+', '-');
  std::replace(k.begin(), k.end(), '/', '_');
  k.erase(std::find(k.begin(), k.end(), '='), k.end());

  jwk_set_t *jwks = jwks_create(("{\"kty\":\"oct\",\"k\":\"" + k + "\"}").c_str());
  if (!jwks || jwks_error(jwks)) {
    jwks_free(jwks);
    Error("Unable to load the JWT key");
    return std::make_pair("", 0);
  }

  TokenClaims claims;
  jwt_checker_t *checker = jwt_checker_new();
  int err = !checker
            || jwt_checker_setkey(checker, JWT_ALG_HS256, jwks_item_get(jwks, 0))
            || jwt_checker_setcb(checker, copyClaims, &claims)
            || jwt_checker_verify(checker, jwt_token_str.c_str());
  if (err) Error("Could not decode JWT: %s", checker ? jwt_checker_error_msg(checker) : "out of memory");
  jwt_checker_free(checker);
  jwks_free(jwks);
  if (err) return std::make_pair("", 0);

  if (!claims.has_type) {
    Error("Missing token type. This should not happen");
    return std::make_pair("", 0);
  } else if (!isAllowedTokenType(claims.type, allow_zmu)) {
    Error("Only access tokens are allowed. Please do not use refresh tokens");
    return std::make_pair("", 0);
  }
  if (!claims.has_user) {
    Error("User not found in claim");
    return std::make_pair("", 0);
  }
  Debug(1, "Got %s as user claim from token", claims.user.c_str());
  if (!claims.has_iat) {
    Error("IAT not found in claim. This should not happen");
    return std::make_pair("", 0);
  }
  Debug(1, "Got IAT token=%u", (unsigned int)claims.iat);
  return std::make_pair(claims.user, (unsigned int)claims.iat);
}
#elif HAVE_LIBJWT
std::pair <std::string, unsigned int> verifyToken(const std::string &jwt_token_str, const std::string &key, bool allow_zmu) {
  std::string username = "";
  unsigned int token_issued_at = 0;
  int err = 0;
  jwt_t *jwt = nullptr;

  // jwt_decode() allocates the jwt_t itself and overwrites the pointer, so one made
  // beforehand with jwt_new() leaked on every call. It also takes the algorithm from
  // the token's header, so the key verifies whichever HMAC the token names; only
  // HS256 is issued, so anything else is refused here. refs GHSA-hrf4-3mqh-65cw
  err = jwt_decode(&jwt, jwt_token_str.c_str(),
                   reinterpret_cast<const unsigned char *>(key.c_str()), key.length());
  if (err) {
    jwt_free(jwt);
    Error("Could not decode JWT");
    return std::make_pair("", 0);
  }
  if (jwt_get_alg(jwt) != JWT_ALG_HS256) {
    jwt_free(jwt);
    Error("JWT is not signed with HS256");
    return std::make_pair("", 0);
  }

  const char *c_type = jwt_get_grant(jwt, (const char*)"type");
  if (!c_type) {
    jwt_free(jwt);
    Error("Missing token type. This should not happen");
    return std::make_pair("", 0);
  } else if (!isAllowedTokenType(std::string(c_type), allow_zmu)) {
    jwt_free(jwt);
    Error("Only access tokens are allowed. Please do not use refresh tokens");
    return std::make_pair("", 0);
  }

  // jwt_decode() checks the signature only, so an expired token has to be refused here.
  // jwt-cpp and libjwt 3 do it themselves. jwt_get_grant_int() sets errno.
  const time_t expires_at = jwt_get_grant_int(jwt, "exp");
  if (errno != ENOENT && expires_at <= time(nullptr)) {
    jwt_free(jwt);
    Error("Token has expired");
    return std::make_pair("", 0);
  }

  const char *c_username = jwt_get_grant(jwt, (const char*)"user");
  if (!c_username) {
    jwt_free(jwt);
    Error("User not found in claim");
    return std::make_pair("", 0);
  }

  username = std::string(c_username);
  Debug(1, "Got %s as user claim from token", username.c_str());

  token_issued_at = (unsigned int)jwt_get_grant_int(jwt, "iat");
  if (errno == ENOENT) {
    jwt_free(jwt);
    Error("IAT not found in claim. This should not happen");
    return std::make_pair("", 0);
  }

  Debug(1, "Got IAT token=%u", token_issued_at);
  jwt_free(jwt);
  return std::make_pair(username, token_issued_at);
}
#else // HAVE_LIBJWT
std::pair <std::string, unsigned int> verifyToken(const std::string &jwt_token_str, const std::string &key, bool allow_zmu) {
  std::string username = "";
  unsigned int token_issued_at = 0;
  try {
    // is it decodable?
    auto decoded = jwt::decode(jwt_token_str);
    auto verifier = jwt::verify()
                    .allow_algorithm(jwt::algorithm::hs256{ key })
                    .with_issuer("ZoneMinder");

    // signature verified?
    verifier.verify(decoded);

    // make sure it has fields we need
    if (decoded.has_payload_claim("type")) {
      std::string type = decoded.get_payload_claim("type").as_string();
      if (!isAllowedTokenType(type, allow_zmu)) {
        Error("Only access tokens are allowed. Please do not use refresh tokens");
        return std::make_pair("", 0);
      }
    } else {
      // something is wrong. All ZM tokens have type
      Error("Missing token type. This should not happen");
      return std::make_pair("", 0);
    }

    if (decoded.has_payload_claim("user")) {
      username = decoded.get_payload_claim("user").as_string();
      Debug(1, "Got %s as user claim from token", username.c_str());
    } else {
      Error("User not found in claim");
      return std::make_pair("", 0);
    }

    if (decoded.has_payload_claim("iat")) {
      token_issued_at = (unsigned int) (decoded.get_payload_claim("iat").as_integer());
      Debug(1, "Got IAT token=%u", token_issued_at);
    } else {
      Error("IAT not found in claim. This should not happen");
      return std::make_pair("", 0);
    }
  } // try
  catch (const std::exception &e) {
    Error("Unable to verify token: %s", e.what());
    return std::make_pair("", 0);
  } catch (...) {
    Error("unknown exception");
    return std::make_pair("", 0);
  }
  return std::make_pair(username, token_issued_at);
}
#endif // HAVE_LIBJWT

std::string dummyBcryptHash(const std::string &stored_hash) {
  // The salt and digest are fixed text, not the hash of any password.
  return stored_hash.substr(0, 7) + ".TdkDgbHzYUj8DnjPs.8n.WdtW/UYm0Mfdz3TQ8/21YEZjNolRmPG";
}

bool verifyPassword(const char *username, const char *input_password, const char *db_password_hash) {
  using namespace zm::crypto;

  bool password_correct = false;
  if ( strlen(db_password_hash) < 4 ) {
    // actually, should be more, but this is min. for next code
    Error("DB Password is too short or invalid to check");
    return false;
  }
  if ( db_password_hash[0] == '*' ) {
    // MYSQL PASSWORD
    Debug(1, "%s is using an SHA1 encoded password", username);

    SHA1::Digest digest = SHA1::GetDigestOf(SHA1::GetDigestOf(input_password));
    std::string hex_digest = '*' + StringToUpper(ByteArrayToHexString(digest));

    password_correct = (strcmp(db_password_hash, hex_digest.c_str()) == 0);
  } else if (
    (db_password_hash[0] == '$')
    &&
    (db_password_hash[1] == '2')
    &&
    (db_password_hash[3] == '$')
  ) {
    // BCRYPT
    Debug(1, "%s is using a bcrypt encoded password", username);
    BCrypt bcrypt;
    password_correct = bcrypt.validatePassword(std::string(input_password), std::string(db_password_hash));
  } else if ( strncmp(db_password_hash, "-ZM-",4) == 0 ) {
    Error("Authentication failed - migration of password not complete. Please log into web console for this user and retry this operation");
    return false;
  } else {
    Warning("%s is using a plain text (not recommended) or scheme not understood", username);
    password_correct = (strcmp(input_password, db_password_hash) == 0);
  }

  return password_correct;
}

std::string generateKey(const int length) {

  const std::string lookup = "0123456789ABCDEF";

  std::random_device rnd;
  std::mt19937 rng(rnd());
  std::uniform_int_distribution<> genDigit(0,15);
  std::string keyBuffer (length, '0');
  for ( int i = 0; i < length; i++ ) {
    keyBuffer[i] = lookup[genDigit(rng)];
  }
  return keyBuffer;


}

std::string zm::crypto::LogFingerprint(const std::string &secret) {
  if (secret.empty()) return "fp:none";
  SHA256::Digest digest = SHA256::GetDigestOf(secret);
  return "fp:" + ByteArrayToHexString(digest).substr(0, 8);
}
