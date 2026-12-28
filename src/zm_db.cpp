//
// ZoneMinder MySQL Implementation, $Date$, $Revision$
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
#include "zm_db.h"

#include "zm_config.h"
#include "zm_logger.h"
#include "zm_signal.h"
#include "zm_utils.h"
#include <algorithm>
#include <cctype>
#include <cinttypes>
#include <cstdlib>
#include <random>
#include <sys/time.h>
#include <unistd.h>

MYSQL dbconn;
std::mutex db_mutex;
zmDbQueue  dbQueue;
unsigned long db_thread_id;

bool zmDbConnected = false;

bool zmDbHostAndPort(const std::string &value, std::string &host,
                     std::string &portOrSocket) {
  portOrSocket.clear();

  if (!value.empty() && value[0] == '[') {
    std::string::size_type close = value.find(']');
    if (close != std::string::npos) {
      host = value.substr(1, close - 1);
      if (close + 1 < value.size() && value[close + 1] == ':') {
        portOrSocket = value.substr(close + 2);
        return !portOrSocket.empty();
      }
      return false;
    }
  }

  // A socket path may itself contain colons.
  std::string::size_type first_colon = value.find(':');
  bool has_socket = first_colon != std::string::npos
      && value.compare(first_colon + 1, 1, "/") == 0;

  // A bare IPv6 literal has no port: every colon is part of the address.
  if (!has_socket && std::count(value.begin(), value.end(), ':') > 1) {
    host = value;
    return false;
  }

  std::string::size_type colon = value.find(':');
  if (colon == std::string::npos) {
    host = value;
    return false;
  }

  host = value.substr(0, colon);
  portOrSocket = value.substr(colon + 1);
  // An empty port is no port
  return !portOrSocket.empty();
}

