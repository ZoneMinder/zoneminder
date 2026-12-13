<?php
require_once(__DIR__.'/Network.php');

// Record the client address for this request, keeping the previous one when it
// changes so an auth hash issued against it can still be validated. How long
// that stays acceptable is auth's decision; see authHashCandidateAddrs() in
// auth.php.
function zm_session_set_remote_addr() {
  $addr = getRemoteAddr();
  if (isset($_SESSION['remoteAddr']) and ($_SESSION['remoteAddr'] !== '') and ($_SESSION['remoteAddr'] !== $addr)) {
    // Only ever keep one previous address. Drop the cached hash belonging to
    // the one being displaced so a client whose address changes repeatedly
    // cannot accumulate AuthHash slots in the session.
    if (isset($_SESSION['prevRemoteAddr']) and ($_SESSION['prevRemoteAddr'] !== $addr)) {
      unset($_SESSION['AuthHash'.$_SESSION['prevRemoteAddr']]);
    }
    $_SESSION['prevRemoteAddr'] = $_SESSION['remoteAddr'];
    $_SESSION['prevRemoteAddrAt'] = time();
  }
  $_SESSION['remoteAddr'] = $addr;
}

// True when the browser reached us over https, directly or through a proxy
// that says so. Cookies set then carry the Secure flag so they are never sent
// over plain http.
function zm_request_is_secure() {
  if (!empty($_SERVER['HTTPS']) and (strtolower($_SERVER['HTTPS']) !== 'off')) return true;
  // IIS/ARR and some load balancers report TLS with Front-End-Https rather than
  // X-Forwarded-Proto. Server::Protocol() treats it as https, so the cookies
  // this deployment sets must agree.
  if (!empty($_SERVER['HTTP_FRONT_END_HTTPS']) and (strtolower($_SERVER['HTTP_FRONT_END_HTTPS']) === 'on')) return true;
  if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
    $proto = explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO']);
    return strtolower(trim($proto[0])) === 'https';
  }
  return false;
}

// Wrapper around setcookie that auto-sets samesite, and deals with older versions of php
function zm_setcookie($cookie, $value, $options=array()) {
  if (!isset($options['path'])) {
    $options['path'] = '/';
  }
  if (!isset($options['expires'])) {
    $options['expires'] = time()+3600*24*30*12*10; // 10 years?!
  }
  if (!isset($options['samesite'])) {
    $options['samesite'] = 'Strict';
  }
  if (!isset($options['secure']) and zm_request_is_secure()) {
    $options['secure'] = true;
  }

  setcookie($cookie, $value, $options);
  //ZM\Debug("Setting cookie for $cookie to $value");
}

// A session is only worth storing if the client actually carries it. A request
// that arrives without our cookie - a bot, an image tag or a cross-origin ajax
// poll authenticated by auth hash or token - still gets a session for the life
// of the request, but writing it out leaves a Sessions row that nothing will
// ever load again. Viewing an event polls the event's server every
// ZM_WEB_REFRESH_STATUS seconds, so a cross-origin poll used to add a row every
// few seconds. Login is the exception: that is where a session is first issued.
$zm_session_persist = false;

// Store this session even though the client arrived without our cookie.
function zm_session_persist() {
  global $zm_session_persist;
  $zm_session_persist = true;
}

function zm_session_is_persistable() {
  global $zm_session_persist;
  return $zm_session_persist || !empty($_COOKIE[session_name()]);
}

// ZM_COOKIE_LIFETIME as the session code uses it. It is the session cookie
// lifetime and sets when the session id is regenerated (half of it), so a value
// under a minute, 0 included, would regenerate the id on nearly every request
// and parallel ajax calls would race on the old one. Such a value is replaced
// by the option's default, 3600, with one warning per request.
function zmCookieLifetime($value = null) {
  static $warned = false;
  if ($value === null) $value = defined('ZM_COOKIE_LIFETIME') ? ZM_COOKIE_LIFETIME : 3600;
  $value = intval($value);
  if ($value >= 60) return $value;
  if (!$warned) {
    $warned = true;
    ZM\Warning("ZM_COOKIE_LIFETIME is $value, less than 60 seconds. Using 3600.");
  }
  return 3600;
}

