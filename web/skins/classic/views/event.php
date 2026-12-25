<?php
//
// ZoneMinder web event view file, $Date$, $Revision$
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
require_once('includes/Event_Data.php');
require_once('includes/Filter.php');
require_once('includes/Zone.php');

$eid = validInt($_REQUEST['eid']);
$fid = !empty($_REQUEST['fid']) ? validInt($_REQUEST['fid']) : 1;

$Event = new ZM\Event($eid);
$monitor = $Event->Monitor();

if (!$Event->canView()) {
  $view = 'error';
  return;
}

zm_session_start();
if (isset($_REQUEST['rate'])) {
  $rate = validInt($_REQUEST['rate']);
} else if (isset($_COOKIE['zmEventRate'])) {
  $rate = validInt($_COOKIE['zmEventRate']);
} else {
  $rate = reScale(RATE_BASE, $monitor->DefaultRate(), ZM_WEB_DEFAULT_RATE);
}
if ($rate > 1600) {
  $rate = 1600;
  zm_setcookie('zmEventRate', $rate);
}

// $scaleSelected - temporarily to adapt the new algorithm, because $scale can only be a numeric value!
if (isset($_REQUEST['scale'])) {
  $scale = validInt($_REQUEST['scale']);
  $scaleSelected = $_REQUEST['scale'];
} else if (isset($_COOKIE['zmEventScale'.$Event->MonitorId()])) {
  $scale = validInt($_COOKIE['zmEventScale'.$Event->MonitorId()]);
  $scaleSelected = $_COOKIE['zmEventScale'.$Event->MonitorId()];
} else {
  $scale = validInt($monitor->DefaultScale());
  $scaleSelected = $monitor->DefaultScale();
}
//if (!validInt($scale) and $scale != '0') {
//  $scale = '0';
//}
$scale = '10'; // temporarily to adapt the new algorithm, not used in new calculations!

# The size changeScale() last gave this monitor's video. Opening the page at it keeps the video
# from resizing after load, which in gapless playback (a page load per event) happened on every
# event. changeScale() still corrects it if the window or the layout has changed.
$videoSizeStyle = '';
$videoSizeCookie = 'zmEventVideoSize'.$Event->MonitorId();
if (isset($_COOKIE[$videoSizeCookie]) and preg_match('/^(\d{1,5})x(\d{1,5})$/', $_COOKIE[$videoSizeCookie], $videoSize)) {
  $videoSizeStyle = ' style="width:'.intval($videoSize[1]).'px;height:'.intval($videoSize[2]).'px;"';
}

$streamQualitySelected = '0';
if (isset($_REQUEST['streamQuality'])) {
  $streamQualitySelected = $_REQUEST['streamQuality'];
} else if (isset($_COOKIE['zmStreamQuality'])) {
  $streamQualitySelected = $_COOKIE['zmStreamQuality'];
} else if (isset($_SESSION['zmStreamQuality']) ) {
  $streamQualitySelected = $_SESSION['zmStreamQuality'];
}

$showZones = false;
if (isset($_REQUEST['showZones'])) {
  $showZones = $_REQUEST['showZones'] == 1;
  $_SESSION['zmEventShowZones'.$monitor->Id()] = $showZones;
} else if (isset($_COOKIE['zmEventShowZones'.$monitor->Id()])) {
  $showZones = $_COOKIE['zmEventShowZones'.$monitor->Id()] == 1;
} else if (isset($_SESSION['zmEventShowZones'.$monitor->Id()]) ) {
  $showZones = $_SESSION['zmEventShowZones'.$monitor->Id()];
}

$codecs = array(
  'auto'  => translate('Auto'),
  'MP4'   => translate('MP4'),
  'MP4HLS'=> ['Name'=> 'MP4 HLS', 'disabled'=> (!file_exists($Event->Path() . '/index.m3u8'))],
  'MJPEG' => translate('MJPEG'),
);
$codec = 'auto';
if (isset($_REQUEST['codec']) and is_string($_REQUEST['codec'])) {
  $codec = $_REQUEST['codec'];
  $_SESSION['zmEventCodec'.$Event->MonitorId()] = $codec;
} else if ( isset($_SESSION['zmEventCodec'.$Event->MonitorId()]) ) {
  $codec = $_SESSION['zmEventCodec'.$Event->MonitorId()];
} else {
  $codec = $monitor->DefaultCodec();
}
if (!isset($codecs[$codec]) || (is_array(($codecs[$codec])) && $codecs[$codec]['disabled'])) {
  if (!isset($codecs[$codec])) ZM\Warning("Invalid value for Codec: $codec, reverting to auto");
  $codec = 'auto';
  unset($_SESSION['zmEventCodec'.$Event->MonitorId()]);
}
session_write_close();


