<?php
//
// ZoneMinder web montagereview view file, $Date$, $Revision$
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


// ---------------------

// Montage Review -- show all (visible) monitors, and allow to review time ranges easily for all monitors.
//
// This is similar to the timeline view, but is NOT linked to events directly, and shows all monitors' images.
// It also will do a pseudo play function from history, as well as a live display of images.
//

// Valid query string:
//
//        &maxTime, minTime = string formats (locale) of starting and ending time for history (pass both or none), default = last hour
//                            if not specified, but current is, then should center 1 hour on current
//
//        &current = string format of time, where the slider is positioned first in history mode (normally only used in reloads, default = half scale)
//                   also used when jumping from event view to montagereview
//
//        &speed = one of the valid speeds below (see $speeds in php section, default = 1.0)
//
//        &scale = image size scale (.1 to 1.0, or 1.1 = fit, default = fit)
//
//        &live=1 whether to start in live mode, 1 = yes, 0 = no
//
//        &z1, &z2, etc. = initial monitor specific zoom, numeral is a monitor id, default = 1.0, used in page reloads normally
//
//        &group = group number of monitors to display, comes from console if set, default is none (i.e. not limited by group)
//
//        &fit = if present then use fit-mode and ignore scale
//

// It takes very high bandwidth to the server, and a pretty fast client to keep up with the image rate.  To reduce the rate
// change the playback slider to 0 and then it does not try to play at the same time it is scrubbing.
//

if ( !canView('Events') ) {
  $view = 'error';
  return;
}

require_once('includes/Filter.php');
include('_monitor_filters.php');
$resultMonitorFilters = buildMonitorsFilters();
$filterbar = $resultMonitorFilters['filterBar'];
$displayMonitors = $resultMonitorFilters['displayMonitors'];
$selected_monitor_ids = $resultMonitorFilters['selected_monitor_ids'];

$preference = ZM\User_Preference::find_one([
    'UserId'=>$user->Id(),
    'Name'=>'MontageSort'.(isset($_SESSION['GroupId']) ? is_array($_SESSION['GroupId']) ? implode(',', $_SESSION['GroupId']) : $_SESSION['GroupId']: '')
]);
if ($preference) {
  $monitors_by_id = array_to_hash_by_key('Id', $displayMonitors);
  $sorted_monitors = [];
  foreach (explode(',', $preference->Value()) as $id) {
    if (isset($monitors_by_id[$id])) {
      $sorted_monitors[] = $monitors_by_id[$id];
      unset($monitors_by_id[$id]);
    } else {
      ZM\Debug("Ordered monitor not found in monitorsById $id");
    }
  }
  // A monitor the saved order does not list (added since) goes after the listed ones.
  if (count($sorted_monitors)) $displayMonitors = array_merge($sorted_monitors, array_values($monitors_by_id));
}

$liveMode = 0; // default to live
if ( isset($_REQUEST['live']) && ($_REQUEST['live'] != '0') )
  $liveMode = 1;

// Parse input parameters -- note for future, validate/clean up better in case we don't get called from self.
// Live overrides all the min/max stuff but it is still processed

// The default (nothing at all specified) is for 1 hour so we do not read the whole database

// A real date and time: not unparsable (false, which would put a window around 1970) and not an
// impossible day such as 31 February, which strtotime() rolls into the next month.
$validRequestTime = function($time): bool {
  if (!is_string($time) or strtotime($time) === false) return false;
  $parsed = date_parse($time);
  return $parsed and !$parsed['error_count'] and !$parsed['warning_count'];
};

// A rejected bound counts as not given, both for the window below and for the
// filter terms built from the request.
foreach (array('minTime', 'maxTime') as $bound) {
  if (isset($_REQUEST[$bound]) and !$validRequestTime($_REQUEST[$bound])) unset($_REQUEST[$bound]);
}

if (isset($_REQUEST['current'])) {
  $defaultCurrentTime = validHtmlStr($_REQUEST['current']);
  $defaultCurrentTimeSecs = strtotime($defaultCurrentTime);
  if (!$validRequestTime($_REQUEST['current'])) unset($defaultCurrentTimeSecs);
}

