<?php
App::uses('AppController', 'Controller');
/**
 * Monitors Controller
 *
 * @property Monitor $Monitor
 * @property PaginatorComponent $Paginator
 */
class MonitorsController extends AppController {

/**
 * @var array
 */
  public $components = array('Paginator', 'RequestHandler');

  public function beforeRender() {
    $this->set($this->Monitor->enumValues());
  }

  public function beforeFilter() {
    parent::beforeFilter();
  }

/**
 * index method
 *
 * @return void
 */
  public function index() {
    $this->Monitor->recursive = 0;

    $this->FilterComponent = $this->Components->load('Filter');
    // The columns of Monitors and of the tables find() joins at recursive 0
    // (hasOne, belongsTo), plus GroupId, served by the Groups_Monitors join
    // below. Anything else would reach MySQL as an unknown column and come
    // back as a 500.
    $fields = array('Monitor' => array_keys($this->Monitor->schema()));
    if (!$this->canQueryCredentials($this->Monitor->find('list', array('fields' => array('Id', 'Id'), 'conditions' => array('Monitor.Deleted' => 0))))) {
      $fields['Monitor'] = array_values(array_diff($fields['Monitor'], $this->monitorCredentialColumns()));
    }
    foreach (array_merge(array_keys($this->Monitor->hasOne), array_keys($this->Monitor->belongsTo)) as $alias) {
      $fields[$alias] = array_keys($this->Monitor->{$alias}->schema());
    }
    if ($this->request->params['named']) {
      $filter_params = $this->request->params['named'];
    } else {
      // The query string filters like the equivalent named parameters, so
      // /monitors.json?Enabled=1 is no longer ignored. The API client sends its
      // credentials and transport keys alongside them; those are not fields.
      $filter_params = $this->request->query;
      foreach (array('token', 'auth', 'user', 'pass', 'username', 'password', 'stateful', 'url', 'ext') as $transport) {
        unset($filter_params[$transport]);
      }
      // Keys that cannot be a field, such as a client's _=<time> cache buster,
      // were always ignored here, so keep ignoring them.
      foreach (array_keys($filter_params) as $key) {
        if (!preg_match('/^[A-Za-z]/', (string)$key)) unset($filter_params[$key]);
      }
    }
    $named = $this->FilterComponent->qualifyFields($filter_params, $fields, array('GroupId'));
    $conditions = $this->FilterComponent->buildFilter($named);

    $filters_deleted = false;
    foreach (array_keys($filter_params) as $attribute) {
      if (preg_match('/^(Monitor\.)?Deleted\b/i', trim($attribute))) $filters_deleted = true;
    }
    if (!$filters_deleted) {
      $conditions[] = array('Monitor.Deleted' => 0);
    }

    // Only join Groups_Monitors when the request actually filters by group, so
    // a bare GroupId named param can resolve against that table. Joining it
    // unconditionally multiplied rows for monitors in multiple groups, which we
    // used to collapse with GROUP BY `Monitor`.`Id`. That GROUP BY fails under
    // ONLY_FULL_GROUP_BY on engines without functional-dependency detection
    // (e.g. MariaDB), which rejects the non-grouped SELECT columns. Refs #3633.
    $group_filter = false;
    foreach ($conditions as $key => $value) {
      if (strpos((string)$key, 'GroupId') !== false) { $group_filter = true; break; }
      if (is_array($value)) {
        foreach ($value as $sub_key => $sub_value) {
          if (strpos((string)$sub_key, 'GroupId') !== false) { $group_filter = true; break 2; }
        }
      }
    }

    $find_array = array(
      'conditions' => &$conditions,
      'contain'    => array('Group'),
    );
    // sort and direction are taken out of the filter above, so apply them here
    $sort = isset($this->request->params['named']['sort']) ? $this->request->params['named']['sort'] : $this->request->query('sort');
    if ($sort !== null) {
      $direction = isset($this->request->params['named']['direction']) ? $this->request->params['named']['direction'] : $this->request->query('direction');
      $sortable = array_keys($this->Monitor->schema());
      if (is_string($sort) and in_array($sort, $this->monitorCredentialColumns(), true)
        and !$this->canQueryCredentials($this->Monitor->find('list', array('fields' => array('Id', 'Id'), 'conditions' => array('Monitor.Deleted' => 0))))) {
        $sortable = array_diff($sortable, $this->monitorCredentialColumns());
      }
      if (!is_string($sort) or !in_array($sort, $sortable, true)) {
        throw new BadRequestException('Unknown sort field');
      }
      if ($direction === null) $direction = 'asc';
      if (!is_string($direction) or !in_array(strtolower($direction), array('asc', 'desc'), true)) {
        throw new BadRequestException('direction must be asc or desc');
      }
      $find_array['order'] = array('Monitor.'.$sort => strtolower($direction));
    }
    if ($group_filter) {
      $find_array['joins'] = array(
        array(
          'table' => 'Groups_Monitors',
          'type'  => 'left',
          'conditions' => array(
            'Groups_Monitors.MonitorId = Monitor.Id',
          ),
        ),
      );
    }

    $monitors = $this->Monitor->find('all', $find_array);
    $allowed_monitors = [];
    $seen_monitor_ids = [];
    require_once __DIR__ .'/../../../includes/Monitor.php';
    foreach ($monitors as $m) {
      // A monitor matching multiple GroupId values appears once per match;
      // collapse those here rather than with a GROUP BY (see note above).
      $monitor_id = $m['Monitor']['Id'];
      if (isset($seen_monitor_ids[$monitor_id])) continue;
      $seen_monitor_ids[$monitor_id] = true;
      $monitor = new ZM\Monitor($m['Monitor']);
      if (!$monitor->canView()) continue;
      $m['Monitor'] = $this->hideCredentials($m['Monitor'], $monitor);
      array_push($allowed_monitors, $m);
    }
    $this->set(array(
          'monitors' => $allowed_monitors,
          '_serialize' => array('monitors')
          ));
  }

/**
 * view method
 *
 * @throws NotFoundException
 * @param string $id
 * @return void
 */
  public function view($id = null) {
    $this->Monitor->recursive = 0;
    if (!$this->Monitor->exists($id)) {
      throw new NotFoundException(__('Invalid monitor'));
    }
    
    require_once __DIR__ .'/../../../includes/Monitor.php';
    $options = array('conditions' => array( array('Monitor.'.$this->Monitor->primaryKey => $id)));
    $monitor = $this->Monitor->find('first', $options);
    $zm_monitor = new ZM\Monitor($monitor['Monitor']);
    if (!$zm_monitor->canView()) {
      throw new UnauthorizedException(__('Insufficient Privileges'));
      return;
    }

    if ($zm_monitor->JanusEnabled()) {
      $monitor['Monitor']['Janus_Pin'] = $zm_monitor->Janus_Pin();
    }
    $monitor['Monitor'] = $this->hideCredentials($monitor['Monitor'], $zm_monitor);
    $this->set(array(
      'monitor' => $monitor,
      '_serialize' => array('monitor')
    ));
  }

