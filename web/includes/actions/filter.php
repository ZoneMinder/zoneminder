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

global $error_message;
// Event scope actions, view permissions only required
if (!canView('Events')) {
	$error_message = 'You do not have permission to view Events.';
	ZM\Warning($error_message);
  return;
}

if (isset($_REQUEST['object']) and ($_REQUEST['object'] == 'filter')) {
  if ($action == 'addterm') {
    $_REQUEST['filter'] = addFilterTerm($_REQUEST['filter'], $_REQUEST['line']);
  } else if ($action == 'delterm') {
    $_REQUEST['filter'] = delFilterTerm($_REQUEST['filter'], $_REQUEST['line']);
  } else if (canView('Events')) {
    require_once('includes/Filter.php');
    $filter = new ZM\Filter(validCardinal($_REQUEST['Id']));

    if ($action == 'delete') {
      if (!empty($_REQUEST['Id'])) {
        if ($filter->canDelete()) {
          if ($filter->Background()) {
            $filter->control('stop');
          }
          if (!$filter->delete()) {
            $error_message .= 'Error deleting filter: '.htmlspecialchars(dbLastError()).'<br/>';
          } else {
            ZM\AuditAction('delete', 'filter', $_REQUEST['Id'], 'Name: '.$filter->Name());
          }
        } else {
          $error_message .= 'You do not have permission to delete the filter.<br/>';
        }
      } else {
        ZM\Error('No filter id passed when deleting');
      }
    } else if (( $action == 'Save' ) or ( $action == 'SaveAs' ) or ( $action == 'execute' )) {
      if (isset($_REQUEST['filter']['Name'])) {
        $_REQUEST['filter']['Name'] = is_string($_REQUEST['filter']['Name']) ? trim($_REQUEST['filter']['Name']) : '';
        if ((($action == 'Save') or ($action == 'SaveAs')) and ($_REQUEST['filter']['Name'] === '')) {
          $error_message .= 'Filter name is required.<br/>';
          return;
        }
      }
      $_REQUEST['filter']['Query']['sort_field'] = validStr($_REQUEST['filter']['Query']['sort_field']);
      $_REQUEST['filter']['Query']['sort_asc'] = validStr($_REQUEST['filter']['Query']['sort_asc']);
      $limit = validInt($_REQUEST['filter']['Query']['limit']);
      // A negative LIMIT is an SQL syntax error, which would stop the filter from ever running
      $_REQUEST['filter']['Query']['limit'] = ($limit === '') ? '' : (string)max(0, (int)$limit);
      $_REQUEST['filter']['Query']['skip_locked'] = isset($_REQUEST['filter']['Query']['skip_locked']) ? validInt($_REQUEST['filter']['Query']['skip_locked']) : 0;
      
      $_REQUEST['filter']['AutoCopy'] = empty($_REQUEST['filter']['AutoCopy']) ? 0 : 1;
      $_REQUEST['filter']['AutoCopyTo'] = empty($_REQUEST['filter']['AutoCopyTo']) ? 0 : $_REQUEST['filter']['AutoCopyTo'];
      $_REQUEST['filter']['AutoMove'] = empty($_REQUEST['filter']['AutoMove']) ? 0 : 1;
      $_REQUEST['filter']['AutoMoveTo'] = empty($_REQUEST['filter']['AutoMoveTo']) ? 0 : $_REQUEST['filter']['AutoMoveTo'];
      $_REQUEST['filter']['AutoArchive'] = empty($_REQUEST['filter']['AutoArchive']) ? 0 : 1;
      $_REQUEST['filter']['AutoTag'] = empty($_REQUEST['filter']['AutoTag']) ? 0 : 1;
      // The tag must exist; anything else turns the action off
      $autoTagId = $_REQUEST['filter']['AutoTagId'] ?? '';
      if (!is_scalar($autoTagId) or !preg_match('/^[1-9][0-9]*$/', (string)$autoTagId)
        or !dbFetchOne('SELECT Id FROM Tags WHERE Id=?', 'Id', array($autoTagId))) {
        $autoTagId = 0;
      }
      $_REQUEST['filter']['AutoTagId'] = $autoTagId;
      // zmfilter would run an interval of 0 again without pausing
      if (isset($_REQUEST['filter']['ExecuteInterval']) and ($_REQUEST['filter']['ExecuteInterval'] !== '')) {
        $_REQUEST['filter']['ExecuteInterval'] = max(1, (int)validCardinal($_REQUEST['filter']['ExecuteInterval']));
      }
      if (!$autoTagId) $_REQUEST['filter']['AutoTag'] = 0;
      $_REQUEST['filter']['AutoUnarchive'] = empty($_REQUEST['filter']['AutoUnarchive']) ? 0 : 1;
      // The view only renders this checkbox when ZM_OPT_FFMPEG is on, so leave the stored value alone otherwise
      if (ZM_OPT_FFMPEG) {
        $_REQUEST['filter']['AutoVideo'] = empty($_REQUEST['filter']['AutoVideo']) ? 0 : 1;
      } else {
        unset($_REQUEST['filter']['AutoVideo']);
      }
      // The view only renders this checkbox when ZM_OPT_UPLOAD is on, so leave the stored value alone otherwise
      if (ZM_OPT_UPLOAD) {
        $_REQUEST['filter']['AutoUpload'] = empty($_REQUEST['filter']['AutoUpload']) ? 0 : 1;
      } else {
        unset($_REQUEST['filter']['AutoUpload']);
      }
      // The view only renders this checkbox when ZM_OPT_EMAIL is on, so leave the stored value alone otherwise
      if (ZM_OPT_EMAIL) {
        $_REQUEST['filter']['AutoEmail'] = empty($_REQUEST['filter']['AutoEmail']) ? 0 : 1;
      } else {
        unset($_REQUEST['filter']['AutoEmail']);
      }
      // The view only renders this checkbox when ZM_OPT_MESSAGE is on, so leave the stored value alone otherwise
      if (ZM_OPT_MESSAGE) {
        $_REQUEST['filter']['AutoMessage'] = empty($_REQUEST['filter']['AutoMessage']) ? 0 : 1;
      } else {
        unset($_REQUEST['filter']['AutoMessage']);
      }
      $_REQUEST['filter']['AutoExecute'] = empty($_REQUEST['filter']['AutoExecute']) ? 0 : 1;
      $_REQUEST['filter']['AutoDelete'] = empty($_REQUEST['filter']['AutoDelete']) ? 0 : 1;
      $_REQUEST['filter']['UpdateDiskSpace'] = empty($_REQUEST['filter']['UpdateDiskSpace']) ? 0 : 1;
      $_REQUEST['filter']['Background'] = empty($_REQUEST['filter']['Background']) ? 0 : 1;
      $_REQUEST['filter']['Concurrent'] = empty($_REQUEST['filter']['Concurrent']) ? 0 : 1;
      $_REQUEST['filter']['LockRows'] = empty($_REQUEST['filter']['LockRows']) ? 0 : 1;
      // A filter deleted in another tab would be saved here as a new one
      if (($action == 'Save') and validCardinal($_REQUEST['Id']) and !$filter->Id()) {
        ZM\Warning('Filter not found for save');
        $error_message .= 'Filter not found.<br/>';
        return;
      }
      // Save overwrites the stored filter, so the user must be allowed to edit it as it is now,
      // not only as it would be after their changes (which could name them as the owner).
      // SaveAs and execute write a new filter, checked below with the changes applied.
      if ($filter->Id() and ($action == 'Save') and !$filter->canEdit()) {
        $error_message .= 'You do not have permission to save this filter.<br/>';
        return;
      }
      // The row written is the one named by the request's Id, which the check above covered
      unset($_REQUEST['filter']['Id']);
      $changes = $filter->changes($_REQUEST['filter']);
      ZM\Debug('Changes: ' . print_r($changes, true));

      // SaveAs always writes a new row, so pressing it on an unmodified filter
      // must still make a copy; every other action needs something to change.
      // save() inserts the filter's current values, so an empty $changes still
      // produces a copy with the original settings.
      if (count($changes) or ($action == 'SaveAs')) {
        $filter->set($changes); // apply changes so that canEdit can use new values

        // ZM_ALLOWED_COMMANDS narrows what "Execute command" may run. Refused
        // here so the operator is told now rather than finding out from a log
        // line the next time the filter runs; zmfilter.pl asks again at that
        // point, because a row can reach the database another way.
        if ($filter->AutoExecute() and $filter->AutoExecuteCmd()) {
          require_once('includes/Command.php');
          if (!commandAllowedByConfig($filter->AutoExecuteCmd())) {
            $error_message .= commandRefusedMessage().'<br/>';
            return;
          }
        }

        if ($filter->canEdit()) {
          $stop_after_save = false;
          if ($filter->Id() and ($action == 'Save')) {
            $stop_after_save = true;
          } else if ($action == 'execute') {
            # If there are changes use a temp filter to do the execute
            $filter->Name('_TempFilter'.time());
            $filter->Id(null);
          } else if ($action == 'SaveAs') {
            $filter->Id(null);
          }
          if (!$filter->save($changes)) {
            $error_message = $filter->get_last_error();
            return;
          }
          if (($action == 'SaveAs') and !$filter->Id()) {
            // No new Id means no copy exists; don't pretend by redirecting to the original.
            $error_message .= 'Failed to save a copy of the filter.<br/>';
            return;
          }
          if ($stop_after_save) {
            $filter->control('stop');
          }
          ZM\AuditAction('save', 'filter', $filter->Id(), 'Name: '.$filter->Name().' Action: '.$action);
          if ($action == 'Save' or $action == 'SaveAs' ) {
            // We update the request id so that the newly saved filter is auto-selected
            $_REQUEST['Id'] = $filter->Id();
          }
        } else {
          $error_message .= 'You do not have permission to save this filter.<br/>';
          return;
        }
      } # end if changes

      // The outcome of Execute goes on the redirect, so the filter page can say
      // whether it ran and a reload does not run the filter again.
      $executed = '';
      if ($action == 'execute') {
        if ($filter->canEdit()) {
          $status = $filter->execute();
          if (count($changes)) {
            $filter->delete();
            $filter->Id($_REQUEST['Id']);
          }
          $executed = $status ? '&executed=0' : '&executed=1';
        } else {
          $error_message .= 'You do not have permission to execute this filter.<br/>';
          // The redirect below would drop the message before the page renders.
          return;
        }
      } else if ($filter->Background()) {
        $filter->control('start');
      }
      global $redirect;
      $redirect = '?view=filter&Id='.$_REQUEST['Id'].$executed;

    } else if ($action == 'control') {
      if (!$filter->Id() or !$filter->canEdit()) {
        $error_message .= 'You do not have permission to control this filter.<br/>';
      } else if ( $_REQUEST['command'] == 'start'
        or $_REQUEST['command'] == 'stop'
        or $_REQUEST['command'] == 'restart'
      ) {
        $filter->control($_REQUEST['command'], $_REQUEST['ServerId']);
      } else {
        ZM\Error('Invalid command for filter ('.$_REQUEST['command'].')');
      }
    } // end if save or execute
  } // end if canView(Events)
} // end if object == filter
?>
