/*
 * ZoneMinder Logger Implementation, $Date$, $Revision$
 * Copyright (C) 2001-2008 Philip Coombes
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
*/

#include "zm_logger.h"

#include "zm_db.h"
#include "zm_signal.h"
#include "zm_time.h"
#include "zm_utils.h"
#include <libgen.h>
#include <syslog.h>
#include <unistd.h>

#ifdef __FreeBSD__
#include <sys/thr.h>
#endif
#include <cerrno>
#include <csignal>
#include <cstdarg>
#include <cstring>


bool Logger::smInitialised = false;
std::atomic<Logger *> Logger::smInstance(nullptr);

// Serialises creating and replacing the instance. Without it two threads making
// the first log call together each built a Logger: both filled smCodes at once
// and the second constructor panicked on finding the first.
static std::mutex instance_mutex;
// The Logger this thread is creating or deleting while it holds instance_mutex.
// initialise() logs, and so can the destructor (closeFile), while smInstance is
// null; those calls use this one instead of waiting on the mutex they hold.
static thread_local Logger *instance_held_here = nullptr;

Logger::StringMap Logger::smCodes;
Logger::IntMap Logger::smSyslogPriorities;
std::atomic<bool> Logger::smDoLogRotate(false);
std::atomic<int> Logger::smLevelChange(0);
// Changed from a signal handler, which is only safe on a lock-free atomic.
static_assert(std::atomic<int>::is_always_lock_free, "SIGUSR1/2 handler needs a lock-free atomic");
thread_local int Logger::smDatabaseLogPaused = 0;

void Logger::usrHandler(int sig) {
  // SIGHUP means reload, which for zmc costs a camera reconnect and a gap in
  // recording. logrotate only needs the file handle dropped, so it sends
  // SIGWINCH instead. Just flag it, the next logPrint does the work.
  if (sig == SIGWINCH) {
    smDoLogRotate = true;
    return;
  }
  // Logging from here takes log_mutex, glibc's syslog and tzset locks and
  // dbQueue's mutex. A signal landing on a thread that already holds one of
  // them waits on itself forever. Only record the change; the next log call
  // applies it from normal context (see fetch()).
  if (sig == SIGUSR1)
    smLevelChange++;
  else if (sig == SIGUSR2)
    smLevelChange--;
}

Logger *Logger::fetchSlow() {
  Logger *instance = smInstance.load(std::memory_order_acquire);
  if (!instance) {
    if (instance_held_here) return instance_held_here;
    std::lock_guard<std::mutex> lock(instance_mutex);
    // Another thread may have created it while this one waited
    instance = smInstance.load(std::memory_order_acquire);
    if (!instance) {
      instance = new Logger();
      instance_held_here = instance;
      Options options;
      instance->initialise("undef", options);
      instance_held_here = nullptr;
      // Published only once initialised, so no thread logs through a half-built one
      smInstance.store(instance, std::memory_order_release);
    }
  }
  if (smLevelChange.load(std::memory_order_relaxed))
    instance->applyLevelChange();
  return instance;
}

void Logger::applyLevelChange() {
  int change = smLevelChange.exchange(0);
  if (!change) return;
  Level new_level;
  {
    std::lock_guard<std::recursive_mutex> lck(log_mutex);
    // limit() first: level() ignores anything at or below NOOPT.
    new_level = level(limit(mLevel + change));
  }
  Info("Logger - Level changed to %d %s", new_level, smCodes[new_level].c_str());
}

Logger::Logger() :
  mLevel(INFO),
  mTerminalLevel(NOLOG),
  mDatabaseLevel(NOLOG),
  mFileLevel(NOLOG),
  mSyslogLevel(NOLOG),
  mEffectiveLevel(NOLOG),
  mDbConnected(false),
  mLogPath(staticConfig.PATH_LOGS.c_str()),
  //  mLogFile( mLogPath+"/"+mId+".log" ),
  mLogFileFP(nullptr),
  mHasTerminal(false),
  mFlush(false) {
  if (smInstance) {
    Panic("Attempt to create second instance of Logger class");
  }

  if (!smInitialised) {
    smCodes[INFO] = "INF";
    smCodes[WARNING] = "WAR";
    smCodes[ERROR] = "ERR";
    smCodes[FATAL] = "FAT";
    smCodes[PANIC] = "PNC";
    smCodes[AUDIT] = "AUD";
    smCodes[NOLOG] = "OFF";

    smSyslogPriorities[INFO] = LOG_INFO;
    smSyslogPriorities[WARNING] = LOG_WARNING;
    smSyslogPriorities[ERROR] = LOG_ERR;
    smSyslogPriorities[FATAL] = LOG_ERR;
    smSyslogPriorities[PANIC] = LOG_ERR;
    smSyslogPriorities[AUDIT] = LOG_NOTICE;

    char code[4] = "";
    // Extra comparison against DEBUG1 to ensure GCC knows we are printing a single byte.
    for (int i = DEBUG1; i>=DEBUG1 && i <= DEBUG9; i++) {
      snprintf(code, sizeof(code), "DB%d", i);
      smCodes[i] = code;
      smSyslogPriorities[i] = LOG_DEBUG;
    }

    smInitialised = true;
  }  // end if ! smInitialised

  if (fileno(stderr) && isatty(fileno(stderr))) {
    mHasTerminal = true;
    mTerminalLevel = WARNING;
  }
}  // End Logger::Logger

