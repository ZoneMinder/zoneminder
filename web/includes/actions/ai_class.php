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

// AI Object Class edit actions
if (!canEdit('System')) {
  ZM\Warning('Need System permissions to manage AI object classes');
  return;
}

global $error_message;

if ($action == 'save') {
  if (!empty($_REQUEST['id'])) {
    $dbClass = dbFetchOne('SELECT * FROM AI_Object_Classes WHERE Id=?', NULL, [$_REQUEST['id']]);
    // A row deleted in another tab matches nothing, so the UPDATE would report a save that never happened.
    if (!$dbClass) {
      ZM\Warning('AI object class not found for save');
      $error_message .= 'AI object class not found<br/>';
      $view = 'options';
      $_REQUEST['tab'] = 'ai_classes';
      return;
    }
  } else {
    $dbClass = array();
    // Add New Class is offered even when no dataset exists, so a new class can be
    // posted without a DatasetId, which the NOT NULL column refuses with a raw DB error.
    if ((int)validCardinal($_REQUEST['newClass']['DatasetId'] ?? 0) <= 0) {
      ZM\Warning('Refusing to save AI object class without a DatasetId');
      $error_message .= 'AI object class Dataset is required<br/>';
    } else if (!isset($_REQUEST['newClass']['ClassIndex']) or $_REQUEST['newClass']['ClassIndex'] === '') {
      // A new class left without an index gets the next one in its dataset.
      $_REQUEST['newClass']['ClassIndex'] = dbFetchOne(
        'SELECT COALESCE(MAX(ClassIndex)+1, 0) AS NextIndex FROM AI_Object_Classes WHERE DatasetId=?',
        'NextIndex', [validCardinal($_REQUEST['newClass']['DatasetId'] ?? 0)]);
    }
  }

  // Required in the browser only. A blank value would be written as NULL to a NOT NULL column.
  // A blank index on a new class was filled in above.
  $newClass = (isset($_REQUEST['newClass']) and is_array($_REQUEST['newClass'])) ? $_REQUEST['newClass'] : array();
  foreach (array('ClassName'=>'Name', 'ClassIndex'=>'Index') as $field=>$label) {
    if (!$error_message) {
      $value = array_key_exists($field, $newClass) ? $newClass[$field] : ($dbClass[$field] ?? null);
      if (!is_scalar($value) or trim((string)$value) === '') {
        ZM\Warning('Refusing to save AI object class with an empty '.$field);
        $error_message .= 'AI object class '.$label.' is required<br/>';
      }
    }
  }

  // An index is the number a dataset's model gives one class, so two classes
  // of a dataset can't share it.
  $taken = false;
  if (!$error_message) {
    $taken = dbFetchOne('SELECT ClassName FROM AI_Object_Classes WHERE DatasetId=? AND ClassIndex=? AND Id!=?',
      'ClassName', [
        (int)validCardinal($_REQUEST['newClass']['DatasetId'] ?? 0),
        (int)validCardinal($_REQUEST['newClass']['ClassIndex'] ?? 0),
        (int)validCardinal($_REQUEST['id'] ?? 0)]);
    if ($taken !== false) {
      $error_message .= sprintf(translate('ClassIndexInUse'), validHtmlStr($_REQUEST['newClass']['ClassIndex'] ?? ''),
        validHtmlStr($taken)).'<br/>';
    }
  }

  // ClassName is unique within a dataset, so another class with the name is refused
  // here instead of by MySQL as a duplicate key error.
  if (isset($_REQUEST['newClass']['ClassName']) and is_scalar($_REQUEST['newClass']['ClassName'])) {
    $takenName = dbFetchOne(
      'SELECT ClassName AS Taken FROM AI_Object_Classes WHERE DatasetId=? AND ClassName=? AND Id!=?',
      'Taken', [
        (int)validCardinal($_REQUEST['newClass']['DatasetId'] ?? 0),
        $_REQUEST['newClass']['ClassName'],
        (int)validCardinal($_REQUEST['id'] ?? 0)]);
    if ($takenName !== false) {
      $error_message .= sprintf(translate('ClassNameInUse'),
        validHtmlStr($_REQUEST['newClass']['ClassName'])).'<br/>';
    }
  }

  $types = array();
  $changes = $error_message ? array() : getFormChanges($dbClass, $_REQUEST['newClass'], $types);

  if (count($changes)) {
    if (!empty($_REQUEST['id'])) {
      $result = dbQuery('UPDATE AI_Object_Classes SET '.implode(', ', $changes).' WHERE Id = ?',
        array($_REQUEST['id']) );
    } else {
      $result = dbQuery('INSERT INTO AI_Object_Classes SET '.implode(', ', $changes));
    }
    if ($result) {
      $refreshParent = true;
      ZM\AuditAction((!empty($_REQUEST['id']) ? 'update' : 'create'), 'ai_class',
        validCardinal(!empty($_REQUEST['id']) ? $_REQUEST['id'] : dbInsertId()),
        'Changed: '.implode(', ', array_keys($changes)));
    } else {
      $error_message .= 'Error saving object class: '.validHtmlStr(dbLastError()).'<br/>';
    }
  }
  if (!$error_message) {
    $redirect = '?view=options&tab=ai_classes';
  } else {
    // The modal posts view=ai_class, which has no view file, so show the error on the options page.
    $view = 'options';
    $_REQUEST['tab'] = 'ai_classes';
  }
} else if ($action == 'delete') {
  if ( !empty($_REQUEST['markIds']) ) {
    foreach ($_REQUEST['markIds'] as $Id) {
      if (!dbQuery('DELETE FROM AI_Object_Classes WHERE Id=?', array($Id))) {
        $error_message .= 'Error deleting object class: '.validHtmlStr(dbLastError()).'<br/>';
      } else {
        ZM\AuditAction('delete', 'ai_class', validCardinal($Id), '');
      }
    }
    if (!$error_message) $refreshParent = true;
  }
  if (!$error_message)
    $redirect = '?view=options&tab=ai_classes';
} else {
  ZM\Error("Unknown action $action in saving AI Object Class");
}

// zmc reads the class names and aliases when it starts listening for ONVIF
// events, so restart the monitors that tag events with them.
if (!empty($refreshParent) and daemonCheck()) {
  foreach (ZM\Monitor::find(['Deleted'=>false, 'ONVIF_Event_Listener'=>true, 'ONVIF_Event_Tags'=>true]) as $monitor) {
    $monitor->zmcControl('restart');
  }
}
?>