$replayModes = array(
  'none'    => translate('None'),
  'single'  => translate('ReplaySingle'),
  'all'     => translate('ReplayAll'),
  'gapless' => translate('ReplayGapless'),
);

if (isset($_REQUEST['streamMode']))
  $streamMode = validHtmlStr($_REQUEST['streamMode']);
else
  $streamMode = 'video';

$replayMode = '';
if (isset($_REQUEST['replayMode']) and is_string($_REQUEST['replayMode'])) {
  if (isset($replayModes[$_REQUEST['replayMode']])) {
    $replayMode = $_REQUEST['replayMode'];
  } else {
    ZM\Warning('Invalid value for replayMode in request.');
  }
} else if (isset($_COOKIE['replayMode'])) {
  if (isset($replayModes[$_COOKIE['replayMode']])) {
    $replayMode = $_COOKIE['replayMode'];
  } else {
    ZM\Warning('Invalid value for replayMode in cookies. Removing.');
    zm_setcookie('replayMode', '', array('expires'=>time()-86400));
  }
} else {
  $preference = $user->Preference('replayMode');
  if ($preference->Value()) {
    if (isset($replayModes[$preference->Value()])) {
      $replayMode = $preference->Value();
    } else {
      ZM\Warning('Invalid value '.$preference->Value().' for replayMode in user preferences for user '.$user->Username());
    }
  }
}

if ((!$replayMode) or !$replayModes[$replayMode]) {
  $replayMode = 'none';
}

# Player selection.  The three explicit codec choices force a specific player
# server-side; 'auto' emits no player here and lets JavaScript pick one after
# the page renders, based on whether the browser can natively decode this
# event's codec (PHP cannot know that).  See js/EventStream.js chooseEventPlayer().
$force_native = ($codec == 'MP4') || ($codec == 'MP4HLS'); # native <video>
$force_zms    = ($codec == 'MJPEG');                       # zms re-stream
$auto         = !$force_native && !$force_zms;             # JS decides
# Kept for the downstream uses that only care whether a <video> is server-rendered
# (the stream-quality control at ~255 and the fps span at ~559).  For 'auto' both
# render in their zms form and the JS hides them if it picks the native player.
$video_tag = $force_native;

# HLS is a native-playback source.  Compute it once here so both the force-native
# branch and the 'auto' data emitted to JS can reference it.
$has_hls = file_exists($Event->Path() . '/index.m3u8')
  && (($codec == 'MP4HLS') || ($codec == 'auto'));
$hlsSrc = '';
if ($has_hls) {
  $hlsServer = $Event->Server();
  $hlsSrc = $hlsServer->PathToIndex() . '?view=view_hls&amp;eid=' . $Event->Id();
  if (ZM_OPT_USE_AUTH) {
    if (ZM_AUTH_RELAY == 'hashed') {
      $hlsSrc .= '&amp;auth=' . generateAuthHash(ZM_AUTH_HASH_IPS);
    } else if (ZM_AUTH_RELAY == 'plain') {
      $hlsSrc .= '&amp;user=' . urlencode($_SESSION['username'] ?? '') . '&amp;pass=' . urlencode($_SESSION['password'] ?? '');
    } else if (ZM_AUTH_RELAY == 'none') {
      $hlsSrc .= '&amp;user=' . urlencode($_SESSION['username'] ?? '');
    }
  }
}


// These are here to figure out the next/prev event, however if there is no filter, then default to one that specifies the Monitor
if ( !isset($_REQUEST['filter']) ) {
  $_REQUEST['filter'] = array(
    'Query'=>array(
      'terms'=>array(
        array('attr'=>'MonitorId', 'op'=>'=', 'val'=>$Event->MonitorId())
      )
    )
  );
}
parseSort();
$filter = ZM\Filter::parse($_REQUEST['filter']);
$idTerm = $filter->has_term('Id');
if (count($filter->terms())==1 and $idTerm and !is_array($idTerm['val']) and strpos($idTerm['val'], ',') === false) {
  # Special case, coming from filter specifying this exact event. A list of events is kept.
  $filter->terms([]);
  $filter->addTerm(['attr' => 'MonitorId', 'op' => '=', 'val' => $Event->MonitorId(), 'cnj' => 'and']);
}
$filterQuery = $filter->querystring();
$connkey = generateConnKey();

