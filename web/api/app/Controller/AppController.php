<?php
/**
 * Application level Controller
 *
 * This file is application-wide controller file. You can put all
 * application-wide controller-related methods here.
 *
 * CakePHP(tm) : Rapid Development Framework (https://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright     Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 * @link          https://cakephp.org CakePHP(tm) Project
 * @package       app.Controller
 * @since         CakePHP(tm) v 0.2.9
 * @license       https://www.opensource.org/licenses/mit-license.php MIT License
 */
App::uses('Controller', 'Controller');
require_once __DIR__ .'/../../../includes/log_redact.php';
App::uses('CrudControllerTrait', 'Crud.Lib');

/**
 * Application Controller
 *
 * Add your application-wide methods in the class below, your controllers
 * will inherit them.
 *
 * @package           app.Controller
 * @link              https://book.cakephp.org/2.0/en/controllers.html#the-app-controller
 */
// Cake and the controllers set components such as $this->FilterComponent as properties; PHP 8.2 deprecates that.
#[\AllowDynamicProperties]
class AppController extends Controller {
  use CrudControllerTrait;

  public $components = [
    'RequestHandler',
    'Crud.Crud' => [
      # No Crud actions are mapped. CrudControllerTrait would otherwise answer any action a
      # controller does not define (view, add, edit, keyvalue, ...) with a generic handler
      # that applies none of the controller's permission or per-monitor checks, e.g.
      # zones/view/<id> returned any zone. A controller must implement each action itself.
      'actions' => [],
      'listeners' => ['Api', 'ApiTransformation']
    #],
    #'DebugKit.Toolbar' => [
    #  'bootstrap' => true, 'routes' => true
    ]
  ];

  # Whether this request carried a password or a token that was checked. A page on another
  # site doesn't know one, whereas the browser adds the web server's login to any request.
  private $ownCredentials = false;

