<?php
//
// ZoneMinder web video view file, $Date$, $Revision$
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

if (!canView('Events')) {
  $view = 'error';
  return;
}

require_once('includes/Event.php');

$eid = validInt($_REQUEST['eid']);

$event = new ZM\Event($eid);

if (!$event->canView()) {
  $view = 'error';
  return;
}

$monitor = $event->Monitor();
// Not the monitor view's $rates and $scales: those hold Stop, negative rates, Auto,
// fit_to_width and 640px entries, none of which zmvideo.pl can turn into a video
// (rate 0.25-100, scale 0.25-4).
$videoRates = array();
foreach ($rates as $value => $label) {
  if ($value > 0) $videoRates[$value] = $label;
}
$videoScales = array(
  25 => '1/4x', 50 => '1/2x', 75 => '3/4x', 100 => '1x', 150 => '1.5x',
  200 => '2x', 300 => '3x', 400 => '4x',
);

// The monitor's DefaultScale can be Auto, fit_to_width or 640px, which reScale() cannot
// multiply; only a number is a scale to start from.
$defaultRate = $monitor->DefaultRate();
$defaultScale = $monitor->DefaultScale();
if (isset($_REQUEST['rate']))
  $rate = validInt($_REQUEST['rate']);
else
  $rate = reScale(RATE_BASE, is_numeric($defaultRate) ? $defaultRate : 0, ZM_WEB_DEFAULT_RATE);
if (!isset($videoRates[$rate])) $rate = RATE_BASE;

if (isset($_REQUEST['scale']))
  $scale = validInt($_REQUEST['scale']);
else
  $scale = reScale(SCALE_BASE, is_numeric($defaultScale) ? $defaultScale : 0, is_numeric(ZM_WEB_DEFAULT_SCALE) ? ZM_WEB_DEFAULT_SCALE : 0);
if (!isset($videoScales[$scale])) $scale = SCALE_BASE;

$event_path = $event->Path();

$videoFormats = array();
$ffmpegFormats = preg_split('/\s+/', ZM_FFMPEG_FORMATS);
foreach ( $ffmpegFormats as $ffmpegFormat ) {
  if ( preg_match('/^([^*]+)(\*\*?)$/', $ffmpegFormat, $matches) ) {
    $videoFormats[$matches[1]] = $matches[1];
    if ( !isset($videoFormat) && $matches[2] == '*' ) {
      $videoFormat = $matches[1];
    }
  } else {
    $videoFormats[$ffmpegFormat] = $ffmpegFormat;
  }
}

$videoFiles = array();
// The event's own recording is listed too: its container comes from the monitor,
// and ZM_FFMPEG_FORMATS, which is for generated videos, need not name it.
$recordingPattern = '/^(?:incomplete|'.preg_quote($event->Id(), '/').'-video)\..*\.(?:mkv|webm)$/';
if ($dir = opendir($event_path)) {
  while (($file = readdir($dir)) !== false) {
    $file = $event_path.'/'.$file;
    if (is_file($file)) {
      if (preg_match('/\.(?:'.join('|', $videoFormats).')$/', $file)
        || preg_match($recordingPattern, basename($file))) {
        $videoFiles[] = $file;
      }
    }
  }
  closedir($dir);
}



// The list holds the videos generated on this page and, since ZM_FFMPEG_FORMATS
// has mp4, the event's own recording: the file zmc writes (incomplete.<ext> while
// recording, then <Id>-video.<codec>.<ext>, kept in DefaultVideo). Deleting the
// recording needs Events edit; a generated video can be made again from it, so
// anyone who may generate one (Events view) may delete one.
$canDeleteVideo = function($file) use ($event): bool {
  if (canEdit('Events')) return true;
  $name = basename($file);
  $isRecording = ($event->DefaultVideo() && $name == $event->DefaultVideo())
    || preg_match('/^incomplete\./', $name)
    || preg_match('/^'.preg_quote($event->Id(), '/').'-video\./', $name);
  return !$isRecording;
};

// A link names a file by its position in the list and by its name. The list changes when a
// video is made or removed, so a position alone can reach a different file than the one
// the link was drawn for.
$namesFile = function($file, $key, $source): bool {
  return !isset($source[$key]) || (is_scalar($source[$key]) && basename($file) === (string)$source[$key]);
};

