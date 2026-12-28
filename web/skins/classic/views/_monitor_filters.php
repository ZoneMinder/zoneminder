<?php
//
// ZoneMinder web console file, $Date$, $Revision$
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

// A multiple select posts a list of values. An element that is itself an array
// (Status[][]=x) is no value: it raises an array to string conversion warning
// in array_diff() and in the query binding, and is kept in the zmFilter_* cookie.
function filterSelectionScalars($value) {
  if (!is_array($value)) return $value;
  return array_values(array_filter($value, 'is_scalar'));
}

// Helper function to get filter value from request or cookie
// We get from request so that we can use bookmarks
// Otherwise everything is done in js in cookies.
function getFilterSelection($name) {
  $selectedValue = '';
  $cookieValue = '';
  $cookieName = 'zmFilter_'.$name;

  if (isset($_REQUEST[$name])) {
    $selectedValue = filterSelectionScalars($_REQUEST[$name]);
    $cookieValue = json_encode($selectedValue);
    if (!isset($_COOKIE[$cookieName]) or ($_COOKIE[$cookieName] != $cookieValue)) {
      zm_setcookie($cookieName, $cookieValue);
    }
  } else if (isset($_COOKIE[$cookieName])) {
    $cookieValue = $_COOKIE[$cookieName];
    if ($cookieValue && $cookieValue !== '') {
      // Try to decode JSON for array values
      $decoded = json_decode($cookieValue, true);
      $selectedValue = ($decoded !== null) ? filterSelectionScalars($decoded) : $cookieValue;
    }
  }
  return $selectedValue;
}

// The Name and Source filters take what was typed, so they must come back as a
// string. A cookie that happens to be valid JSON ("[12]", "123", "true") is
// decoded by getFilterSelection() into an array, int or bool, and preg_match()
// on an array is a TypeError that breaks every view built on the filter bar.
function getFilterText($name) {
  $value = getFilterSelection($name);
  if (is_string($value)) return $value;
  $cookieName = 'zmFilter_'.$name;
  if (!isset($_REQUEST[$name]) and isset($_COOKIE[$cookieName]) and is_string($_COOKIE[$cookieName]))
    return $_COOKIE[$cookieName];
  return '';
}

// The Name filter takes plain text or a regular expression, optionally in
// /pattern/flags form. strpos() cannot tell a leading '/' from none, so a
// delimited pattern was wrapped a second time, and text that is not a valid
// regular expression (an unclosed bracket, say) never fell back to a literal
// match because PHP 8 no longer sets $php_errormsg.
function monitorNameRegexp($filter) {
  $regexp = preg_match('/^\/.+\/[a-z]*$/i', $filter) ? $filter : '/'.str_replace('/', '\/', $filter).'/i';
  if (@preg_match($regexp, '') === false)
    $regexp = '/'.preg_quote($filter, '/').'/i';
  return $regexp;
}

// Deleted monitors are hidden from every monitor listing, which leaves no way
// to find one again after it has been deleted. 'Deleted' is therefore offered
// as a pseudo status in the Status filter: on its own it lists only the deleted
// monitors, alongside real statuses it adds them to that selection, and when it
// is not selected the listing stays restricted to live monitors as before.
//
// Returns a single WHERE fragment covering both Deleted and Status, and appends
// its bind values to $values. $statusColumn is the expression the caller uses
// for the live status, which differs between callers.
function monitorStatusFilterSql($statusFilter, &$values, $statusColumn) {
  if ($statusFilter === '' or $statusFilter === null) {
    $statuses = array();
  } else {
    $statuses = is_array($statusFilter) ? $statusFilter : array($statusFilter);
  }
  $include_deleted = in_array('Deleted', $statuses);
  $statuses = array_values(array_diff($statuses, array('Deleted')));

  if ($include_deleted and !count($statuses))
    return 'M.`Deleted`=true';

  $sql = 'M.`Deleted`=false';
  if (count($statuses)) {
    $sql .= ' AND '.$statusColumn.' IN ('.implode(',', array_fill(0, count($statuses), '?')).')';
    $values = array_merge($values, $statuses);
  }
  return $include_deleted ? '('.$sql.' OR M.`Deleted`=true)' : $sql;
}