Logger::~Logger() {
  terminate();
  smCodes.clear();
  smSyslogPriorities.clear();
  smInitialised = false;
}

void Logger::initialise(const std::string &id, const Options &options) {
  char *envPtr;

  // A level change still pending was meant for the configuration being replaced.
  smLevelChange = 0;

  if ( !id.empty() )
    this->id(id);

  std::string tempLogFile;

  if ( (envPtr = getTargettedEnv("LOG_FILE")) and *envPtr ) {
    tempLogFile = envPtr;
  } else if ( options.mLogFile.size() ) {
    tempLogFile = options.mLogFile;
  } else {
    // options.mLogPath defaults to '.' so only use it if we don't already have a path
    if ( (!mLogPath.size()) || options.mLogPath != "." ) {
      mLogPath = options.mLogPath;
    }
    tempLogFile = mLogPath+"/"+mId+".log";
  }

  Level tempLevel = INFO;
  Level tempTerminalLevel = mTerminalLevel;

  if ( options.mTerminalLevel != NOOPT )
    tempTerminalLevel = options.mTerminalLevel;
  else
    tempTerminalLevel = config.log_level_term >= DEBUG1 ? DEBUG9 : config.log_level_term;

  // DEBUG1 == 1.  So >= DEBUG1, we set to DEBUG9?! Why? icon: because log_level_database only goes up to debug.
  Level tempDatabaseLevel;
  if ( options.mDatabaseLevel != NOOPT )
    tempDatabaseLevel = options.mDatabaseLevel;
  else
    tempDatabaseLevel = config.log_level_database >= DEBUG1 ? DEBUG9 : config.log_level_database;

  Level tempFileLevel;
  if ( options.mFileLevel != NOOPT )
    tempFileLevel = options.mFileLevel;
  else
    tempFileLevel = config.log_level_file >= DEBUG1 ? DEBUG9 : config.log_level_file;

  Level tempSyslogLevel;
  if ( options.mSyslogLevel != NOOPT )
    tempSyslogLevel = options.mSyslogLevel;
  else
    tempSyslogLevel = config.log_level_syslog >= DEBUG1 ? DEBUG9 : config.log_level_syslog;

  // Legacy
  if ( (envPtr = getenv("LOG_PRINT")) )
    tempTerminalLevel = atoi(envPtr) ? DEBUG9 : NOLOG;

  if ( (envPtr = getTargettedEnv("LOG_LEVEL")) )
    tempLevel = atoi(envPtr);
  if ( (envPtr = getTargettedEnv("LOG_LEVEL_TERM")) )
    tempTerminalLevel = atoi(envPtr);
  if ( (envPtr = getTargettedEnv("LOG_LEVEL_DATABASE")) )
    tempDatabaseLevel = atoi(envPtr);
  if ( (envPtr = getTargettedEnv("LOG_LEVEL_FILE")) )
    tempFileLevel = atoi(envPtr);
  if ( (envPtr = getTargettedEnv("LOG_LEVEL_SYSLOG")) )
    tempSyslogLevel = atoi(envPtr);

  if ( config.log_debug ) {
    StringVector targets = Split(config.log_debug_target, "|");
    for ( unsigned int i = 0; i < targets.size(); i++ ) {
      const std::string &target = targets[i];
      if ( target == mId || target == "_"+mId || target == "_"+mIdRoot || target == "" ) {
        if ( config.log_debug_level > NOLOG ) {
          tempLevel = config.log_debug_level;
          if ( config.log_debug_file[0] ) {
            tempLogFile = config.log_debug_file;
            tempFileLevel = tempLevel;
          }
        }
      }
    }  // end foreach target
  } else {
    // if we don't have debug turned on, then the max effective log level is INFO.
    // Only cap the overall level. The per-target levels stay as configured so
    // that raising the level with SIGUSR1 sends debug to the targets set for it.
    if ( tempLevel > INFO ) tempLevel = INFO;
  }  // end if config.log_debug

  logFile(tempLogFile);

  terminalLevel(tempTerminalLevel);
  databaseLevel(tempDatabaseLevel);
  fileLevel(tempFileLevel);
  syslogLevel(tempSyslogLevel);

  level(tempLevel);

  mFlush = false;
  if ( (envPtr = getenv("LOG_FLUSH")) ) {
    mFlush = atoi(envPtr);
  } else if ( config.log_debug ) {
    mFlush = true;
  }

  {
    struct sigaction action;
    memset(&action, 0, sizeof(action));
    action.sa_handler = usrHandler;
    action.sa_flags = SA_RESTART;

    // Does this REALLY need to be fatal?
    if ( sigaction(SIGUSR1, &action, 0) < 0 ) {
      Fatal("sigaction(), error = %s", strerror(errno));
    }
    if ( sigaction(SIGUSR2, &action, 0) < 0) {
      Fatal("sigaction(), error = %s", strerror(errno));
    }
    if ( sigaction(SIGWINCH, &action, 0) < 0) {
      Fatal("sigaction(), error = %s", strerror(errno));
    }
  }

  mInitialised = true;

  Debug(1, "LogOpts: level=%s effective=%s, screen=%s, database=%s, logfile=%s->%s, syslog=%s",
        smCodes[mLevel].c_str(),
        smCodes[mEffectiveLevel].c_str(),
        smCodes[mTerminalLevel].c_str(),
        smCodes[mDatabaseLevel].c_str(),
        smCodes[mFileLevel].c_str(),
        mLogFile.c_str(),
        smCodes[mSyslogLevel].c_str()
       );
}