// A delete changes the event's files, so it only goes through a POST, which is the
// request index.php checks the CSRF token on.
if (isset($_POST['deleteIndex'])) {
  $deleteIndex = validCardinal($_POST['deleteIndex']);
  if (!isset($videoFiles[$deleteIndex])) {
    ZM\Warning('No video file at index '.$deleteIndex);
  } else if (!$namesFile($videoFiles[$deleteIndex], 'deleteName', $_POST)) {
    ZM\Warning('Video file at index '.$deleteIndex.' is not the one asked to delete');
  } else if (!$canDeleteVideo($videoFiles[$deleteIndex])) {
    ZM\Warning('Must have Events edit permission to delete an event\'s recording');
  } else if (!@unlink($videoFiles[$deleteIndex])) {
    ZM\Warning('Failed to delete '.$videoFiles[$deleteIndex]);
  } else {
    unset($videoFiles[$deleteIndex]);
  }
} else if (isset($_REQUEST['downloadIndex'])) {
  $downloadIndex = validInt($_REQUEST['downloadIndex']);
  if (!isset($videoFiles[$downloadIndex])) {
    ZM\Warning("No video file at index $downloadIndex for $eid. Downloading not possible.");
  } else if (!$namesFile($videoFiles[$downloadIndex], 'downloadName', $_REQUEST)) {
    ZM\Warning('Video file at index '.$downloadIndex.' is not the one asked to download');
  } else {
    ZM\Debug("Download $downloadIndex, file: " . $videoFiles[$downloadIndex]);
    header('Pragma: public');
    header('Expires: 0');
    header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
    header('Cache-Control: private', false); // required by certain browsers
    header('Content-Description: File Transfer');
    header('Content-disposition: attachment; filename="'.basename($videoFiles[$downloadIndex]).'"'); // basename is required because the video index contains the path and firefox doesn't strip the path but simply replaces the slashes with an underscore.
    header('Content-Transfer-Encoding: binary');
    header('Content-Type: application/force-download');
    header('Content-Length: '.filesize($videoFiles[$downloadIndex])); 
    // can't be output buffering, as this file might be large
    while (ob_get_level()) {
      ob_end_clean();
    }
    set_time_limit(0);
    readfile($videoFiles[$downloadIndex]);
  }
  exit;
}

$focusWindow = true;

xhtmlHeaders(__FILE__, translate('Video'));
getBodyTopHTML();
echo getNavBarHTML();
?>
  <div id="page">
    <div class="w-100 py-1">
      <div class="float-left pl-3">
        <button type="button" id="backBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Back') ?>" disabled><i class="fa fa-arrow-left"></i></button>
        <button type="button" id="refreshBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Refresh') ?>" ><i class="fa fa-refresh"></i></button>
        <button type="button" id="videoBtn" class="btn btn-normal" data-on-click="generateVideo" data-toggle="tooltip" data-placement="top" title="<?php echo translate('GenerateVideo') ?>" disabled><i class="fa fa-file-video-o"></i></button>
      </div>
      <div class="w-100 pt-2">
        <h2><?php echo translate('Video') ?></h2>
      </div>
    </div>
    <div id="content">
<?php
if (isset($_REQUEST['showIndex']) and isset($videoFiles[validInt($_REQUEST['showIndex'])])
    and $namesFile($videoFiles[validInt($_REQUEST['showIndex'])], 'showName', $_REQUEST)) {
  $showIndex = validInt($_REQUEST['showIndex']);
  $path_parts = pathinfo($videoFiles[$showIndex]);

  $width = $event->Width();
  $height = $event->Height();

  foreach (explode('-', $path_parts['filename']) as $option) {
    if ( preg_match('/^s(\d+(?:_\d+)?)$/', $option, $temp_matches) ) {
      $fileScale = (float)(preg_replace('/_/', '.', $temp_matches[1]) );
      $width = (int)round($width * $fileScale);
      $height = (int)round($height * $fileScale);
    } elseif ( preg_match('/^S(\d+)x(\d+)$/', $option, $temp_matches) ) {
      $width = $temp_matches[1];
      $height = $temp_matches[2];
    }
  }
?>
      <h3 id="videoFile"><?php echo $path_parts['basename'] ?></h3>
      <div id="imageFeed"><?php outputVideoStream('videoStream',
        '?view=view_video&event_id='.$eid.'&file='.urlencode($path_parts['basename']),
      (isset($_REQUEST['width']) ? validInt($_REQUEST['width']) : $width),
      (isset($_REQUEST['height']) ? validInt($_REQUEST['height']) : $height),
      $path_parts['extension'], $path_parts['filename']) ?></div>
<?php
}
?>
      <form name="contentForm" id="videoForm" method="post" action="?">
        <input type="hidden" name="id" value="<?php echo $event->Id() ?>"/>
        <table id="contentTable" class="minor">
          <tbody>
            <tr>
              <th class="text-nowrap text-right pr-3" scope="row"><?php echo translate('VideoFormat') ?></th>
              <td><?php echo buildSelect('videoFormat', $videoFormats) ?></td>
            </tr>
            <tr>
              <th class="text-nowrap text-right pr-3" scope="row"><?php echo translate('FrameRate') ?></th>
              <td><?php echo buildSelect('rate', $videoRates) ?></td>
            </tr>
            <tr>
              <th class="text-nowrap text-right pr-3" scope="row"><?php echo translate('VideoSize') ?></th>
              <td><?php echo buildSelect('scale', $videoScales) ?></td>
            </tr>
            <tr>
              <th class="text-nowrap text-right pr-3" scope="row"><?php echo translate('Transform') ?></th>
              <td>