// Resolve the shared monitor-attribute filters (ServerId/StorageId/Status/
// Capturing/Analysing/Recording/MonitorName/Source) to the set of viewable
// monitor ids they select, so views that filter events (which have no such
// columns) can constrain to those monitors. Returns null when no attribute
// filter is active (meaning "all monitors" -> caller should not constrain).
// Group and Monitor selection are handled as first-class event terms and are
// intentionally excluded here. refs #4976
function getFilteredMonitorIds() {
  require_once('includes/Monitor.php');

  $conditions = array();
  $values = array();
  foreach (array('ServerId', 'StorageId', 'Capturing', 'Analysing', 'Recording') as $filter) {
    $filterValue = getFilterSelection($filter);
    if ($filterValue === '' or $filterValue === array() or $filterValue === null)
      continue;
    $column = '`'.$filter.'`';
    if (is_array($filterValue)) {
      $conditions[] = $column.' IN ('.implode(',', array_map(function(): string {return '?';}, $filterValue)).')';
      $values = array_merge($values, $filterValue);
    } else {
      $conditions[] = $column.'=?';
      $values[] = $filterValue;
    }
  }
  # See buildMonitorsFilters(): Function=None monitors have no Monitor_Status row.
  # Appended last so the bind values stay in the same order as the conditions.
  $statusFilter = getFilterSelection('Status');
  $conditions[] = monitorStatusFilterSql($statusFilter, $values, "COALESCE(`Status`, 'NotRunning')");

  $monitorNameFilter = getFilterText('MonitorName');
  $sourceFilter = getFilterText('Source');

  if (count($conditions) == 1 and !$statusFilter and !$monitorNameFilter and !$sourceFilter)
    return null; // no attribute filter active -> all monitors

  $sql = 'SELECT M.* FROM Monitors AS M
    LEFT JOIN Monitor_Status AS S ON S.MonitorId=M.Id
    WHERE '.implode(' AND ', $conditions);
  $ids = array();
  foreach (dbFetchAll($sql, null, $values) as $row) {
    if (!visibleMonitor($row['Id']))
      continue; // never widen visibility beyond what the user may view

    if ($monitorNameFilter) {
      if (!preg_match(monitorNameRegexp($monitorNameFilter), $row['Name'])) continue;
    }
    if ($sourceFilter) {
      $Monitor = new ZM\Monitor($row);
      $regexp = monitorNameRegexp($sourceFilter);
      if (!preg_match($regexp, $Monitor->Source()) and !preg_match($regexp, $Monitor->Path()))
        continue;
    }
    $ids[] = $row['Id'];
  }
  return $ids;
}

function addFilterSelect($name, $options, $selectedValue=null, $label=null) {
  if ($selectedValue == null) $selectedValue = getFilterSelection($name);
  
  $html = '<span class="term '.$name.'Filter"><label>'.translate($label ? $label : $name).'</label>';
  $html .= '<span class="term-value-wrapper">';
  $html .= htmlSelect($name.'[]', $options,
    $selectedValue,
      array(
        'data-on-change-this'=>'monitorFilterOnChange',
        'class'=>'chosen',
        'multiple'=>'multiple',
        'data-placeholder'=>translate('All'),
      )
    );
  $html .= addButtonResetForFilterSelect($name.'[]');
  $html .= '</span>';
  $html .= '</span>'.PHP_EOL;
  return $html;
}

function addButtonResetForFilterSelect($nameSelect) {
  if (isset($_COOKIE['zmUseOldMenuView']) and $_COOKIE["zmUseOldMenuView"] === 'true') {
    $html = '';
  } else {
    $html = PHP_EOL . '
      <span class="btn-term-remove-all">
        <button type="button" name="clearAllBtn" data-on-click-this="resetSelectElement" data-select-target="'.$nameSelect.'">
          <i class="material-icons">clear</i>
          <span class="text"></span>
        </button>
      </span>' . PHP_EOL;
  }
  return $html;
}