void Logger::reinitialise(const std::string &id, const Options &options) {
  // Under log_mutex, so no thread writes through a target while it is reopened.
  std::lock_guard<std::recursive_mutex> lck(log_mutex);
  // Start from what a new instance would have: the log path from the static
  // config, and syslog closed so that openlog() is called again with the id.
  mLogPath = staticConfig.PATH_LOGS;
  if (mSyslogLevel > NOLOG) {
    closeSyslog();
    mSyslogLevel = NOLOG;
  }
  // initialise() closes the log file; the next write reopens it.
  initialise(id, options);
}

void Logger::terminate() {
  if ( mFileLevel > NOLOG )
    closeFile();

  if ( mSyslogLevel > NOLOG )
    closeSyslog();

  if ( mDatabaseLevel > NOLOG )
    closeDatabase();
}

// These don't belong here, they have nothing to do with logging
bool Logger::boolEnv(const std::string &name, bool defaultValue) {
  const char *envPtr = getenv(name.c_str());
  return envPtr ? atoi(envPtr) : defaultValue;
}

int Logger::intEnv(const std::string &name, bool defaultValue) {
  const char *envPtr = getenv(name.c_str());
  return envPtr ? atoi(envPtr) : defaultValue;
}

std::string Logger::strEnv(const std::string &name, const std::string &defaultValue) {
  const char *envPtr = getenv(name.c_str());
  return envPtr ? envPtr : defaultValue;
}

char *Logger::getTargettedEnv(const std::string &name) {
  std::string envName = name+"_"+mId;
  char *envPtr = getenv(envName.c_str());
  if ( !envPtr && mId != mIdRoot ) {
    envName = name+"_"+mIdRoot;
    envPtr = getenv(envName.c_str());
  }
  if ( !envPtr )
    envPtr = getenv(name.c_str());
  return envPtr;
}

const std::string &Logger::id(const std::string &id) {
  std::string tempId = id;

  size_t pos;
  // Remove whitespace
  while ( (pos = tempId.find_first_of(" \t")) != std::string::npos ) {
    tempId.replace(pos, 1, "");
  }
  // Replace non-alphanum with underscore
  while ( (pos = tempId.find_first_not_of("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_")) != std::string::npos ) {
    tempId.replace(pos, 1, "_");
  }
  if ( mId != tempId ) {
    mId = tempId;
    pos = mId.find('_');
    if ( pos != std::string::npos ) {
      mIdRoot = mId.substr(0, pos);
      if ( ++pos < mId.size() )
        mIdArgs = mId.substr(pos);
    }
  }
  return mId;
}

