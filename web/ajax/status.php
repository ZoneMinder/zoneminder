<?php
require_once('includes/log_redact.php');
if (!isset($_REQUEST['entity'])) {
  \ZM\Error("No entity pass to status request.");
  http_response_code(404);
  return;
} else {

}

if ($_REQUEST['entity'] == 'navBar') {
  global $bandwidth_options, $user;
  $data = array();
  if ( ZM_OPT_USE_AUTH && (ZM_AUTH_RELAY == 'hashed') ) {
    $auth_hash = generateAuthHash(ZM_AUTH_HASH_IPS);
    $data['auth'] = $auth_hash;
    $data['auth_relay'] = get_auth_relay();
  }
  // Each widget on the navbar has its own function
  // Call the functions we want to dynamically update
  $data['getBandwidthHTML'] = getBandwidthHTML($bandwidth_options, $user);
  $data['getSysLoadHTML'] = getSysLoadHTML();
  $data['getCpuUsageHTML'] = getCpuUsageHTML();
  $data['getDbConHTML'] = getDbConHTML();
  $data['getStorageHTML'] = getStorageHTML();
  //$data['getShmHTML'] = getShmHTML();
  $data['getRamHTML'] = getRamHTML();
  $data['getLogStatusHTML'] = logState();

  ajaxResponse($data);
  return;
}