bool zmDbConnect() {
  // For some reason having these lines causes memory corruption and crashing on newer debian/ubuntu
  // But they really need to be here in order to prevent a double open of mysql
  if (zmDbConnected)  {
    //Warning("Calling zmDbConnect when already connected");
    return true;
  }

  if (!mysql_init(&dbconn)) {
    Error("Can't initialise database connection: %s", mysql_error(&dbconn));
    return false;
  }

  if ( !staticConfig.DB_SSL_CA_CERT.empty() ) {
    mysql_options(&dbconn, MYSQL_OPT_SSL_CA, staticConfig.DB_SSL_CA_CERT.c_str());

    // Only for mutual TLS. The client library tries to load an empty path and
    // then fails to connect, so leave out what is not set.
    if ( !staticConfig.DB_SSL_CLIENT_KEY.empty() )
      mysql_options(&dbconn, MYSQL_OPT_SSL_KEY, staticConfig.DB_SSL_CLIENT_KEY.c_str());
    if ( !staticConfig.DB_SSL_CLIENT_CERT.empty() )
      mysql_options(&dbconn, MYSQL_OPT_SSL_CERT, staticConfig.DB_SSL_CLIENT_CERT.c_str());

    // Whether to verify the server certificate. When enabled this is full
    // identity verification (the certificate must chain to the CA and its
    // CN/SAN must match the host we connect to), matching the PHP and Perl
    // layers which only offer an identity-checking verify flag. Set
    // ZM_DB_SSL_VERIFY_SERVER_CERT to 0/false/no/off to allow a self-signed or
    // non-matching server certificate. An empty/unset value leaves the client
    // library default in place so existing installs are not changed on upgrade.
    // The controlling option differs by client library: MySQL 8.0 removed
    // MYSQL_OPT_SSL_VERIFY_SERVER_CERT in favour of MYSQL_OPT_SSL_MODE, while
    // older MariaDB/MySQL only have the former, so CMake feature-detects which
    // is available.
    std::string verify_value = staticConfig.DB_SSL_VERIFY_SERVER_CERT;
    std::transform(verify_value.begin(), verify_value.end(), verify_value.begin(),
        [](unsigned char c) { return std::tolower(c); });
    if (!verify_value.empty()) {
      bool verify_server_cert = !(verify_value == "0" || verify_value == "false"
          || verify_value == "no" || verify_value == "off");
#if defined(HAVE_MYSQL_OPT_SSL_MODE)
      unsigned int ssl_mode = verify_server_cert ? SSL_MODE_VERIFY_IDENTITY : SSL_MODE_REQUIRED;
      mysql_options(&dbconn, MYSQL_OPT_SSL_MODE, &ssl_mode);
#elif defined(HAVE_MYSQL_OPT_SSL_VERIFY_SERVER_CERT)
      // This branch only compiles on clients without MYSQL_OPT_SSL_MODE (older
      // MariaDB/MySQL), where my_bool is the expected argument type and defined.
      my_bool verify_flag = verify_server_cert ? 1 : 0;
      mysql_options(&dbconn, MYSQL_OPT_SSL_VERIFY_SERVER_CERT, &verify_flag);
#endif
    }
  }

  std::string dbHost;
  std::string dbPortOrSocket;
  bool havePortOrSocket =
    zmDbHostAndPort(staticConfig.DB_HOST, dbHost, dbPortOrSocket);
  if ( !havePortOrSocket ) {
    if ( !mysql_real_connect(
           &dbconn,
           dbHost.c_str(),
           staticConfig.DB_USER.c_str(),
           staticConfig.DB_PASS.c_str(),
           nullptr, 0, nullptr, 0) ) {
      Error("Can't connect to server: %s", mysql_error(&dbconn));
      mysql_close(&dbconn);
      return false;
    }
  } else if ( !dbPortOrSocket.empty() && dbPortOrSocket[0] == '/' ) {
    if ( !mysql_real_connect(
           &dbconn,
           nullptr,
           staticConfig.DB_USER.c_str(),
           staticConfig.DB_PASS.c_str(),
           nullptr, 0, dbPortOrSocket.c_str(), 0) ) {
      Error("Can't connect to server: %s", mysql_error(&dbconn));
      mysql_close(&dbconn);
      return false;
    }
  } else {
    if ( !mysql_real_connect(
           &dbconn,
           dbHost.c_str(),
           staticConfig.DB_USER.c_str(),
           staticConfig.DB_PASS.c_str(),
           nullptr,
           atoi(dbPortOrSocket.c_str()),
           nullptr, 0) ) {
      Error("Can't connect to server: %s", mysql_error(&dbconn));
      mysql_close(&dbconn);
      return false;
    }
  }
  if ( mysql_select_db(&dbconn, staticConfig.DB_NAME.c_str()) ) {
    Error("Can't select database: %s", mysql_error(&dbconn));
    mysql_close(&dbconn);
    return false;
  }
  if (mysql_query(&dbconn, "SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED")) {
    Error("Can't set isolation level: %s", mysql_error(&dbconn));
  }
  // Use utf8mb4 so the connection can carry the full Unicode range. The "utf8"
  // alias is only 3-byte utf8mb3, which mangles 4-byte characters (e.g. emoji
  // and supplementary-plane scripts) in utf8mb4 columns like Monitors.Name to
  // '?' on both read and write. refs #4785
  if (mysql_set_character_set(&dbconn, "utf8mb4")) {
    Warning("Can't set connection character set to utf8mb4, falling back to utf8: %s", mysql_error(&dbconn));
    mysql_set_character_set(&dbconn, "utf8");
  }
  db_thread_id = mysql_thread_id(&dbconn);
  zmDbConnected = true;
  return zmDbConnected;
}

/* Calls to zmDbReconnect must have the lock. */
bool zmDbReconnect() {
  if (zmDbConnected) {
    mysql_close(&dbconn);
    zmDbConnected = false;
  }
  if (zmDbConnect()) {
    Debug(1, "Reconnected to db...");
  } else {
    Debug(1, "Failed to reconnect to db");
  }
  return zmDbConnected;
}

void zmDbClose() {
  std::lock_guard<std::mutex> lck(db_mutex);
  if (zmDbConnected) {
    Debug(1, "Closing database. Connection id was %lu", db_thread_id);
    mysql_close(&dbconn);
    // mysql_init() call implicitly mysql_library_init() but
    // mysql_close() does not call mysql_library_end()
    mysql_library_end();
    zmDbConnected = false;
  }
}

MYSQL_RES *zmDbFetch(const std::string &query) {
  std::lock_guard<std::mutex> lck(db_mutex);
  if (!zmDbConnected && !zmDbConnect()) {
    Error("Not connected.");
    return nullptr;
  }


  int rc = mysql_query(&dbconn, query.c_str());
  if (rc) {
    std::string reason = mysql_error(&dbconn); // store for later because it will get clobbered by second attempt
    Debug(1, "Can't run query: %s rc:%d, reason:%s", query.c_str(), rc, reason.c_str());
    if (mysql_ping(&dbconn) and zmDbReconnect()) {
      rc = mysql_query(&dbconn, query.c_str());
    }
    if (rc) {
      Error("Can't run query: %s rc:%d, reason:%s", query.c_str(), rc, reason.c_str());
      return nullptr;
    }
  }
  MYSQL_RES *result = mysql_store_result(&dbconn);
  if (!result) {
    Error("Can't use query result: %s for query %s", mysql_error(&dbconn), query.c_str());
  }
  return result;
}