  // A filter or sort on a credential column would let a user probe values the
  // response hides, so only a user who can edit every monitor they can view may.
  private function canQueryCredentials($monitorIds) {
    global $user;
    if (!$user) return false;
    foreach ($monitorIds as $id) {
      if (visibleMonitor($id) and !editableMonitor($id)) return false;
    }
    return true;
  }

/**
 * add method
 *
 * @return void
 */
  // The EventStartCommand / EventEndCommand values the request supplies, if any.
  private function requestCommandFields() {
    require_once __DIR__ .'/../../../includes/Monitor.php';
    $fields = array();
    foreach (ZM\Monitor::$commandFields as $field) {
      if ($this->requestHasField('Monitor', $field)) $fields[$field] = $this->requestField('Monitor', $field);
    }
    return $fields;
  }

  public function add() {
    if ( !$this->request->is('post') ) {
      throw new BadRequestException(__('Invalid method. Should be post'));
      return;
    }

    global $user;
    $canAdd = (!$user) || ($user->canEdit('System') || $user->canCreate('Monitors') );
    if ( !$canAdd ) {
      throw new UnauthorizedException(__('Insufficient privileges'));
      return;
    }
    // Before the command check: taking the Id out can leave the Monitor entry empty, and save()
    // then reads the bare top level fields, which the check had not looked at.
    $this->pinRequestId($this->Monitor, null);
    // A new monitor's command fields start empty, so any value is a change.
    require_once __DIR__ .'/../../../includes/Monitor.php';
    $new_monitor = new ZM\Monitor();
    if (count($new_monitor->commandFieldChangesNotAllowed($this->requestCommandFields()))) {
      throw new UnauthorizedException(__('Setting the event commands requires System edit permission'));
    }
    $this->Monitor->create();
    $id = null;
    if ($this->Monitor->save($this->request->data) ) {
      require_once __DIR__ .'/../../../includes/Zone.php';
      $zone = new ZM\Zone();
      $zone->save(array('MonitorId'=>$this->Monitor->id, 'Name'=>'All',
        'Units'=>'Percent',
        'Coords'=>'0.00,0.00 100.00,0.00 100.00,100.00 0.00,100.00',
        'Area'=>10000,
        'MinAlarmPixels'=>0.05,
        'MaxAlarmPixels'=>75,
        'MinFilterPixels'=>0.05,
        'MaxFilterPixels'=>75,
        'MinBlobPixels'=>0.05
      ));
      $saved = new ZM\Monitor($this->Monitor->find('first', array(
        'conditions' => array('Id' => $this->Monitor->id)
      ))['Monitor']);
      if ($saved->Capturing() != 'None' and $saved->Type() != 'WebSite') {
        $saved->zmcControl('start');
        if ($saved->Controllable()) {
          $saved->sendControlCommand('start');
        }
        $saved->zmtrackControl('start');
      }
      //return $this->flash(__('The monitor has been saved.'), array('action' => 'index'));
      $message = 'Saved';
      $id = $this->Monitor->id;
    } else {
      $message = $this->Monitor->validationErrors ? $this->Monitor->validationErrors : 'Error';
      $this->response->statusCode(400);
    }
    $this->set(array(
      'message' => $message,
      'id' => $id,
      '_serialize' => array('message', 'id')
    ));
  }

/**
 * edit method
 *
 * @throws NotFoundException
 * @param string $id
 * @return void
 */
  public function edit($id = null) {
    $this->Monitor->id = $id;

    if ( !$this->Monitor->exists($id) ) {
      throw new NotFoundException(__('Invalid monitor'));
    }

    $monitor = $this->Monitor->find('first', array(
      'conditions' => array('Id' => $id)
    ))['Monitor'];
    require_once __DIR__ .'/../../../includes/Monitor.php';
    $zm_monitor = new ZM\Monitor($monitor);
    if (!$zm_monitor->canEdit()) {
      throw new UnauthorizedException(__('Insufficient Privileges'));
      return;
    }

    $message = '';
    if ($this->request->is(array('post', 'put'))) {
      $this->pinRequestId($this->Monitor, $id);
      // After the Id is out, as in add().
      if (count($zm_monitor->commandFieldChangesNotAllowed($this->requestCommandFields()))) {
        throw new UnauthorizedException(__('Changing the event commands requires System edit permission'));
      }
      # A Group list read back from the API is the associated rows (Id), which save() cannot
      # read as a join; leave it unchanged rather than clearing every Groups_Monitors row.
      $this->requestAssociatedIds('Monitor', 'Group', true);
      if ($this->Monitor->save($this->request->data)) {
        $message = 'Saved';

        $savedRow = $this->Monitor->find('first', array(
          'conditions' => array('Id' => $id)
        ))['Monitor'];
        $this->resizeZones($id, $monitor, $savedRow);

        // Restart the daemons the way the console's save does
        // (includes/actions/monitor.php): zmc, and the control server of a
        // controllable monitor, which otherwise keeps the ControlAddress,
        // ControlDevice and Control it read when it started. ZM\Monitor sends
        // the commands to the monitor's own server in a multi-server setup.
        // Stopped with the old row, started with the saved one.
        if ($zm_monitor->Type() != 'WebSite') {
          $zm_monitor->zmcControl('stop');
          if ($zm_monitor->Controllable()) {
            $zm_monitor->sendControlCommand('stop');
          }
        }
        $saved = new ZM\Monitor($savedRow);
        if ($saved->Capturing() != 'None' and $saved->Type() != 'WebSite' and !$saved->Deleted()) {
          $saved->zmcControl('start');
          if ($saved->Controllable()) {
            $saved->sendControlCommand('start');
          }
          $saved->zmtrackControl('start');
        }
      } else {
        $this->response->statusCode(400);
        $message = 'Error ' . print_r($this->Monitor->validationErrors, true);
      }
    } else {
      throw new BadRequestException(__('Invalid method. Should be post or put'));
    }

    $this->set(array(
      'message' => $message,
      '_serialize' => array('message')
    ));

  } // end function edit

