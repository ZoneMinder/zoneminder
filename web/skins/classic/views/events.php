<?php
//
// ZoneMinder web events view file, $Date$, $Revision$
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

if ( !canView('Events') || (!empty($_REQUEST['execute']) && !canEdit('Events')) ) {
  $view = 'error';
  return;
}

require_once('includes/Event.php');
require_once('includes/Filter.php');
require_once('_monitor_filters.php'); // getFilterSelection() for shared zmFilter_* cookies

$eventsSql = 'SELECT E.*,M.Name AS MonitorName,M.DefaultScale FROM Monitors AS M INNER JOIN Events AS E on (M.Id = E.MonitorId) WHERE';
if (count($user->unviewableMonitorIds())) {
  $ids = $user->viewableMonitorIds();
  $user_monitor_ids = ' M.Id in ('.(count($ids) ? implode(',', array_map('intval', $ids)) : '0').')';
  $eventsSql .= $user_monitor_ids;
} else {
  $eventsSql .= ' 1';
}

$filter = isset($_REQUEST['filter_id']) ? new ZM\Filter(validCardinal($_REQUEST['filter_id'])) : new ZM\Filter();
if ( isset($_REQUEST['filter']) && is_array($_REQUEST['filter']) ) {
  $filter->set($_REQUEST['filter']);
}
 
if (!$filter->Id()) {
  $sharedMonitorId = getFilterSelection('MonitorId');
  if (is_array($sharedMonitorId)) $sharedMonitorId = implode(',', $sharedMonitorId);
  $sharedGroupId = getFilterSelection('GroupId');
  if (is_array($sharedGroupId)) $sharedGroupId = implode(',', $sharedGroupId);

  # The zmFilter_* cookies remember what was last selected in console, montage
  # and montagereview. They are a convenience for the default, filter-less page:
  # a filter given in the request is authoritative and must not be widened or
  # narrowed by them (issue #5026). Deciding here keeps it in the layer that
  # knows what was requested - Filter renders the value it is handed and looks
  # nothing up. Terms keep their cookie name either way, so edits still persist.
  $use_stored = !isset($_REQUEST['filter']);
  $storedMonitorId = $use_stored ? $sharedMonitorId : '';
  $storedGroupId   = $use_stored ? $sharedGroupId : '';
  $storedNotes     = ($use_stored and isset($_COOKIE['eventsNotes'])) ? $_COOKIE['eventsNotes'] : '';
  $storedTags      = ($use_stored and isset($_COOKIE['eventsTags'])) ? $_COOKIE['eventsTags'] : '';
  $storedArchived  = ($use_stored and isset($_COOKIE['zmFilterArchived'])) ? $_COOKIE['zmFilterArchived'] : '';
  $storedEndTime   = ($use_stored and isset($_COOKIE['zmFilter_EndDateTime'])) ? $_COOKIE['zmFilter_EndDateTime'] : '';
  # The only one with a default of its own: the list opens on the last hour.
  $storedStartTime = $use_stored
    ? (empty($_COOKIE['zmFilter_StartDateTime'])
        ? date('Y-m-d H:i:s', time()-3600) : $_COOKIE['zmFilter_StartDateTime'])
    : '';

  if (!$filter->has_term('Monitor')) {
    $filter->addTerm(array('cnj'=>'and', 'attr'=>'Monitor', 'op'=> '=',
      'val'=> $storedMonitorId, 'cookie'=>'zmFilter_MonitorId'), 0);
  }
  if (ZM\Group::find_one() and !$filter->has_term('Group'))
    $filter->addTerm(array('cnj'=>'and', 'attr'=>'Group', 'op'=> '=',
      'val'=> $storedGroupId, 'cookie'=>'zmFilter_GroupId'), 0);
  if (!$filter->has_term('Notes')) {
    $filter->addTerm(array('cnj'=>'and', 'attr'=>'Notes', 'op'=> 'LIKE',
      'val'=> $storedNotes, 'cookie'=>'eventsNotes'));
  }
  if (!$filter->has_term('DateTime', '>=') and !$filter->has_term('StartDateTime', '>=')) {
    $filter->addTerm(array('attr' => 'DateTime', 'op' => '>=',
      'val' => $storedStartTime, 'cnj' => 'and', 'cookie'=>'zmFilter_StartDateTime'));
  }
  if (!$filter->has_term('DateTime', '<=') and !$filter->has_term('StartDateTime', '<=')) {
    $filter->addTerm(array('attr' => 'DateTime', 'op' => '<=',
      'val' => $storedEndTime, 'cnj' => 'and', 'cookie'=>'zmFilter_EndDateTime'));
  }
  if (!$filter->has_term('Tags')) {
    $filter->addTerm(array('attr' => 'Tags', 'op' => '=',
      'val' => $storedTags, 'cnj' => 'and', 'cookie'=>'eventsTags'));
  }
  if (!$filter->has_term('Archived')) {
    $filter->addTerm(array('attr' => 'Archived', 'op' => '=',
      'val' => $storedArchived, 'cnj' => 'and', 'cookie'=>'zmFilterArchived'));
  }
  $filter->sort_terms(['Group','Monitor','DateTime','StartDateTime','EndDateTime','Notes','Tags','Archived']);
  #$filter->addTerm(array('cnj'=>'and', 'attr'=>'AlarmFrames', 'op'=> '>', 'val'=>'10'));
  #$filter->addTerm(array('cnj'=>'and', 'attr'=>'StartDateTime', 'op'=> '<=', 'val'=>''));
}

