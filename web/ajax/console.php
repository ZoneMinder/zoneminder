<?php
$message = '';
$data = array();

// Handle query task for bootstrap-table AJAX requests
if (!empty($_REQUEST['task'])) {
  $task = $_REQUEST['task'];
  
  if ($task == 'query') {
    $data = queryRequest();
    ajaxResponse($data);
    return;
  }

  if ($task == 'export') {
    exportMonitorsJSON();
    return;
  }
}

// Handle legacy action-based requests
$action = (isset($_REQUEST['action']) && is_scalar($_REQUEST['action'])) ? $_REQUEST['action'] : '';
if ( canEdit('Monitors') ) {
  switch ( $action ) {
  case 'sort' :
  {
    if ( ! saveMonitorSequence($_POST['monitor_ids']) )
      ajaxError('Unable to save the monitor order: '.dbLastError());
    return;
  } // end case sort
  default:
    ZM\Warning('unknown action '.$action);
  }
} else {
  ZM\Warning('Cannot edit monitors');
}

ajaxError('Unrecognised action '.validHtmlStr($action).' or insufficient permissions for user '.validHtmlStr($user->Username()));

//
// FUNCTION DEFINITIONS
//

function saveMonitorSequence($monitor_ids) {
  if ( !is_array($monitor_ids) ) {
    \ZM\Warning('The monitor order is not a list of monitor ids');
    return false;
  }
  # Two concurrent sorts could generate odd sorting... so lock the table.
  # LOCK TABLES commits any open transaction, so there is none to commit here.
  $dbConn = zmDbConn();
  $dbConn->exec('LOCK TABLES Monitors WRITE');
  $ok = true;
  try {
    $ids = array();
    for ( $i = 0; $i < count($monitor_ids); $i += 1 ) {
      $monitor_id = $monitor_ids[$i];
      if ( !is_scalar($monitor_id) ) {
        \ZM\Warning('Ignoring a monitor id that is not a value');
        continue;
      }
      $monitor_id = preg_replace('/^monitor_id-/', '', $monitor_id);
      if ( ( !$monitor_id ) or ! ( is_integer($monitor_id) or ctype_digit($monitor_id) ) ) {
        \ZM\Warning('Got '.$monitor_id.' from '.$monitor_ids[$i]);
        continue;
      }
      if ( !editableMonitor($monitor_id) ) {
        \ZM\Warning('Not allowed to edit monitor '.$monitor_id.', skipping it in the sort');
        continue;
      }
      $ids[] = $monitor_id;
    } // end for each monitor_id
    if ( $ids ) {
      // A paginated table only posts the visible rows, so reuse the Sequence values those rows already held
      $sequences = dbFetchAll('SELECT Sequence FROM Monitors WHERE Id IN ('.implode(',', array_fill(0, count($ids), '?')).') ORDER BY Sequence', 'Sequence', $ids);
      if ( count(array_unique($sequences)) != count($ids) ) {
        $first = $sequences ? $sequences[0] : 0;
        $sequences = range($first, $first + count($ids) - 1);
      }
      foreach ( $ids as $i => $monitor_id ) {
        if ( ! dbQuery('UPDATE Monitors SET Sequence=? WHERE Id=?', array($sequences[$i], $monitor_id)) ) {
          $ok = false;
          break;
        }
      }
    }
  } finally {
    $dbConn->exec('UNLOCK TABLES');
  }
  return $ok;
}

// The status the console shows. A deleted monitor has no daemons, so whatever
// Monitor_Status row it left behind is stale - report it as Deleted instead of a
// status the row cannot actually be in. No row means no daemon has run.
function consoleMonitorStatus($monitor) {
  if ($monitor['Deleted']) return 'Deleted';
  if ($monitor['Status']) return $monitor['Status'];
  return $monitor['Type'] == 'WebSite' ? 'Running' : 'NotRunning';
}

// The legacy Function column is skipped: nothing maintains it any more.
function monitorMatchesSearch($monitor, $search) {
  foreach (array('Name', 'Device', 'Id', 'Status') as $field) {
    if (isset($monitor[$field]) && stripos($monitor[$field], $search) !== false)
      return true;
  }
  // The raw Host and Path hold credentials: match what the Source column shows, as the Source filter does.
  $Monitor = new ZM\Monitor($monitor);
  return stripos($Monitor->Source(), $search) !== false || stripos(pathWithoutQuery($Monitor->Path()), $search) !== false;
}

// Cameras often take credentials as query parameters (user=, pwd=), and Path()
// only strips user:pass@, so match the path without its query string.
function pathWithoutQuery($path) {
  $cut = strcspn((string)$path, '?#');
  return substr((string)$path, 0, $cut);
}

// The Source filter matches what the Source column shows, or the Path, as the
// filter bar does. The raw Host holds credentials and hides the port.
function monitorMatchesSource($monitor, $regexp) {
  $Monitor = new ZM\Monitor($monitor);
  return preg_match($regexp, $Monitor->Source()) || preg_match($regexp, pathWithoutQuery($Monitor->Path()));
}

