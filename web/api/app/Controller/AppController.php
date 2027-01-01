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
class AppController extends Controller {
  use CrudControllerTrait;

  public $components = [
    'RequestHandler',
    'Crud.Crud' => [
      # No Crud actions are mapped. CrudControllerTrait would otherwise answer any action a
      # controller does not define (Configs add, Controls add and edit, and keyvalue and
      # category everywhere) with a generic handler that applies none of the controller's
      # permission checks. A controller must implement each action itself.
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

    # For use throughout the app.
    global $user;
    # With authentication off, auth.php makes this one $user. The actions need it, and the
    # functions in auth.php, either way.
    global $defaultUser;
    # This will auto-login if username=&password= are set, or auth=
    require_once __DIR__ .'/../../../includes/auth.php';

    if ( ZM_OPT_USE_AUTH ) {

      if ( ZM_OPT_USE_LEGACY_API_AUTH or !strcasecmp($this->params->action, 'login') ) {
        # This is here because historically we allowed user=&pass= in the api. web-ui auth uses username=&password=
        $username = $this->request->query('user') ? $this->request->query('user') : $this->request->data('user');
        $password = $this->request->query('pass') ? $this->request->query('pass') : $this->request->data('pass');
        if ( $username and $password ) {
          $ret = validateUser($username, $password);
          $user = $ret[0];
          $retstatus = $ret[1];
          if ( !$user ) {
            throw new UnauthorizedException(__($retstatus));
            return;
          } 
          ZM\Debug("Login successful for user \"$username\"");
          $this->ownCredentials = true;
        }
      }

      if ( ZM_OPT_USE_LEGACY_API_AUTH ) {
        require_once __DIR__ .'/../../../includes/session.php';
        $stateful = $this->request->query('stateful') ? $this->request->query('stateful') : $this->request->data('stateful');
        if ( $stateful ) {
          zm_session_start();
          if ( $user ) {
            if ((!empty($username) and !empty($password))
                or empty($_SESSION['username']) or ($_SESSION['username'] !== $user['Username'])) {
              // The session takes on a user it did not hold: a password login, or a
              // stateful request with a token or an auth hash. A new session id, the
              // old session dropped, so an id planted in the client beforehand (any
              // anonymous request stores one) doesn't become this user's session
              // (session fixation).
              zm_session_regenerate_id_login();
            }
            $_SESSION['username'] = $user['Username'];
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

      # The actions read the global $user. auth.php runs inside this method, and an unset()
      # of $user there would leave this method with a variable of its own: a user for the
      # checks below, and none for the action, which takes that to mean authentication is off.
      $GLOBALS['user'] = $user;

      if ( $user and ( $user['APIEnabled'] != 1 ) ) {
        ZM\Error('API disabled for: '.$user['Username']);
        throw new UnauthorizedException(__('API disabled for: '.$user['Username']));
        $user = null;
      }

      // We need to reject methods that are not authenticated
      // besides login and logout
      if ( strcasecmp($this->params->action, 'logout') ) {
        if ( !( $user and $user['Username'] ) ) {
          throw new UnauthorizedException(__('Not Authenticated'));
          return;
        } else if ( !( $user and $user['Enabled'] ) ) {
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
  } # end function beforeFilter()

  # Throw if a web page on another site may have sent this request, unless it carried its
  # own credentials. Call it before changing anything. refs GHSA-cm32-7xgv-vp5r
  protected function requireOwnRequest() {
    require_once __DIR__ .'/../../../includes/Network.php';
    # Pages on our other servers may call us. Only the web UI has loaded the list.
    global $Servers;
    if ( !isset($Servers) ) {
      require_once __DIR__ .'/../../../includes/Server.php';
      $Servers = ZM\Server::find();
    }
    if ( mayBeForgedRequest($this->ownCredentials) ) {
      ZM\Warning('Refused an API request to '.$this->request->params['controller'].'/'.$this->request->params['action']
        .' that may have been sent by a page on another site');
      throw new ForbiddenException(__('Request may come from another site'));
    }
  }

  # Monitor columns that hold, or can hold, camera credentials.
  protected function monitorCredentialColumns() {
    return array('User', 'Pass', 'ONVIF_Username', 'ONVIF_Password', 'Host', 'Path', 'SecondPath', 'ONVIF_URL', 'ControlAddress', 'ControlDevice');
  }

  # A Monitor row as this user may have it: camera credentials are for users who can
  # edit the monitor. There is no $user when authentication is off.
  protected function hideCredentials($row) {
    global $user;
    if (!is_array($row) or !$user) return $row;
    if (!empty($row['Id']) and canEdit('Monitors', $row['Id'])) return $row;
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
}