Logger::Level Logger::level(Logger::Level level) {
  std::lock_guard<std::recursive_mutex> lck(log_mutex);
  if (level > NOOPT) {
    level = limit(level);

    // Worked out before it is stored: other threads read it with no lock, and
    // building it in place showed them NOLOG part way through, so a line logged
    // during a reload could be dropped.
    Level effective = NOLOG;
    if (mTerminalLevel > effective)
      effective = mTerminalLevel;
    if (mDatabaseLevel > effective)
      effective = mDatabaseLevel;
    if (mFileLevel > effective)
      effective = mFileLevel;
    if (mSyslogLevel > effective)
      effective = mSyslogLevel;
    if (effective > level)
      effective = level;

    mLevel.store(level, std::memory_order_relaxed);
    mEffectiveLevel.store(effective, std::memory_order_relaxed);

    // DEBUG levels should flush
    if (level > INFO)
      mFlush = true;
  }
  return mLevel.load(std::memory_order_relaxed);
}

Logger::Level Logger::terminalLevel(Logger::Level terminalLevel) {
  std::lock_guard<std::recursive_mutex> lck(log_mutex);
  if ( terminalLevel > NOOPT ) {
    if ( !mHasTerminal )
      terminalLevel = NOLOG;
    mTerminalLevel = limit(terminalLevel);
  }
  return mTerminalLevel;
}

Logger::Level Logger::databaseLevel(Logger::Level databaseLevel) {
  std::lock_guard<std::recursive_mutex> lck(log_mutex);
  if (databaseLevel > NOOPT) {
    databaseLevel = limit(databaseLevel);
    if (mDatabaseLevel != databaseLevel) {
      if ((databaseLevel > NOLOG) && (mDatabaseLevel <= NOLOG)) { // <= NOLOG would be NOOPT
        if (!zmDbConnected) {
          databaseLevel = NOLOG;
        }
      }
      mDatabaseLevel = databaseLevel;
    }
  }

  return mDatabaseLevel;
}

Logger::Level Logger::fileLevel(Logger::Level fileLevel) {
  std::lock_guard<std::recursive_mutex> lck(log_mutex);
  if (fileLevel > NOOPT) {
    fileLevel = limit(fileLevel);
    // Always close, because we may have changed file names
    if (mFileLevel > NOLOG)
      closeFile();
    mFileLevel = fileLevel;
    // Don't try to open it here because it will create the log file even if we never write to it.
  }
  return mFileLevel;
}

Logger::Level Logger::syslogLevel(Logger::Level syslogLevel) {
  std::lock_guard<std::recursive_mutex> lck(log_mutex);
  if (syslogLevel > NOOPT) {
    syslogLevel = limit(syslogLevel);
    if (mSyslogLevel != syslogLevel) {
      if (mSyslogLevel > NOLOG)
        closeSyslog();
      mSyslogLevel = syslogLevel;
      if (mSyslogLevel > NOLOG)
        openSyslog();
    }
  }
  return mSyslogLevel;
}

void Logger::logFile(const std::string &logFile) {
  bool addLogPid = false;
  std::string tempLogFile = logFile;
  if (!tempLogFile.empty() and tempLogFile[tempLogFile.length()-1] == '+') {
    tempLogFile.resize(tempLogFile.length()-1);
    addLogPid = true;
  }
  if (addLogPid)
    mLogFile = stringtf("%s.%05d", tempLogFile.c_str(), getpid());
  else
    mLogFile = tempLogFile;
}

void Logger::openFile() {
  if (mLogFile.size()) {
    if ( (mLogFileFP = fopen(mLogFile.c_str(), "a")) == nullptr ) {
      mFileLevel = NOLOG;
      Error("fopen() for %s %zu, error = %s", mLogFile.c_str(), mLogFile.size(), strerror(errno));
    } else {
      // The crash handler writes to this file with write(2), not through the Logger.
      zmSetCrashLogFile(fileno(mLogFileFP));
    }
  } else {
    puts("Called Logger::openFile() without a filename");
  }
}

void Logger::closeFile() {
  if (mLogFileFP) {
    fflush(mLogFileFP);
    if (fclose(mLogFileFP) < 0) {
      mLogFileFP = nullptr;
      Error("fclose(), error = %s", strerror(errno));
    }
    mLogFileFP = nullptr;
  }
}

void Logger::closeDatabase() {
}