// Source, Server, Storage and Function are display values, not row columns.
function monitorSortValue($monitor, $sort, $ServersById, $StorageById) {
  switch ($sort) {
  case 'Source':
    return (new ZM\Monitor($monitor))->Source();
  case 'Server':
    return isset($ServersById[$monitor['ServerId']]) ? $ServersById[$monitor['ServerId']]->Name() : '';
  case 'Storage':
    return isset($StorageById[$monitor['StorageId']]) ? $StorageById[$monitor['StorageId']]->Name() : '';
  case 'Function':
    return $monitor['Capturing'].' '.$monitor['Analysing'].' '.$monitor['Recording'];
  }
  if (isset($monitor[$sort])) return $monitor[$sort];
  return preg_match('/(Events|Count|Sequence)$/', $sort) ? 0 : '';
}

// Compare two sort values. Source holds host and port strings, where a plain
// strcasecmp puts 192.168.1.10 before 192.168.1.9, so read embedded numbers.
function compareMonitorSortValues($aVal, $bVal, $sort) {
  if ($sort == 'Source') {
    return strnatcasecmp((string)$aVal, (string)$bVal);
  }
  if (is_numeric($aVal) && is_numeric($bVal)) {
    return $aVal <=> $bVal;
  }
  return strcasecmp($aVal, $bVal);
}

// A monitor with no events has NULL, or no Event_Summaries row at all.
function monitorEventDiskSpace($monitor, $period) {
  return human_filesize(isset($monitor[$period.'EventDiskSpace']) ? $monitor[$period.'EventDiskSpace'] : 0);
}