  // Keep a monitor's zones on the same part of the picture when its Width or Height change,
  // as the console's save does (includes/actions/monitor.php): swap x and y when the size is
  // rotated, rescale the pixel thresholds of a zone that is not in percent, and turn a legacy
  // pixel zone (integer coordinates, which zmc reads as pixels of the old size) into percent.
  private function resizeZones($id, $old, $new) {
    // An old size of 0 was automatic, so the picture was the last size zmc saw. A new size of 0
    // is automatic from now on: zmc changes it, and only percentages follow that.
    $auto = (!intval($old['Width']) or !intval($old['Height']));
    $oldW = intval($old[$auto ? 'LastWidth' : 'Width']);
    $oldH = intval($old[$auto ? 'LastHeight' : 'Height']);
    $newW = intval($new['Width']);
    $newH = intval($new['Height']);
    if (($old['Width'] == $newW and $old['Height'] == $newH) or $oldW <= 0 or $oldH <= 0) return;
    require_once __DIR__ .'/../../../includes/functions.php';
    require_once __DIR__ .'/../../../includes/Zone.php';

    $fields = array('MinAlarmPixels', 'MaxAlarmPixels', 'MinFilterPixels', 'MaxFilterPixels', 'MinBlobPixels', 'MaxBlobPixels');
    $rotated = ($newW == $oldH and $newH == $oldW);
    $oldA = $oldW * $oldH;
    $newA = $newW * $newH;
    foreach (ZM\Zone::find(array('MonitorId' => $id)) as $zone) {
      $row = array('Coords' => $zone->Coords(), 'Units' => $zone->Units());
      foreach ($fields as $field) $row[$field] = $zone->$field();
      $current = array_merge($row, array('Area' => $zone->Area()));
      $points = coordsToPoints($row['Coords']);
      if (!$points or count($points) < 3) continue;

      $changes = array();
      $legacyPixels = strpos($row['Coords'], '.') === false;
      if ($legacyPixels) {
        convertPixelPointsToPercent($points, $oldW, $oldH, true);
        convertZoneThresholdsToPercent($row, getPolyArea($points) / 10000.0 * $oldA, true);
        foreach ($fields as $field) $changes[$field] = $row[$field];
        $changes['Units'] = 'Percent';
      } else if (!$rotated and $newA > 0 and $row['Units'] != 'Percent') {
        foreach ($fields as $field) {
          if ($row[$field] === null) continue;
          $changes[$field] = intval(round(($row[$field]*$newA)/$oldA));
        }
      }
      if ($rotated) {
        foreach ($points as &$point) {
          $x = $point['x'];
          $point['x'] = $point['y'];
          $point['y'] = $x;
        }
        unset($point);
      }
      if ($legacyPixels or $rotated) {
        $changes['Coords'] = pointsToCoords($points);
        $changes['Area'] = getPolyArea($points);
      }
      $changes = array_diff_assoc($changes, $current);
      if (count($changes)) $zone->save($changes);
    } # end foreach zone
  } # end function resizeZones

/**
 * delete method
 *
 * @throws NotFoundException
 * @param string $id
 * @return void
 */
  public function delete($id = null) {
    $this->Monitor->id = $id;
    if ( !$this->Monitor->exists() ) {
      throw new NotFoundException(__('Invalid monitor'));
    }
    global $user;
    $canEdit = (!$user) || ($user->canEdit('System'));
    if ( !$canEdit ) {
      throw new UnauthorizedException(__('Insufficient privileges'));
      return;
    }
    $this->request->allowMethod('post', 'delete');

    // Delete the way the console does: ZM\Monitor::delete() stops zmc and
    // zmcontrol and marks the monitor Deleted. A hard delete of the row left
    // its events pointing at a monitor that no longer exists.
    require_once __DIR__ .'/../../../includes/Monitor.php';
    $monitor = new ZM\Monitor($id);
    // Already deleted: the row stays for an undelete, but there is nothing left to delete.
    // Its zones stay with it, as in the console.
    if ( $monitor->Deleted() ) {
      throw new NotFoundException(__('Invalid monitor'));
    }
    if ( $monitor->delete() ) {
      $this->set(array(
        'message' => 'Deleted',
        '_serialize' => array('message'),
      ));
      return;
    } else {
      throw new InternalErrorException(__('The monitor could not be deleted.'));
    }
  }

