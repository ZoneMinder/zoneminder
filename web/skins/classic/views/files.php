<?php
//
// ZoneMinder web files view
// Copyright (C) 2022 ZoneMinder Inc.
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

if (!canView('Events')) {
  $view = 'error';
  return;
}

$canEditSystem = canEdit('System');

$storage_areas = ZM\Storage::find();
$storage_areas_by_path = array_to_hash_by_key('Path', $storage_areas);
$path = (!empty($_REQUEST['path'])) ? detaintPathAllowAbsolute($_REQUEST['path']) : '';
if (!$path) {
  $path = (count($storage_areas)==0) ?  ZM_DIR_EVENTS : $storage_areas[0]->Path();
}

$is_ok_path = false;
$real_bases = array();
if ($path) {
  # Resolve the request first so a '.' or '..' segment cannot pass the folder checks and then
  # resolve to the storage root. A path that does not resolve is refused.
  $real = realpath($path);
  if ($real !== false) {
    foreach ($storage_areas as $storage) {
      $base = realpath($storage->Path());
      if ($base === false) continue;
      $base = rtrim($base, '/');
      if ($real === $base or strpos($real, $base.'/') === 0) {
        $is_ok_path = true;
        $real_bases[] = $base;
      }
    }
  }
  if ($is_ok_path) $path = $real;
  # Without System view, only an event folder of a monitor the user can view,
  # which is where the event page links to.
  if ($is_ok_path and !canView('System')) {
    $visible = false;
    foreach ($real_bases as $base) {
      if (strpos($path, $base.'/') !== 0) continue;
      $parts = explode('/', substr($path, strlen($base) + 1));
      if (ctype_digit($parts[0])) {
        $monitor = ZM\Monitor::find_one(['Id'=>$parts[0]]);
        if ($monitor and $monitor->canView()) {
          $visible = true;
          break;
        }
      }
    }
    if (!$visible) {
      $view = 'error';
      return;
    }
  }
  if ($is_ok_path) {
    $path_parts = pathinfo($path);

    if (@is_file($path)) {
      if (output_file($path))
        return;
      $path = $path_parts['dirname'];
    }
  }
} # end if path

$show_hidden = isset($_REQUEST['show_hidden']) ? $_REQUEST['show_hidden'] : 0;

function guess_material_icon($file) {
  $path_parts = pathinfo($file);
  if (!isset($path_parts['extension'])) {
    return 'note';
  } else if ( $path_parts['extension'] == 'mp4' or $path_parts['extension'] == 'webm') {
    return 'video_file';
  } else if ($path_parts['extension'] == 'jpg') {
    return 'image';
  } else if ($path_parts['extension'] == 'zip') {
    return 'folder_zip';
  }
}

xhtmlHeaders(__FILE__, translate('Files'));
getBodyTopHTML();
echo getNavBarHTML();
?>
  <div id="page">
    <div id="content" class="row flex-nowrap">
      <div class="col">
        <form id="filesForm" name="filesForm" method="post" action="?view=files&path=<?php echo urlencode($path); ?>">
          <div id="toolbar">
            <div class="path">
<?php
$files = array();
$folders = array();
$parent = '';