$statusData = array(
  'system' => array(
    'permission' => 'System',
    'table' => 'Monitors',
    'limit' => 1,
    'elements' => array(
      // Deleted monitors keep their row, so they must not be counted
      'MonitorCount' => array( 'sql' => 'count(if(`Deleted` = 0,1,NULL))' ),
      'ActiveMonitorCount' => array( 'sql' => 'count(if(`Deleted` = 0 and `Capturing` != \'None\',1,NULL))' ),
      'State' => array( 'func' => function() { return daemonCheck() ? translate('Running') : translate('Stopped'); } ),
      'Load' => array( 'func' => function() { return getLoad(); } ),
      'Disk' => array( 'func' => function() { return getDiskPercent(); } ),
    ),
  ),
  'monitor' => array(
    #'permission' => 'Monitors',
    'object'  => 'Monitor',
    'table' => 'Monitors',
    'limit' => 1,
    'selector' => 'Monitors.Id',
    # statusHideMonitorCredentials() takes the credentials out of these, and the
    # order of the rows would show them again.
    'unsortable' => array('host', 'path', 'controladdress', 'controldevice'),
    'elements' => array(
      'Id' => array( 'sql' => 'Monitors.Id' ),
      'Name' => array( 'sql' => 'Monitors.Name' ),
      'Type' => true,
      'Capturing' => true,
      'Analysing' => true,
      'Recording' => true,
      'Enabled' => true,
      'LinkedMonitors' => true,
      'Triggers' => true,
      'Device' => true,
      'Channel' => true,
      'Format' => true,
      'Host' => true,
      'Port' => true,
      'Path' => true,
      // The size zmc captures at: the last one it saw when none is set
      'Width' => array( 'sql' => 'IF(Monitors.Width AND Monitors.Height, Monitors.Width, Monitors.LastWidth)' ),
      'Height' => array( 'sql' => 'IF(Monitors.Width AND Monitors.Height, Monitors.Height, Monitors.LastHeight)' ),
      'Palette' => true,
      'Orientation' => true,
      'Brightness' => true,
      'Contrast' => true,
      'Hue' => true,
      'Colour' => true,
      'EventPrefix' => true,
      'LabelFormat' => true,
      'LabelX' => true,
      'LabelY' => true,
      'LabelSize' => true,
      'ImageBufferCount' => true,
      'WarmupCount' => true,
      'PreEventCount' => true,
      'PostEventCount' => true,
      'AlarmFrameCount' => true,
      'SectionLength' => true,
      'MotionFrameSkip' => true,
      'MotionDetectionBackend' => true,
      'MotionFrameWidth' => true,
      'MaxFPS' => true,
      'AlarmMaxFPS' => true,
      'FPSReportInterval' => true,
      'RefBlendPerc' => true,
      'Controllable' => true,
      'ControlId' => true,
      'ControlDevice' => true,
      'ControlAddress' => true,
      'AutoStopTimeout' => true,
      'TrackMotion' => true,
      'TrackDelay' => true,
      'ReturnLocation' => true,
      'ReturnDelay' => true,
      'DefaultRate' => true,
      'DefaultScale' => true,
      'WebColour' => true,
      'Sequence' => true,
      'MinEventId' => array( 'sql' => '(SELECT min(Events.Id) FROM Events WHERE Events.MonitorId = Monitors.Id)' ),
      'MaxEventId' => array( 'sql' => '(SELECT max(Events.Id) FROM Events WHERE Events.MonitorId = Monitors.Id)' ),
      'TotalEvents' => array( 'sql' => '(SELECT count(Events.Id) FROM Events WHERE Events.MonitorId = Monitors.Id)' ),
      // Read from shared memory, as zmu -s does, rather than starting zmu on every poll
      'Status' => (isset($_REQUEST['id'])?array( 'func' => function(): string {
        $monitor = ZM\Monitor::find_one(['Id'=>validInt($_REQUEST['id'])]);
        $state = $monitor ? $monitor->GetState() : false;
        return ($state === false) ? '' : (string)$state;
      } ):null),
      'FrameRate' => (isset($_REQUEST['id'])?array( 'zmu' => '-m '.escapeshellarg(validInt($_REQUEST['id'])).' -f' ):null),
      'CaptureFPS' => [ 'sql'=>'(SELECT `CaptureFPS` FROM Monitor_Status WHERE MonitorId=Monitors.Id)' ],
      'AnalysisFPS' => [ 'sql'=>'(SELECT `AnalysisFPS` FROM Monitor_Status WHERE MonitorId=Monitors.Id)' ],
      'CaptureBandwidth' => [ 'sql'=>'(SELECT `CaptureBandwidth` FROM Monitor_Status WHERE MonitorId=Monitors.Id)' ],
    ),
  ),
  'events' => array(
    'permission' => 'Events',
    'table' => 'Events',
    'defaultLimit' => 100,
    'selector' => 'Events.MonitorId',
    # A list of events: only those on monitors the user can view, see collectData().
    'monitorFilter' => 'Events.MonitorId',
    'elements' => array(
      'Id' => true,
      'MonitorId' => true,
      'Name' => true,
      'Cause' => true,
      'Notes' => true,
      'StartDateTime' => true,
      'StartDateTimeFormatted' => array('postFunction'=>function($row){
        global $dateTimeFormatter;
        return $dateTimeFormatter->format(strtotime($row['StartDateTime']));
      }),
      # Left for backwards compatibility. Remove in 1.37
      'EndDateTime' => true,
      'EndDateTimeFormatted' => array('postFunction'=>function($row){
        global $dateTimeFormatter;
        return empty($row['EndDateTime']) ? '' : $dateTimeFormatter->format(strtotime($row['EndDateTime']));
      }),
      'Width' => true,
      'Height' => true,
      'Length' => true,
      'Frames' => true,
      'AlarmFrames' => true,
      'TotScore' => true,
      'AvgScore' => true,
      'MaxScore' => true,
    ),
  ),
  'event' => array(
    'permission' => 'Events',
    'eventParam' => 'id',
    'table' => 'Events',
    'limit' => 1,
    'selector' => 'Events.Id',
    'elements' => array(
      'Id' => array( 'sql' => 'Events.Id' ),
      'MonitorId' => true,
      'MonitorName' => array('sql' => '(SELECT Monitors.Name FROM Monitors WHERE Monitors.Id = Events.MonitorId)'),
      'Name' => true,
      'Cause' => true,
      'DiskSpace' => true,
      'Storage' => array('sql' => '(SELECT Storage.Name FROM Storage WHERE Storage.Id=Events.StorageId)'),
      'StartDateTime' => true,
      'StartDateTimeFormatted' => array('postFunction'=>function($row){
        global $dateTimeFormatter;
        return $dateTimeFormatter->format(strtotime($row['StartDateTime']));
      }),
      # Left for backwards compatibility. Remove in 1.37
      'EndDateTime' => true,
      'EndDateTimeFormatted' => array('postFunction'=>function($row){
        global $dateTimeFormatter;
        return empty($row['EndDateTime']) ? '' : $dateTimeFormatter->format(strtotime($row['EndDateTime']));
      }),
      'Width' => true,
      'Height' => true,
      'Length' => true,
      'Frames' => true,
      'DefaultVideo' => true,
      'AlarmFrames' => true,
      'TotScore' => true,
      'AvgScore' => true,
      'MaxScore' => true,
      'Archived' => true,
      'Videoed' => true,
      'Uploaded' => true,
      'Emailed' => true,
      'Messaged' => true,
      'Executed' => true,
      'Notes' => true,
      'MinFrameId' => array( 'sql' => '(SELECT min(Frames.FrameId) FROM Frames WHERE EventId=Events.Id)' ),
      'MaxFrameId' => array( 'sql' => '(SELECT max(Frames.FrameId) FROM Frames WHERE Events.Id = Frames.EventId)' ),
      'MinFrameDelta' => array( 'sql' => '(SELECT min(Frames.Delta) FROM Frames WHERE Events.Id = Frames.EventId)' ),
      'MaxFrameDelta' => array( 'sql' => '(SELECT max(Frames.Delta) FROM Frames WHERE Events.Id = Frames.EventId)' ),
      // The event view moves between events without a page load, so its Download
      // link needs the server-built URL (right host, auth relay) for each event.
      'DownloadUrl' => array( 'postFunction' => function($row) {
        $Event = new ZM\Event($row['Id']);
        return $Event->DefaultVideo() ? $Event->getStreamSrc(array('mode'=>'mp4'), '&') : '';
      }),
    ),
  ),
  'frames' => array(
    'permission' => 'Events',
    'eventParam' => 'id',
    'table' => 'Frames',
    'defaultLimit' => 100,
    'selector' => 'EventId',
    'elements' => array(
      'EventId' => true,
      'FrameId' => true,
      'Type' => true,
      'Delta' => true,
      // elements is a whitelist, so the event view's cue graph was reading an
      // undefined Score off every frame until these were added.
      'Score' => true,
      'AudioLevel' => true,
    ),
  ),
  'frame' => array(
    'permission' => 'Events',
    'eventParam' => 'id',
    'table' => 'Frames',
    'limit' => 1,
    'selector' => array( array( 'table' => 'Events', 'join' => 'Events.Id = Frames.EventId', 'selector'=>'Events.Id' ), 'Frames.FrameId' ),
    'elements' => array(
      //'Id' => array( 'sql' => 'Frames.FrameId' ),
      'FrameId' => true,
      'EventId' => true,
      'Type' => true,
      'TimeStamp' => true,
      'TimeStampShort' => array( 'sql' => 'date_format( Frames.TimeStamp, \''.MYSQL_FMT_DATETIME_SHORT.'\' )' ),
      'Delta' => true,
      'Score' => true,
      //'Image' => array( 'postFunc' => 'getFrameImage' ),
    ),
  ),
  'frameimage' => array(
    'permission' => 'Events',
    'eventParam' => 'eid',
    'func' => 'getFrameImage'
  ),
  'nearframe' => array(
    'permission' => 'Events',
    'eventParam' => 'id',
    'func' => 'getNearFrame'
  ),
  'nearevents' => array(
    'permission' => 'Events',
    'eventParam' => 'id',
    'func' => 'getNearEvents'
  )
);

