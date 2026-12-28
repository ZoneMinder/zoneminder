<?php
//
// ZoneMinder file view file
// Copyright (C) 2001-2008 Philip Coombes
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

if (!(canView('Events') or canView('Snapshots'))) {
  $view = 'error';
  return;
}

$archivetype = isset($_REQUEST['type']) ? $_REQUEST['type'] : '';
if ( !$archivetype ) {
  ZM\Error('No archive type given to archive.php. Please specify a tar or zip archive.');
  return;
}

switch ($archivetype) {
  case 'tar.gz':
    $mimetype = 'gzip';
    $file_ext = 'tar.gz';
    break;
  case 'tar':
    $mimetype = 'tar';
    $file_ext = 'tar';
    break;
  case 'zip':
    $mimetype = 'zip';
    $file_ext = 'zip';
    break;
  default:
    $mimetype = NULL;
    $file_ext = NULL;
}

if ( !$mimetype ) {
  ZM\Error('Unsupported archive type specified. Supported archives are tar and zip');
  return;
}

$connkey = isset($_REQUEST['connkey'])?$_REQUEST['connkey']:'';
# The default name below is built from connkey, so connkey must not be able
# to add a path to it. Same filter as exportEvents(). refs GHSA-863f-vp6q-j9p4
$connkey = preg_replace('/[^\w\-.]/', '', $connkey);
$filename = isset($_REQUEST['file'])?$_REQUEST['file']:exportOwnerPrefix()."zmExport_$connkey.$file_ext";
# The archive name must be a single path component, not a path. Stripping only
# '/' left '..' intact (GHSA-fvx4-86xp-9v22); a value with a directory
# separator, a null byte, or a '.'/'..' traversal is a crafted request, so fall
# back to the generated default.
if ( $filename === '' or $filename === '.' or $filename === '..'
    or preg_match('@[/\\\\]@', $filename) or strpos($filename, "\0") !== false )
  $filename = exportOwnerPrefix()."zmExport_$connkey.$file_ext";

if (!exportNameBelongsToUser($filename)) {
  ZM\Warning('Refusing an archive that does not belong to the requesting user.');
  return;
}

$filename_path = ZM_DIR_EXPORTS.'/'.$filename;
ZM\Debug('downloading archive from '.$filename_path);
# Backstop: resolve the final path and refuse anything that is not at or below
# ZM_DIR_EXPORTS, including through a symlink.
$real_base = realpath(ZM_DIR_EXPORTS);
$real_path = realpath($filename_path);
$within_exports = ($real_base !== false and $real_path !== false
    and ($real_path === $real_base or strpos($real_path, $real_base.DIRECTORY_SEPARATOR) === 0));
if ( is_readable($filename_path) and $within_exports ) {
  while (ob_get_level()) {
    ob_end_clean();
  }
  header("Content-type: application/$mimetype");
  header("Content-Disposition: inline; filename=$filename");
  header('Content-Length: '.filesize($filename_path));
  set_time_limit(0);
  if ( !@readfile($filename_path) ) {
    ZM\Error("Error sending $filename_path");
  }
} else {
  ZM\Error($filename_path.' does not exist or is not readable.');
}
?>