// Range precedence: deprecated minTime/maxTime URL params (kept for old bookmarks)
// -> shared zmFilter_* date cookies (persisted from the events list and from
// montagereview navigation) -> last hour. refs #4976
if ( !isset($_REQUEST['minTime']) && !isset($_REQUEST['maxTime']) ) {
  if (isset($defaultCurrentTimeSecs)) {
    $minTime = date('Y-m-d H:i:s', $defaultCurrentTimeSecs - 1800);
    $maxTime = date('Y-m-d H:i:s', $defaultCurrentTimeSecs + 1800);
  } else {
    $time = time();
    # This view always needs a window to draw, but a stored one may only be used
    # when the request did not specify a filter. With a filter present the window
    # is guessed from its own DateTime terms below; falling back to the stored
    # window instead would narrow the filter the user asked for.
    $use_stored = !isset($_REQUEST['filter']);
    $maxTime = ($use_stored and isset($_COOKIE['zmFilter_EndDateTime']) and $_COOKIE['zmFilter_EndDateTime'])
      ? validHtmlStr($_COOKIE['zmFilter_EndDateTime']) : date('Y-m-d H:i:s', $time);
    $minTime = ($use_stored and isset($_COOKIE['zmFilter_StartDateTime']) and $_COOKIE['zmFilter_StartDateTime'])
      ? validHtmlStr($_COOKIE['zmFilter_StartDateTime']) : date('Y-m-d H:i:s', $time - 3600);
  }
} else {
  if (isset($_REQUEST['minTime']))
    $minTime = validHtmlStr($_REQUEST['minTime']);

  if (isset($_REQUEST['maxTime']))
    $maxTime = validHtmlStr($_REQUEST['maxTime']);

  // Only one end given: derive the other as the no-parameter default does
  if (!isset($maxTime)) {
    $maxTime = date('Y-m-d H:i:s', time());
  } else if (!isset($minTime)) {
    $minTime = date('Y-m-d H:i:s', strtotime($maxTime) - 3600);
  }
}

// AS a special case a "all" is passed in as an extreme interval - if so, clear them here and let the database query find them

if ( (strtotime($maxTime) - strtotime($minTime))/(365*24*3600) > 30 ) {
  // test years
  $minTime = null;
  $maxTime = null;
}