  public function sourceTypes() {
    $sourceTypes = $this->Monitor->query('describe Monitors Type;');

    preg_match('/^enum\((.*)\)$/', $sourceTypes[0]['COLUMNS']['Type'], $matches);
    foreach( explode(',', $matches[1]) as $value ) {
      $enum[] = trim( $value, "'" );
    }

    $this->set(array(
      'sourceTypes' => $enum,
      '_serialize' => array('sourceTypes')
    ));
  }

  // The cause given to alarm on, as zmu records it: letters, digits, spaces and plain
  // punctuation only, at most 31 bytes (the size of the shared trigger_cause field), cut on
  // a character boundary. The cause is stored as the event's Cause and in its Notes, so it
  // is kept to plain text: markup, quotes, backslashes and control characters are dropped.
  // Returns '' when nothing usable is left, which keeps the default "Forced Web".
  private function alarmCause($cause) {
    if (!is_string($cause)) return '';
    // Fails (null) on invalid UTF-8
    $cause = preg_replace('/[^\p{L}\p{M}\p{N} _.,:;!?()\[\]\/+#@%=-]+/u', '', $cause);
    if ($cause === null) return '';
    $cause = trim(preg_replace('/ {2,}/', ' ', $cause));
    $cut = '';
    foreach (preg_split('//u', $cause, -1, PREG_SPLIT_NO_EMPTY) as $char) {
      if (strlen($cut) + strlen($char) > 31) break;
      $cut .= $char;
    }
    return rtrim($cut);
  }

