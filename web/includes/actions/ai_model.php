<?php
//
// ZoneMinder web action file
// Copyright (C) 2024 ZoneMinder LLC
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

// AI Model edit actions
if (!canEdit('System')) {
  ZM\Warning('Need System permissions to manage AI models');
  return;
}

global $error_message;

if ($action == 'save') {
  if (!empty($_REQUEST['id'])) {
    $dbModel = dbFetchOne('SELECT * FROM AI_Models WHERE Id=?', NULL, [$_REQUEST['id']]);
    // A row deleted in another tab matches nothing, so the UPDATE would report a save that never happened.
    if (!$dbModel) {
      ZM\Warning('AI model not found for save');
      $error_message .= 'AI model not found<br/>';
      $view = 'options';
      $_REQUEST['tab'] = 'ai_models';
      return;
    }
  } else {
    $dbModel = array();
  }

  $newModel = (isset($_REQUEST['newModel']) and is_array($_REQUEST['newModel'])) ? $_REQUEST['newModel'] : array();

  // The modal marks Name required, but only in the browser. A blank value
  // becomes NULL, which the NOT NULL column refuses with a raw DB error.
  $name = array_key_exists('Name', $newModel) ? $newModel['Name'] : ($dbModel['Name'] ?? null);
  if (!is_scalar($name) or trim((string)$name) === '') {
    ZM\Warning('Refusing to save AI model with an empty Name');
    $error_message .= 'AI model Name is required<br/>';
  }

  $types = array();
  $changes = $error_message ? array() : getFormChanges($dbModel, $newModel, $types);

  if (count($changes)) {
    if (!empty($_REQUEST['id'])) {
      $result = dbQuery('UPDATE AI_Models SET '.implode(', ', $changes).' WHERE Id = ?',
        array($_REQUEST['id']) );
    } else {
      $result = dbQuery('INSERT INTO AI_Models SET '.implode(', ', $changes));
    }
    if ($result) {
      $refreshParent = true;
      ZM\AuditAction((!empty($_REQUEST['id']) ? 'update' : 'create'), 'ai_model',
        validCardinal(!empty($_REQUEST['id']) ? $_REQUEST['id'] : dbInsertId()),
        'Changed: '.implode(', ', array_keys($changes)));
    } else {
      $error_message .= 'Error saving model: '.validHtmlStr(dbLastError()).'<br/>';
    }
  }
  if (!$error_message) {
    $redirect = '?view=options&tab=ai_models';
  } else {
    // The modal posts view=ai_model, which has no view file, so show the error on the options page.
    $view = 'options';
    $_REQUEST['tab'] = 'ai_models';
  }
} else if ($action == 'delete') {
  if ( !empty($_REQUEST['markIds']) ) {
    foreach ($_REQUEST['markIds'] as $Id) {
      if (!dbQuery('DELETE FROM AI_Models WHERE Id=?', array($Id))) {
        $error_message .= 'Error deleting model: '.validHtmlStr(dbLastError()).'<br/>';
      } else {
        ZM\AuditAction('delete', 'ai_model', validCardinal($Id), '');
      }
    }
    if (!$error_message) $refreshParent = true;
  }
  if (!$error_message)
    $redirect = '?view=options&tab=ai_models';
} else {
  ZM\Error("Unknown action $action in saving AI Model");
}
?>
