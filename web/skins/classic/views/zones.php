<?php
//
// ZoneMinder web zones view file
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

$mids = null;
if ( isset($_REQUEST['mid']) ) {
  $mids = array();
  $mids[] = validInt($_REQUEST['mid']);
} else if ( isset($_REQUEST['mids']) and is_array($_REQUEST['mids']) ) {
  $mids = array_map(function($mid){return validCardinal($mid);}, $_REQUEST['mids'] );
} else if ($user->unviewableMonitorIds()) {
  $viewableMonitorIds = $user->viewableMonitorIds();
  if ( count($viewableMonitorIds) ) {
    $mids = dbFetchAll('SELECT Id FROM Monitors WHERE Deleted=false AND Id IN ('.implode(',', array_map(function(): string{return '?';}, $viewableMonitorIds)).')', 'Id', $viewableMonitorIds);
  } else {
    // IN () is a syntax error, so a user who can view no monitor has no zones
    $mids = array();
  }
} else {
  $mids = dbFetchAll('SELECT Id FROM Monitors WHERE Deleted=false', 'Id');
}

if ( !($mids and count($mids)) ) {
  $view = 'error';
  return;
}
$monitors = ZM\ZM_Object::Objects_Indexed_By_Id('ZM\Monitor', array('Id'=>$mids));
# A monitor the user may not view is left out, as a monitor that does not exist is.
$mids = array_values(array_filter($mids, function($mid) use ($monitors): bool { return isset($monitors[$mid]) and $monitors[$mid]->canView(); }));
# The page's script lists every monitor in $monitors, so it is cut down as well.
# refs GHSA-q3p6-4jqx-r5x2
$monitors = array_filter($monitors, function($monitor) use ($mids): bool { return in_array($monitor->Id(), $mids); });
if ( !count($mids) ) {
  $view = 'error';
  return;
}

xhtmlHeaders(__FILE__, translate('Zones'));
getBodyTopHTML();
echo getNavBarHTML();
?>
  <div id="page">
    <div class="w-100 py-1">
      <div class="float-left pl-3">
        <button type="button" id="backBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Back') ?>" disabled><i class="fa fa-arrow-left"></i></button>
        <button type="button" id="refreshBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Refresh') ?>" ><i class="fa fa-refresh"></i></button>
      </div>
      <div class="w-100 pt-2">
        <h2><?php echo translate('Zones') ?></h2>
      </div>
    </div>
    <div id="content">
<?php
  foreach ( $mids as $mid ) {
    $monitor = $monitors[$mid];
    $hasSize = ($monitor->ViewWidth() and $monitor->ViewHeight());
    # ViewWidth() and ViewHeight() are already rotated
    $minX = 0;
    $maxX = 100;
    $minY = 0;
    $maxY = 100;

    $zones = array();
    foreach ( dbFetchAll('SELECT * FROM Zones WHERE MonitorId=? ORDER BY Area DESC', NULL, array($mid)) as $row ) {
      $row['Points'] = coordsToPoints($row['Coords']);
      # Percent coordinates are always written with decimals; without any they are pixels
      if (!str_contains($row['Coords'], '.')) {
        convertPixelPointsToPercent($row['Points'], $monitor->ViewWidth(), $monitor->ViewHeight(), true);
      }

      $row['OutOfBounds'] = false;
      foreach ($row['Points'] as $point) {
        if ($point['x'] < $minX || $point['x'] > $maxX || $point['y'] < $minY || $point['y'] > $maxY) {
          $row['OutOfBounds'] = true;
          break;
        }
      }

      limitPoints($row['Points'], $minX, $minY, $maxX, $maxY);
      $row['Area'] = getPolyArea($row['Points']);
      $row['Coords'] = pointsToCoords($row['Points']);
      $row['AreaCoords'] = preg_replace('/\s+/', ',', $row['Coords']);
      $zones[] = $row;
    }

    $options = array('zones'=>true, 'state'=>true, 'mode'=>'single', 'width'=>'auto');
?>
    <div class="Monitor">
      <form name="contentForm" method="post" action="?view=<?php echo $view ?>">
<?php foreach ( $mids as $page_mid ) { ?>
        <input type="hidden" name="mids[]" value="<?php echo $page_mid ?>"/>
<?php } ?>
        <?php echo $monitor->getStreamHTML($options); ?>
        <div class="zones">
<?php if (!$hasSize) { ?>
          <p class="warning"><?php echo translate('ZoneNeedsResolution') ?></p>
<?php } ?>
          <table id="zonesTable" class="major">
            <thead>
              <tr>
                <th class="colName"><?php echo translate('Name') ?></th>
                <th class="colType"><?php echo translate('Type') ?></th>
                <th class="colUnits"><?php echo translate('AreaUnits') ?></th>
                <th class="colMark"><?php echo translate('Mark') ?></th>
              </tr>
            </thead>
            <tbody>
<?php
  foreach ($zones as $zone) {
?>
              <tr>
                <td class="colName"><?php echo makeLink('?view=zone&mid='.$mid.'&zid='.$zone['Id'], validHtmlStr($zone['Name']), $hasSize, 'data-on-click-true="streamCmdQuit"');
                  if ($zone['OutOfBounds']) {
                    echo ' <span class="text-warning" title="'.htmlspecialchars('Zone coordinates extend beyond image dimensions ('.$monitor->ViewWidth().'x'.$monitor->ViewHeight().'). Points have been clamped.').'">&nbsp;<i class="fa fa-exclamation-triangle"></i></span>';
                  }
                ?></td>
                <td class="colType"><?php echo validHtmlStr($zone['Type']) ?></td>
                <td class="colUnits"><?php echo intval($zone['Area'] / 10000 * $monitor->ViewWidth() * $monitor->ViewHeight()) ?>&nbsp;/&nbsp;<?php echo sprintf('%.2f', $zone['Area'] / 100) ?></td>
                <td class="colMark"><input type="checkbox" name="markZids[]" value="<?php echo $zone['Id'] ?>" data-on-click-this="configureDeleteButton"<?php if ( !$monitor->canEdit() ) { ?> disabled="disabled"<?php } ?>/></td>
              </tr>
<?php
  }
?>
            </tbody>
          </table>
          <div id="contentButtons">
            <button type="button" data-on-click-this="AddNewZone" data-url="?view=zone&amp;mid=<?php echo $monitor->Id() ?>&amp;zid=0" <?php echo ($hasSize and $monitor->canEdit()) ? '' : 'disabled="disabled"' ?>>
              <i class="material-icons">add_circle</i><span class="text"><?php echo translate('Add New Zone') ?></span>
            </button>
            <button type="submit" name="action" id="deleteBtn" value="delete" disabled="disabled">
              <i class="material-icons">delete</i><span class="text"><?php echo translate('Delete') ?></span>
            </button>
          </div>
        </div><!--zones-->
        <br class="clear"/>
      </form>
      </div><!--Monitor-->
<?php 
  } # end foreach monitor
?>
    </div>
  </div>
<?php
if (defined('ZM_JANUS_PATH') and ZM_JANUS_PATH) {
?>
  <script src="<?php echo cache_bust('js/adapter.min.js') ?>"></script>
  <script src="/javascript/janus/janus.js"></script>
<?php
}
if (defined('ZM_GO2RTC_PATH') and ZM_GO2RTC_PATH) {
  echo '<script type="module" src="js/video-stream.js"></script>'.PHP_EOL;
}
?>
  <script src="<?php echo cache_bust('js/MonitorStream.js') ?>"></script>
<?php xhtmlFooter() ?>