parseSort();

$filterQuery = $filter->querystring();

xhtmlHeaders(__FILE__, translate('Events'));
getBodyTopHTML();
echo getNavBarHTML();
?>
  <div id="page">
    <div id="content" class="container-fluid">
      <!-- Toolbar button placement and styling handled by bootstrap-tables -->
      <div id="toolbar" class="container-fluid">
        <div class="row">
          <div class="col-sm-1">
            <div id="leftButtons" class="buttons">
              <button id="backBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Back') ?>" disabled><i class="fa fa-arrow-left"></i></button>
              <button id="refreshBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Refresh') ?>" ><i class="fa fa-refresh"></i></button>
              <button id="tlineBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('ShowTimeline') ?>" ><i class="fa fa-history"></i></button>
              <button id="filterBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Filter') ?>"><i class="fa fa-filter"></i></button>
              <button id="tagsBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('ManageTags') ?>"><i class="fa fa-tags"></i></button>
              <a class="btn" href="#" data-flip-control-object="#fieldsTable"><i id="fbflip" class="material-icons" data-icon-visible="filter_alt_off" data-icon-hidden="filter_alt"></i></a>
            </div>
          </div> <!-- .col-sm-1-->
          <div class="col-sm-9">
  <?php
    if (!$filter->Id()) {
      echo $filter->simple_widget();
    } else {
      echo $filter->widget();
    }
  ?>

          </div> <!-- .col-sm-9-->
          <div class="col-sm-2">
            <div id="rightButtons" class="buttons">
              <button id="viewBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('View') ?>" disabled><i class="fa fa-binoculars"></i></button>
              <button id="archiveBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Archive') ?>" disabled><i class="fa fa-archive"></i></button>
              <button id="unarchiveBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Unarchive') ?>" disabled><i class="fa fa-file-archive-o"></i></button>
              <button id="editBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Edit') ?>" disabled><i class="fa fa-pencil"></i></button>
              <button id="exportBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Export') ?>" disabled><i class="fa fa-external-link"></i></button>
              <button id="downloadBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('DownloadVideo') ?>" disabled><i class="fa fa-download"></i></button>
              <button id="deleteBtn" class="btn btn-danger" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Delete') ?>" disabled><i class="fa fa-trash"></i></button>
            </div><!--#rightButtons .buttons-->
          </div> <!-- .col-sm-2-->
        </div> <!-- .row-->
      </div> <!-- #toolbar -->

      <div id="events" class="table-responsive">
      <!-- Table styling handled by bootstrap-tables -->
        <table
          id="eventTable"
          data-locale="<?php echo i18n() ?>"
          data-side-pagination="server"
          data-page-size="<?php echo ZM_WEB_EVENTS_PER_PAGE ?>"
          data-ajax="ajaxRequest"
          data-pagination="true"
          data-show-pagination-switch="true"
          data-page-list="[5, 10, 25, 50, 100, 200, 500, 1000, All]"
          data-search="true"
          data-cookie="true"
          data-cookie-same-site="Strict"
          data-cookie-id-table="zmEventsTable"
          data-cookie-expire="2y"
          data-remember-order="false"
          data-show-columns="true"
          data-show-export="true"
          data-uncheckAll="true"
          data-toolbar="#toolbar"
          data-sort-name="<?php echo $filter->sort_field() ?>"
          data-sort-order="<?php echo $filter->sort_asc() ? 'asc' : 'desc' ?>"
          data-server-sort="true"
          data-show-fullscreen="true"
          data-click-to-select="true"
          data-maintain-meta-data="true"
          data-buttons-class="btn btn-normal"
          data-show-jump-to="true"
          data-show-refresh="true"
          data-check-on-init="true"
          data-mobile-responsive="true"
          data-min-width="562"
          data-show-footer="true"
          class="table-sm table-borderless table"
          style="display:none;"
        >
          <thead class="thead-highlight">
            <!-- Row styling is handled by bootstrap-tables -->
            <tr>
              <th data-sortable="false" data-field="toggleCheck" data-checkbox="true"></th>
              <th data-sortable="false" data-field="Thumbnail" style="width: <?php echo ZM_WEB_LIST_THUMB_WIDTH?>px;"><?php echo translate('Thumbnail') ?></th>
              <th data-sortable="true" data-field="Id" class="EventId"><?php echo translate('Id') ?></th>
              <th data-sortable="true" data-field="Name" class="Name"><?php echo translate('Name') ?></th>
              <th data-sortable="true" data-field="Archived" class="Archived"><?php echo translate('Archived') ?></th>
              <th data-sortable="true" data-field="Emailed" class="Emailed"><?php echo translate('Emailed') ?></th>
              <th data-sortable="true" data-field="Monitor" class="Monitor"><?php echo translate('Monitor') ?></th>
              <th data-sortable="true" data-field="Cause" class="Cause" data-click-to-select="false"><?php echo translate('Cause') ?></th>
              <th data-sortable="true" data-field="Tags" class="Tags"><?php echo translate('Tags') ?></th>
              <th data-sortable="true" data-field="StartDateTime" class="StartDateTime"><?php echo translate('AttrStartTime') ?></th>
              <th data-sortable="true" data-field="EndDateTime" class="EndDateTime"><?php echo translate('AttrEndTime') ?></th>
              <th data-sortable="true" data-field="Length" data-footer-formatter="totalLengthFormatter" class="Length"><?php echo translate('Duration') ?></th>