zmDbRow *zmDbFetchOne(const std::string &query) {
  zmDbRow *row = new zmDbRow();
  if (row->fetch(query)) {
    return row;
  }
  delete row;
  return nullptr;
}

MYSQL_RES *zmDbRow::fetch(const std::string &query) {
  result_set = zmDbFetch(query);
  if (!result_set) return result_set;

  int n_rows = mysql_num_rows(result_set);
  if (n_rows != 1) {
    Error("Bogus number of lines return from query, %d returned for query %s.", n_rows, query.c_str());
    mysql_free_result(result_set);
    result_set = nullptr;
    return result_set;
  }

  row = mysql_fetch_row(result_set);
  if (!row) {
    mysql_free_result(result_set);
    result_set = nullptr;
    Error("Error getting row from query %s. Error is %s", query.c_str(), mysql_error(&dbconn));
  }
  return result_set;
}

useconds_t zmDbContentionBackoff(int attempt) {
  if (attempt < 1 or attempt > kMaxDbContentionRetries) return 0;

  // 50ms doubling per attempt, plus up to 50ms of spread. Attempt 1 waits about
  // 100ms, attempt 5 about 1.6s.
  static thread_local std::mt19937 generator{std::random_device{}()};
  std::uniform_int_distribution<useconds_t> jitter(0, 49999);
  return (50000u * (1u << attempt)) + jitter(generator);
}

namespace {

// Whether a failed query lost a lock race and is worth re-running, sleeping for
// the backoff first when it is. InnoDB picks a victim to roll back on deadlock
// and expects it to retry; a lock wait timeout is the same situation reached
// more slowly. Every other error will fail again the same way.
//
// `attempts` is this query's running count and is advanced here.
bool retry_after_contention(unsigned int err, const std::string &query, int &attempts) {
  if (err != ER_LOCK_DEADLOCK and err != ER_LOCK_WAIT_TIMEOUT) return false;

  useconds_t backoff = zmDbContentionBackoff(attempts + 1);
  if (!backoff) {
    Error("Giving up on query after %d attempts against lock contention: %s",
          attempts, query.c_str());
    return false;
  }
  attempts++;
  Debug(1, "Lock contention (errno %u) on %s, retry %d of %d in %u us",
        err, query.c_str(), attempts, kMaxDbContentionRetries, backoff);
  usleep(backoff);
  return true;
}

}  // namespace

/* performs SQL queries.  Will repeat if error is LOCK_WAIT_TIMEOUT
 * We assume that in general our SQL is properly formed, so errors will
 * be due to external factors.
 */

int zmDbDo(const std::string &query) {
  std::lock_guard<std::mutex> lck(db_mutex);
  if (!zmDbConnected and !zmDbConnect())
    return 0;
  int rc;

  int contention_attempts = 0;

  while ((rc = mysql_query(&dbconn, query.c_str())) and !zm_terminate) {
    std::string reason = mysql_error(&dbconn);
    // Read before anything else can clobber it.
    unsigned int err = mysql_errno(&dbconn);
    Debug(1, "Failed running sql query %s, thread_id: %lu, %d %s", query.c_str(), db_thread_id, rc, reason.c_str());

    if (mysql_ping(&dbconn)) {
      // Was a connection error
      while (!zmDbReconnect() and !zm_terminate) {
        // If we failed. Sleeping 1 sec may be way too much.
        sleep(1);
      }
      if (zm_terminate) return 0;
      continue;
    }

    // Not a connection error.
    if (retry_after_contention(err, query, contention_attempts)) continue;

    Error("Can't run query %s: %d %s", query.c_str(), rc, reason.c_str());
    return 0;
  }
  if (rc) {
    Error("Can't run query %s while terminating: %s", query.c_str(), mysql_error(&dbconn));
    return 0;
  }

  Debug(1, "Success running sql query %s, thread_id: %lu", query.c_str(), db_thread_id);
  return 1;
}