$filter = null;
if (isset($_REQUEST['filter'])) {
  $filter = ZM\Filter::parse($_REQUEST['filter']);
  $terms = $filter->terms();

	# Try to guess min/max time from filter
	foreach ($terms as &$term) {
    if ($term['attr'] == 'Notes') {
      # Tag it so edits persist, but do not seed from the stored value: we are
      # inside the branch where the request specified a filter, and that filter
      # must not be narrowed by what was last typed in another view.
      $term['cookie'] = 'Notes';
    } else if ($term['attr'] == 'StartDateTime') {
			if ($term['op'] == '<=' or $term['op'] == '<') {
				$maxTime = $term['val'];
			} else if ( $term['op'] == '>=' or $term['op'] == '>' ) {
				$minTime = $term['val'];
			}
    } else if ($term['attr'] == 'DateTime') {
			if ($term['op'] == '<=' or $term['op'] == '<') {
				$maxTime = $term['val'];
			} else if ( $term['op'] == '>=' or $term['op'] == '>' ) {
				$minTime = $term['val'];
			}
    }
  } # end foreach term
  $filter->terms($terms);
} else {
  $filter = new ZM\Filter();
  if (isset($_REQUEST['minTime']) && isset($_REQUEST['maxTime']) && (count($displayMonitors) != 0)) {
    $filter->addTerm(array('attr' => 'DateTime', 'op' => '>=', 'val' => $_REQUEST['minTime'], 'obr' => '1', 'cookie'=>'zmFilter_StartDateTime'));
    $filter->addTerm(array('attr' => 'DateTime', 'op' => '<=', 'val' => $_REQUEST['maxTime'], 'cnj' => 'and', 'cbr' => '1', 'cookie'=>'zmFilter_EndDateTime'));
    // No monitor terms here. The monitor filter bar renders its own control for
    // the selection, so repeating it as filter terms drew a second monitor
    // selector. Neither is needed for the query: the bar has already reduced
    // $displayMonitors, and loadEventData() asks for those ids. The MonitorId
    // branch this replaces was marked "this should be redundant" when written.
  } # end if REQUEST[Filter]
}
// The range comes from the request, stored cookies or the filter's date terms, and
// is written into the page script, so keep only what parses as a time and use its
// canonical form. refs GHSA-qm44-862r-fmq3
foreach (array('minTime', 'maxTime') as $rangeVar) {
  if (isset($$rangeVar) and ($$rangeVar !== null) and ($$rangeVar !== '')) {
    $rangeSecs = strtotime($$rangeVar);
    $$rangeVar = ($rangeSecs === false) ? null : date('Y-m-d H:i:s', $rangeSecs);
  }
}
if (!$liveMode) {
  # Stored selections are a convenience for the default, filter-less page: a
  # filter given in the request is authoritative and must not be widened or
  # narrowed by them (issue #5026). Resolved here rather than in Filter, which
  # renders whatever value it is handed and looks nothing up. Terms keep their
  # cookie name either way so edits still persist client-side.
  $use_stored = !isset($_REQUEST['filter']);
  $storedArchived = ($use_stored and isset($_COOKIE['Archived'])) ? $_COOKIE['Archived'] : '';
  $storedTags     = ($use_stored and isset($_COOKIE['eventsTags'])) ? $_COOKIE['eventsTags'] : '';
  $storedNotes    = ($use_stored and isset($_COOKIE['eventsNotes'])) ? $_COOKIE['eventsNotes'] : '';
  if (!$filter->has_term('Archived')) {
    $filter->addTerm(array('attr' => 'Archived', 'op' => '=', 'val' => $storedArchived, 'cnj' => 'and', 'cookie'=>'Archived'));
  }
  if (!$filter->has_term('DateTime', '>=')) {
    $filter->addTerm(array('attr' => 'DateTime', 'op' => '>=', 'val' => $minTime, 'cnj' => 'and', 'cookie'=>'zmFilter_StartDateTime'));
  }
  if (!$filter->has_term('DateTime', '<=')) {
    $filter->addTerm(array('attr' => 'DateTime', 'op' => '<=', 'val' => $maxTime, 'cnj' => 'and', 'cookie'=>'zmFilter_EndDateTime'));
  }
  if (!$filter->has_term('Tags')) {
    $filter->addTerm(array('attr' => 'Tags', 'op' => '=', 'val' => $storedTags,
      'cnj' => 'and', 'cookie'=>'eventsTags'));
  }
  if (!$filter->has_term('Notes')) {
    $filter->addTerm(array('cnj'=>'and', 'attr'=>'Notes', 'op'=> 'LIKE', 'val'=>$storedNotes, 'cookie'=>'eventsNotes'));
  }
}
if (count($filter->terms()) ) {
  # This is to enable the download button
  zm_session_start();
  $_SESSION['montageReviewFilter'] = $filter;
  session_write_close();
}

// Note that this finds incomplete events as well, and any frame records written, but still cannot "see" to the end frame
// if the bulk record has not been written - to be able to include more current frames reduce bulk frame sizes (event size can be large)
// Note we round up just a bit on the end time as otherwise you get gaps, like 59.78 to 00 in the next second, which can give blank frames when moved through slowly.

// For events that never wrote EndDateTime (zmc killed/crashed mid-event),
// fall back to StartDateTime + Length. Length is flushed to the DB every few
// seconds during recording, so it reflects the actual recorded duration even
// when zmc died. When Length is 0 too (an empty crash-orphaned event), fall
// back to StartDateTime so the event has no span. Otherwise the event would
// appear to extend across all the down-time, suggesting recorded video that
// doesn't exist.
$eventsSql = 'SELECT
  E.*, E.StartDateTime AS StartDateTime,UNIX_TIMESTAMP(E.StartDateTime) AS StartTimeSecs,
    CASE
      WHEN E.EndDateTime IS NOT NULL THEN E.EndDateTime
      WHEN E.Length > 0 THEN DATE_ADD(E.StartDateTime, INTERVAL FLOOR(E.Length) SECOND)
      ELSE E.StartDateTime
    END AS EndDateTime,
    CASE
      WHEN E.EndDateTime IS NOT NULL THEN UNIX_TIMESTAMP(E.EndDateTime)
      WHEN E.Length > 0 THEN UNIX_TIMESTAMP(E.StartDateTime) + E.Length
      ELSE UNIX_TIMESTAMP(E.StartDateTime)
    END AS EndTimeSecs,
    M.Name AS MonitorName,M.DefaultScale FROM Monitors AS M INNER JOIN Events AS E on (M.Id = E.MonitorId)
  WHERE 1 > 0
