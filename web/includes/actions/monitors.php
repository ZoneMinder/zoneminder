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

// Monitor edit actions, monitor id derived, require edit permissions for that monitor
if ( ! canEdit('Monitors') ) {
  ZM\Warning("Monitor actions require Monitors Permissions");
  return;
}

if ( $action == 'save' ) {
  global $error_message;
  // An Id in the form would pick the monitor that save() writes, past the
  // permission check on each mid. refs GHSA-3hqq-jpvj-5m86
  unset($_REQUEST['newMonitor']['Id']);
  foreach ( $_REQUEST['mids'] as $mid ) {
    $mid = ValidInt($mid);
    if ( ! canEdit('Monitors', $mid) ) {
      ZM\Warning("Cannot edit monitor $mid");
      continue;
    }
    $Monitor = new ZM\Monitor($mid);
    // Saving a monitor that failed to load would insert a new one, which a user
    // limited to some monitors must not do.
    // refs GHSA-3hqq-jpvj-5m86
    if ( ! $Monitor->Id() ) {
      ZM\Warning("Refused to save monitor $mid: the monitor no longer exists");
      $error_message .= 'Monitor '.validHtmlStr($mid).' no longer exists.<br/>';
      continue;
    }
    if ( $Monitor->Type() != 'WebSite' ) {
      $Monitor->zmcControl('stop');
    }
    $Monitor->save($_REQUEST['newMonitor']);
    if ( $Monitor->Function() != 'None' && $Monitor->Type() != 'WebSite' ) {
      $Monitor->zmcControl('start');
    }
  } // end foreach mid
  $view = 'console';
} else {
  ZM\Warning("Unknown action $action in Monitor");
} // end if action == Delete
?>
