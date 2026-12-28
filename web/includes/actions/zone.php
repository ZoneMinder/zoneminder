<?php
//
// ZoneMinder web action file
// Copyright (C) 2019 ZoneMinder LLC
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

// Monitor edit actions, require a monitor id and edit permissions for that monitor
if ( !empty($_REQUEST['mid']) && canEdit('Monitors', $_REQUEST['mid']) ) {
  $mid = validInt($_REQUEST['mid']);
  if ( ($action == 'zone') && isset($_REQUEST['zid']) ) {
    $zid = validInt($_REQUEST['zid']);
    $monitor = new ZM\Monitor($mid);

    if ( !empty($zid) ) {
      $zone = dbFetchOne('SELECT * FROM Zones WHERE MonitorId=? AND Id=?', NULL, array($mid, $zid));
    } else {
      $zone = array();
    }

    if ( $_REQUEST['newZone']['Units'] == 'Percent' ) {
			foreach (array(
						'MinAlarmPixels','MaxAlarmPixels',
						'MinFilterPixels','MaxFilterPixels',
						'MinBlobPixels','MaxBlobPixels'
						) as $field ) {
				if ( isset($_REQUEST['newZone'][$field]) and $_REQUEST['newZone'][$field] )
					$_REQUEST['newZone'][$field] = intval(($_REQUEST['newZone'][$field]*$_REQUEST['newZone']['Area'])/100);
			}
		}

    unset($_REQUEST['newZone']['Points']);

    # convert these fields to integer e.g. NULL -> 0
    $types = array(
        'OverloadFrames' => 'integer',
        'ExtendAlarmFrames' => 'integer',
        );

    // Only a zone's own settings are taken from the form. Its monitor and id come
    // from mid and zid, which were checked above; column names are not case
    // sensitive in SQL, so this names what may be saved, not what may not.
    $columns = array_flip(array(
        'Name', 'Type', 'Units', 'NumCoords', 'Coords', 'Area', 'AlarmRGB', 'CheckMethod',
        'MinPixelThreshold', 'MaxPixelThreshold', 'MinAlarmPixels', 'MaxAlarmPixels',
        'FilterX', 'FilterY', 'MinFilterPixels', 'MaxFilterPixels', 'MinBlobPixels',
        'MaxBlobPixels', 'MinBlobs', 'MaxBlobs', 'OverloadFrames', 'ExtendAlarmFrames',
        ));

    $changes = getFormChanges($zone, $_REQUEST['newZone'], $types, $columns);

    if ( count($changes) ) {
      if ( $zid > 0 ) {
        dbQuery('UPDATE Zones SET '.implode(', ', $changes).' WHERE MonitorId=? AND Id=?', array($mid, $zid));
      } else {
        dbQuery('INSERT INTO Zones SET MonitorId=?, '.implode(', ', $changes), array($mid));
      }
      if ( daemonCheck() && ($monitor->Type() != 'WebSite') ) {
        $monitor->zmcControl('reload');
      }
      if ( ($_REQUEST['newZone']['Type'] == 'Privacy') && $monitor->Controllable() ) {
        $monitor->sendControlCommand('quit');
      }
    } // end if changes
    # HTTP_REFERER will typically be ?view=zone so no good.
    # if a referer is passed in $_REQUEST then use it otherwise go to ?view=zones.
    # The zone form always posts REFERER, empty when the form had no Referer
    # (a typed URL or bookmark); an empty $redirect renders the zone view with
    # this action's $zone, which has no Points. The form fills it from the
    # Referer its page was loaded with, which can be another site, so only go
    # back to it when it is on this server.
    $redirect = localRedirectUrl(isset($_REQUEST['REFERER']) ? $_REQUEST['REFERER'] : '', '?view=zones&mid='.$mid);
  } // end if action 
} // end if $mid and canEdit($mid)
?>