$whatDisplay = (isset($_COOKIE["zmWhatDisplay"])) ? strtolower($_COOKIE["zmWhatDisplay"]) : 'default';
$dataNotDisplayVideo = 'false';

if (false !== strpos($whatDisplay, 'default')) { // Default monitor settings
  if (false === (strpos(strtolower($monitor->WhatDisplay()), 'video'))) $dataNotDisplayVideo = 'true';
} else {
  if (false === (strpos($whatDisplay, 'video'))) $dataNotDisplayVideo = 'true';
}

xhtmlHeaders(__FILE__, translate('Event').' '.$Event->Id());
getBodyTopHTML();
?>
  <div id="page">
    <?php echo getNavBarHTML() ?>
    <div id="content">
<?php 
if ( !$Event->Id() ) {
  echo '<div class="error">Event was not found.</div>';
}

if ( $Event->Id() and !file_exists($Event->Path()) )
  echo '<div class="error">Event was not found at '.validHtmlStr($Event->Path()).'.  It is unlikely that playback will be possible.</div>';
?>

<!-- BEGIN HEADER -->
    <div id="header" class="d-flex flex-row flex-wrap justify-content-between px-3 py-1">
      <div id="toolbar" >
        <button id="backBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Back') ?>" disabled><i class="fa fa-arrow-left"></i></button>
        <button id="refreshBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Refresh') ?>" ><i class="fa fa-refresh"></i></button>
<?php if ($Event->Id()) { ?>
        <button id="archiveBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Archive') ?>" disabled><i class="fa fa-archive"></i></button>
        <button id="unarchiveBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Unarchive') ?>" disabled><i class="fa fa-file-archive-o"></i></button>
        <button id="editBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Edit') ?>" disabled><i class="fa fa-pencil"></i></button>
        <button id="exportBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Export') ?>"><i class="fa fa-external-link"></i></button>
        <a id="downloadBtn" class="btn btn-normal" href="<?php echo $Event->getStreamSrc(array('mode'=>'mp4'),'&amp;')?>"
          title="<?php echo translate('Download'). ' ' . $Event->DefaultVideo() ?>"
          download
          <?php echo $Event->DefaultVideo() ? '' : 'style="display:none;"' ?>
><i class="fa fa-download"></i></a>
        <button id="videoBtn" class="btn btn-normal" data-toggle="tooltip" data-toggle="tooltip" data-placement="top" title="<?php echo translate('GenerateVideo') ?>"><i class="fa fa-file-video-o"></i></button>
        <button id="statsBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Stats') ?>" ><i class="fa fa-info"></i></button>
        <button id="framesBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Frames') ?>" ><i class="fa fa-picture-o"></i></button>
        <button id="deleteBtn" class="btn btn-danger" data-toggle="tooltip" data-placement="top" title="<?php echo translate('Delete') ?>"><i class="fa fa-trash"></i></button>
        <a id="montageReviewBtn" href="?view=montagereview&live=0&current=<?php echo urlencode($Event->StartDateTime()) ?>" class="btn btn-normal" title="<?php echo translate('Montage Review') ?>"><i class="material-icons md-18">grid_view</i></a>
<?php
  if (canView('System')) { ?>
    <button id="toggleZonesButton" class="btn btn-<?php echo $showZones?'normal':'secondary'?>" title="<?php echo translate(($showZones?'Hide':'Show').' Zones')?>" ><span class="material-icons"><?php echo $showZones?'layers_clear':'layers'?></span></button>
<?php
  }
  if (defined('ZM_OPT_TRAINING') and ZM_OPT_TRAINING) { ?>
    <a id="annotateBtn" class="btn btn-normal" href="?view=training&eid=<?php echo $Event->Id() ?>" data-toggle="tooltip" data-placement="top" title="<?php echo translate('ObjectTraining') ?>"><i class="fa fa-crosshairs"></i></a>
<?php
  }
  } // end if Event->Id