<?php if (defined('ZM_OPT_USE_GEOLOCATION') and ZM_OPT_USE_GEOLOCATION) { ?>
              <th data-sortable="true" data-field="Location" class="Location"><?php echo translate('Location') ?></th>
<?php } ?>
              <th data-sortable="true" data-field="Frames" class="Frames"><?php echo translate('Frames') ?></th>
              <th data-sortable="true" data-field="AlarmFrames" class="AlarmFrames" data-switchable-label="<?php echo str_replace('<br/>', ' ', translate('AlarmBrFrames')) ?>"><?php echo translate('AlarmBrFrames') ?></th>
              <th data-sortable="true" data-field="TotScore" class="TotScore" data-switchable-label="<?php echo str_replace('<br/>', ' ', translate('TotalBrScore')) ?>"><?php echo translate('TotalBrScore') ?></th>
              <th data-sortable="true" data-field="AvgScore" class="AvgScore" data-switchable-label="<?php echo str_replace('<br/>', ' ', translate('AvgBrScore')) ?>"><?php echo translate('AvgBrScore') ?></th>
              <th data-sortable="true" data-field="MaxScore" class="MaxScore" data-switchable-label="<?php echo str_replace('<br/>', ' ', translate('MaxBrScore')) ?>"><?php echo translate('MaxBrScore') ?></th>
              <th data-sortable="false" data-field="Storage" class="Storage"><?php echo translate('Storage') ?></th>
              <th data-sortable="true" data-field="DiskSpace" data-footer-formatter="totalDiskSpaceFormatter" class="DiskSpace"><?php echo translate('DiskSpace') ?></th>
            </tr>
          </thead>
          <tbody>
          <!-- Row data populated via Ajax -->
          </tbody>
        </table>
      </div> <!--events-->
    </div><!--content-->
  </div><!-- #page -->
  <script src="<?php echo cache_bust('skins/classic/js/export.js') ?>"></script>
<?php xhtmlFooter() ?>