function buildMonitorsFilters() {
  global $user, $Servers, $view;
  require_once('includes/Monitor.php');
  

  $storage_areas = ZM\Storage::find();
  $StorageById = array();
  foreach ($storage_areas as $S) {
    $StorageById[$S->Id()] = $S;
  }

  $ServersById = array();
  foreach ($Servers as $s) {
    $ServersById[$s->Id()] = $s;
  }

  $html =
'
<div class="controlHeader">

  <!-- Used to submit the form with the enter key -->
  <input type="submit" class="d-none"/>
  <input type="hidden" name="filtering" value=""/>
';
  $groupSql = '';
  if (canView('Groups')) {
    $GroupsById = array();
    foreach (ZM\Group::find() as $G) {
      $GroupsById[$G->Id()] = $G;
    }

    if (count($GroupsById)) {
      $group_id = getFilterSelection('GroupId');
      $html .= addFilterSelect('GroupId', ZM\Group::get_dropdown_options(), $group_id, 'Group');
      $groupSql = ZM\Group::get_group_sql($group_id);
    }
  }

  $selected_monitor_ids = getFilterSelection('MonitorId');
  if (!$selected_monitor_ids) {
    $selected_monitor_ids = array();
  } else if (!is_array($selected_monitor_ids)) {
    $selected_monitor_ids = array($selected_monitor_ids);
  }

  $conditions = array();
  $values = array();

  if ( $groupSql )
    $conditions[] = $groupSql;
  foreach ( array('ServerId','StorageId','Capturing','Analysing','Recording') as $filter ) {
    $filterValue = getFilterSelection($filter);
    if ( $filterValue ) {
      $column = '`'.$filter.'`';
      if ( is_array($filterValue) ) {
        $conditions[] = $column.' IN ('.implode(',', array_map(function(): string{return '?';}, $filterValue)).')';
        $values = array_merge($values, $filterValue);
      } else {
        $conditions[] = $column.'=?';
        $values[] = $filterValue;
      }
    }
  } # end foreach filter

  # Function=None monitors have no Monitor_Status row, so the LEFT JOIN leaves
  # S.Status NULL. Treat a missing status as NotRunning so that filter matches
  # them, mirroring the NULL->NotRunning coalesce used for display in console.php.
  # This also carries the Deleted restriction - see monitorStatusFilterSql().
  $conditions[] = monitorStatusFilterSql(getFilterSelection('Status'), $values, "COALESCE(`Status`, 'NotRunning')");

  if (count($user->unviewableMonitorIds()) ) {
    $ids = $user->viewableMonitorIds();
    // IN () is a syntax error, so a user who can view no monitor matches nothing
    $conditions[] = 'M.Id IN ('.(count($ids) ? implode(',',array_map(function(): string{return '?';}, $ids)) : '0').')';
    $values = array_merge($values, $ids);
  }

  $monitorNameValue = getFilterText('MonitorName');
  $html .= '<span class="term MonitorNameFilter"><label>'.translate('Name').'</label>';
  $html .= '<span class="term-value-wrapper">';
  $html .= '<input type="text" name="MonitorName" value="'.($monitorNameValue ? validHtmlStr($monitorNameValue) : '').'" placeholder="'.translate('text or regular expression').'" data-on-input="monitorFilterOnChange"/></span>';
  $html .= '</span>'.PHP_EOL;

  $html .= addFilterSelect('Capturing', ['None'=>translate('None'), 'Always'=>translate('Always'), 'OnDemand'=>translate('On Demand')]);
  $html .= addFilterSelect('Analysing', ['None'=>translate('None'), 'Always'=>translate('Always')]);
  $html .= addFilterSelect('Recording', ['None'=>translate('None'), 'OnMotion'=>translate('On Motion'),'Always'=>translate('Always')]);

  if ( count($ServersById) > 1 ) {
    $html .= '<span class="term ServerFilter"><label>'. translate('Server').'</label>';
    $html .= '<span class="term-value-wrapper">';
    $html .= htmlSelect('ServerId[]', $ServersById,
      getFilterSelection('ServerId') ?: '',
      array(
        'data-on-change-this'=>'monitorFilterOnChange',
        'class'=>'chosen',
        'multiple'=>'multiple',
        'data-placeholder'=>translate('All'),
      )
    );
    $html .= addButtonResetForFilterSelect('ServerId[]');
    $html .= '</span>';
    $html .= '</span>';
  } # end if have Servers

  if ( count($StorageById) > 1 ) {
    $html .= '<span class="term StorageFilter"><label>'.translate('Storage').'</label>';
    $html .= '<span class="term-value-wrapper">';
    $html .= htmlSelect('StorageId[]', $StorageById,
      getFilterSelection('StorageId') ?: '',
      array(
        'data-on-change-this'=>'monitorFilterOnChange',
        'class'=>'chosen',
        'multiple'=>'multiple',
        'data-placeholder'=>translate('All'),
      ) );
    $html .= addButtonResetForFilterSelect('StorageId[]');
    $html .= '</span>';
    $html .= '</span>';
  } # end if have Storage Areas

  $html .= '<span class="term StatusFilter"><label>'.translate('Status').'</label>';
  $status_options = array(
    'Unknown' => translate('StatusUnknown'),
    'NotRunning' => translate('StatusNotRunning'),
    'Running' => translate('StatusRunning'),
    'Connected' => translate('StatusConnected'),
    'Deleted' => translate('StatusDeleted'),
    );
  $html .= '<span class="term-value-wrapper">';
  $html .= htmlSelect( 'Status[]', $status_options,
    getFilterSelection('Status') ?: '',
    array(
      'data-on-change-this'=>'monitorFilterOnChange',
      'class'=>'chosen',
      'multiple'=>'multiple',
      'data-placeholder'=>translate('All')
    ) );
  $html .= addButtonResetForFilterSelect('Status[]');
  $html .= '</span>';
  $html .= '</span>';

  $sourceValue = getFilterText('Source');
  $html .= '<span class="term SourceFilter"><label>'.translate('Source').'</label>';
  $html .= '<span class="term-value-wrapper">';
  $html .= '<input type="text" name="Source" value="'.($sourceValue ? validHtmlStr($sourceValue) : '').'" placeholder="'.translate('text or regular expression').'"/>';
  $html .= '</span>';
  $html .= '</span>';

  $sqlFrom = 'SELECT M.*, S.*, E.*
    FROM Monitors AS M
    LEFT JOIN Monitor_Status AS S ON S.MonitorId=M.Id
    LEFT JOIN Event_Summaries AS E ON E.MonitorId=M.Id
    WHERE ';
  # The "all available" count is what the filters are counted against, so it
  # stays restricted to live monitors however the Status filter is set.
  $sqlAll = $sqlFrom.'M.`Deleted`=false';
  $sqlSelected = $sqlFrom . implode(' AND ', $conditions).' ORDER BY Sequence ASC';
  $monitors = dbFetchAll($sqlSelected, null, $values);

  $colAllAvailableMonitors = 0;
  foreach ( dbFetchAll($sqlAll) as $row ) {
    if ( visibleMonitor($row['Id']) ) { #We count only available monitors.
      ++$colAllAvailableMonitors;
    }
  }
  
  $displayMonitors = array();
  $monitors_dropdown = array();

  $monitorNameFilter = getFilterText('MonitorName');
  $sourceFilter = getFilterText('Source');

  # Check to see if the selected monitor_id is in the results.
  if ( count($selected_monitor_ids) ) {
    $found_selected_monitor = false;

    for ( $i = 0; $i < count($monitors); $i++ ) {
      if ( !visibleMonitor($monitors[$i]['Id']) ) {
        continue;
      }

      if ( $monitorNameFilter ) {
        $Monitor = new ZM\Monitor($monitors[$i]);
        if ( !preg_match(monitorNameRegexp($monitorNameFilter), $Monitor->Name()) ) {
          continue;
        }
      }

      if ( $sourceFilter ) {
        $Monitor = new ZM\Monitor($monitors[$i]);
        $regexp = monitorNameRegexp($sourceFilter);
        if ( !preg_match($regexp, $Monitor->Source()) ) {
          if ( !preg_match($regexp, $Monitor->Path()) ) {
            continue;
          }
        }
      }

      if ( in_array($monitors[$i]['Id'], $selected_monitor_ids) ) {
        $found_selected_monitor = true;
      }
    } // end foreach monitor
    if ( !$found_selected_monitor ) {
      $selected_monitor_ids = array();
    }
  } // end if a monitor was specified

  for ( $i = 0; $i < count($monitors); $i++ ) {
    if ( !visibleMonitor($monitors[$i]['Id']) ) {
      #ZM\Debug('Monitor '.$monitors[$i]['Id'].' is not visible');
      continue;
    }

    if ( $monitorNameFilter ) {
      $Monitor = new ZM\Monitor($monitors[$i]);
      if ( !preg_match(monitorNameRegexp($monitorNameFilter), $Monitor->Name()) ) {
        continue;
      }
    }

    if ( $sourceFilter ) {
      $Monitor = new ZM\Monitor($monitors[$i]);
      $regexp = monitorNameRegexp($sourceFilter);
      ZM\Debug("Using $regexp for source");
      if ( !preg_match($regexp, $Monitor->Source()) ) {
        ZM\Debug("Source didn't match $regexp ".$Monitor->Source());
        if ( !preg_match($regexp, $Monitor->Path()) ) {
          continue;
        }
      }
    }

    $monitors_dropdown[$monitors[$i]['Id']] = $monitors[$i]['Id'].' '.$monitors[$i]['Name'];

    if ( count($selected_monitor_ids) and ! in_array($monitors[$i]['Id'], $selected_monitor_ids) ) {
      continue;
    }
    $displayMonitors[] = $monitors[$i];
  } # end foreach monitor
  # Built into its own string as well as appended, so a caller can place the
  # resulting selection somewhere other than beside the attributes that produced
  # it. See monitorSelect and filterBarWithoutMonitor in the return below.
  $monitor_select_html = '<span class="term MonitorFilter"><label>'.translate('Monitor').'</label>';
  $monitor_select_html .= '<span class="term-value-wrapper">';
  $monitor_select_html .= htmlSelect('MonitorId[]', $monitors_dropdown, $selected_monitor_ids,
    array(
      'data-on-change-this'=>'monitorFilterOnChange',
      'class'=>'chosen',
      'multiple'=>'multiple',
      'data-placeholder'=>translate('All'),
    ) );
  $monitor_select_html .= addButtonResetForFilterSelect('MonitorId[]');
  $monitor_select_html .= '</span>';
  $monitor_select_html .= '</span>';
  $html .= $monitor_select_html;
  # Repurpose this variable to be the list of MonitorIds as a result of all the filtering
  $display_monitor_ids = array_map(function(array $monitor_row){return $monitor_row['Id'];}, $displayMonitors);

  $html .= '</div>';

  return [
    "filterBar" => $html,
    // The monitor selection on its own, and the attribute filters without it.
    // Both are slices of filterBar, which is unchanged for existing callers.
    "monitorSelect" => $monitor_select_html,
    "filterBarWithoutMonitor" => str_replace($monitor_select_html, '', $html),
    "displayMonitors" => $displayMonitors,
    "storage_areas" => $storage_areas, //Console page
    "StorageById" => $StorageById, //Console page
    "colAllAvailableMonitors" => $colAllAvailableMonitors, //Console page
    "selected_monitor_ids" => $selected_monitor_ids
  ];
}
?>
