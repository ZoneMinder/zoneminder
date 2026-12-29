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
if (!canEdit('Monitors')) {
  ZM\Warning("Monitor actions require Monitors Permissions");
  return;
}

if ($action == 'save') {
  global $error_message;
  // An Id in the form would pick the monitor that save() writes, past the
  // permission check on each mid. refs GHSA-3hqq-jpvj-5m86
  unset($_REQUEST['newMonitor']['Id']);
  foreach ($_REQUEST['mids'] as $mid) {
    $mid = ValidInt($mid);
    if (!canEdit('Monitors', $mid)) {
      ZM\Warning('Cannot edit monitor '.$mid);
      continue;
    }
    $Monitor = new ZM\Monitor($mid);
    // Saving a monitor that failed to load would insert a new one, which needs
    // Monitors create permission. A deleted one is not edited either.
    // refs GHSA-3hqq-jpvj-5m86
    if (!$Monitor->Id() or $Monitor->Deleted()) {
      ZM\Warning('Refused to save monitor '.$mid.': the monitor no longer exists');
      $error_message .= 'Monitor '.validHtmlStr($mid).' no longer exists.<br/>';
      continue;
    }
    // Before stopping it, so a refused save leaves the monitor running.
    $refused = $Monitor->commandFieldChangesNotAllowed($_REQUEST['newMonitor']);
    if (count($refused)) {
      $error_message .= 'Changing '.implode(', ', $refused).' requires System edit permission.<br/>';
      continue;
    }
    if ($Monitor->Type() != 'WebSite') {
      $Monitor->zmcControl('stop');
    }
    if (!$Monitor->save($_REQUEST['newMonitor'])) {
      $error_message .= 'Error saving monitor: ' . $Monitor->get_last_error().'<br/>';
    }
    if ($Monitor->Capturing() != 'None' && $Monitor->Type() != 'WebSite') {
      $Monitor->zmcControl('start');
    }
  } // end foreach mid

  if ($error_message) {
    $view = 'console';
  } else {
    $redirect = '?view=console';
  }
} else {
  ZM\Warning("Unknown action $action in Monitor");
} // end if action == Delete
?>