// ZM session start function support timestamp management
function zm_session_start() {
  if (ini_get('session.name') != 'ZMSESSID') {
    // Make sure use_strict_mode is enabled.
    // use_strict_mode is mandatory for security reasons.
    ini_set('session.use_strict_mode', 1);

    $currentCookieParams = session_get_cookie_params();
    if (defined('ZM_OPT_USE_REMEMBER_ME') && ZM_OPT_USE_REMEMBER_ME != 'None' && ZM_OPT_USE_REMEMBER_ME != '' && ZM_OPT_USE_REMEMBER_ME != '0' && empty($_COOKIE['ZM_REMEMBER_ME'])) {
      $currentCookieParams['lifetime'] = 0;
    } else {
      $currentCookieParams['lifetime'] = zmCookieLifetime();
    }
    $currentCookieParams['httponly'] = true;
    if (zm_request_is_secure()) $currentCookieParams['secure'] = true;
    $currentCookieParams['samesite'] = 'Strict';
    session_set_cookie_params($currentCookieParams);

    ini_set('session.name', 'ZMSESSID');
    //ZM\Debug('Setting cookie parameters to '.print_r($currentCookieParams, true));
  }
  session_start();
  // To help prevent session hijacking, remember the client address. See
  // Network.php / getRemoteAddr() for the X-Forwarded-For handling.
  zm_session_set_remote_addr();
  $now = time();
  // Do not allow to use expired session ID
  if ( !empty($_SESSION['last_time']) && ($_SESSION['last_time'] < ($now - 180)) ) {
    //ZM\Info('Destroying session due to timeout.');
    session_destroy();
    session_start();
  } else if ( !empty($_SESSION['generated_at']) ) {
    $cookieLifetime = zmCookieLifetime();
    if ( $_SESSION['generated_at']<($now-($cookieLifetime/2)) ) {
      ZM\Debug('Regenerating session because generated_at ' . $_SESSION['generated_at'] . ' < ' . $now . '-'.$cookieLifetime.'/2 = '.($now-$cookieLifetime/2));
      zm_session_regenerate_id();
    }
  }
} // function zm_session_start()

// session regenerate id function
// Assumes that zm_session_start has been called previously
function zm_session_regenerate_id() {
  if (!is_session_started()) session_start();

  // Set deleted timestamp. Session data must not be deleted immediately for reasons.
  $_SESSION['last_time'] = time();
  session_write_close();

  session_start();
  
  //ZM\Debug("Regenerating session. Old id was " . session_id());
  session_regenerate_id();
  //ZM\Debug("Regenerating session. New id was " . session_id());
  unset($_SESSION['last_time']);
  $_SESSION['generated_at'] = time();
  zm_session_set_remote_addr();
} // function zm_session_regenerate_id()

// Regenerate the session id at a privilege boundary (login).
// When called with an already-started session (the normal login flow), this
// should emit a single Set-Cookie via session_regenerate_id(true) while
// discarding any pre-auth session data and deleting the old session server-side.
// Assumes zm_session_start() has been called previously.
function zm_session_regenerate_id_login() {
  if (!is_session_started()) zm_session_start();
  // The client has no cookie yet on a first login, but this session must be stored.
  zm_session_persist();
  // Discard any pre-auth session contents so nothing carries across the
  // authentication boundary.
  $_SESSION = array();
  // New id + delete the old session file server-side. Emits a single Set-Cookie.
  session_regenerate_id(true);
  $_SESSION['generated_at'] = time();
  // Bind a fresh login to the address it came from only. Any address carried
  // over from before the privilege boundary must not stay acceptable.
  unset($_SESSION['prevRemoteAddr']);
  unset($_SESSION['prevRemoteAddrAt']);
  $_SESSION['remoteAddr'] = getRemoteAddr();
} // function zm_session_regenerate_id_login()

function is_session_started() {
  if ( php_sapi_name() !== 'cli' ) {
    return session_status() === PHP_SESSION_ACTIVE ? TRUE : FALSE;
  } else {
    \ZM\Warning("php_sapi_name === 'cli'");
  }
  return FALSE;
} // function is_session_started()

function zm_session_clear() {
  if (!is_session_started()) session_start();
  $_SESSION = array();
  if ( ini_get('session.use_cookies') ) {
    $p = session_get_cookie_params();
    # Update the cookie to expire in the past.
    $p['expires'] = time() - 31536000;
    unset($p['lifetime']); // Not valid for a cookie
    zm_setcookie(session_name(), '', $p);
  }
  session_unset();
  session_destroy();
  session_write_close();
} // function zm_session_clear()