';

// This program only calls itself with the time range involved -- it does all monitors (the user can see, in the called group) all the time

$monitor_ids_sql = '';
if (count($user->unviewableMonitorIds())) {
  // IN () is a syntax error, so a user who can view no monitor matches nothing
  $viewableMonitorIds = $user->viewableMonitorIds();
  $eventsSql .= ' AND E.MonitorId IN ('.(count($viewableMonitorIds) ? implode(',', $viewableMonitorIds) : '0').')';
}
if ( count($selected_monitor_ids) ) {
  $monitor_ids_sql = ' IN (' . implode(',', array_map('intval', $selected_monitor_ids)).')';
  $eventsSql .= ' AND E.MonitorId '.$monitor_ids_sql;
}

$fitMode = 1;
$fit = isset($_REQUEST['fit']) ? validCardinal($_REQUEST['fit']) : '';
if ($fit !== '')
  $fitMode = $fit;

if (isset($_REQUEST['scale'])) {
  $defaultScale = (float)validNum($_REQUEST['scale']);
  if ($defaultScale <= 0 or $defaultScale > 1.1) $defaultScale = 1.0;
} else {
  $defaultScale = 1;
}

$speeds = [0, 0.1, 0.25, 0.5, 0.75, 1.0, 1.5, 2, 3, 5, 10, 20, 50];

if (isset($_REQUEST['speed'])) {
  $defaultSpeed = validNum($_REQUEST['speed']);
} else if (isset($_COOKIE['speed'])) {
  $defaultSpeed = validNum($_COOKIE['speed']);
} else {
  $defaultSpeed = 1;
}

$speedIndex = 5; // default to 1x
for ( $i = 0; $i < count($speeds); $i++ ) {
  if ( $speeds[$i] == $defaultSpeed ) {
    $speedIndex = $i;
    break;
  }
}

$initialDisplayInterval = 100;
// The page adapts its interval in tenths of a millisecond and sends it back as it is
$displayInterval = isset($_REQUEST['displayinterval']) ? validNum($_REQUEST['displayinterval']) : '';
if (is_numeric($displayInterval) and $displayInterval >= 0)
  $initialDisplayInterval = (float)$displayInterval;

$minTimeSecs = $maxTimeSecs = 0;
if (isset($minTime) && isset($maxTime)) {
  if ($minTime >= $maxTime) {
    if (!isset($error_message)) $error_message = '';
    $error_message .= 'Invalid minTime and maxTime specified.<br/>';
    if ($minTime > $maxTime) {
      $temp = $minTime;
      $minTime = $maxTime;
      $maxTime = $temp;
      $terms = $filter->terms();
      foreach ($terms as &$term) {
        if ($term['attr'] != 'DateTime' and $term['attr'] != 'StartDateTime') continue;
        if ($term['op'] == '>=' or $term['op'] == '>') $term['val'] = $minTime;
        else if ($term['op'] == '<=' or $term['op'] == '<') $term['val'] = $maxTime;
      }
      unset($term);
      $filter->terms($terms);
    }
  }
  $minTimeSecs = strtotime($minTime);
  $maxTimeSecs = strtotime($maxTime);
}
$eventsSql .= ' AND '.$filter->sql();
$eventsSql .= ' ORDER BY E.StartDateTime ASC';

$monitors = array();
foreach ($displayMonitors as $row) {
  if ($row['Type'] == 'WebSite')
    continue;
  $monitors[] = new ZM\Monitor($row);
}

xhtmlHeaders(__FILE__, translate('MontageReview') );
getBodyTopHTML();
?>
<div id="page">
  <?php echo getNavBarHTML() ?>
  <div id="content">
  <form id="montagereview_form" action="?" method="get">
    <input type="hidden" name="view" value="montagereview"/>
    <div id="header">