<?php 
  $transforms = array(
    ''=>translate('None'),
    'hue=s=0'=>translate('Grayscale'),
  );
  echo buildSelect('transform', $transforms);
?>
              </td>
            </tr>
            <tr>
              <th class="text-nowrap text-right pr-3" scope="row"><?php echo translate('OverwriteExisting') ?></th>
              <td><input type="checkbox" name="overwrite" value="1"<?php if ( !empty($_REQUEST['overwrite']) ) { ?> checked="checked"<?php } ?>/></td>
            </tr>
          </tbody>
        </table>
      </form>
      <h2 id="videoProgress" class="text-warning invisible"> 
        <span class="spinner-grow" role="status" aria-hidden="true"></span> 
        <?php echo translate('GeneratingVideo') ?>
      </h2>
      <h2 id="videoFilesHeader"><?php echo translate('VideoGenFiles') ?></h2>

      <table id="videoTable" class="major">
        <thead>
          <tr>
            <th scope="row"><?php echo translate('Filename') ?></th>
            <th scope="row"><?php echo translate('Size') ?></th>
            <th scope="row"><?php echo translate('Rate') ?></th>
            <th scope="row"><?php echo translate('Scale') ?></th>
            <th scope="row"><?php echo translate('Action') ?></th>
          </tr>
        </thead>
        <tbody>
<?php

  if ( count($videoFiles) == 0 ) {
       ?>
      <td>No Video Files Found</td>
      <?php
  } else {
    // The links carry the file's key in $videoFiles, which deleteIndex/downloadIndex/
    // showIndex look up; a running counter skipped empty files and drifted from it.
    foreach ( $videoFiles as $index => $file ) {
      if ( filesize($file) > 0 ) {
        $rateText = '';
        $scaleText = '';
        $path_parts = pathinfo($file);

        foreach (explode('-', $path_parts['filename']) as $option) {
          // Only the options zmvideo.pl writes; the event name in front can hold any word
          if ( preg_match('/^r(\d+(?:_\d+)?)$/', $option, $temp_matches) ) {
            $fileRate = (int)round(100 * (float)preg_replace('/_/', '.', $temp_matches[1]));
            $rateText = isset($rates[$fileRate])?$rates[$fileRate]:($fileRate."x");
          } elseif ( preg_match('/^[FR](\d+(?:_\d+)?)$/', $option, $temp_matches) ) {
            $rateText = preg_replace('/_/', '.', $temp_matches[1]).'fps';
          } else if ( preg_match('/^s(\d+(?:_\d+)?)$/', $option, $temp_matches) ) {
            $fileScale = (int)round(100 * (float)preg_replace('/_/', '.', $temp_matches[1]));
            $scaleText = isset($videoScales[$fileScale])?$videoScales[$fileScale]:($fileScale.'x');
          } elseif ( preg_match('/^S(\d+x\d+)$/', $option, $temp_matches) ) {
            $scaleText = $temp_matches[1];
          }
        } # end foreach option in filename
?>
        <tr>
          <td>
            <a href="?view=video&eid=<?php echo $event->Id() ?>&showName=<?php echo urlencode($path_parts['basename']) ?>&showIndex=<?php echo $index ?>"><?php echo $path_parts['basename'] ?></a></td>
          <td><?php echo human_filesize(filesize($file)) ?></td>
          <td><?php echo $rateText ?></td>
          <td><?php echo $scaleText ?></td>
          <td>
            <a href="?view=video&eid=<?php echo $event->Id() ?>&downloadIndex=<?php echo $index ?>&downloadName=<?php echo urlencode($path_parts['basename']) ?>"><?php echo translate('Download') ?></a>
<?php if ($canDeleteVideo($file)) { ?>
               &nbsp;/&nbsp;
            <form method="post" action="?view=video&eid=<?php echo $event->Id() ?>" class="d-inline">
              <input type="hidden" name="deleteIndex" value="<?php echo $index ?>"/>
              <input type="hidden" name="deleteName" value="<?php echo htmlspecialchars($path_parts['basename']) ?>"/>
              <button type="submit" class="btn btn-link p-0 align-baseline"><?php echo translate('Delete') ?></button>
            </form>
<?php } ?>
          </td>
        </tr>
<?php
      } # end if filesize
    } # end foreach videoFile
  }
?>
        </tbody>
      </table>
    </div>
  </div>
  <link href="skins/<?php echo $skin ?>/js/video-js.css" rel="stylesheet">
  <script src="skins/<?php echo $skin ?>/js/video.min.js"></script>
  <script src="./js/videojs.zoomrotate.js"></script>
<?php xhtmlFooter() ?>