  // arm/disarm alarms
  // expected format: http(s):/portal-api-url/monitors/alarm/id:M/command:C.json
  // where M=monitorId
  // where C=on|off|status|disable
  // command:on takes an optional cause (query or POST data), recorded on the event in
  // place of "Forced Web" after alarmCause() has filtered it
  public function alarm() {
    $id = $this->request->params['named']['id'];
    if ( !$this->Monitor->exists($id) ) {
      throw new NotFoundException(__('Invalid monitor'));
    }
    require_once __DIR__ .'/../../../includes/Monitor.php';
    if ( (new ZM\Monitor($id))->Deleted() ) {
      throw new NotFoundException(__('Invalid monitor'));
    }

    $cmd = strtolower($this->request->params['named']['command']);
    switch ($cmd) {
      case 'on':
        $q = '-a';
        $verbose = '-v';
        // Read cause from the query string, falling back to POST data. Compare to
        // null rather than testing truthiness so a literal "0" is not discarded.
        $cause_raw = $this->request->query('cause');
        if ($cause_raw === null) $cause_raw = $this->request->data('cause');
        $cause = $this->alarmCause($cause_raw);
        if ($cause !== '') {
          // Wrap in single quotes with POSIX quote escaping rather than
          // escapeshellarg(), which drops bytes that are invalid in the server's
          // locale and so mangles a UTF-8 cause under a C/POSIX locale. This stays
          // safe independently of what alarmCause() lets through.
          $q .= " --cause '".str_replace("'", "'\\''", $cause)."'";
        }
        break;
      case 'off':
        $q = '-c';
        $verbose = '-v';
        break;
      case 'disable':
        $q = '-n';
        $verbose = '-v';
        break;
      case 'status':
        $verbose = ''; // zmu has a bug - gives incorrect verbose output in this case
        $q = '-s';
        break;      
      default :
        throw new BadRequestException(__('Invalid command'));
    }
    if ($cmd != 'status') $this->requireOwnRequest();

    // zmu only checks that the user can see the monitor, so a monitor the user may only
    // view could have its alarms forced or disabled. Changing alarm state needs edit.
    require_once __DIR__ .'/../../../includes/Monitor.php';
    $zm_monitor = new ZM\Monitor($id);
    if (!(($cmd == 'status') ? $zm_monitor->canView() : $zm_monitor->canEdit())) {
      throw new UnauthorizedException(__('Insufficient Privileges'));
    }
    // A monitor assigned to another server records its alarms there, so the local
    // zmu cannot reach it. Answer as daemonStatus() does instead of running zmu.
    if (defined('ZM_SERVER_ID') and ($zm_monitor->ServerId() != ZM_SERVER_ID)) {
      $this->set(array(
        'status' => false,
        'statustext' => 'Monitor is assigned to a different server',
        '_serialize' => array('status','statustext'),
      ));
      return;
    }

    $shellcmd = ZM_PATH_BIN.'/zmu'
      .($verbose ? " $verbose" : '')
      .' -m'.escapeshellarg($id)
      ." $q";
    $password = $this->requestPassword();
    $status = exec($shellcmd.zmuCredentials($password), $output, $rc);
    // Logged without the credentials.
    ZM\Debug("Command: $shellcmd output: ".implode(PHP_EOL, $output)." rc: $rc");
    if ($rc) {
      $this->response->statusCode(500);
      $this->set(array(
        'status'=>'false',
        'code' => $rc,
        'error'=> implode(PHP_EOL, $output),
        '_serialize' => array('status','code','error'),
      ));
    } else if ($cmd == 'status') {
      // In 1.36.16 the values got shifted up so that we could index into an array of strings.
      // So do a hack to restore the previous behavour
      $this->set(array(
        'status' => intval($status)-1,
        'output' => intval($output[0])-1,
        '_serialize' => array('status','output'),
      ));
    } else {
      $this->set(array(
        'status' => $status,
        'output' => implode(PHP_EOL, $output),
        '_serialize' => array('status','output'),
      ));
    }
  }