<?php
$filter_inline = filterSettingsInline();
// #mfbpanel holds more than the filter on this page. The scale and speed
// sliders, the pan/zoom/period buttons, Live, Fit, Download Video and the
// timeline are all inside it, and they stay behind when skin.js lifts the
// filter out into the sidebar extruder. So this flip icon is the only way to
// reach them in either mode and is rendered in both, as on montage and watch.
$html = '<a class="flip" href="#"
         data-flip-control-object="#mfbpanel"
         data-flip-control-run-after-func="applyChosen drawGraph"
         data-flip-control-run-after-complet-func="changeScale">
           <i id="mfbflip" class="material-icons md-18" data-icon-visible="filter_alt_off" data-icon-hidden="filter_alt"></i>
         </a>'.PHP_EOL;
$html .= '<div id="mfbpanel" class="'.($filter_inline ? '' : 'hidden-shift ').'container-fluid">'.PHP_EOL;
echo $html;
// The monitor attribute filters pick which cameras are shown and are rarely
// changed once set, so they sit behind their own control instead of taking rows
// of the filter bar. skin.js applies hidden-shift from data-initial-state-icon,
// which moves the block off screen while leaving it measurable so Chosen still
// initialises the selects inside it.
//
// The toggle is inline-only: in sidebar mode insertControlModuleMenu() moves the
// bar's contents into the extruder, which has its own control, so the toggle
// would be left expanding an emptied container in a panel that is now reachable.
if ($filter_inline) {
  echo '<a class="flip" href="#"
           data-flip-control-object="#monitorFilterBar"
           data-initial-state-icon="hidden"
           data-flip-control-run-after-func="applyChosen">
          <i class="material-icons md-18" data-icon-visible="expand_less" data-icon-hidden="expand_more"></i>
          '.translate('MonitorFilters').'
        </a>'.PHP_EOL;
}
// The container itself is rendered in both modes: it is where
// insertControlModuleMenu() collects the attribute filters from, so dropping it
// in sidebar mode would not move them to the sidebar, it would lose them. With
// no toggle there to do it, it carries the class that toggle would have applied,
// keeping the emptied container out of the visible panel.
echo '<div id="monitorFilterBar"'.($filter_inline ? '' : ' class="hidden-shift"').'>'.
  $resultMonitorFilters['filterBarWithoutMonitor'].'</div>'.PHP_EOL;
if (count($filter->terms())) {
  // The monitor selection is what those attribute filters produce, so it stays
  // on show with the event filter terms rather than collapsing with them. It is
  // spliced into simple_widget()'s own flex row so it sits on the same line;
  // emitted as a sibling it would take a row of its own.
  // The monitor attribute filters above decide which monitors exist to choose
  // between, so they are what the Monitor term should offer. Anything they
  // exclude cannot appear in these events either. Set on the filter before
  // asking it for a widget, rather than handed to the widget.
  $monitor_term_options = array();
  foreach ($resultMonitorFilters['displayMonitors'] as $m) {
    $monitor_term_options[$m['Id']] = $m['Id'].' '.validHtmlStr($m['Name']);
  }
  $filter->monitor_options($monitor_term_options);

  $terms_html = $filter->simple_widget();
  $spliced = 0;
  $terms_html = preg_replace(
    '/(<div id="fieldsTable"[^>]*>)/',
    '$1'.str_replace('$', '\\$', $resultMonitorFilters['monitorSelect']),
    $terms_html, 1, $spliced);
  echo $terms_html;
  if (!$spliced) {
    // simple_widget() no longer opens with that div; do not lose the control.
    ZM\Warning('Could not place the monitor selector in the filter terms row');
    echo '<div class="controlHeader">'.$resultMonitorFilters['monitorSelect'].'</div>';
  }
}
?>

<!--
        <div id="DateTimeDiv">
          <input type="text" name="minTime" id="minTime" value="<?php echo preg_replace('/T/', ' ', $minTime) ?>"/> to 
          <input type="text" name="maxTime" id="maxTime" value="<?php echo preg_replace('/T/', ' ', $maxTime) ?>"/>
        </div>