if ($path) {
  if (!$is_ok_path) {
    echo '<div class="error">Path is not valid. Path must be below a designated Storage area.<br/></div>';
    $path = '';
  } else {
    $exploded = explode('/', $path);
    $array = array();
    for ($i = 0; $i < count($exploded); $i++) {
      if ($exploded[$i])
        $parent = $parent . '/' . $exploded[$i];
      $parent_enc = urlencode($parent);
      $array[] = "<a href='?view=files&amp;path={$parent_enc}'>" . validHtmlStr($exploded[$i]) . '</a>';
    }
    array_pop($exploded);

    $parent = implode('/', $exploded);
    $sep = '<i class="bread-crumb"> / </i>';
    echo implode($sep, $array).'<br/>';
  } 
} # end if path
?>
            </div><!--path-->
            <div id="contentButtons" class='rightInFlexContainer'>
              <button id="btnDeleteFiles" type="button" class="btn btn-danger" data-on-click-this="deleteFiles" disabled="disabled">
              <?php echo translate('Delete') ?>
              </button>
            </div>
          </div><!--toolbar-->
          <div id="inner-content" class="fixed-table-body">
            <table id="contentTable" class="major table-striped">
              <thead class="thead-highlight">
                <tr>
                  <th class="colSelect"><input type="checkbox" name="toggleCheck" value="1" data-checkbox-name="files[]" data-on-click-this="updateFormCheckboxesByName"<?php if (!$canEditSystem) echo ' disabled="disabled"' ?>></th>
                  <th class="colName"><?php echo translate('Filename') ?></th>
                  <th class="colMtime"><?php echo translate('Last Modified') ?></th>
                  <th class="colSize"><?php echo translate('Size') ?></th>
                </tr>
              </thead>
              <tbody>
<?php
function get_dir_size($dir_path) {
  global $storage_areas_by_path;
  if (isset($storage_areas_by_path[$dir_path])) return $storage_areas_by_path[$dir_path]->DiskSpace();
  $size = 0;
  $entries = is_readable($dir_path) ? scandir($dir_path) : array();
  foreach ($entries as $file) {
    if ($file == '.' || $file == '..') {
      continue;
    }
    $full_path = $dir_path.'/'.$file;
    if (@is_file($full_path)) {
      $stat = stat($full_path);
      if (!$stat) {
        ZM\Error("Fail to stat $full_path");
        continue;
      }
      $size += $stat[7];
    } else if (@is_dir($full_path)) {
      $size += get_dir_size($full_path);
    }
  } # end foreach
  return $size;
} # end function get_dir_size
      

if ($path) {
  $entries = is_readable($path) ? scandir($path) : array();
  foreach ($entries as $file) {
    if ($file == '.' || $file == '..') {
      continue;
    }
    if (!$show_hidden && substr($file, 0, 1) === '.') {
      continue;
    }
    $full_path = $path.'/'.$file;
    if (@is_file($full_path)) {
      $files[] = $file;
    } else if (@is_dir($full_path)) {
      $folders[] = $file;
    }
  }
} else { # ! path
  foreach ($storage_areas as $storage) {
    $folders[] = $storage->Path();
  }
}
natcasesort($files);
natcasesort($folders);
if ($parent != '') {
  echo '
<tr>
  <td class="colSelect"></td>
  <td colspan="3"><span class="material-icons md-18">folder</span><a href="?view=files&amp;path='.urlencode($parent).'">..</a></td>
</tr>';
}
foreach ($folders as $folder) {
  $full_path = ($path?$path.'/':'').$folder;
  $url = urlencode($full_path);
  $stat = stat($full_path);
  echo '
<tr>
  <td class="colSelect"><input type="checkbox" name="files[]" value="'.validHtmlStr($folder).'"/></td>
  <td><span class="material-icons md-18">folder</span><a href="?view=files&amp;path='.$url.'">'.validHtmlStr($folder).'</a></td>
  <td class="colMtime">'.$dateTimeFormatter->format($stat[9]).'</td>
  <td class="colSize">'.human_filesize(get_dir_size($full_path)).'</td>
</tr>';
}
foreach ($files as $file) {
  $full_path = ($path?$path.'/':'').$file;
  $url = urlencode($full_path);
  $stat = stat($full_path);
  echo '<tr><td class="colSelect"><input type="checkbox" name="files[]" value="'.validHtmlStr($file).'"/></td>
     <td><span class="material-icons md-18">'.guess_material_icon($file).'</span><a href="?view=files&amp;path='.$url.'">'.validHtmlStr($file).'</a></td>
     <td class="colMtime">'.$dateTimeFormatter->format($stat[9]).'</td>
     <td class="colSize">'.human_filesize($stat[7]).'</td>
     </tr>';
}

?>
              </tbody>
            </table>
          </div>
        </form>
      </div>
    </div>
  </div>
<?php xhtmlFooter() ?>