uint64_t zmDbDoInsert(const std::string &query) {
  std::lock_guard<std::mutex> lck(db_mutex);
  if (!zmDbConnected and !zmDbConnect())
    return 0;
  int rc;
  int contention_attempts = 0;
  while ((rc = mysql_query(&dbconn, query.c_str())) and !zm_terminate) {
    std::string reason = mysql_error(&dbconn);
    unsigned int err = mysql_errno(&dbconn);
    if (mysql_ping(&dbconn)) {
      if (!zmDbReconnect()) sleep(1);
      continue;
    }

    if (retry_after_contention(err, query, contention_attempts)) continue;

    Error("Can't run query %s: %d %s", query.c_str(), rc, reason.c_str());
    return 0;
  }
  if (rc) {
    Error("Can't run query %s while terminating: %s", query.c_str(), mysql_error(&dbconn));
    return 0;
  }
  uint64_t id = mysql_insert_id(&dbconn);
  Debug(2, "Success running sql insert %s. Resulting id is %" PRIu64, query.c_str(), id);
  return id;
}

int zmDbDoUpdate(const std::string &query) {
  std::lock_guard<std::mutex> lck(db_mutex);
  if (!zmDbConnected and !zmDbConnect())
    return 0;
  int rc;
  int contention_attempts = 0;
  while ( (rc = mysql_query(&dbconn, query.c_str())) and !zm_terminate) {
    std::string reason = mysql_error(&dbconn);
    unsigned int err = mysql_errno(&dbconn);
    if (mysql_ping(&dbconn)) {
      if (!zmDbReconnect()) sleep(1);
      continue;
    }

    if (retry_after_contention(err, query, contention_attempts)) continue;

    Error("Can't run query %s: %s", query.c_str(), reason.c_str());
    return -rc;
  }
  int affected = mysql_affected_rows(&dbconn);
  Debug(2, "Success running sql update %s. Rows modified %d", query.c_str(), affected);
  return affected;
}

zmDbRow::~zmDbRow() {
  if (result_set) {
    mysql_free_result(result_set);
    result_set = nullptr;
  }
  row = nullptr;
}

zmDbQueue::zmDbQueue(size_t max_log_rows) :
  mMaxLogRows(max_log_rows),
  mLogRows(0),
  mDroppedLogs(0),
  mTerminate(false),
  mDone(false) {
  mThread = std::thread(&zmDbQueue::process, this);
}

zmDbQueue::~zmDbQueue() {
  stop();
}

void zmDbQueue::stop() {
  {
    std::unique_lock<std::mutex> lock(mMutex);

    mTerminate = true;
  }
  mCondition.notify_all();

  if (mThread.joinable()) mThread.join();
}

namespace {

// Written straight to the database: going through the logger would queue
// another row.
void write_dropped_summary(size_t dropped) {
  struct timeval now;
  gettimeofday(&now, nullptr);
  Logger::DatabaseLogPause pause_db_logging;
  zmDbDo(stringtf(
           "INSERT INTO `Logs` "
           "( `TimeKey`, `Component`, `ServerId`, `Pid`, `Level`, `Code`, `Message`, `File`, `Line` )"
           " VALUES "
           "( %jd.%06jd, '%s', %d, %d, %d, 'WAR', '%zu log messages dropped, database log queue full', 'zm_db.cpp', 0 )",
           static_cast<intmax_t>(now.tv_sec), static_cast<intmax_t>(now.tv_usec),
           zmDbEscapeString(Logger::fetch()->id()).c_str(), staticConfig.SERVER_ID, getpid(),
           Logger::WARNING, dropped));
}

}  // namespace

bool zmDbQueue::stop(std::chrono::milliseconds wait) {
  bool done;
  {
    std::unique_lock<std::mutex> lock(mMutex);
    mTerminate = true;
    mCondition.notify_all();
    done = mDoneCondition.wait_for(lock, wait, [this] { return mDone; });
  }

  if (mThread.joinable()) {
    if (done) mThread.join();
    else mThread.detach();
  }
  return done;
}

bool zmDbQueue::drain(std::chrono::milliseconds wait) {
  std::unique_lock<std::mutex> lock(mMutex);
  // Only wait for what is queued now: rows pushed while waiting (logs, status,
  // the next event) don't hold the caller up.
  const uint64_t target = mPushed;
  return mIdleCondition.wait_for(lock, wait, [this, target]{ return mFinished >= target; });
}