  // Check if a daemon is running for the monitor id
/**
 * Load a monitor the caller is allowed to act on.
 *
 * daemonStatus() and daemonControl() checked nothing at all, so any enabled,
 * API-enabled account could read the state of, and start or stop, the daemons
 * of a monitor it is not permitted even to see. index() and view() have always
 * filtered on ZM\Monitor::canView(), so the two daemon actions were the odd
 * ones out.
 *
 * @param int $id monitor id
 * @param bool $for_edit whether the caller intends to change the monitor's state
 * @throws NotFoundException|UnauthorizedException
 * @return array the Monitor row
 */
  private function monitorForDaemonAction($id, $for_edit) {
    if (!$this->Monitor->exists($id)) {
      throw new NotFoundException(__('Invalid monitor'));
    }
    require_once __DIR__ .'/../../../includes/Monitor.php';
    $monitor = $this->Monitor->find('first', array(
      'conditions' => array('Monitor.'.$this->Monitor->primaryKey => $id)
    ));
    if (!empty($monitor['Monitor']['Deleted'])) {
      throw new NotFoundException(__('Invalid monitor'));
    }
    $zm_monitor = new ZM\Monitor($monitor['Monitor']);
    # Reporting state needs view; starting or stopping capture is a change to
    # the monitor, so it needs edit, the same as any other mutation here.
    if ($for_edit ? !$zm_monitor->canEdit() : !$zm_monitor->canView()) {
      throw new UnauthorizedException(__('Insufficient Privileges'));
    }
    return $monitor['Monitor'];
  }

/**
 * zmdc.pl takes the daemon and command as separate arguments, and they are
 * interpolated into the command line, so both are restricted to known values
 * rather than merely escaped.
 */
  private function assertDaemonAndCommand($daemon, $command) {
    $daemons = array('zmc', 'zma', 'zmfilter.pl', 'zmaudit.pl', 'zmtrigger.pl',
      'zmwatch.pl', 'zmupdate.pl', 'zmtrack.pl', 'zmcontrol.pl', 'zmstats.pl', 'zmeventnotification.pl');
    $commands = array('start', 'stop', 'restart', 'reload', 'status', 'check', 'logrot');
    if (($daemon !== null) and !in_array($daemon, $daemons, true)) {
      throw new BadRequestException(__('Invalid daemon'));
    }
    if (!in_array($command, $commands, true)) {
      throw new BadRequestException(__('Invalid command'));
    }
  }

