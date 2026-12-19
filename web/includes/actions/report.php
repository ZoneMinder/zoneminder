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

// System edit actions
//if (!canEdit('System') ) {
  //ZM\Warning('Need System permissions to add servers');
  //return;
//}

require_once('includes/Report.php');
if (!empty($_REQUEST['id'])) {
  $report = new ZM\Report(validCardinal($_REQUEST['id']));
} else {
  $report = new ZM\Report();
}
global $redirect;
global $error_message;

if (!empty($_REQUEST['id']) and !$report->Id()) {
  // Saving a report that failed to load would insert a new row
  ZM\Warning('Report '.$_REQUEST['id'].' not found');
  $redirect = '?view=reports';
  return;
}

// Reports show events, so creating, changing or deleting one needs Events edit.
// refs GHSA-qjp3-3p3v-w5x7
if (!$report->canEdit()) {
  ZM\Warning('You do not have permission to edit reports');
  $error_message .= 'You do not have permission to edit reports.<br/>';
  return;
}

if ($action == 'save') {
  $posted = isset($_REQUEST['Report']) && is_array($_REQUEST['Report']) ? $_REQUEST['Report'] : array();
  // The row written is the one named by the request's id, which was checked above
  unset($posted['Id']);
  // A report runs its filter for whoever views it, so it may only name a filter the
  // user saving it may view.
  if (isset($posted['FilterId']) and $posted['FilterId'] !== '') {
    require_once('includes/Filter.php');
    $filter = is_scalar($posted['FilterId']) ? new ZM\Filter(validCardinal($posted['FilterId'])) : null;
    if (!$filter or !$filter->Id() or !$filter->canView()) {
      ZM\Warning('Report filter '.(is_scalar($posted['FilterId']) ? $posted['FilterId'] : '').' not found or not viewable');
      $error_message .= 'You do not have permission to use that filter.<br/>';
      return;
    }
  }
  $changes = $report->changes($posted);

  if (count($changes)) {
    if (!$report->save($changes)) {
      $error_message .= "Error saving report: " . $report->get_last_error().'</br>';
    } else {
      $redirect = '?view=report&id='.$report->Id();
    }
  }
} else if ($action == 'delete') {
  $report->delete();
  $redirect = '?view=reports';
} else {
  ZM\Error("Unknown action $action in saving Report");
}
?>