  // Global beforeFilter function
  //Zoneminder sets the username session variable
  // to the logged in user. If this variable is set
  // then you are logged in
  // its pretty simple to extend this to also check
  // for role and deny API access in future 
  // Also checking to do this only if ZM_OPT_USE_AUTH is on
  public function beforeFilter() {
    // Crud's ApiListener registers its exception renderer for API requests when
    // the component starts; use ours, which keeps internals out of 5xx bodies.
    if ( Configure::read('Exception.renderer') == 'Crud.CrudExceptionRenderer' ) {
      Configure::write('Exception.renderer', 'ZmExceptionRenderer');
    }
    if ( ! ZM_OPT_USE_API ) {
      throw new UnauthorizedException(__('API Disabled'));
      return; 
    } 

    # RequestHandler only decodes a JSON body in its startup(), which runs after this
    # filter, so the user=/pass= read below would find the data empty. Decode it now;
    # startup() then sets the same data again.
    if ( empty($this->request->data) and $this->RequestHandler->requestedWith('json') ) {
      $this->request->data = (array)$this->request->input('json_decode', true);
    }

    # For use throughout the app. If not logged in, this will be null.
    global $user;
    require_once __DIR__ .'/../../../includes/auth.php';
    # This will auto-login if username=&password= are set, or auth=
    zm_authenticate_request();
   
    if ( ZM_OPT_USE_AUTH ) {
      if ( ZM_OPT_USE_LEGACY_API_AUTH or !strcasecmp($this->params->action, 'login') ) {
        # This is here because historically we allowed user=&pass= in the api. web-ui auth uses username=&password=
        $username = $this->request->query('user') ? $this->request->query('user') : $this->request->data('user');
        $password = $this->request->query('pass') ? $this->request->query('pass') : $this->request->data('pass');
        if ( is_string($username) and is_string($password) and $username and $password ) {
          $ret = validateUser($username, $password);
          $user = $ret[0];
          $retstatus = $ret[1];
          if ( !$user ) {
            throw new UnauthorizedException(__($retstatus));
            return;
          } 
          ZM\Debug("Login successful for user \"$username\"");
          $this->ownCredentials = true;
          migrateHash($username, $password);
        }
      }

      if ( ZM_OPT_USE_LEGACY_API_AUTH ) {
        require_once __DIR__ .'/../../../includes/session.php';
        $stateful = $this->request->query('stateful') ? $this->request->query('stateful') : $this->request->data('stateful');
        if ( $stateful ) {
          // zm_session_start() already populates $_SESSION['remoteAddr'] from
          // getRemoteAddr() (X-Forwarded-For via a trusted proxy), matching what
          // getAuthUser() uses for validation. Don't overwrite it with bare
          // REMOTE_ADDR here — that bound the hash to the proxy IP and broke
          // validation behind a reverse proxy.
          zm_session_start();
          if ($user) {
            if ((!empty($username) and !empty($password))
                or empty($_SESSION['username']) or $_SESSION['username'] !== $user->Username()) {
              // The session takes on a user it did not hold: a password login, or a
              // stateful request with a token or an auth hash. A new session id, the
              // old session dropped, so an id planted in the client beforehand (any
              // anonymous request stores one) doesn't become this user's session
              // (session fixation). This also stores the session.
              zm_session_regenerate_id_login();
            } else {
              // The session already is this user's: keep it, and store it even though
              // this request arrived without a cookie.
              zm_session_persist();
            }
            $_SESSION['username'] = $user->Username();
            // Remember the password hash so a password change ends this session,
            // as it does for the web login (userFromSession()).
            if (ZM_AUTH_TYPE == 'builtin') $_SESSION['passwordHash'] = $user->Password();
            // No password in the session: zmu gets a token (zmuCredentials()).
            generateAuthHash(ZM_AUTH_HASH_IPS);
          }
          session_write_close();
        } else if ( isset($_COOKIE['ZMSESSID']) and !$user ) {
          # Have a cookie set, try to load user by session
          if ( ! is_session_started() )
            zm_session_start();

          $user = userFromSession();
          session_write_close();
        }
      }

      # NON LEGACY, token based access
      $token = $this->request->query('token') ? $this->request->query('token') : $this->request->data('token');
      if ( $token ) {
        // if you pass a token to login, we should only allow
        // refresh tokens to regenerate new access and refresh tokens
        if ( !strcasecmp($this->params->action, 'login') ) {
          $only_allow_token_type = 'refresh';
        } else {
          // for any other methods, don't allow refresh tokens
          // they are supposed to be infrequently used for security
          // purposes
          $only_allow_token_type = 'access';
        }
        $ret = validateToken($token, $only_allow_token_type, true);
        $user = $ret[0];
        $retstatus = $ret[1];
        if ( !$user ) {
          throw new UnauthorizedException(__($retstatus));
          return;
        } 
        $this->ownCredentials = true;
      } # end if token

      // We need to reject methods that are not authenticated
      // besides login and logout
      if ( strcasecmp($this->params->action, 'logout') ) {
        if ( !( $user and $user->Username() ) ) {
          throw new UnauthorizedException(__('Not Authenticated'));
          return;
        } else if ( !( $user and $user->Enabled() ) ) {
          throw new UnauthorizedException(__('User is not enabled'));
          return;
        }
      } # end if ! login or logout

    } # end if ZM_OPT_AUTH

    # Actions that change something for a GET call requireOwnRequest() themselves.
    if ( !$this->request->is(array('get', 'head', 'options')) ) {
      $this->requireOwnRequest();
    }

    // make sure populated user object has APIs enabled

    $origin = corsAllowedOrigin();
    if ($origin !== '') {
      ZM\Debug('Setting Access-Control-Allow-Origin from '.$origin);
      $this->response->header('Access-Control-Allow-Origin: ' . $origin);
      $this->response->header('Access-Control-Allow-Credentials: true');
      $this->response->header('Access-Control-Allow-Headers: x-requested-with,x-request');
    }

  } # end function beforeFilter()

  # Throw if a web page on another site may have sent this request, unless it carried its
  # own credentials. Call it before changing anything. refs GHSA-cm32-7xgv-vp5r
  protected function requireOwnRequest() {
    require_once __DIR__ .'/../../../includes/Network.php';
    if ( mayBeForgedRequest($this->ownCredentials) ) {
      ZM\Warning('Refused an API request to '.$this->request->params['controller'].'/'.$this->request->params['action']
        .' that may have been sent by a page on another site');
      throw new ForbiddenException(__('Request may come from another site'));
    }
  }

  # The Url of an s3fs storage area holds the access key and secret: keep them for users who can edit System.
  protected function hideStorageSecrets($row) {
    global $user;
    if (!is_array($row) or empty($row['Url'])) return $row;
    if (!$user or $user->canEdit('System')) return $row;
    $row['Url'] = ZM\removeUserinfo($row['Url']);
    return $row;
  }

  # Model::save() takes the record id from a primary key in the data it is given, so an
  # edit authorized for the id in the URL could otherwise write to whichever id the request
  # body names. Drop any primary key from the request data and pin the model to $id.
  protected function pinRequestId($model, $id) {
    $alias = $model->alias;
    $key = $model->primaryKey;
    if (isset($this->request->data[$alias]) and is_array($this->request->data[$alias])) {
      unset($this->request->data[$alias][$key]);
    }
    unset($this->request->data[$key]);
    $model->id = $id;
  }

