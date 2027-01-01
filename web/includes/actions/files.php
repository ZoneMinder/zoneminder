<?php
//
// ZoneMinder web action file
// Copyright (C) 2023 ZoneMinder Inc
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

global $error_message;

if ($action == 'delete') {
  if (!canEdit('System')) {
    $error_message .= 'You do not have System Edit permissions, you cannot delete files.<br/>';
    return;
  } // end if canEdit(System)

  $path = (!empty($_REQUEST['path'])) ? detaintPathAllowAbsolute($_REQUEST['path']) : ZM_DIR_EVENTS;
  $is_ok_path = false;
  # Compare resolved paths, as the files view does. A prefix test let "/events2" pass
  # for "/events", and a ".." segment or a symlink lead out of the Storage area.
  # A path that does not resolve is refused. refs GHSA-rvvp-pwwf-5g76
  $real = realpath($path);
  if ($real !== false) {
    foreach (ZM\Storage::find() as $storage) {
      $base = realpath($storage->Path());
      if ($base === false) continue;
      $base = rtrim($base, '/');
      if ($real === $base or strpos($real, $base.'/') === 0) {
        $is_ok_path = true;
      }
    }
  }
  if ($is_ok_path) $path = $real;
  $path_parts = pathinfo($path);

  # $is_ok_path was computed above but never consulted, so a path outside every
  # Storage area still reached unlink(). detaintPathAllowAbsolute() permits
  # absolute paths, so this is what keeps the delete inside a Storage area.
  if (!$is_ok_path) {
    $error_message .= 'Path is not valid. Path must be below a designated Storage area.<br/>';
    ZM\Warning("Refusing to delete files under '$path': not below a Storage area");
    return;
  }

  foreach ($_REQUEST['files'] as $file) {
    # Each entry is one file name in this folder, as the files view posts it.
    # A name with a slash could go through a symlink to a file outside the Storage area.
    if (!is_string($file) or strpos($file, '/') !== false) {
      ZM\Debug('Refusing to delete a file name that is not a single name');
      $error_message .= 'File name is not valid.<br/>';
      continue;
    }
    $full_path = $path.'/'.detaintPath($file);
    if (is_file($full_path)) {
      unlink($full_path);
    } else {
      ZM\Debug("$full_path is not a file");
      $error_message .= 'We do not support deleting directories at this time.<br/>';
    }
  }
} // end if object == filter
?>