  public function daemonStatus() {
    $id = $this->request->params['named']['id'];
    $daemon = $this->request->params['named']['daemon'];

    $this->monitorForDaemonAction($id, false);

    if (preg_match('/^[a-z]+$/i', $daemon) !== 1) {
      throw new BadRequestException(__('Invalid command'));
    }

    $monitor = $this->Monitor->find('first', array(
      'fields' => array('Id', 'Type', 'Device', 'Capturing', 'ServerId'),
      'conditions' => array('Id' => $id)
    ));

    // Clean up the returned array
    $monitor = Set::extract('/Monitor/.', $monitor);
    if ($monitor[0]['Capturing'] == 'None') {
      $this->set(array(
        'status' => false,
        'statustext' => 'Monitor capturing is set to None',
        '_serialize' => array('status','statustext'),
      ));
      return;
    }
    if (defined('ZM_SERVER_ID') and ($monitor[0]['ServerId'] != ZM_SERVER_ID)) {
      $this->set(array(
        'status' => false,
        'statustext' => 'Monitor is assigned to a different server',
        '_serialize' => array('status','statustext'),
      ));
      return;
    }

    // Pass -d for local, otherwise -m
    if ( $monitor[0]['Type'] == 'Local' ) {
      $args = '-d '. escapeshellarg($monitor[0]['Device']);
    } else {
      $args = '-m '. escapeshellarg($monitor[0]['Id']);
    }

    // Build the command, and execute it
    $command = escapeshellarg(ZM_PATH_BIN.'/zmdc.pl').' status '.escapeshellarg($daemon).' '.$args;
    $status = exec($command);
    ZM\Debug("Command: $command output: $status");

    // Only "running since" or "pending at" mean running; no answer means zmdc is down.
    // https://github.com/ZoneMinder/ZoneMinder/issues/799#issuecomment-108996075
    // Also sending back the status text so we can check if the monitor is in pending
    // state which means there may be an error
    $statustext = $status;
    $status = (preg_match('/ (running since|pending at) /', $status) === 1);

    $this->set(array(
      'status' => $status,
      'statustext' => $statustext,
      '_serialize' => array('status','statustext'),
    ));
  }

/**
 * Stop or start a monitor's daemons, with no permission check of its own.
 *
 * Kept separate from the daemonControl() route so that delete(), which has
 * already required System Edit, is not additionally required to pass the
 * per-monitor edit check that the route applies. A System Edit account need not
 * hold Monitors Edit, and re-gating here would have stopped it deleting.
 */
  private function runDaemonControl($id, $command, $daemon=null) {
    // Need to see if it is local or remote
    $monitor = $this->Monitor->find('first', array(
      'fields' => array('Id', 'Type', 'Capturing', 'Device', 'ServerId'),
      'conditions' => array('Id' => $id)
    ));
    return $this->Monitor->daemonControl($monitor['Monitor'], $command, $daemon);
  }

  public function daemonControl($id, $command, $daemon=null) {
    $this->assertDaemonAndCommand($daemon, $command);
    if (!in_array($command, array('status', 'check'), true)) $this->requireOwnRequest();
    $this->monitorForDaemonAction($id, true);
    $status_text = $this->runDaemonControl($id, $command, $daemon);

    // The model answers false when it did not run the command (Capturing is
    // None, or the monitor belongs to another server) or zmdc.pl exited
    // non-zero. zmdc.pl reports its errors on stdout, so the old unconditional
    // "ok" made a failed start look like a successful one.
    if ($status_text === false) {
      $status = 'error';
      $status_text = $this->Monitor->daemonControlError;
      if (!is_string($status_text) or $status_text === '') {
        $status_text = 'Failed to '.$command.' '.($daemon ? $daemon : 'zmc');
      }
    } else {
      $status = 'ok';
    }

    $this->set(array(
      'status' => $status,
      'statustext' => $status_text,
      '_serialize' => array('status','statustext'),
    ));
  } // end function daemonControl
} // end class MonitorsController