  # A find() condition limiting $field to the monitors the user may view: empty when the user
  # is not restricted, and matching nothing when the user may view no monitor at all.
  protected function viewableMonitorCondition($field) {
    global $user;
    if (!$user or !$user->unviewableMonitorIds()) return array();
    $ids = $user->viewableMonitorIds();
    return array($field => count($ids) ? $ids : array(0));
  }

  # Monitor columns that hold, or can hold, camera credentials.
  protected function monitorCredentialColumns() {
    return array('User', 'Pass', 'ONVIF_Username', 'ONVIF_Password', 'Host', 'Path', 'SecondPath', 'ONVIF_URL', 'ControlAddress', 'ControlDevice');
  }

  # Camera credentials are for users who can edit the monitor.
  protected function hideCredentials($row, $zm_monitor) {
    if ($zm_monitor->canEdit()) return $row;
    foreach (array('User', 'Pass', 'ONVIF_Username', 'ONVIF_Password', 'ControlDevice') as $field) {
      if (isset($row[$field])) $row[$field] = '';
    }
    foreach (array('Host', 'Path', 'SecondPath', 'ONVIF_URL', 'ControlAddress') as $field) {
      if (empty($row[$field])) continue;
      # removeUrlCredentials() takes user:password@ (a password may hold a raw /, ? or #)
      # and credentials given as parameters (?user=..&pwd=..); the second pass
      # takes a user name without a password and no scheme.
      $row[$field] = preg_replace('#^([a-z][a-z0-9+.-]*://)?[^/?\#]*@#i', '$1', ZM\removeUrlCredentials($row[$field]));
    }
    return $row;
  }

  # hideCredentials() for a Monitor row read through an association.
  protected function hideRowCredentials($row) {
    if (!is_array($row) or !isset($row['Id'])) return $row;
    require_once __DIR__ .'/../../../includes/Monitor.php';
    return $this->hideCredentials($row, new ZM\Monitor($row));
  }

  # A field from the request data, or null, read the way Model::set() will save it: from
  # Model[field] when the request has a non-empty Model entry, otherwise from the bare field.
  # Reading Model[field] whenever Model was an array let {"Monitor":[],"EventEndCommand":"x"}
  # pass a check that found no value while save() stored x. refs GHSA-fp33-8fx5-4j6c
  protected function requestField($alias, $field) {
    $data = $this->request->data;
    if (!empty($data[$alias])) {
      $data = is_array($data[$alias]) ? $data[$alias] : array();
    }
    return isset($data[$field]) ? $data[$field] : null;
  }

  # Whether the request data has the field at all, a null value included, read the same
  # way as requestField(). save() stores a null it is given, so a check that only looks at
  # requestField() treats {"ParentId":null} as no change while save() clears the column.
  protected function requestHasField($alias, $field) {
    $data = $this->request->data;
    if (!empty($data[$alias])) {
      $data = is_array($data[$alias]) ? $data[$alias] : array();
    }
    return is_array($data) and array_key_exists($field, $data);
  }

  # The password sent with the request, from pass or password in the query or the body.
  # A password of "0" is a password: only a missing or empty one is not.
  protected function requestPassword() {
    foreach (array(array('query', 'pass'), array('data', 'pass'), array('query', 'password'), array('data', 'password')) as $source) {
      $value = $this->request->{$source[0]}($source[1]);
      if (is_string($value) && $value !== '') return $value;
    }
    return null;
  }

  # Throw unless the user may view monitor $monitorId.
  protected function requireMonitorView($monitorId) {
    require_once __DIR__ .'/../../../includes/Monitor.php';
    $monitor = new ZM\Monitor($monitorId);
    if (!$monitor->Id()) {
      throw new NotFoundException(__('Invalid monitor'));
    }
    if (!$monitor->canView()) {
      throw new UnauthorizedException(__('Insufficient Privileges'));
    }
  }

  # Throw unless the user may edit monitor $monitorId.
  protected function requireMonitorEdit($monitorId) {
    require_once __DIR__ .'/../../../includes/Monitor.php';
    $monitor = new ZM\Monitor($monitorId);
    if (!$monitor->Id()) {
      throw new NotFoundException(__('Invalid monitor'));
    }
    if (!$monitor->canEdit()) {
      throw new UnauthorizedException(__('Insufficient Privileges'));
    }
  }