function queryRequest() {
  global $user, $Servers;
  require_once('includes/Monitor.php');
  require_once('includes/Group.php');
  require_once('includes/Group_Monitor.php');
  require_once getSkinFile('views/_monitor_filters.php');
  
  $data = array(
    'total' => 0,
    'totalNotFiltered' => 0,
    'rows' => array()
  );
  
  // Get pagination parameters
  $offset = 0;
  if (isset($_REQUEST['offset']) and ($_REQUEST['offset'] != 'NaN')) {
    if (!is_scalar($_REQUEST['offset']) or (!is_int($_REQUEST['offset']) and !ctype_digit((string)$_REQUEST['offset']))) {
      ZM\Error('Invalid value for offset: ' . (is_scalar($_REQUEST['offset']) ? $_REQUEST['offset'] : gettype($_REQUEST['offset'])));
    } else {
      $offset = $_REQUEST['offset'];
    }
  }
  
  $limit = 0;
  if (isset($_REQUEST['limit']) and ($_REQUEST['limit'] != 'NaN')) {
    if (!is_scalar($_REQUEST['limit']) or (!is_int($_REQUEST['limit']) and !ctype_digit((string)$_REQUEST['limit']))) {
      ZM\Error('Invalid value for limit: ' . (is_scalar($_REQUEST['limit']) ? $_REQUEST['limit'] : gettype($_REQUEST['limit'])));
    } else {
      $limit = $_REQUEST['limit'];
    }
  }
  
  // Get search parameter
  $search = (isset($_REQUEST['search']) and is_string($_REQUEST['search'])) ? $_REQUEST['search'] : '';
  
  // Get sort parameters
  $sort = (isset($_REQUEST['sort']) and is_string($_REQUEST['sort'])) ? $_REQUEST['sort'] : 'Sequence';
  $order = (isset($_REQUEST['order']) and is_string($_REQUEST['order'])) ? strtoupper($_REQUEST['order']) : 'ASC';
  
  // Build monitor query with filters from request parameters, falling back to cookies
  $conditions = array();
  $values = array();
  
  // Get filter values from request, falling back to cookies for persistence after page refresh.
  // getFilterSelection() reads $_REQUEST first, then the zmFilter_* cookie.
  $request_filters = array(
    'GroupId' => getFilterSelection('GroupId'),
    'ServerId' => getFilterSelection('ServerId'),
    'StorageId' => getFilterSelection('StorageId'),
    'Capturing' => getFilterSelection('Capturing'),
    'Analysing' => getFilterSelection('Analysing'),
    'Recording' => getFilterSelection('Recording'),
    'Status' => getFilterSelection('Status'),
    'MonitorId' => getFilterSelection('MonitorId'),
    'MonitorName' => getFilterText('MonitorName'),
    'Source' => getFilterText('Source')
  );
  // Text filters must be strings; guard against a cookie value that happens to be valid JSON.
  if (is_array($request_filters['MonitorName'])) $request_filters['MonitorName'] = '';
  if (is_array($request_filters['Source'])) $request_filters['Source'] = '';
  
  // Apply GroupId filter using get_group_sql() to include child groups.
  // Use validCardinal() to sanitize ID values before use.
  if ($request_filters['GroupId']) {
    $groupIds = is_array($request_filters['GroupId']) ? $request_filters['GroupId'] : array($request_filters['GroupId']);
    $groupIds = array_values(array_filter(array_map('validCardinal', $groupIds)));
    if (count($groupIds)) {
      $groupSql = ZM\Group::get_group_sql($groupIds);
      if ($groupSql) {
        $conditions[] = $groupSql;
      }
    }
  }
  
  foreach (array('ServerId','StorageId') as $filter) {
    if ($request_filters[$filter]) {
      $filter_values = is_array($request_filters[$filter]) ? $request_filters[$filter] : array($request_filters[$filter]);
      // Use validCardinal() to sanitize ID values
      $filter_values = array_values(array_filter(array_map('validCardinal', $filter_values)));
      if (count($filter_values)) {
        $conditions[] = 'M.'.$filter.' IN (' . implode(',', array_fill(0, count($filter_values), '?')) . ')';
        $values = array_merge($values, $filter_values);
      }
    }
  }
  
  foreach (array('Capturing','Analysing','Recording') as $filter) {
    if ($request_filters[$filter]) {
      $filter_values = is_array($request_filters[$filter]) ? $request_filters[$filter] : array($request_filters[$filter]);
      if (count($filter_values)) {
        $conditions[] = 'M.'.$filter.' IN (' . implode(',', array_fill(0, count($filter_values), '?')) . ')';
        $values = array_merge($values, $filter_values);
      }
    }
  }
  
  // Carries the Deleted restriction as well as the status match, so that
  // selecting the 'Deleted' pseudo status is what surfaces deleted monitors.
  $conditions[] = monitorStatusFilterSql($request_filters['Status'], $values,
    'COALESCE(S.Status, IF(M.Type="WebSite","Running","NotRunning"))');

  // Build SQL query
  $sql = 'SELECT M.*, S.*, E.*, (SELECT Name FROM Manufacturers WHERE Manufacturers.Id=M.ManufacturerId) AS Manufacturer, (SELECT Name FROM Models where Models.Id=M.ModelId) AS Model
    FROM Monitors AS M
    LEFT JOIN Monitor_Status AS S ON S.MonitorId=M.Id
    LEFT JOIN Event_Summaries AS E ON E.MonitorId=M.Id
    WHERE ' . implode(' AND ', $conditions);

  // Get total count before filtering
  $monitors = dbFetchAll($sql, null, $values);
  $unfiltered_monitors = array();
  foreach ($monitors as $monitor) {
    if (visibleMonitor($monitor['Id'])) {
      $unfiltered_monitors[] = $monitor;
    }
  }
  $data['totalNotFiltered'] = count($unfiltered_monitors);
  
  // Apply search filter
  $filtered_monitors = $unfiltered_monitors;
  if ($search != '') {
    $filtered_monitors = array_filter($unfiltered_monitors, function($monitor) use ($search) {
      return monitorMatchesSearch($monitor, $search);
    });
  }
  
  // Apply MonitorName and Source request filters
  if ($request_filters['MonitorName']) {
    $regexp = monitorNameRegexp($request_filters['MonitorName']);
    $filtered_monitors = array_filter($filtered_monitors, function(array $monitor) use ($regexp): int|false {
      return preg_match($regexp, $monitor['Name']);
    });
  }
  
  if ($request_filters['Source']) {
    $regexp = monitorNameRegexp($request_filters['Source']);
    $filtered_monitors = array_filter($filtered_monitors, function($monitor) use ($regexp) {
      return monitorMatchesSource($monitor, $regexp);
    });
  }
  
  // Apply MonitorId filter (use validCardinal() to sanitize ID values)
  if ($request_filters['MonitorId']) {
    $monitor_ids = is_array($request_filters['MonitorId']) ? $request_filters['MonitorId'] : array($request_filters['MonitorId']);
    $monitor_ids = array_values(array_filter(array_map('validCardinal', $monitor_ids)));
    if (count($monitor_ids)) {
      $filtered_monitors = array_filter($filtered_monitors, function(array $monitor) use ($monitor_ids): bool {
        return in_array($monitor['Id'], $monitor_ids);
      });
    }
  }
  
  $data['total'] = count($filtered_monitors);
  
  // Get storage areas and servers
  $storage_areas = ZM\Storage::find();
  $StorageById = array();
  foreach ($storage_areas as $S) {
    $StorageById[$S->Id()] = $S;
  }
  
  $ServersById = array();
  foreach ($Servers as $s) {
    $ServersById[$s->Id()] = $s;
  }
  
  // Sort monitors
  $sort_values = array();
  foreach ($filtered_monitors as $monitor) {
    $sort_values[$monitor['Id']] = monitorSortValue($monitor, $sort, $ServersById, $StorageById);
  }
  usort($filtered_monitors, function(array $a, array $b) use ($sort_values, $order, $sort) {
    $aVal = $sort_values[$a['Id']];
    $bVal = $sort_values[$b['Id']];
    
    $result = compareMonitorSortValues($aVal, $bVal, $sort);
    
    return $order == 'ASC' ? $result : -$result;
  });
  
  // The footer totals cover every monitor the filters select, not just this page.
  $all_filtered_monitors = $filtered_monitors;

  // Apply pagination
  if ($limit > 0) {
    $filtered_monitors = array_slice($filtered_monitors, $offset, $limit);
  } else {
    $filtered_monitors = array_slice($filtered_monitors, $offset);
  }
  
  // Get group IDs for each monitor
  $monitor_ids = array_map(function(array $m) { return $m['Id']; }, $filtered_monitors);
  $group_ids_by_monitor_id = array();
  if (count($monitor_ids)) {
    foreach (ZM\Group_Monitor::find(array('MonitorId'=>$monitor_ids)) as $GM) {
      if (!isset($group_ids_by_monitor_id[$GM->MonitorId()]))
        $group_ids_by_monitor_id[$GM->MonitorId()] = array();
      $group_ids_by_monitor_id[$GM->MonitorId()][] = $GM->GroupId();
    }
  }
  
  $still_monitor_ids = array();
  foreach ($filtered_monitors as $monitor) {
    if (ZM_WEB_LIST_THUMBS && canView('Stream') && ($monitor['Capturing'] != 'None')
      && ($monitor['Analysing'] == 'None') && ($monitor['Decoding'] == 'None')) {
      $still_monitor_ids[] = intval($monitor['Id']);
    }
  }
  $still_events_by_monitor_id = array();
  if (count($still_monitor_ids)) {
    $placeholders = implode(',', array_fill(0, count($still_monitor_ids), '?'));
    $rows = dbFetchAll(
      'SELECT E.* FROM Events E JOIN (SELECT MAX(Id) AS Id FROM Events WHERE EndDateTime IS NOT NULL AND MonitorId IN ('.$placeholders.') GROUP BY MonitorId) L ON L.Id = E.Id',
      NULL,
      $still_monitor_ids
    );
    foreach ($rows as $row) {
      $still_events_by_monitor_id[$row['MonitorId']] = new ZM\Event($row);
    }
  }

  // Process each monitor and build row data
  $footer_totals = array(
    'monitor_count' => count($all_filtered_monitors),
    'total_bandwidth' => 0,
    'total_fps' => 0,
    'total_analysis_fps' => 0,
    'total_zones' => 0,
    'status_counts' => array(),
    'event_totals' => array(
      'Total' => array('events' => 0, 'diskspace' => 0),
      'Hour' => array('events' => 0, 'diskspace' => 0),
      'Day' => array('events' => 0, 'diskspace' => 0),
      'Week' => array('events' => 0, 'diskspace' => 0),
      'Month' => array('events' => 0, 'diskspace' => 0),
      'Archived' => array('events' => 0, 'diskspace' => 0)
    )
  );
  
  foreach ($all_filtered_monitors as $monitor) {
    $footer_totals['total_bandwidth'] += isset($monitor['CaptureBandwidth']) ? $monitor['CaptureBandwidth'] : 0;
    $footer_totals['total_fps'] += isset($monitor['CaptureFPS']) ? floatval($monitor['CaptureFPS']) : 0;
    $footer_totals['total_analysis_fps'] += isset($monitor['AnalysisFPS']) ? floatval($monitor['AnalysisFPS']) : 0;
    $footer_totals['total_zones'] += isset($monitor['ZoneCount']) ? intval($monitor['ZoneCount']) : 0;
    $status = consoleMonitorStatus($monitor);
    if (!isset($footer_totals['status_counts'][$status]))
      $footer_totals['status_counts'][$status] = 0;
    $footer_totals['status_counts'][$status] += 1;
    
    foreach (array('Total', 'Hour', 'Day', 'Week', 'Month', 'Archived') as $period) {
      $footer_totals['event_totals'][$period]['events'] += isset($monitor[$period.'Events']) ? intval($monitor[$period.'Events']) : 0;
      $footer_totals['event_totals'][$period]['diskspace'] += isset($monitor[$period.'EventDiskSpace']) ? intval($monitor[$period.'EventDiskSpace']) : 0;
    }
  }

  foreach ($filtered_monitors as $monitor) {
    $Monitor = new ZM\Monitor($monitor);
    $Monitor->GroupIds(isset($group_ids_by_monitor_id[$Monitor->Id()]) ? $group_ids_by_monitor_id[$Monitor->Id()] : array());
    
    $row = array();
    $row['Id'] = $monitor['Id'];
    $row['Name'] = validHtmlStr($monitor['Name']);
    $row['Function'] = $monitor['Function'];
    $row['Enabled'] = $monitor['Enabled'];
    $row['Manufacturer'] = $monitor['Manufacturer'];
    $row['Model'] = $monitor['Model'];
    $row['Sequence'] = isset($monitor['Sequence']) ? $monitor['Sequence'] : 0;
    
    $row['Deleted'] = $monitor['Deleted'] ? 1 : 0;
    $monitor['Status'] = consoleMonitorStatus($monitor);
    $row['Status'] = $monitor['Status'];
    
    // Server
    if (count($Servers)) {
      $Server = isset($ServersById[$monitor['ServerId']]) ? $ServersById[$monitor['ServerId']] : new ZM\Server($monitor['ServerId']);
      $row['Server'] = validHtmlStr($Server->Name());
      $row['ServerId'] = $monitor['ServerId'];
    }
    
    // Source
    $row['Source'] = validHtmlStr($Monitor->Source());
    $row['Width'] = $Monitor->Width();
    $row['Height'] = $Monitor->Height();
    
    // Storage
    if (isset($StorageById[$monitor['StorageId']])) {
      $row['Storage'] = validHtmlStr($StorageById[$monitor['StorageId']]->Name());
    } else if ($monitor['StorageId']) {
      $row['Storage'] = '<span class="error">Deleted '.$monitor['StorageId'].'</span>';
    } else {
      $row['Storage'] = '';
    }
    
    // Event counts with filter querystrings
    $eventCounts = array(
      'Total' => array(
        'filter' => array('Query' => array('terms' => array()))
      ),
      'Hour' => array(
        'filter' => array('Query' => array('terms' => array(
          array('cnj' => 'and', 'attr' => 'StartDateTime', 'op' => '>=', 'val' => '-1 hour')
        )))
      ),
      'Day' => array(
        'filter' => array('Query' => array('terms' => array(
          array('cnj' => 'and', 'attr' => 'StartDateTime', 'op' => '>=', 'val' => '-1 day')
        )))
      ),
      'Week' => array(
        'filter' => array('Query' => array('terms' => array(
          array('cnj' => 'and', 'attr' => 'StartDateTime', 'op' => '>=', 'val' => '-7 day')
        )))
      ),
      'Month' => array(
        'filter' => array('Query' => array('terms' => array(
          array('cnj' => 'and', 'attr' => 'StartDateTime', 'op' => '>=', 'val' => '-1 month')
        )))
      ),
      'Archived' => array(
        'filter' => array('Query' => array('terms' => array(
          array('cnj' => 'and', 'attr' => 'Archived', 'op' => '=', 'val' => '1')
        )))
      )
    );
    
    foreach ($eventCounts as $period => $eventCount) {
      $row[$period.'Events'] = (int)$monitor[$period.'Events'];
      $row[$period.'EventDiskSpace'] = monitorEventDiskSpace($monitor, $period);
      
      // Generate filter querystring for this period and monitor
      $filter = addFilterTerm(
        $eventCount['filter'],
        count($eventCount['filter']['Query']['terms']),
        array('cnj' => 'and', 'attr' => 'Monitor', 'op' => '=', 'val' => $monitor['Id'])
      );
      parseFilter($filter);
      $row[$period.'FilterQuery'] = $filter['querystring'];
    }
    
    // Zone count
    $row['ZoneCount'] = $monitor['ZoneCount'];
    
    // FPS and bandwidth
    $row['CaptureFPS'] = isset($monitor['CaptureFPS']) ? $monitor['CaptureFPS'] : '0.00';
    $row['AnalysisFPS'] = isset($monitor['AnalysisFPS']) ? $monitor['AnalysisFPS'] : '0.00';

    // Format bandwidth with units (bytes per second) - use human_filesize for consistency
    $bandwidth = isset($monitor['CaptureBandwidth']) ? $monitor['CaptureBandwidth'] : 0;
    if ($bandwidth > 0) {
      $row['CaptureBandwidth'] = human_filesize($bandwidth).'/s';
    } else {
      $row['CaptureBandwidth'] = '';
    }
    $row['Analysing'] = isset($monitor['Analysing']) ? $monitor['Analysing'] : 'None';
    $row['Recording'] = isset($monitor['Recording']) ? $monitor['Recording'] : 'None';
    // console.js treats this as both an enable flag AND the text to display:
    //   if (row.ONVIF_Event_Listener) html += "Use ONVIF '" + row.ONVIF_Event_Listener + "'"
    // So send the alarm text only when the listener is actually enabled, else 0.
    $row['ONVIF_Event_Listener'] = !empty($monitor['ONVIF_Event_Listener']) ? $monitor['ONVIF_Alarm_Text'] : 0;
    $row['UpdatedOn'] = isset($monitor['UpdatedOn']) ? $monitor['UpdatedOn'] : '';
    $row['Type'] = $monitor['Type'];
    $row['Capturing'] = isset($monitor['Capturing']) ? $monitor['Capturing'] : 'None';
    
    // Groups
    if (canView('Groups')) {
      $groups_html = implode('<br/>',
        array_map(function($group_id): string {
          $Group = ZM\Group::find_one(array('Id'=>$group_id));
          if ($Group) {
            $Groups = $Group->Parents();
            array_push($Groups, $Group);
          } else {
            $Groups = array();
          }
          return implode(' &gt; ', array_map(function($Group) {
            if (canView('Stream')) {
              return '<a href="?view=montagereview&amp;GroupId='.$Group->Id().'">'.validHtmlStr($Group->Name()).'</a>';
            } else {
              return validHtmlStr($Group->Name());
            }
          }, $Groups));
        }, $Monitor->GroupIds())
      );
      $row['Groups'] = $groups_html;
    } else {
      $row['Groups'] = '';
    }
    
    // Thumbnail
    $row['Thumbnail'] = '';
    if (ZM_WEB_LIST_THUMBS && ($monitor['Capturing'] != 'None') && canView('Stream')) {
      // If we know the monitor's aspect ratio, derive thumb height from
      // ZM_WEB_LIST_THUMB_HEIGHT (override) or the actual ratio. If we
      // don't (auto-detect monitor with Width=0/Height=0), leave height
      // unset so the browser preserves the native aspect ratio from the
      // delivered image bytes rather than letterboxing into a square.
      $know_aspect = $Monitor->ViewWidth() && $Monitor->ViewHeight();
      $options = array(
        'width'  => ZM_WEB_LIST_THUMB_WIDTH,
        'scale'  => $Monitor->ViewWidth() ? max(1, (int)round(100 * ZM_WEB_LIST_THUMB_WIDTH / $Monitor->ViewWidth())) : 100,
        'mode'   => 'single',
      );
      if (ZM_WEB_LIST_THUMB_HEIGHT) {
        $options['height'] = ZM_WEB_LIST_THUMB_HEIGHT;
      } else if ($know_aspect) {
        $options['height'] = ZM_WEB_LIST_THUMB_WIDTH * $Monitor->ViewHeight() / $Monitor->ViewWidth();
      }

      $stillSrc = $Monitor->getStreamSrc($options);
      // Calculate optimal scale for the popup stream based on browser width
      // The JS overlay uses 60% of window.innerWidth (see calculateOverlayDimensions in skin.js)
      $browser_width = 1920; // Default fallback
      if (isset($_COOKIE['zmBrowserSizes'])) {
        $zmBrowserSizes = jsonDecode($_COOKIE['zmBrowserSizes']);
        if (!empty($zmBrowserSizes['innerWidth'])) {
          $browser_width = validInt($zmBrowserSizes['innerWidth']);
        }
      }
      $target_width = $browser_width * 0.6; // Match JS overlay sizing (60% of viewport)
      $options['scale'] = $Monitor->ViewWidth() ? intval(100 * $target_width / $Monitor->ViewWidth()) : 100;
      if ($options['scale'] > 100) $options['scale'] = 100;
      else if ($options['scale'] < 10) $options['scale'] = 10;
      $options['mode'] = 'jpeg';
      $streamSrc = $Monitor->getStreamSrc($options);

      $videoAttr = '';
      $go2rtcAttr = '';
      $liveStreamAttr = '';

      // Debug info for troubleshooting. The stream servers' URLs go to every console
      // viewer, so never with the user:password@ an admin may have put in them.
      $debugInfo = 'Analysing='.$monitor['Analysing'].',Decoding='.$monitor['Decoding'].
        ',Go2RTC='.$Monitor->Go2RTCEnabled().
        ',ZM_GO2RTC_PATH='.(defined('ZM_GO2RTC_PATH') ? ZM\removeUserinfo(ZM_GO2RTC_PATH) : 'undefined');
      $debugAttr = ' data-debug="'.htmlspecialchars($debugInfo).'"';

      // STILL THUMBNAIL: When not analysing/decoding, use the most recent event thumbnail
      // (ZM's nph-zms can't produce frames when not decoding)
      if ($monitor['Analysing'] == 'None' && $monitor['Decoding'] == 'None') {
        $debugAttr .= ' data-debug-still="event"';
        $event = isset($still_events_by_monitor_id[$monitor['Id']]) ? $still_events_by_monitor_id[$monitor['Id']] : null;
        if ($event) {
          $stillSrc = $event->getThumbnailSrc(array(), '&amp;');
          // Default stream/video sources from event (may be overridden by live streaming below)
          // Use browser width for optimal scale (same as live stream calculation above)
          $event_scale = $event->Width() ? intval(100 * $target_width / $event->Width()) : 100;
          if ($event_scale > 100) $event_scale = 100;
          else if ($event_scale < 10) $event_scale = 10;
          $streamSrc = $event->getStreamSrc(array(
            'mode' => 'jpeg', 'scale' => $event_scale, 'maxfps' => ZM_WEB_VIDEO_MAXFPS,
            'replay' => 'single', 'rate' => '400'), '&amp;');
          if ($event->DefaultVideo()) {
            $videoSrc = $event->getStreamSrc(array('mode' => 'mp4'), '&amp;');
            $videoAttr = ' video_src="'.$videoSrc.'" data-event-start="'.htmlspecialchars($event->StartDateTime()).'"';
          }
        }
      } else {
        $debugAttr .= ' data-debug-still="monitor"';
      }

      // HOVER OVERLAY: Check for external streaming methods (these work independently of ZM's decode/analyze)
      // Priority: go2rtc > rtsp2web > janus > event replay > ZM native stream
      if ($Monitor->Go2RTCEnabled() && defined('ZM_GO2RTC_PATH') && ZM_GO2RTC_PATH) {
        $liveStreamAttr = ' data-stream-type="go2rtc"'.
          ' data-go2rtc-src="'.htmlspecialchars(ZM\removeUserinfo(ZM_GO2RTC_PATH)).'"'.
          ' data-stream-channel="'.validHtmlStr($Monitor->StreamChannel() ?: 'Restream').'"'.
          ' data-monitor-id="'.$monitor['Id'].'"';
        $go2rtcAttr = ' go2rtc_src="'.htmlspecialchars(ZM\removeUserinfo(ZM_GO2RTC_PATH)).'" go2rtc_mid="'.$monitor['Id'].'"';
        $debugAttr .= ' data-debug-overlay="go2rtc"';
      } else if ($Monitor->RTSP2WebEnabled() && defined('ZM_RTSP2WEB_PATH') && ZM_RTSP2WEB_PATH) {
        $liveStreamAttr = ' data-stream-type="rtsp2web"'.
          ' data-rtsp2web-src="'.htmlspecialchars(ZM\removeUserinfo(ZM_RTSP2WEB_PATH)).'"'.
          ' data-stream-channel="'.validHtmlStr($Monitor->StreamChannel() ?: 'Restream').'"'.
          ' data-monitor-id="'.$monitor['Id'].'"';
        $debugAttr .= ' data-debug-overlay="rtsp2web"';
      } else if ($Monitor->JanusEnabled()) {
        $janusPath = defined('ZM_JANUS_PATH') && ZM_JANUS_PATH ? ZM\removeUserinfo(ZM_JANUS_PATH) : '';
        $liveStreamAttr = ' data-stream-type="janus"'.
          ' data-janus-src="'.htmlspecialchars($janusPath).'"'.
          ' data-monitor-id="'.$monitor['Id'].'"';
        $debugAttr .= ' data-debug-overlay="janus"';
      } else if ($monitor['Analysing'] == 'None' && $monitor['Decoding'] == 'None') {
        // No external streaming and ZM not running - overlay will use event replay (already set above)
        $debugAttr .= ' data-debug-overlay="event-replay"';
      } else {
        // Use native ZM streaming (zms) - Analysing or Decoding is running
        $debugAttr .= ' data-debug-overlay="zm-native"';
      }

      $thmbWidth = isset($options['width']) && $options['width'] ? 'width:'.$options['width'].'px;' : '';
      $thmbHeight = isset($options['height']) && $options['height'] ? 'height:'.$options['height'].'px;' : '';

      // Container style only pins height when we have one; otherwise the
      // browser sizes the cell to the actual delivered image.
      $monDataWidth = $Monitor->ViewWidth() ? ' data-monitor-width="'.$Monitor->ViewWidth().'"' : '';
      $monDataHeight = $Monitor->ViewHeight() ? ' data-monitor-height="'.$Monitor->ViewHeight().'"' : '';
      $imgWidthAttr = isset($options['width']) && $options['width'] ? ' width="'.$options['width'].'"' : '';
      $imgHeightAttr = isset($options['height']) && $options['height'] ? ' height="'.$options['height'].'"' : '';

      $row['Thumbnail'] = '<div class="colThumbnail" style="'.$thmbHeight.'"><a href="?view=watch&amp;mid='.$monitor['Id'].'">'.
        '<img id="thumbnail'.$Monitor->Id().'" src="'.$stillSrc.'" style="'.$thmbWidth.$thmbHeight.
        '" stream_src="'.$streamSrc.'" still_src="'.$stillSrc.'"'.$videoAttr.$go2rtcAttr.$liveStreamAttr.$debugAttr.
        $monDataWidth.$monDataHeight.$imgWidthAttr.$imgHeightAttr.
        ' loading="lazy" /></a></div>';
    }
    
    $data['rows'][] = $row;
  }
  
  // Add footer totals to response
  $data['footer'] = array(
    'monitor_count' => $footer_totals['monitor_count'],
    'bandwidth_fps' => human_filesize($footer_totals['total_bandwidth']).'/s '.
                       round($footer_totals['total_fps'], 2).' fps / '.
                       round($footer_totals['total_analysis_fps'], 2).' fps',
    'total_zones' => $footer_totals['total_zones']
  );

  // The status breakdown above the buttons, over every monitor the filters
  // select, in a fixed order so the line doesn't reshuffle between refreshes.
  $data['statusCounts'] = array();
  $status_order = array('Connected', 'Running', 'NotRunning', 'Unknown', 'Deleted');
  $statuses = array_keys($footer_totals['status_counts']);
  usort($statuses, function($a, $b) use ($status_order) {
    $ai = array_search($a, $status_order);
    $bi = array_search($b, $status_order);
    if ($ai === false) $ai = count($status_order);
    if ($bi === false) $bi = count($status_order);
    return $ai == $bi ? strcmp($a, $b) : $ai - $bi;
  });
  foreach ($statuses as $status) {
    $data['statusCounts'][] = array(
      'status' => $status,
      'label' => translate('Status'.$status),
      'count' => $footer_totals['status_counts'][$status],
    );
  }

  // Build filter querystrings for footer event totals (matching header behavior)
  $eventCountsFooter = array(
    'Total' => array(
      'filter' => array('Query' => array('terms' => array()))
    ),
    'Hour' => array(
      'filter' => array('Query' => array('terms' => array(
        array('cnj' => 'and', 'attr' => 'StartDateTime', 'op' => '>=', 'val' => '-1 hour')
      )))
    ),
    'Day' => array(
      'filter' => array('Query' => array('terms' => array(
        array('cnj' => 'and', 'attr' => 'StartDateTime', 'op' => '>=', 'val' => '-1 day')
      )))
    ),
    'Week' => array(
      'filter' => array('Query' => array('terms' => array(
        array('cnj' => 'and', 'attr' => 'StartDateTime', 'op' => '>=', 'val' => '-7 day')
      )))
    ),
    'Month' => array(
      'filter' => array('Query' => array('terms' => array(
        array('cnj' => 'and', 'attr' => 'StartDateTime', 'op' => '>=', 'val' => '-1 month')
      )))
    ),
    'Archived' => array(
      'filter' => array('Query' => array('terms' => array(
        array('cnj' => 'and', 'attr' => 'Archived', 'op' => '=', 'val' => '1')
      )))
    )
  );

  // Add formatted event totals to footer with filter querystrings
  foreach (array('Total', 'Hour', 'Day', 'Week', 'Month', 'Archived') as $period) {
    $data['footer'][$period.'Events'] = $footer_totals['event_totals'][$period]['events'];
    $data['footer'][$period.'EventDiskSpace'] = human_filesize($footer_totals['event_totals'][$period]['diskspace']);

    $data['footer'][$period.'FilterQuery'] = consoleFooterFilterQuery($eventCountsFooter[$period]['filter'], $all_filtered_monitors);
  }
  
  return $data;
}