void zmDbQueue::process() {
  std::unique_lock<std::mutex> lock(mMutex);

  while (!mTerminate) {
    if (mQueue.empty()) {
      mCondition.wait(lock);
    }
    while (!mQueue.empty() or mDroppedLogs) {
      size_t dropped = 0;
      if (mDroppedLogs and mLogRows <= mMaxLogRows / 2) {
        dropped = mDroppedLogs;
        mDroppedLogs = 0;
      }
      size_t backlog = mQueue.size();
      std::string sql;
      bool log_row = false;
      if (!mQueue.empty()) {
        sql = std::move(mQueue.front().first);
        log_row = mQueue.front().second;
        mQueue.pop();
        if (log_row) --mLogRows;
      }
      const bool took_row = !sql.empty();
      if (dropped) {
        lock.unlock();
        write_dropped_summary(dropped);
        lock.lock();
      }
      if (!took_row) continue;
      // My idea for leaving the locking around each sql statement is to allow
      // other db writers to get a chance
      lock.unlock();
      if (backlog > 40) {
        // Not while holding mMutex: logging takes the logger's mutex, and a
        // thread already holding that one waits on mMutex to push its row.
        // A row about the backlog would only add to it, so none is written.
        Logger::DatabaseLogPause pause_db_logging;
        Warning("db queue size has grown larger %zu than 40 entries", backlog);
      }
      if (log_row) {
        // An insert into Logs. A line about it would queue another insert, and at
        // a debug database level its "Success running sql query" line would do
        // so without end, so lines about these inserts stay out of the database.
        // Lines about the other queued writes (events, frames, stats) go there.
        Logger::DatabaseLogPause pause_db_logging;
        zmDbDo(sql);
      } else {
        zmDbDo(sql);
      }
      lock.lock();
      ++mFinished;
      mIdleCondition.notify_all();
    }
  }
  mDone = true;
  mDoneCondition.notify_all();
}  // end void zmDbQueue::process()

void zmDbQueue::push(std::string &&sql, bool log_row, bool keep) {
  {
    std::unique_lock<std::mutex> lock(mMutex);
    if (mTerminate) return;
    if (log_row) {
      if (mLogRows >= mMaxLogRows and !keep) {
        ++mDroppedLogs;
        return;
      }
      ++mLogRows;
    }
    mQueue.emplace(std::move(sql), log_row);
    ++mPushed;
  }
  mCondition.notify_all();
}

size_t zmDbQueue::logRowsQueued() {
  std::unique_lock<std::mutex> lock(mMutex);
  return mLogRows;
}

size_t zmDbQueue::logRowsDropped() {
  std::unique_lock<std::mutex> lock(mMutex);
  return mDroppedLogs;
}

namespace {

// Escaping without a connection to ask about the character set. Only correct
// because the connection is utf8mb4: no byte of a multi-byte UTF-8 sequence
// falls in ASCII, so there is no sequence a trailing backslash can be absorbed
// into. It would be unsafe for a character set like GBK, which is the reason
// mysql_real_escape_string wants the handle in the first place.
std::string escape_without_connection(const std::string &to_escape) {
  std::string escaped;
  escaped.reserve(to_escape.length() * 2);

  for (char c : to_escape) {
    switch (c) {
      case '\0':   escaped += "\\0"; break;
      case '\n':   escaped += "\\n"; break;
      case '\r':   escaped += "\\r"; break;
      case '\\':   escaped += "\\\\"; break;
      case '\'':   escaped += "\\'"; break;
      case '"':    escaped += "\\\""; break;
      case '\x1a': escaped += "\\Z"; break;
      default:     escaped += c; break;
    }
  }
  return escaped;
}

}  // namespace

std::string zmDbEscapeString(const std::string& to_escape) {
  // mysql_real_escape_string reads the character set off the connection, so a
  // closed handle sends it into freed state.
  //
  // Deliberately does not take db_mutex, even though it is reading connection
  // state: the logger calls this from Error(), and zmDbFetch reaches Error()
  // while holding db_mutex. Locking here would self-deadlock the process on any
  // failed query. Reading the flag unlocked matches what the logger already
  // does before deciding to call this at all.
  if (!zmDbConnected) {
    return escape_without_connection(to_escape);
  }

  // According to docs, size of safer_whatever must be 2 * length + 1
  // due to unicode conversions + null terminator.
  std::string escaped((to_escape.length() * 2) + 1, '\0');

  size_t escaped_len = mysql_real_escape_string(&dbconn, &escaped[0], to_escape.c_str(), to_escape.length());
  escaped.resize(escaped_len);

  return escaped;
}