// Camera credentials are for users who can edit the monitor. A viewer gets Host, Path and ControlAddress without the user:password@ part or credentials given as URL parameters, and no ControlDevice.
function statusHideMonitorCredentials(array $row) {
  if (!isset($row['Id']) || editableMonitor($row['Id'])) return $row;
  // The request may name an element in any case, and the row has the name as requested.
  foreach ($row as $field=>$value) {
    if ($value === null or $value === '') continue;
    $name = strtolower($field);
    if ($name == 'controldevice') $row[$field] = '';
    else if (in_array($name, array('host', 'path', 'controladdress')))
      $row[$field] = ZM\removeUrlCredentials($value);
  }
  return $row;
}

function collectData() {
  global $statusData;

  $entity = strtolower(validJsStr($_REQUEST['entity']));
  if (!isset($statusData[$entity])) {
    ajaxError('Unrecognised entity '.$entity);
    return;
  }
  $entitySpec = &$statusData[$entity];
  #print_r( $entitySpec );
  if (isset($entitySpec['permission'])) {
    if (!canView($entitySpec['permission'])) {
      ajaxError('Unrecognised action or insufficient permissions for '.$entity.' permission: '.$entitySpec['permission']);
      return;
    }
  }

  # These entities name an event, so the monitor it belongs to must be viewable.
  if (!empty($entitySpec['eventParam'])) {
    if (!isset($_REQUEST[$entitySpec['eventParam']])) {
      ajaxError('Event id required for '.$entity);
      return;
    }
    $param = $entitySpec['eventParam'];
    # An id list is read by position below, so drop the keys the request gave it.
    if (is_array($_REQUEST[$param])) $_REQUEST[$param] = array_values($_REQUEST[$param]);
    $eventParam = is_array($_REQUEST[$param]) ? reset($_REQUEST[$param]) : $_REQUEST[$param];
    $requestedEvent = new ZM\Event(validInt($eventParam));
    if (!$requestedEvent->Id()) {
      ajaxError('Event not found');
      return;
    }
    if (!$requestedEvent->canView()) {
      ajaxError('Insufficient permissions for event '.$requestedEvent->Id());
      return;
    }
    # The code below reads the id from the request again and cleans it another way
    # (validJsStr strips tags, so 7<5 checks event 75 but reads 7). Give it the checked id.
    if (is_array($_REQUEST[$param])) {
      $_REQUEST[$param][0] = strval($requestedEvent->Id());
    } else {
      $_REQUEST[$param] = strval($requestedEvent->Id());
    }
  }

  if ( !empty($entitySpec['func']) ) {
    return call_user_func($entitySpec['func']);
  }

  $data = array();
  $postFuncs = array();
  $postFunctions = array();

  $fieldSql = array();
  $joinSql = array();
  $groupSql = array();
  $values = array();

  $elements = &$entitySpec['elements'];
  $lc_elements = array_change_key_case($elements);

  $id = false;
  if ( isset($_REQUEST['id']) )
    if ( !is_array($_REQUEST['id']) )
      $id = array( validJsStr($_REQUEST['id']) );
    else
      $id = array_values($_REQUEST['id']);

  # Early per-object permission check before processing elements.
  # This must happen before the element loop because func/zmu elements
  # execute immediately and would bypass the post-SQL canView() check.
  if (isset($entitySpec['object']) && $id) {
    $object_name = 'ZM\\'.$entitySpec['object'];
    $object = new $object_name($id[0]);
    if (!$object->Id()) {
      ajaxError('Not found: '.$entity.' id '.$id[0]);
      return;
    }
    if (!$object->canView()) {
      ajaxError('Insufficient permissions for '.$entity.' id '.$id[0]);
      return;
    }
  }

  # An entity that lists rows of many monitors keeps to the monitors the user can
  # view: a monitor named by id must be viewable, and the query is limited to the
  # viewable ones. The global permission checked above does not look at monitors.
  $viewableMonitorIds = null;
  if (!empty($entitySpec['monitorFilter'])) {
    global $user;
    if ($user and count($user->unviewableMonitorIds())) {
      if ($id and !visibleMonitor(validInt($id[0]))) {
        ajaxError('Insufficient permissions for monitor '.validInt($id[0]));
        return;
      }
      $viewableMonitorIds = array_map('intval', $user->viewableMonitorIds());
    }
  }

  if ( !isset($_REQUEST['element']) )
    $_REQUEST['element'] = array_keys($elements);
  else if ( !is_array($_REQUEST['element']) )
    $_REQUEST['element'] = array( validJsStr($_REQUEST['element']) );

  if ( isset($entitySpec['selector']) ) {
    if ( !is_array($entitySpec['selector']) )
      $entitySpec['selector'] = array( $entitySpec['selector'] );
    foreach( $entitySpec['selector'] as $selector )
      if ( is_array( $selector ) && isset($selector['table']) && isset($selector['join']) )
        $joinSql[] = 'left join '.$selector['table'].' on '.$selector['join'];
  }

  foreach ( $_REQUEST['element'] as $element ) {
    if ( !is_string($element) or !($elementData = $lc_elements[strtolower($element)] ?? null) ) {
      ajaxError('Bad '.validJsStr($_REQUEST['entity']).' element '.(is_string($element) ? $element : ''));
      continue;
    }
    if (isset($elementData['func'])) {
      $data[$element] = call_user_func($elementData['func']);
    } else if ( isset($elementData['postFunc']) ) {
      $postFuncs[$element] = $elementData['postFunc'];
    } else if ( isset($elementData['postFunction']) ) {
      $postFunctions[$element] = $elementData['postFunction'];
    } else if ( isset($elementData['zmu']) ) {
      $command = getZmuCommand(' '.$elementData['zmu']);
      $data[$element] = exec($command);
    } else {
      if ( isset($elementData['sql']) )
        $fieldSql[] = $elementData['sql'].' as '.$element;
      else
        $fieldSql[] = '`'.$element.'`';
      if ( isset($elementData['table']) && isset($elementData['join']) ) {
        $joinSql[] = 'left join '.$elementData['table'].' on '.$elementData['join'];
      }
      if ( isset($elementData['group']) ) {
        $groupSql[] = $elementData['group'];
      }
    }
  } # end foreach element

  if (isset($entitySpec['object'])) {
    $fieldSql[] = 'Id';
  }

  if ( count($fieldSql) ) {
    $sql = 'SELECT '.join(', ', $fieldSql).' FROM '.$entitySpec['table'];
    if ( $joinSql )
      $sql .= ' '.join(' ', array_unique($joinSql));
    $where = array();
    if ( $id && !empty($entitySpec['selector']) ) {
      $index = 0;
      foreach ( $entitySpec['selector'] as $selIndex => $selector ) {
        $selectorParamName = ':selector' . $selIndex;
        if ( is_array($selector) ) {
          $where[] = $selector['selector'].' = '.$selectorParamName;
          $values[$selectorParamName] = validInt($id[$index]);
        } else {
          $where[] = $selector.' = '.$selectorParamName;
          $values[$selectorParamName] = validInt($id[$index]);
        }
        $index++;
      }
    }
    if ( $viewableMonitorIds !== null ) {
      if ( count($viewableMonitorIds) ) {
        $params = array();
        foreach ( $viewableMonitorIds as $index => $monitorId ) {
          $params[] = ':viewable'.$index;
          $values[':viewable'.$index] = $monitorId;
        }
        $where[] = $entitySpec['monitorFilter'].' IN ('.join(',', $params).')';
      } else {
        $where[] = '0 = 1'; # no viewable monitor, so no rows
      }
    }
    if ( $where )
      $sql .= ' WHERE '.join(' AND ', $where);
    if ( $groupSql )
      $sql .= ' GROUP BY '.join(',', array_unique($groupSql));
    if ( !empty($_REQUEST['sort']) && is_string($_REQUEST['sort']) ) {
      $sort_fields = explode(',', $_REQUEST['sort']);
      $order_clauses = array();
      $sorted_fields = array();
      foreach ( $sort_fields as $sort_field ) {
        if (!preg_match('/^`?(\w+)`?\s*(ASC|DESC)?( NULLS FIRST)?$/i', $sort_field, $matches)) {
          ZM\Error('Sort field didn\'t match regexp '.$sort_field);
          continue;
        }
        // Check that the field name is one we are actually selecting.
        // $fieldSql entries may be bare (`Name`), backtick-wrapped (`Name`),
        // or aliased (expression as Name), so match against all forms.
        $field = $matches[1];
        $found = false;
        foreach ($fieldSql as $f) {
          if ($f === $field || $f === '`'.$field.'`' || preg_match('/\bas\s+`?'.$field.'`?$/i', $f)) {
            $found = true;
            break;
          }
        }
        if (!$found) {
          ZM\Error('Sort field '.$field.' from '.$sort_field.' not in SQL Fields: '.join(',', $fieldSql));
          continue;
        }
        if (in_array(strtolower($field), $entitySpec['unsortable'] ?? array(), true)) {
          ZM\Error('Sorting '.$entity.' by '.$field.' is not allowed');
          continue;
        }
        $clause = '`'.$field.'`';
        if (!empty($matches[2])) {
          $clause .= ' '.strtoupper($matches[2]);
        }
        if (!empty($matches[3])) {
          $clause .= ' '.strtoupper(trim($matches[3]));
        }
        $order_clauses[] = $clause;
        $sorted_fields[] = $field;
      } # end foreach sort field
      if ($order_clauses) {
        // Rows sharing a sort value have no other order, so pages can repeat or skip them.
        // End the order with the primary key, which is Id except for the composite Frames.
        $primary_keys = ($entitySpec['table'] == 'Frames') ? array('EventId', 'FrameId') : array('Id');
        foreach ($primary_keys as $primary_key) {
          if (!in_array($primary_key, $sorted_fields, true)) {
            $order_clauses[] = '`'.$primary_key.'`';
          }
        }
        $sql .= ' ORDER BY '.join(', ', $order_clauses);
      }
    } # end if has sort
    if ( !empty($entitySpec['limit']) )
      $limit = $entitySpec['limit'];
    elseif ( !empty($_REQUEST['count']) )
      $limit = validInt($_REQUEST['count']);
    elseif ( !$id && !empty($entitySpec['defaultLimit']) )
      $limit = $entitySpec['defaultLimit'];
    $limit_offset = '';
    if ( !empty($_REQUEST['offset']) )
      $limit_offset = validInt($_REQUEST['offset']) . ', ';
    if ( !empty($limit) )
      $sql .= ' limit '.$limit_offset.$limit;
    $single = (isset($entitySpec['limit']) && $entitySpec['limit'] == 1);
    if ( $single ) {
      if ( $sqlData = dbFetchOne($sql, NULL, $values) ) {
        if (isset($entitySpec['object'])) {
          ZM\Debug("Have object".$entitySpec['object']);
          $object_name = 'ZM\\'.$entitySpec['object'];
          $object = new $object_name($sqlData);
          ZM\Debug("Canview:".$object->canView());
          if (!$object->canView()) {
            ajaxError('Insufficient permissions for '.$entity.' id '.$sqlData['Id']);
            return;
          }
        }
        if ($entity == 'monitor') $sqlData = statusHideMonitorCredentials($sqlData);
        foreach ( $postFuncs as $element=>$func )
          $sqlData[$element] = call_user_func($func, $sqlData);
        foreach ( $postFunctions as $element=>$function )
          $sqlData[$element] = $function($sqlData);
        $data = array_merge($data, $sqlData);
      }
    } else {
      $count = 0;
      foreach ( dbFetchAll($sql, NULL, $values) as $sqlData ) {

        if (isset($entitySpec['object'])) {
          ZM\Debug("Have object".$entitySpec['object']);
          $object_name = 'ZM\\'.$entitySpec['object'];
          $object = new $object_name($sqlData);
          ZM\Debug("Canview:".$object->canView());
          if (!$object->canView()) continue;
        }

        if ($entity == 'monitor') $sqlData = statusHideMonitorCredentials($sqlData);
        foreach ( $postFuncs as $element=>$func )
          $sqlData[$element] = call_user_func($func, $sqlData);
        foreach ( $postFunctions as $element=>$function )
          $sqlData[$element] = $function($sqlData);
        $data[] = $sqlData;
        if ( isset($limit) && ++$count >= $limit )
          break;
      } # end foreach
    } # end if have limit == 1
  } else {
    ZM\Debug("No fieldSQL");
  }
  //ZM\Debug(print_r($data, true));
  return $data;
}

