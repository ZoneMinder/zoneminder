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

// AI Dataset edit actions
if (!canEdit('System')) {
  ZM\Warning('Need System permissions to manage AI datasets');
  return;
}

global $error_message;

if ($action == 'save') {
  if (!empty($_REQUEST['id'])) {
    $dbDataset = dbFetchOne('SELECT * FROM AI_Datasets WHERE Id=?', NULL, [$_REQUEST['id']]);
    // A row deleted in another tab matches nothing, so the UPDATE would report a save that never happened.
    if (!$dbDataset) {
      ZM\Warning('AI dataset not found for save');
      $error_message .= 'AI dataset not found<br/>';
      $view = 'options';
      $_REQUEST['tab'] = 'ai_datasets';
      return;
    }
  } else {
    $dbDataset = array();
  }

  $newDataset = (isset($_REQUEST['newDataset']) and is_array($_REQUEST['newDataset'])) ? $_REQUEST['newDataset'] : array();

  // AI_Datasets.Name is unique, so a name another dataset already has is refused
  // here instead of by MySQL as a duplicate key error.
  if (isset($newDataset['Name']) and is_scalar($newDataset['Name'])) {
    $taken = dbFetchOne('SELECT Name AS Taken FROM AI_Datasets WHERE Name=? AND Id!=?',
      'Taken', array($newDataset['Name'], (int)validCardinal($_REQUEST['id'] ?? 0)));
    if ($taken !== false) {
      $error_message .= sprintf(translate('DatasetNameInUse'),
        validHtmlStr($newDataset['Name'])).'<br/>';
    }
  }

  // The modal marks these fields required, but only in the browser. A blank value
  // becomes NULL, which the NOT NULL column refuses with a raw DB error.
  foreach (array('Name'=>'Name', 'NumClasses'=>'Number of Classes') as $field=>$label) {
    $value = array_key_exists($field, $newDataset) ? $newDataset[$field] : ($dbDataset[$field] ?? null);
    if (!is_scalar($value) or trim((string)$value) === '') {
      ZM\Warning('Refusing to save AI dataset with an empty '.$field);
      $error_message .= 'AI dataset '.$label.' is required<br/>';
    }
  }

  $types = array();
  $changes = $error_message ? array() : getFormChanges($dbDataset, $newDataset, $types);

  if (count($changes)) {
    if (!empty($_REQUEST['id'])) {
      $result = dbQuery('UPDATE AI_Datasets SET '.implode(', ', $changes).' WHERE Id = ?',
        array($_REQUEST['id']) );
    } else {
      $result = dbQuery('INSERT INTO AI_Datasets SET '.implode(', ', $changes));
    }
    if ($result) {
      $refreshParent = true;
      ZM\AuditAction((!empty($_REQUEST['id']) ? 'update' : 'create'), 'ai_dataset',
        validCardinal(!empty($_REQUEST['id']) ? $_REQUEST['id'] : dbInsertId()),
        'Changed: '.implode(', ', array_keys($changes)));
    } else {
      $error_message .= 'Error saving dataset: '.validHtmlStr(dbLastError()).'<br/>';
    }
  }
  if (!$error_message) {
    $redirect = '?view=options&tab=ai_datasets';
  } else {
    // The modal posts view=ai_dataset, which has no view file, so show the error on the options page.
    $view = 'options';
    $_REQUEST['tab'] = 'ai_datasets';
  }
} else if ($action == 'delete') {
  if ( !empty($_REQUEST['markIds']) ) {
    foreach ($_REQUEST['markIds'] as $Id) {
      if (!dbQuery('DELETE FROM AI_Datasets WHERE Id=?', array($Id))) {
        $error_message .= 'Error deleting dataset: '.validHtmlStr(dbLastError()).'<br/>';
      } else {
        ZM\AuditAction('delete', 'ai_dataset', validCardinal($Id), '');
      }
    }
    if (!$error_message) $refreshParent = true;
  }
  if (!$error_message)
    $redirect = '?view=options&tab=ai_datasets';
} else {
  ZM\Error("Unknown action $action in saving AI Dataset");
}
?>