?>
      </div>
      
      <h2 id="eventTitle"><?php echo translate('Event').' '.$Event->Id() ?></h2>
      
      <div class="d-flex flex-row">
        <div id="replayControl">
          <label for="replayMode"><?php echo translate('Replay') ?></label>
          <?php echo htmlSelect('replayMode', $replayModes, $replayMode, array('data-on-change'=>'changeReplayMode','id'=>'replayMode','class'=>'chosen')); ?>
        </div>
        <div id="scaleControl">
          <label for="scale"><?php echo translate('Scale') ?></label>
          <?php echo htmlSelect('scale', $scales, $scaleSelected, array('data-on-change'=>'changeScale','id'=>'scale','class'=>'chosen')); ?>
        </div>
          <div id="streamQualityControl"<?php echo $video_tag ? ' style="display: none;"':'' ?>>
          <label for="streamQuality"><?php echo translate('Stream quality') ?></label>
          <?php echo htmlSelect('streamQuality', $streamQuality, $streamQualitySelected, array('data-on-change'=>'changeStreamQuality','id'=>'streamQuality','class'=>'chosen')); ?>
        </div>
        <div id="codecControl">
          <label for="codec"><?php echo translate('Codec') ?></label>
          <?php echo htmlSelect('codec', $codecs, $codec, array('data-on-change'=>'changeCodec','id'=>'codec','class'=>'chosen')); ?>
        </div>
        <div id="whatDisplayControl">
          <label for="whatDisplay"><?php if (defined('AUDIO_MOTION_ENABLED') && AUDIO_MOTION_ENABLED) echo translate('Show') ?></label>
<?php 
            $whatDisplayOptions = [
              'Default'=>translate('Default'),
              'OnlyVideo'=>translate('Only video'),
              'OnlyAudioVisualization'=>translate('Only audio visualization'),
              'VideoAudioVisualization'=>translate('Video and audio visualization')
            ];
            $whatDisplaySelected = 'Default'; // Default
            if (isset($_REQUEST['whatDisplay']) and is_string($_REQUEST['whatDisplay']) and isset($whatDisplayOptions[$_REQUEST['whatDisplay']])) {
              $whatDisplaySelected = validHtmlStr($_REQUEST['whatDisplay']);
            } else if (isset($_COOKIE['zmWhatDisplay']) and isset($whatDisplayOptions[$_COOKIE['zmWhatDisplay']])) {
              $whatDisplaySelected = validHtmlStr($_COOKIE['zmWhatDisplay']);
            }
            if (defined('AUDIO_MOTION_ENABLED') && AUDIO_MOTION_ENABLED) echo htmlSelect('whatDisplay', $whatDisplayOptions, $whatDisplaySelected, array('data-on-change'=>'changeWhatDisplay','id'=>'whatDisplay','class'=>'chosen'));
?>
        </div><!--#whatDisplayControl-->
      </div>
    </div>
