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

if ( !canEdit('System') ) {
  ZM\Warning('Need System permissions to update privacy');
  return;
}

global $error_message;

// Telemetry is written before the prompt flag so that if it cannot be saved the
// prompt stays visible and the user can retry, instead of disappearing while
// telemetry is still being sent.
if ( ($action == 'privacy') && isset($_POST['option']) ) {
  switch( $_POST['option'] ) {
  case '0' :
    if (dbQuery("UPDATE Config SET Value = '0' WHERE Name = 'ZM_TELEMETRY_DATA'") === null) {
      $error_message .= 'Error saving privacy settings: '.validHtmlStr(dbLastError()).'<br/>';
      ZM\Error('Error saving privacy settings: '.dbLastError());
      return;
    }
    if (dbQuery("UPDATE Config SET Value = '0' WHERE Name = 'ZM_SHOW_PRIVACY'") === null) {
      $error_message .= 'Error saving privacy settings: '.validHtmlStr(dbLastError()).'<br/>';
      ZM\Error('Error saving privacy settings: '.dbLastError());
      return;
    }
    $redirect = '?view='.getHomeView();
    break;
  case '1' :
    if (dbQuery("UPDATE Config SET Value = '1' WHERE Name = 'ZM_TELEMETRY_DATA'") === null) {
      $error_message .= 'Error saving privacy settings: '.validHtmlStr(dbLastError()).'<br/>';
      ZM\Error('Error saving privacy settings: '.dbLastError());
      return;
    }
    if (dbQuery("UPDATE Config SET Value = '0' WHERE Name = 'ZM_SHOW_PRIVACY'") === null) {
      $error_message .= 'Error saving privacy settings: '.validHtmlStr(dbLastError()).'<br/>';
      ZM\Error('Error saving privacy settings: '.dbLastError());
      return;
    }
    $redirect = '?view='.getHomeView();
    break;
  default: # Enable the privacy statement if we somehow submit something other than accept or decline
    if (dbQuery("UPDATE Config SET Value = '1' WHERE Name = 'ZM_SHOW_PRIVACY'") === null) {
      $error_message .= 'Error saving privacy settings: '.validHtmlStr(dbLastError()).'<br/>';
      ZM\Error('Error saving privacy settings: '.dbLastError());
      return;
    }
  } // end switch option
} // end if
?>