void Logger::openSyslog() {
  (void) openlog(mId.c_str(), LOG_PID|LOG_NDELAY, LOG_LOCAL1);
  // The crash handler can't call syslog(); it sends to its own socket instead.
  zmSetCrashSyslog(mId.c_str());
}

void Logger::closeSyslog() {
  (void) closelog();
}

bool Logger::throttle(const char *file, int line, int key, Microseconds interval,
                      uint64 &suppressed, TimePoint now) {
  std::lock_guard<std::recursive_mutex> lck(log_mutex);
  Throttle &state = mThrottles[{file, line, key}];
  if (state.have_last && (now - state.last) < interval) {
    state.suppressed++;
    return false;
  }
  suppressed = state.suppressed;
  state.suppressed = 0;
  state.last = now;
  state.have_last = true;
  return true;
}

// The message can hold bytes that are not UTF-8 (text from a camera, or a line cut in the middle of
// a character by the log buffer), and the database refuses those, which loses the row.
std::string LogRowSql(time_t sec, int64 usec, const std::string &component, unsigned int server_id,
                      int pid, int level, const char *code, const std::string &message,
                      const char *file, int line) {
  return stringtf("INSERT INTO `Logs` "
                  "( `TimeKey`, `Component`, `ServerId`, `Pid`, `Level`, `Code`, `Message`, `File`, `Line` )"
                  " VALUES "
                  "( %jd.%06" PRIi64 ", '%s', %d, %d, %d, '%s', '%s', '%s', %d )",
                  static_cast<intmax_t>(sec), usec, component.c_str(), server_id, pid, level, code,
                  zmDbEscapeString(Utf8Sanitize(message)).c_str(), file, line);
}