<?php if ( $Event->Id() ) { ?>
<!-- BEGIN VIDEO CONTENT ROW -->
    <div id="inner-content">
      <div class="d-flex flex-row px-3">
        <div class="container-fluid">
          <div class="row row-cols-1 row-cols-sm-2">
<?php
# Lay the stats out the way showEventStats() would, so the video's column has its final width at
# the first paint instead of changing after load. The details show unless the cookie says off,
# matching getEvtStatsCookie(); the column itself stays for the tags input.
$showEventStats = !(isset($_COOKIE['zmEventStats']) and $_COOKIE['zmEventStats'] == 'off');
?>
            <div id = "eventStats" class="col <?php echo $showEventStats ? 'col-sm-3' : 'col-sm-12' ?> eventStats">
              <div class="tags-container">
                <div id="tags"></div>
                <div class="tag-controls">
                  <div class="tag-dropdown">
                    <!-- input type has to be "search" (not "text") so that the Enter button (not Next) works on mobile Chrome browser. -->
                    <input type="search" id="tagInput" class="tag-input" placeholder="Add tag" data-role="tagsinput"<?php echo canEdit('Events') ? '' : ' disabled="disabled"' ?>>
                    <div class="tag-dropdown-content"></div>
                  </div>
                  <div id="wrapperTagBtn">
                    <button type="button" id="tagPrevBtn"<?php echo canEdit('Events') ? '' : ' disabled="disabled"' ?> title="<?php echo translate('Apply the last tag, then play the previous event') ?>" class="inactive" data-on-click-true="tagAndPrev">
                      <i class="material-icons md-18"
                        style="-moz-transform: scaleX(-1);
                          -o-transform: scaleX(-1);
                          -webkit-transform: scaleX(-1);
                          transform: scaleX(-1);
                          filter: FlipH;
                          -ms-filter: 'FlipH';">
                          label</i>
                    </button>
                    <button type="button" id="tagNextBtn"<?php echo canEdit('Events') ? '' : ' disabled="disabled"' ?> title="<?php echo translate('Apply the last tag, then play the next event') ?>" class="inactive" data-on-click-true="tagAndNext">
                      <i class="material-icons md-18">label</i>
                    </button>
                  </div>
                </div>
              </div><!--tags-container-->
              <div id="eventStatsDetails"<?php echo $showEventStats ? '' : ' style="display:none;"' ?>>
              <!-- VIDEO STATISTICS TABLE -->
              <table id="eventStatsTable" class="table-sm table-borderless">
                <!-- EVENT STATISTICS POPULATED BY JAVASCRIPT -->
              </table>
<?php
if (defined('ZM_OPT_USE_GEOLOCATION') and ZM_OPT_USE_GEOLOCATION) {
?>
              <div id="LocationMap"></div>
<?php
}
?>

              <div id="frames" class="flex-col-3">
<?php 
if (file_exists($Event->Path().'/alarm.jpg')) {
  echo '
<a href="?view=image&eid='. $Event->Id().'&amp;fid=alarm" class="glightbox">
  <img src="?view=image&eid='. $Event->Id().'&amp;fid=alarm&width='.ZM_WEB_LIST_THUMB_WIDTH.'" width="'.ZM_WEB_LIST_THUMB_WIDTH.'" alt="First alarmed frame" title="First alarmed frame"/>
</a>    
';
}
if (file_exists($Event->Path().'/snapshot.jpg')) {
  echo '
<a href="?view=image&eid='. $Event->Id().'&amp;fid=snapshot" class="glightbox">
  <img src="?view=image&eid='. $Event->Id().'&amp;fid=snapshot&width='.ZM_WEB_LIST_THUMB_WIDTH.'" width="'.ZM_WEB_LIST_THUMB_WIDTH.'" alt="Frame with the most motion" title="Frame with the most motion"/>
</a>
';
}
if (file_exists($Event->Path().'/objdetect.jpg')) {
  echo '
<a href="?view=image&eid='. $Event->Id().'&amp;fid=objdetect" class="glightbox">
  <img src="?view=image&eid='. $Event->Id().'&amp;fid=objdetect" width="'.ZM_WEB_LIST_THUMB_WIDTH.'" alt="Detected Objects" title="Detected Objects"/>
</a>
';
}
?>
              </div><!-- id="frames" -->
              </div><!-- id="eventStatsDetails" -->
            </div><!-- id="eventStats" -->
            <div id="wrapperEventVideo" class="col <?php echo $showEventStats ? 'col-sm-9' : 'col-sm-12' ?> pl-0 pr-0">
              <div id="eventVideo">
              <!-- VIDEO CONTENT -->
                <div id="videoFeed">
                  <div id="button_zoom<?php echo $Event->MonitorId()?>" class="button_zoom hidden">
                    <button id="btn-zoom-in<?php echo $Event->MonitorId()?>" class="btn btn-zoom-in hidden" data-on-click="panZoomIn" title="<?php echo translate('Zoom IN')?>"><span class="material-icons md-36">add</span></button>
                    <button id="btn-zoom-out<?php echo $Event->MonitorId()?>" class="btn btn-zoom-out hidden" data-on-click="panZoomOut" title="<?php echo translate('Zoom OUT')?>"><span class="material-icons md-36">remove</span></button>
                    <div class="block-button-center">
                      <button id="btn-fullscreen<?php echo $Event->MonitorId()?>" class="btn btn-fullscreen" title="<?php echo translate('Open full screen')?>"><span class="material-icons md-30">fullscreen</span></button>
                      <button id="btn-view-watch'<?php echo $Event->MonitorId()?>" class="btn btn-view-watch" title="<?php echo translate('Open watch page')?>"><span class="material-icons md-30">open_in_new</span></button>
                      <button id="btn-edit-monitor<?php echo $Event->MonitorId()?>" class="btn btn-edit-monitor" title="<?php echo translate('Edit monitor')?>"><span class="material-icons md-30">edit</span></button>
                    </div>
                  </div>
                  <div id="videoFeedStream<?php echo $Event->MonitorId()?>" data-not-display-video="<?php echo $dataNotDisplayVideo?>">
                    <div id="zoompan" class="zoompan<?php echo $auto ? ' zoompan-auto' : '' ?>">
<?php
if ($force_native) {
  // Explicit MP4 / MP4HLS: render the native <video> server-side.  $has_hls /
  // $hlsSrc were computed above.  Explicit MJPEG renders the zms branch below;
  // 'auto' renders neither and lets JavaScript choose after load.
?>
                  <video id="videoobj" class="video-js"<?php echo $videoSizeStyle ?>
                   <?php echo $scale ? 'width="'.reScale($Event->Width(), $scale).'"' : '' ?>
                   <?php echo $scale ? 'height="'.reScale($Event->Height(), $scale).'"' : '' ?>
                    controls autoplay preload="auto"
                  >
<?php if ($has_hls): ?>
                  <source src="<?php echo $hlsSrc; ?>" type="application/x-mpegURL">
                  <source src="<?php echo $Event->getStreamSrc(array('mode'=>'mp4','format'=>'h264'),'&amp;'); ?>" type="video/mp4">
<?php else: ?>
                  <source src="<?php echo $Event->getStreamSrc(array('mode'=>'mp4','format'=>'h264'),'&amp;'); ?>" type="video/mp4">
<?php endif; ?>
                  <track id="monitorCaption" kind="captions" label="English" srclang="en" src='data:plain/text;charset=utf-8,"WEBVTT\n\n 00:00:00.000 --> 00:00:01.000 ZoneMinder"' default/>
                  Your browser does not support the video tag.
                  </video>
                  <script nonce="<?php echo $cspNonce; ?>">
                    document.addEventListener('DOMContentLoaded', function() {
                      if (typeof videojs === 'undefined') {
                        console.error('videojs is not loaded');
                        return;
                      }
                      var rates = [<?php echo implode(',',
                        array_map(function($r){return $r/100;},
                          array_filter(
                            array_keys($rates),
                            function($r): bool{return $r >= 0 ? true : false;}
                          ))) ?>];
                      var player = videojs('videoobj', {
                        controls: true,
                        autoplay: true,
                        preload: 'auto',
                        playbackRates: rates,
                        // liveui replaces the seekbar with a live-edge-only control,
                        // which makes it impossible to scrub back through the already-
                        // recorded portion of an in-progress event. Always false so the
                        // standard seekbar is rendered.
                        liveui: false,
                        liveTracker: {
                          trackingThreshold: 0
                        }
                      });
                      player.zoomrotate({
                        zoom: 1,
                        rotate: 0
                      });
<?php if ($has_hls && !$Event->EndDateTime()): ?>
                      // Live HLS: retry on errors — the manifest grows as recording continues.
                      // Errors are expected when the event just started (no fragments yet)
                      // or when we catch up to the recording edge.
                      var liveRetryCount = 0;
                      var maxLiveRetries = 30;
                      player.on('error', function() {
                        var error = player.error();
                        if (error && liveRetryCount < maxLiveRetries) {
                          liveRetryCount++;
                          var delay = liveRetryCount <= 3 ? 3000 : 5000;
                          console.log('Live HLS: error code=' + error.code + ', retry ' + liveRetryCount + '/' + maxLiveRetries + ' in ' + (delay/1000) + 's');
                          player.error(null);
                          setTimeout(function() {
                            player.src(player.currentSources());
                          }, delay);
                        }
                      });
                      // Reset retry count on successful playback
                      player.on('playing', function() {
                        liveRetryCount = 0;
                      });
<?php endif; ?>
                    });
                  </script>
<?php
} elseif ($force_zms) {
  if ( (ZM_WEB_STREAM_METHOD == 'mpeg') && ZM_MPEG_LIVE_FORMAT ) {
    $streamSrc = $Event->getStreamSrc(array('mode'=>'mpeg', 'scale'=>($scale > 0 ? $scale : 100), 'rate'=>$rate, 'bitrate'=>ZM_WEB_VIDEO_BITRATE, 'maxfps'=>ZM_WEB_VIDEO_MAXFPS, 'format'=>ZM_MPEG_REPLAY_FORMAT, 'replay'=>$replayMode),'&amp;');
    outputVideoStream('evtStream', $streamSrc, reScale( $Event->Width(), $scale ).'px', reScale( $Event->Height(), $scale ).'px', ZM_MPEG_LIVE_FORMAT );
  } else {
    $streamSrc = $Event->getStreamSrc(array('mode'=>'jpeg', 'frame'=>$fid, 'scale'=>($scale > 0 ? $scale : 100), 'rate'=>$rate, 'maxfps'=>ZM_WEB_VIDEO_MAXFPS, 'replay'=>$replayMode),'&amp;');
    if (!canStreamNative()) {
      echo '<div class="warning">We have detected an inability to stream natively.  Unfortunately we no longer support really ancient browsers.  Trying anyways.</div>';
    }
    outputImageStream('evtStream', $streamSrc,
      ($scale ? reScale($Event->Width(), $scale).'px' : '100%'),
      ($scale ? reScale($Event->Height(), $scale).'px' : 'auto'),
      validHtmlStr($Event->Name()));
  } // end if stream method
} else {
  // codec == 'auto': commit to no player server-side.  Show a single frame as a
  // placeholder; js/EventStream.js chooseEventPlayer() (called from initPage)
  // builds the native <video> or the zms <img> after load and removes this.
  $placeholder_fid = file_exists($Event->Path().'/snapshot.jpg') ? 'snapshot' : $fid;
?>
                  <img id="eventPlaceholder" class="eventPlaceholder"<?php echo $videoSizeStyle ?> src="?view=image&amp;eid=<?php echo $Event->Id() ?>&amp;fid=<?php echo $placeholder_fid ?>" alt="<?php echo validHtmlStr($Event->Name()) ?>"/>
<?php
} /*end player choice*/
?>
                    </div><!--".zoompan"-->
                  </div><!--"#videoFeedStream"-->
                  <div id="progressBar" style="width: 100%;">
                    <div id="alarmCues" style="width: 100%;"></div>
                    <?php # progressBox is the replay position fill. ZM_WEB_SHOW_PROGRESS turns
                          # the progress display off while keeping the bar itself, which is what
                          # you click to jump around the event. See #4850. ?>
                    <div class="progressBox" id="progressBox" title="" style="width: 0%;<?php echo ZM_WEB_SHOW_PROGRESS ? '' : 'display:none;' ?>"></div>
                    <div id="indicator" style="display: none;"></div>
                  </div><!--progressBar-->
                  <svg class="zones" id="zones<?php echo $monitor->Id() ?>" style="display:<?php echo $showZones ? 'block' : 'none'; ?>" viewBox="0 0 100 100" preserveAspectRatio="none">
<?php
    foreach (ZM\Zone::find(array('MonitorId'=>$monitor->Id()), array('order'=>'Area DESC')) as $zone) {
      echo $zone->svg_polygon();
    } // end foreach zone
?>
  Sorry, your browser does not support inline SVG
                  </svg>
                </div><!--videoFeed-->
<?php
if (defined('AUDIO_MOTION_ENABLED') && AUDIO_MOTION_ENABLED) echo '
                <audio-motion id="audioVisualization'.$monitor->Id().'" class="audio-visualization hidden">
                  <div id="audioControlPanel'.$monitor->Id().'" class="audio-control-panel">
                    <div id="volumeControls'.$monitor->Id().'" class="disabled volume">
                      <div id="volumeSlider'.$monitor->Id().'" data-volume="50" data-muted="true" class="volumeSlider noUi-horizontal noUi-base noUi-round"></div>
                      <i id="controlMute'.$monitor->Id().'" class="audio-control-mute material-icons md-22"></i>
                    </div>
                  </div>
                  <canvas></canvas>
                </audio-motion>
' . PHP_EOL;
?>
                <div id="eventControls">
                  <div class="monitorStatus">
                    <span class="MonitorName"><?php echo validHtmlStr($monitor->Name()) . " (". translate('ID'). "=" . $monitor->Id() . ")"; ?>  </span>
                    <span class="stream-info-status-track"></span>
                  </div>
                  <p id="dvrControls">
                    <button type="button" id="prevBtn" title="<?php echo translate('Prev') ?>" class="inactive" data-on-click-true="streamPrev">
                    <i class="material-icons md-18">skip_previous</i>
                    </button>
                    <button type="button" id="fastRevBtn" title="<?php echo translate('Rewind') ?>" class="inactive" data-on-click-true="streamFastRev">
                    <i class="material-icons md-18">fast_rewind</i>
                    </button>
                    <button type="button" id="slowRevBtn" title="<?php echo translate('StepBack') ?>" class="unavail" disabled="disabled" data-on-click-true="streamSlowRev">
                    <i class="material-icons md-18">chevron_left</i>
                    </button>
                    <button type="button" id="pauseBtn" title="<?php echo translate('Pause') ?>" class="inactive" data-on-click="pauseClicked">
                    <i class="material-icons md-18">pause</i>
                    </button>
                    <button type="button" id="playBtn" title="<?php echo translate('Play') ?>" class="active" disabled="disabled" data-on-click="playClicked">
                    <i class="material-icons md-18">play_arrow</i>
                    </button>
                    <button type="button" id="slowFwdBtn" title="<?php echo translate('StepForward') ?>" class="unavail" disabled="disabled" data-on-click-true="streamSlowFwd">
                    <i class="material-icons md-18">chevron_right</i>
                    </button>
                    <button type="button" id="fastFwdBtn" title="<?php echo translate('FastForward') ?>" class="inactive" data-on-click-true="streamFastFwd">
                    <i class="material-icons md-18">fast_forward</i>
                    </button>
                    <!--<button type="button" id="zoomOutBtn" title="<?php echo translate('ZoomOut') ?>" class="unavail" disabled="disabled" data-on-click="clickZoomOut">
                    <i class="material-icons md-18">zoom_out</i>
                    </button>-->
                    <button type="button" id="fullscreenBtn" title="<?php echo translate('Fullscreen') ?>" class="avail" data-on-click="fullscreenClicked">
                    <i class="material-icons md-18">fullscreen</i>
                    </button>
                    <button type="button" id="nextBtn" title="<?php echo translate('Next') ?>" class="inactive" data-on-click-true="streamNext">
                    <i class="material-icons md-18">skip_next</i>
                    </button>
                  </p>
                  <div id="replayStatus">
                    <span id="mode"><?php echo translate('Mode') ?>: <span id="modeValue">Replay</span></span>
                    <span id="rate"><?php echo translate('Rate') ?>: 
<?php 
    #rates are defined in skins/classic/includes/config.php
    echo htmlSelect('rate', $rates, intval($rate), array('id'=>'rateValue'));
?>
                    </span>
                    <span id="progress"<?php echo ZM_WEB_SHOW_PROGRESS ? '' : ' style="display:none;"' ?>><?php echo translate('Progress') ?>: <span id="progressValue">0</span>s</span>
                    <span id="currentTime"><?php echo translate('Time') ?>: <span id="currentTimeValue"></span></span>
                    <span id="zoom"><?php echo translate('Zoom') ?>: <span id="zoomValue">1</span>x</span>
<?php if (!$video_tag) { ?>
                    <span id="fps"><?php echo translate('FPS') ?>: <span id="fpsValue"></span></span>
<?php } ?>
                  </div><!--replayStatus-->
                </div><!--eventControls-->
              </div><!--eventVideo-->
            </div><!--wrapperEventVideo-->
          </div><!-- class="row" -->
        </div><!-- class="container-fluid" -->
        <div id="EventData" class="EventData">
        <?php
          $data = ZM\Event_Data::find(['EventId'=>$Event->Id()]);
          if (count($data)) {
            echo '<table class="table table-striped table-hover table-condensed"><thead><tr><th>'.translate('Timestamp').'</th><th>'.translate('Data').'</th></tr></thead><tbody>'.PHP_EOL;
            foreach ($data as $d) {
              echo '<tr><td class="Timestamp">'.$d->Timestamp().'</td><td class="Data">'.strip_tags($d->Data()).'</td></tr>'.PHP_EOL;
            }
            echo '</tbody></table>';
          }
        ?>
        </div><!--EventData-->
      </div>
<?php
} // end if Event exists
?>
    </div><!--inner-content-->
    </div><!--content-->
    
  </div><!--page-->
  <link href="skins/<?php echo $skin ?>/js/video-js.css" rel="stylesheet">
  <script src="skins/<?php echo $skin ?>/js/video.min.js"></script>
  <script src="./js/videojs.zoomrotate.js"></script>
  <script src="<?php echo cache_bust('skins/classic/views/js/event-zms-hints.js') ?>"></script>
  <script src="<?php echo cache_bust('js/EventStream.js') ?>"></script>
<?php
  echo output_link_if_exists(array('css/base/zones.css'));
  echo output_script_if_exists(array('js/leaflet/leaflet.js'), false);
  echo output_link_if_exists(array('js/leaflet/leaflet.css'), false);
  xhtmlFooter();
?>