// The connection is fetched per call rather than held as a member. This handler
// is constructed while session.php is being included, before anything has
// needed the database, so there is nothing to capture at that point - which is
// what the old `$this->db = $dbConn` constructor got wrong. zmDbConnOrNull()
// returns null when the database is unreachable and the methods below degrade
// to "no session" rather than ending the request.
// SessionUpdateTimestampHandlerInterface is what makes PHP call validateId():
// without it session.use_strict_mode has no effect for a user handler, and an
// id the client made up became its session id.
class ZMSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface {
  // Access time of the stored row read() found, and the id it belongs to.
  private $readId = null;
  private $readAccess = null;
  public function open($path, $name): bool {
    return zmDbConnOrNull() ? true : false;
  }
  public function close() : bool {
    // The example code closed the db connection.. I don't think we care to.
    return true;
  }
  #[\ReturnTypeWillChange]
  public function read($id){
    if (!($db = zmDbConnOrNull())) return '';
    $sth = $db->prepare('SELECT data, access FROM Sessions WHERE id = :id');
    if (!$sth->bindParam(':id', $id, PDO::PARAM_STR, 32)) {
      ZM\Error("Failed to bind param");
      if (!$sth->bindParam(':id', $id, PDO::PARAM_STR)) {
        ZM\Error("Failed to bind param");
      }
    }

    if ( $sth->execute() ) {
      if (( $row = $sth->fetch(PDO::FETCH_ASSOC) ) ) {
        $this->readId = $id;
        $this->readAccess = intval($row['access']);
        return $row['data'];
      } 
    }
    // Return an empty string
    return '';
  }
  public function write($id, $data) : bool {
    if (!zm_session_is_persistable()) return true;
    if (!($db = zmDbConnOrNull())) return false;
    // Create time stamp
    $access = time();

    $sth = $db->prepare('REPLACE INTO Sessions VALUES (:id, :access, :data)');

    $sth->bindParam(':id', $id, PDO::PARAM_STR, 32);
    $sth->bindParam(':access', $access, PDO::PARAM_INT);
    $sth->bindParam(':data', $data);

    return $sth->execute() ? true : false;
  }
  public function destroy($id) : bool {
    if (!($db = zmDbConnOrNull())) return false;
    $sth = $db->prepare('DELETE FROM Sessions WHERE Id = :id');
    $sth->bindParam(':id', $id, PDO::PARAM_STR, 32);
    return $sth->execute() ? true : false;
  }
  #[\ReturnTypeWillChange]
  public function gc($max) {
    if (!($db = zmDbConnOrNull())) return false;
    // Calculate what is to be deemed old
    $now = time();
    $old = $now - $max;
    ZM\Debug('doing session gc ' . $now . '-' . $max. '='.$old);

    // Two-phase delete: find expired ids via the access index (consistent read, no locks),
    // then delete by primary key so InnoDB only takes record locks on the matched rows
    // and not gap locks across the access range — avoids deadlocks with concurrent
    // REPLACE INTO Sessions on every authenticated request.
    $sel = $db->prepare('SELECT id FROM Sessions WHERE access < :old LIMIT 100');
    $sel->bindParam(':old', $old, PDO::PARAM_INT);
    if (!$sel->execute()) return false;
    $ids = $sel->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) return true;

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $del = $db->prepare("DELETE FROM Sessions WHERE id IN ($placeholders)");
    return $del->execute($ids) ? true : false;
  }
  // Whether $id names a stored session. With session.use_strict_mode (set in
  // zm_session_start()) PHP replaces an id that doesn't with a new one, so a
  // client can't choose its session id and nobody can plant one (session
  // fixation).
  public function validateId($id) : bool {
    if (!($db = zmDbConnOrNull())) return false;
    $sth = $db->prepare('SELECT 1 FROM Sessions WHERE id = :id');
    $sth->bindParam(':id', $id, PDO::PARAM_STR, 32);
    return $sth->execute() and ($sth->fetch() !== false);
  }
  // Called instead of write() when the session data didn't change.
  public function updateTimestamp($id, $data) : bool {
    if (($this->readId === $id) && ($this->readAccess !== null) && ((time() - $this->readAccess) < 60)) {
      return true;
    }
    return $this->write($id, $data);
  }
} # end class Session

$session = new ZMSessionHandler;
session_set_save_handler($session, true);
?>