void Logger::logPrint(bool hex, const char *filepath, int line, int level, const char *fstring, ...) {
  if (level > mEffectiveLevel.load(std::memory_order_relaxed)) return;
  if (level < AUDIT || level > DEBUG9)
    Panic("Invalid logger level %d", level);

  log_mutex.lock();

  if (smDoLogRotate.exchange(false)) {
    // logrotate has renamed the file out from under us. Drop the handle and the
    // write below reopens it at the original path.
    closeFile();
  }

  // Can we save some cycles by having these as members and not allocate them on the fly? I think so.
  char            timeString[64];
  char            logString[4096]; // SQL TEXT can hold 64k so we could go up to 32k here but why?
  va_list         argPtr;

  const char *base = strrchr(filepath, '/');
  const char *file = base ? base+1 : filepath;
  const char *classString = smCodes[level].c_str();

  SystemTimePoint now = std::chrono::system_clock::now();
  time_t now_sec = std::chrono::system_clock::to_time_t(now);
  Microseconds now_frac = std::chrono::duration_cast<Microseconds>(
                            now.time_since_epoch() - std::chrono::duration_cast<Seconds>(now.time_since_epoch()));

  char *timePtr = timeString;
  tm now_tm = {};
  timePtr += strftime(timePtr, sizeof(timeString), "%x %H:%M:%S", localtime_r(&now_sec, &now_tm));
  snprintf(timePtr, sizeof(timeString) - (timePtr - timeString), ".%06" PRIi64, static_cast<int64>(now_frac.count()));

  pid_t tid;
#ifdef __FreeBSD__
  long lwpid;
  thr_self(&lwpid);
  tid = lwpid;

  if ( tid < 0 )  // Thread/Process id
#else
#ifdef HAVE_SYSCALL
#ifdef __FreeBSD_kernel__
  if ((syscall(SYS_thr_self, &tid)) < 0)  // Thread/Process id

# else
  // SOLARIS doesn't have SYS_gettid; don't assume
#ifdef SYS_gettid
  if ((tid = syscall(SYS_gettid)) < 0)  // Thread/Process id
#endif // SYS_gettid
#endif
#endif // HAVE_SYSCALL
#endif
    tid = getpid(); // Process id

  char *logPtr = logString;
  logPtr += snprintf(logPtr, sizeof(logString), "%s %s[%d].%s-%s/%d [",
                     timeString,
                     mId.c_str(),
                     tid,
                     classString,
                     file,
                     line
                    );
  char *syslogStart = logPtr;

  va_start(argPtr, fstring);
  if ( hex ) {
    unsigned char *data = va_arg(argPtr, unsigned char *);
    int len = va_arg(argPtr, int);
    int i;
    logPtr += snprintf(logPtr, sizeof(logString)-(logPtr-logString), "%d:", len);
    for ( i = 0; i < len; i++ ) {
      const size_t max_len = sizeof(logString) - (logPtr - logString);
      int rc = snprintf(logPtr, max_len, " %02x", data[i]);
      if (rc < 0 || static_cast<size_t>(rc) > max_len)
        break;
      logPtr += rc;
    }
  } else {
    logPtr += vsnprintf(logPtr, sizeof(logString)-(logPtr-logString), fstring, argPtr);
  }
  va_end(argPtr);

  // vsnprintf returns the length it wanted, not what it wrote, so a long
  // message leaves logPtr past the buffer. Clamp before anything uses it.
  // "]\n" and its NUL need three bytes, so a message ending in the last two
  // is cut too: strncpy would otherwise overwrite the NUL without a new one.
  if ( static_cast<size_t>(logPtr - logString) > sizeof(logString)-3 ) {
    logPtr = logString + sizeof(logString)-3;
  }
  char *syslogEnd = logPtr;
  strncpy(logPtr, "]\n", sizeof(logString)-(logPtr-logString));

  if (level <= mTerminalLevel) {
    puts(logString);
    fflush(stdout);
  }

  if (level <= mFileLevel) {
    if (!mLogFileFP) {
      // FIXME unlocking here is a problem. Another thread could sneak in.
      // We are using a recursive mutex so unlocking shouldn't be necessary
      //log_mutex.unlock();
      // We do this here so that we only create the file if we ever write to it.
      openFile();
      //log_mutex.lock();
    }
    if (mLogFileFP) {
      fputs(logString, mLogFileFP);
      if (mFlush) fflush(mLogFileFP);
    } else if (mTerminalLevel != NOLOG) {
      puts("Logging to file but failed to open it\n");
    }
  }  // end if level <= mFileLevel

  if (level <= mDatabaseLevel and !smDatabaseLogPaused) {
    if (zmDbConnected) {
      std::string sql_string = LogRowSql(now_sec, static_cast<int64>(now_frac.count()), mId, staticConfig.SERVER_ID,
                                         tid, level, classString, {syslogStart, syslogEnd}, file, line);
      dbQueue.push(std::move(sql_string), true, level == FATAL or level == PANIC);
    }
  }  // end if level <= mDatabaseLevel

  if (level <= mSyslogLevel) {
    *syslogEnd = '\0';
    syslog(smSyslogPriorities[level], "%s [%s] [%s]", classString, mId.c_str(), syslogStart);
  }

  log_mutex.unlock();
  if (level == FATAL || level == PANIC) {
    zm_terminate = true;
    if (!dbQueue.stop(std::chrono::seconds(5))) {
      // The queue thread is stuck in a query to an unresponsive database and
      // holds the connection, so it cannot be closed or joined.
      if (level == PANIC) abort();
      _exit(-1);
    }
    zmDbClose();
    logTerm();
    if (level == PANIC) abort();
    exit(-1);
  }
}  // end logPrint

// Other threads find no instance while the old one is deleted and the new one
// set up, and wait in fetchSlow(); anything this thread logs meanwhile goes to
// the instance it holds. The new one is published only once initialised, so no
// thread logs through it while initialise() is still setting its levels.
void logInit(const char *name, const Logger::Options &options) {
  std::lock_guard<std::mutex> lock(instance_mutex);
  instance_held_here = Logger::smInstance.exchange(nullptr);
  delete instance_held_here;

  Logger *instance = new Logger();
  instance_held_here = instance;
  instance->initialise(name, options);
  instance_held_here = nullptr;
  Logger::smInstance.store(instance, std::memory_order_release);
}

void logReload(const char *name, const Logger::Options &options) {
  Logger *instance = Logger::smInstance.load(std::memory_order_acquire);
  if (!instance) {
    logInit(name, options);
    return;
  }
  // Other threads keep logging through the instance Logger::fetch() gave them
  // (the dbQueue thread, the stream socket threads), so re-initialise it in
  // place instead of deleting it.
  instance->reinitialise(name, options);
}

void logTerm() {
  // A Fatal() while this thread creates the Logger (initialise() failing
  // sigaction) lands here holding instance_mutex, with initialise() still
  // running on the instance. Locking again would deadlock and deleting it would
  // pull it out from under initialise(); the caller is about to exit anyway.
  if (instance_held_here) return;
  std::lock_guard<std::mutex> lock(instance_mutex);
  instance_held_here = Logger::smInstance.exchange(nullptr);
  delete instance_held_here;
  instance_held_here = nullptr;
}