function formatDateTime($dt) {
  return $dateTimeFormatter->format(strtotime($dt));
}

$data = collectData();

if ( !isset($_REQUEST['layout']) ) {
  $_REQUEST['layout'] = 'json';
}

switch ( $_REQUEST['layout'] ) {
  case 'xml NOT CURRENTLY SUPPORTED' :
    header('Content-type: application/xml');
    echo('<?xml version="1.0" encoding="iso-8859-1"?>
      ');
    $entity = strtolower($_REQUEST['entity']);
    $entity = preg_replace('/[^A-Za-z0-9]/', '', $entity);
    echo '<'.$entity.'>
';
    foreach ( $data as $key=>$value ) {
      $key = strtolower($key);
      echo "<$key>".htmlentities($value)."</$key>\n";
    }
    echo '</'.$entity.">\n";
    break;
  case 'json' :
    {
      $response = array( strtolower(validJsStr($_REQUEST['entity'])) => $data );
      if ( ZM_OPT_USE_AUTH && (ZM_AUTH_RELAY == 'hashed') ) {
        $auth_hash = generateAuthHash(ZM_AUTH_HASH_IPS);
        $response['auth'] = $auth_hash;
        $response['auth_relay'] = get_auth_relay();
      }
      if ( isset($_REQUEST['loopback']) )
        $response['loopback'] = validJsStr($_REQUEST['loopback']);
        #ZM\Warning(print_r($response, true));
      ajaxResponse($response);
      break;
    }
  case 'text' :
    header('Content-type: text/plain');
    echo join(' ', array_values($data));
    break;
  default:
    ZM\Error('Unsupported layout: '.$_REQUEST['layout']);
}

function getFrameImage() {
  $eventId = validCardinal($_REQUEST['eid']);
  $frameId = validCardinal($_REQUEST['fid']);

  $sql = 'SELECT * FROM Frames WHERE EventId = ? AND FrameId = ?';
  if ( !($frame = dbFetchOne($sql, NULL, array($eventId, $frameId))) ) {
    ZM\Debug("Frame not found for event $eventId frame $frameId");
    $frame = array();
    $frame['EventId'] = $eventId;
    $frame['FrameId'] = $frameId;
    $frame['Type'] = 'Virtual';
  }
  $event = new ZM\Event($frame['EventId']);
  $frame['Image'] = $event->getImageSrc($frame, SCALE_BASE);
  return $frame;
}

function getNearFrame() {
  $eventId = validCardinal($_REQUEST['id'][0]);
  $frameId = validCardinal($_REQUEST['id'][1]);

  $sql = 'SELECT FrameId FROM Frames WHERE EventId = ? AND FrameId <= ? ORDER BY FrameId DESC LIMIT 1';
  if ( !$nearFrameId = dbFetchOne($sql, 'FrameId', array($eventId, $frameId)) ) {
    $sql = 'SELECT * FROM Frames WHERE EventId = ? AND FrameId > ? ORDER BY FrameId ASC LIMIT 1';
    if ( !$nearFrameId = dbFetchOne($sql, 'FrameId', array($eventId, $frameId)) ) {
      return( array() );
    }
  }
  $_REQUEST['entity'] = 'frame';
  $_REQUEST['id'][1] = $nearFrameId;
  return collectData();
}

# The WHERE part that picks the events on one side of the current one in the
# (sort value, Id) ordering. MySQL sorts NULL before every other value, so a
# NULL sort value (EndDateTime, DiskSpace or Frames of an event still recording)
# counts as the smallest one here; a plain > or = against NULL matches nothing.
function nearEventWhere($sortColumn, $cmp, $idCmp, $sortValue, $eventId) {
  if ($sortColumn == 'E.Id') {
    return ['E.Id '.$idCmp.' ?', [$eventId]];
  }
  $values = [];
  if ($sortValue === null) {
    $beyond = ($cmp == '>') ? $sortColumn.' IS NOT NULL' : '0';
  } else if ($cmp == '>') {
    $beyond = $sortColumn.' > ?';
    $values[] = $sortValue;
  } else {
    $beyond = '('.$sortColumn.' < ? OR '.$sortColumn.' IS NULL)';
    $values[] = $sortValue;
  }
  $values[] = $sortValue;
  $values[] = $eventId;
  return ['('.$beyond.' OR ('.$sortColumn.' <=> ? AND E.Id '.$idCmp.' ?))', $values];
}

function getNearEvents() {
  global $user, $sortColumn, $sortOrder;

  $eventId = validCardinal($_REQUEST['id']);
  $NearEvents = array('EventId'=>$eventId);

  $event = dbFetchOne('SELECT * FROM Events WHERE Id=?', NULL, array($eventId));
  if ( !$event ) return $NearEvents;

  $filter = ZM\Filter::parse($_REQUEST['filter']);
  parseSort();
  if ( count($user->unviewableMonitorIds()) ) {
    $filter = $filter->addRequiredTerm(array('cnj'=>'and', 'attr'=>'MonitorId', 'op'=>'IN', 'val'=>$user->viewableMonitorIds()));
  }
  $filter_sql = $filter->sql();

  # parseSort() gives 'asc' or 'desc', the comparisons below are against 'ASC'.
  $sortOrder = strtoupper($sortOrder);

  # When listing, it may make sense to list them in descending order.
  # But when viewing Prev should be timewise earlier and Next should be after.
  if ( $sortColumn == 'E.Id' or $sortColumn == 'E.StartDateTime' ) {
    $sortOrder = 'ASC';
  }

  # The sort value of the current event. Read through the same join as the searches so that
  # sort columns from Monitors (M.Name) resolve too.
  $sortValue = dbFetchOne('SELECT '.$sortColumn.' AS SortValue FROM Events AS E
    INNER JOIN Monitors AS M ON E.MonitorId = M.Id WHERE E.Id=?', 'SortValue', array($eventId));

  # Events are ordered by ($sortColumn $sortOrder, E.Id ASC). Many events can share a sort value,
  # e.g. several monitors starting events in the same second, so Prev/Next must compare the full
  # (sort value, Id) tuple. Comparing the sort value alone with >= / <= lets the event after a tie
  # pick the one before it as its Next, and playback loops between them forever.
  #
  # That tuple is the whole ordering: do not also constrain E.StartDateTime. When the sort is not
  # StartDateTime (e.g. MonitorName, grouping cameras, or Id) a time constraint drops events that
  # are correctly next in the chosen order but started earlier or later than the current one -- the
  # next monitor's first event, or a concurrently recorded event with a higher Id, was skipped
  # (refs #4186).
  $after = ($sortOrder == 'ASC') ? '>' : '<';
  $before = ($sortOrder == 'ASC') ? '<' : '>';
  $reverseOrder = ($sortOrder == 'ASC') ? 'DESC' : 'ASC';

  $nearEvent = function($cmp, $idCmp, $order, $idOrder) use ($eventId, $filter, $sortColumn, $sortValue) {
    $sql = '
    SELECT E.Id AS Id, E.StartDateTime AS StartDateTime
    FROM Events AS E
    INNER JOIN Monitors AS M ON E.MonitorId = M.Id
    LEFT JOIN Events_Tags AS ET ON E.Id = ET.EventId
    LEFT JOIN Tags AS T ON T.Id = ET.TagId
    WHERE ';
    [$where, $values] = nearEventWhere($sortColumn, $cmp, $idCmp, $sortValue, $eventId);
    $sql .= $where;
    if ($filter->sql()) {
      $sql .= ' AND ('.$filter->sql().')';
    }
    $sql .= ' ORDER BY '.$sortColumn.' '.$order;
    if ($sortColumn != 'E.Id') {
      $sql .= ', E.Id '.$idOrder;
    }
    $sql .= ' LIMIT 1';
    $result = dbQuery($sql, $values);
    if (!$result) {
      ZM\Error('Failed to load near event using '.$sql);
      return false;
    }
    return dbFetchNext($result);
  };

  $prevEvent = $nearEvent($before, '<', $reverseOrder, 'DESC');
  $nextEvent = $nearEvent($after, '>', $sortOrder, 'ASC');

  if ( $prevEvent ) {
    $NearEvents['PrevEventId'] = $prevEvent['Id'];
    $NearEvents['PrevEventStartTime'] = $prevEvent['StartDateTime'];
    $NearEvents['PrevEventDefVideoPath'] = getEventDefaultVideoPath($prevEvent['Id']);
  } else {
    $NearEvents['PrevEventId'] = $NearEvents['PrevEventStartTime'] = $NearEvents['PrevEventDefVideoPath'] = 0;
  }
  if ( $nextEvent ) {
    $NearEvents['NextEventId'] = $nextEvent['Id'];
    $NearEvents['NextEventStartTime'] = $nextEvent['StartDateTime'];
    $NearEvents['NextEventDefVideoPath'] = getEventDefaultVideoPath($nextEvent['Id']);
  } else {
    $NearEvents['NextEventId'] = $NearEvents['NextEventStartTime'] = $NearEvents['NextEventDefVideoPath'] = 0;
  }
  return $NearEvents;
} # end function getNearEvents()

?>