-->
        <div id="ScaleDiv">
          <label for="scaleslider"><?php echo translate('Scale')?></label>
          <input id="scaleslider" type="range" min="0.1" max="1.0" value="<?php echo $defaultScale ?>" step="0.10"/>
          <span id="scaleslideroutput"><?php echo number_format((float)$defaultScale,2,'.','')?> x</span>
        </div>
        <div id="SpeedDiv">
          <label for="speedslider"><?php echo translate('Speed') ?></label>
          <input id="speedslider" type="range" min="0" max="<?php echo count($speeds)-1?>" value="<?php echo $speedIndex ?>" step="1"/>
          <span id="speedslideroutput"><?php echo $speeds[$speedIndex] ?> fps</span>
        </div>
        <div id="ButtonsDiv">
          <button type="button" id="panleft"   data-on-click="click_panleft"    >&lt; <?php echo translate('Pan') ?></button>
          <button type="button" id="zoomin"    data-on-click="click_zoomin"     ><?php echo translate('In +') ?></button>
          <button type="button" id="zoomout"   data-on-click="click_zoomout"    ><?php echo translate('Out -') ?></button>
          <button type="button" id="last24" data-on-click="click_last24"     ><?php echo translate('24 Hour') ?></button>
          <button type="button" id="lasteight" data-on-click="click_lastEight"  ><?php echo translate('8 Hour') ?></button>
          <button type="button" id="lasthour"  data-on-click="click_lastHour"   ><?php echo translate('1 Hour') ?></button>
          <button type="button" id="allof"     data-on-click="click_all_events" ><?php echo translate('All Events') ?></button>
          <button type="button" id="liveButton"><?php echo translate('Live') ?></button>
          <button type="button" id="fit"       ><?php echo translate('Fit') ?></button>
          <button type="button" id="panright"  data-on-click="click_panright"   ><?php echo translate('Pan') ?> &gt;</button>
<?php
  if ($liveMode) {
    if (defined('ZM_FEATURES_SNAPSHOTS') and ZM_FEATURES_SNAPSHOTS and canEdit('Snapshots')) { ?>
          <button type="button" name="snapshotBtn" data-on-click-this="takeSnapshot">
            <i class="material-icons md-18">camera_enhance</i>
            &nbsp;<?php echo translate('Snapshot') ?>
          </button>
<?php
    }
  } else if (count($displayMonitors) != 0) {
?>
          <button type="button" id="eventsButton" data-on-click="click_events"><?php echo translate('Events') ?></button>
          <button type="button" id="downloadVideo" data-on-click="click_download"><?php echo translate('Download Video') ?></button>
<?php } // end if !live ?>
<button type="button" id="collapse" data-flip-control-object="#timelinediv" data-flip-control-run-after-func="drawGraph" title="<?php echo translate('Toggle timeline visibility');?>"> <!-- OR run redrawScreen? -->
            <i class="material-icons" data-icon-visible="history_toggle_off" data-icon-hidden="schedule"></i>
          </button>
        </div>
        <div id="timelinediv" class="hidden-shift">
          <canvas id="timeline"></canvas>
          <span id="scrubleft"></span>
          <span id="scrubright"></span>
          <span id="scruboutput"></span>
        </div>
      </div><!--flipMontageHeader-->
      <input type="hidden" name="fit" value="<?php echo $fitMode ?>"/>
      <input type="hidden" name="live" value="<?php echo $liveMode ?>"/>
    </div><!--header-->
  </form>
  <div id="monitors">
<?php
  // Monitor images - these had to be loaded after the monitors used were determined (after loading events)
  foreach ( $monitors as $m ) {
    echo '<canvas title="'.$m->Id().' '.validHtmlStr($m->Name()).'" width="'.($m->CaptureWidth() * $defaultScale).'" height="'.($m->CaptureHeight() * $defaultScale).'" id="Monitor'.$m->Id().'" style="border:1px solid '.validHtmlStr($m->WebColour()).'" monitor_id="'.$m->Id().'">No Canvas Support!!</canvas>
';
  }
?>
  </div>
  <p id="fps">evaluating fps</p>
  </div><!--content-->
</div><!--page-->
<script src="<?php echo cache_bust('skins/classic/js/export.js') ?>"></script>
<script src="<?php echo cache_bust('skins/classic/js/montage_common.js') ?>"></script>
<script src="<?php echo cache_bust('js/EventStream.js') ?>"></script>
<?php xhtmlFooter() ?>