  # The ids of the $assoc records a save of the request links to $alias through its HABTM
  # association, read the way Model::save() reads them, or null when the save leaves the links
  # alone. Model::set() skips a non-array $assoc entry; save() takes $assoc[$assoc] when present,
  # else $assoc, and replaces all links with it. $alias[EventIds]-style fields are not saved
  # (add() copies them to $assoc first). The entry is rewritten to the plain list returned, so a
  # row given as a join record, which save() would store as given, can only link the id checked.
  # An entry that is no id, such as a name, is skipped; with $refuseNonIds it is a 400 instead, so
  # an edit does not answer Saved after replacing every link with an empty list.
  protected function requestAssociatedIds($alias, $assoc, $refuseNonIds = false) {
    if (!isset($this->request->data[$assoc])) return null;
    $rows = $this->request->data[$assoc];
    if (!is_array($rows)) {
      unset($this->request->data[$assoc]);
      return null;
    }
    if (isset($rows[$assoc])) $rows = $rows[$assoc];
    $habtm = $this->{$alias}->hasAndBelongsToMany[$assoc];
    $key = $habtm['associationForeignKey'];
    $foreignKey = isset($habtm['foreignKey']) ? $habtm['foreignKey'] : null;
    $ids = array();
    foreach ((array)$rows as $row) {
      if (is_array($row)) {
        # A record read back from the API is the associated record itself (Id), not a join row.
        if (isset($row[$key])) $row = $row[$key];
        else if (isset($row['Id']) && !isset($row[$foreignKey])) $row = $row['Id'];
        else $row = null;
      }
      if (is_numeric($row)) $ids[] = intval($row);
      else if ($refuseNonIds and is_scalar($row) and $row !== '') {
        throw new BadRequestException(__('%s must be a list of ids', $assoc));
      }
    }
    $this->request->data[$assoc] = array($assoc => $ids);
    return $ids;
  }

  # The event list to save for record $id of $table, from the $eventIds an edit asks for: saving
  # replaces all of the record's links, so its links to events the user may not view, which the
  # API does not show them, are kept. Throw unless the user may view every event in $eventIds.
  # Links to events that no longer exist are dropped.
  protected function eventLinksToSave($table, $key, $id, $eventIds) {
    $this->requireEventsView($eventIds);
    $oldIds = dbFetchAll('SELECT `EventId` FROM `'.$table.'` WHERE `'.$key.'`=?', 'EventId', array($id));
    foreach (array_diff($oldIds, $eventIds) as $eventId) {
      $event = new ZM\Event($eventId);
      if ($event->Id() and !$event->canView()) $eventIds[] = intval($eventId);
    }
    return $eventIds;
  }

  # Throw unless the user may view every event in $eventIds, which includes its monitor.
  protected function requireEventsView($eventIds) {
    require_once __DIR__ .'/../../../includes/Event.php';
    foreach (array_unique($eventIds) as $eventId) {
      $event = new ZM\Event($eventId);
      if (!$event->Id()) {
        throw new NotFoundException(__('Invalid event'));
      }
      if (!$event->canView()) {
        throw new UnauthorizedException(__('Insufficient Privileges'));
      }
    }
  }

  # Throw unless the user may edit every event in $eventIds, which includes its monitor.
  protected function requireEventsEdit($eventIds) {
    require_once __DIR__ .'/../../../includes/Event.php';
    foreach (array_unique($eventIds) as $eventId) {
      $event = new ZM\Event($eventId);
      if (!$event->Id()) {
        throw new NotFoundException(__('Invalid event'));
      }
      if (!$event->canEdit()) {
        throw new UnauthorizedException(__('Insufficient Privileges'));
      }
    }
  }

  # Drop the events on monitors the user may not view from a row's contained Event list.
  protected function filterContainedEvents($row, $key = 'Event') {
    $condition = $this->viewableMonitorCondition('MonitorId');
    if (!count($condition) or !isset($row[$key])) return $row;
    $allowed = $condition['MonitorId'];
    $row[$key] = array_values(array_filter($row[$key], function($event) use ($allowed) {
      return isset($event['MonitorId']) and in_array($event['MonitorId'], $allowed);
    }));
    return $row;
  }

  # Paginator uses sort as an array key and lowercases direction, so a list for either, from the
  # query string or a named parameter, is a TypeError.
  protected function requireScalarSort() {
    foreach (array($this->request->params['named'], $this->request->query) as $params) {
      foreach (array('sort', 'direction') as $key) {
        if (isset($params[$key]) and !is_string($params[$key])) {
          throw new BadRequestException($key.' must be a single value');
        }
      }
    }
  }
}
