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

// Control can be switched off in Options, as for the ajax and API entry points
if ( !defined('ZM_OPT_CONTROL') or !ZM_OPT_CONTROL ) {
  ZM\Warning('Control is disabled');
  return;
}

// Monitor control actions, require a monitor id and control view permissions for that monitor
if ( empty($_REQUEST['mid']) ) {
  ZM\Warning('Settings requires a monitor id');
  return;
}
if ( ! canView('Control', $_REQUEST['mid']) ) {
  ZM\Warning('Settings requires the Control permission');
  return;
}

require_once('includes/control_functions.php');
require_once('includes/Monitor.php');
$mid = validInt($_REQUEST['mid']);
if ( $action == 'control' ) {
  $monitor = new ZM\Monitor($mid);

  $ctrlCommand = buildControlCommand($monitor);
  if (!$monitor->sendControlCommand($ctrlCommand)) {
    // Stay on the control page, which shows the error, rather than going back as if it worked.
    $error_message .= 'Failed to send the control command to monitor '.$mid.'.<br/>';
    return;
  }
  // Back to the page the command came from, if that is on this server.
  $redirect = localRedirectUrl(isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '', '?view=control&mid='.$mid);
}
?>