// The querystring a footer event total links to: the period's filter limited to the monitors
// the console is listing. With none listed the term would have no value and drop out, and the
// link would show every event, so it names monitor 0, which no event has.
function consoleFooterFilterQuery($filter, $monitors) {
  $filter = addFilterTerm(
    $filter,
    count($filter['Query']['terms']),
    array('cnj' => 'and', 'attr' => 'Monitor', 'op' => 'IN', 'val' => count($monitors) ? implode(',', array_column($monitors, 'Id')) : '0')
  );
  parseFilter($filter);
  return $filter['querystring'];
}

// Remove camera credentials from an exported monitor for users who cannot edit it.
function exportStripCredentials(array $data) {
  unset($data['User'], $data['Pass'], $data['ONVIF_Username'], $data['ONVIF_Password'], $data['ControlDevice']);
  foreach (array('Host', 'Path', 'SecondPath', 'ControlAddress', 'ONVIF_URL') as $field) {
    if (isset($data[$field])) {
      $data[$field] = ZM\removeUserinfo($data[$field]);
    }
  }
  return $data;
}

function exportMonitorsJSON() {
  require_once('includes/Monitor.php');
  require_once('includes/Zone.php');
  require_once('includes/Group.php');
  require_once('includes/Group_Monitor.php');

  if (!canView('Monitors')) {
    ajaxError('Insufficient permissions');
    return;
  }

  // Fields to exclude from export (runtime/instance-specific, not useful for import)
  $exclude_fields = array('Id', 'Deleted', 'ServerId', 'StorageId', 'Sequence', 'ZoneCount');
  $zone_exclude_fields = array('Id', 'MonitorId');

  // Get all non-deleted visible monitors
  $sql = 'SELECT M.* FROM Monitors AS M WHERE M.Deleted=false ORDER BY M.Sequence ASC';
  $db_monitors = dbFetchAll($sql);

  // Build group name lookup: MonitorId => array of group names
  $group_names_by_monitor = array();
  $all_groups = ZM\Group::find();
  $groups_by_id = array();
  foreach ($all_groups as $G) {
    $groups_by_id[$G->Id()] = $G;
  }
  foreach (ZM\Group_Monitor::find() as $GM) {
    $mid = $GM->MonitorId();
    $gid = $GM->GroupId();
    if (isset($groups_by_id[$gid])) {
      if (!isset($group_names_by_monitor[$mid])) {
        $group_names_by_monitor[$mid] = array();
      }
      $group_names_by_monitor[$mid][] = $groups_by_id[$gid]->Name();
    }
  }

  $export = array(
    'version' => ZM_VERSION,
    'exported' => date('c'),
    'monitors' => array()
  );

  foreach ($db_monitors as $db_row) {
    if (!visibleMonitor($db_row['Id'])) continue;

    $Monitor = new ZM\Monitor($db_row);

    // Serialize all monitor fields via to_json, then filter
    $monitor_data = json_decode($Monitor->to_json(), true);
    foreach ($exclude_fields as $field) {
      unset($monitor_data[$field]);
    }

    // Add group names
    $monitor_data['Groups'] = isset($group_names_by_monitor[$db_row['Id']])
      ? $group_names_by_monitor[$db_row['Id']]
      : array();

    // Add zones
    $zones = ZM\Zone::find(array('MonitorId' => $db_row['Id']));
    $monitor_data['Zones'] = array();
    foreach ($zones as $zone) {
      $zone_data = json_decode($zone->to_json(), true);
      foreach ($zone_exclude_fields as $field) {
        unset($zone_data[$field]);
      }
      $monitor_data['Zones'][] = $zone_data;
    }

    if (!editableMonitor($db_row['Id'])) {
      $monitor_data = exportStripCredentials($monitor_data);
    }

    $export['monitors'][] = $monitor_data;
  }

  header('Content-Type: application/json; charset=utf-8');
  header('Content-Disposition: attachment; filename="zm_monitors_export.json"');
  echo json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
  exit();
}
?>
