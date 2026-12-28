<?php
//
// ZoneMinder web cycle view file, $Date$, $Revision$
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

if ( !canView('Stream') ) {
  $view = 'error';
  return;
}

include('_monitor_filters.php');
$resultMonitorFilters = buildMonitorsFilters();
$filterbar = $resultMonitorFilters['filterBar'];
$displayMonitors = $resultMonitorFilters['displayMonitors'];

$options = array();

if ( empty($_REQUEST['mode']) ) {
  if ( canStream() )
    $options['mode'] = 'stream';
  else
    $options['mode'] = 'still';
} else {
  $options['mode'] = validHtmlStr($_REQUEST['mode']);
}
$options['mode'] = 'single';

$widths = array(
  'auto'  => translate('auto'),
  '100%'  => '100%',
  '160px' => '160px',
  '320px' => '320px',
  '352px' => '352px',
  '640px' => '640px',
  '1280px' => '1280px',
  '1920px'  =>  '1920px'
);

$heights = array(
  'auto'  => translate('auto'),
  '240px' => '240px',
  '480px' => '480px',
  '720px' => '720px',
  '1080px'  =>  '1080px',
);


// The legacy Function column is no longer maintained, Capturing says whether
// a monitor is disabled.
function cycleSkipsMonitor($row) {
  return $row['Capturing'] == 'None';
}

$monIdx = 0;
$monitors = array();
$monitor = NULL;
foreach( $displayMonitors as &$row ) {
  if ( cycleSkipsMonitor($row) )
    continue;
  if ( isset($_REQUEST['mid']) && ($row['Id'] == $_REQUEST['mid']) )
    $monIdx = count($monitors);

  $monitors[] = $cycleMonitor = new ZM\Monitor($row);
  # No size until the camera has been seen
  if ($width = $cycleMonitor->CaptureWidth()) $widths[$width.'px'] = $width.'px';
  if ($height = $cycleMonitor->CaptureHeight()) $heights[$height.'px'] = $height.'px';
  unset($row);
} # end foreach Monitor

if ( $monitors ) {
  $monitor = $monitors[$monIdx];
  $nextMid = $monIdx==(count($monitors)-1)?$monitors[0]->Id():$monitors[$monIdx+1]->Id();
}
if ( !$monitor ) {
  ZM\Error('There was no monitor to display.');
}

zm_session_start();

$sanitizeScale = function($scale) use ($scales): string {
  if ( is_array($scale) ) {
    return '0';
  }
  $scale = (string)$scale;
  // A saved percentage that is no longer listed, such as 50 or 200, still scales the stream
  return (array_key_exists($scale, $scales) or preg_match('/^\d+$/', $scale)) ? $scale : '0';
};

$scaleSelected = '0';
if ( isset($_REQUEST['scale']) ) {
  $scaleSelected = $sanitizeScale($_REQUEST['scale']);
} else if ( isset($_COOKIE['zmCycleScale']) ) {
  $scaleSelected = $sanitizeScale($_COOKIE['zmCycleScale']);
} else if ( $monitor ) {
  $scaleSelected = $sanitizeScale($monitor->DefaultScale());
}

// The select keeps fit_to_width and NNNpx so the cycle script can apply them.
// getStreamHTML() only understands a numeric scale, so it gets Auto for those.
$options['scale'] = preg_match('/^\d+$/', $scaleSelected) ? $scaleSelected : '0';

if ( isset($_COOKIE['zmCycleWidth']) and $_COOKIE['zmCycleWidth'] ) {
  $_COOKIE['zmCycleWidth'] = preg_replace('/[^0-9A-Za-z%]/', '', $_COOKIE['zmCycleWidth']);
  $_SESSION['zmCycleWidth'] = $options['width'] = $_COOKIE['zmCycleWidth'];
#} elseif ( isset($_SESSION['zmCycleWidth']) and $_SESSION['zmCycleWidth'] ) {
  #$options['width'] = $_SESSION['zmCycleWidth'];
} else {
  $options['width'] = 'auto';
}

if ( isset($_COOKIE['zmCycleHeight']) and $_COOKIE['zmCycleHeight'] ) {
  $_COOKIE['zmCycleHeight'] = preg_replace('/[^0-9A-Za-z%]/', '', $_COOKIE['zmCycleHeight']);
  $_SESSION['zmCycleHeight'] = $options['height'] = $_COOKIE['zmCycleHeight'];
#else if ( isset($_SESSION['zmCycleHeight']) and $_SESSION['zmCycleHeight'] )
  #$options['height'] = $_SESSION['zmCycleHeight'];
} else {
  $options['height'] = 'auto';
}

session_write_close();

noCacheHeaders();
xhtmlHeaders(__FILE__, translate('CycleWatch'));
getBodyTopHTML();
echo $navbar = getNavBarHTML();
?>
  <div id="page">
    <div id="header">
      <div id="headerButtons">
<?php if ( $options['mode'] == 'stream' ) { ?>
        <a href="?view=<?php echo $view ?>&amp;mode=still&amp;mid=<?php echo $monitor ? $monitor->Id() : '' ?>"><?php echo translate('Stills') ?></a>
<?php } else { ?>
        <a href="?view=<?php echo $view ?>&amp;mode=stream&amp;mid=<?php echo $monitor ? $monitor->Id() : '' ?>"><?php echo translate('Stream') ?></a>
<?php } ?>
      </div>
      <div class="controlHeader">
        <form method="get">
          <input type="hidden" name="view" value="cycle"/>
          <?php echo $filterbar ?>
        </form>
      </div>
      <div id="sizeControl">
        <span id="widthControl">
          <label><?php echo translate('Width') ?></label>
          <?php echo htmlSelect('width', $widths, $options['width'], array('id'=>'width', 'data-on-change-this'=>'changeSize') ); ?>
        </span>
        <span id="heightControl">
          <label><?php echo translate('Height') ?></label>
          <?php echo htmlSelect('height', $heights, $options['height'], array('id'=>'height', 'data-on-change-this'=>'changeSize') ); ?>
        </span>
        <span id="scaleControl">
          <label><?php echo translate('Scale') ?></label>
          <?php echo htmlSelect('scale', $scales, $scaleSelected, array('id'=>'scale', 'data-on-change-this'=>'changeScale') ); ?>
        </span>
      </div>
    </div>
    <div class="container-fluid h-100">
      <div class="row flex-nowrap h-100" id="content">
        <nav id="sidebar" class="h-100">
          <ul class="nav nav-pills flex-column h-100">
  <?php
  foreach ( $monitors as $m ) {
            echo '<li class="nav-item"><a class="nav-link'.( $m->Id() == $monitor->Id() ? ' active' : '' ).'" href="?view=cycle&amp;mid='.$m->Id().'">'.validHtmlStr($m->Name()).'</a></li>';
  }
  ?>
          </ul>
        </nav>
        <div class="container-fluid col-sm-offset-2 h-100 pr-0">

          <div id="imageFeed<?php echo $monitor ? $monitor->Id() : '' ?>" class="imageFeed">
          <?php 
            if ( $monitor ) {
              echo $monitor->getStreamHTML($options);
            } else {
              echo 'There are no monitors to view.';
            }
          ?>
          </div>

          <div id="buttons" class="buttons">
            <button type="button" value="&lt;" id="prevBtn" title="<?php echo translate('PreviousMonitor') ?>" class="active" data-on-click-true="cyclePrev">&lt;&lt;</button>
            <button type="button" value="||" id="pauseBtn" title="<?php echo translate('PauseCycle') ?>" class="active" data-on-click-true="cyclePause">||</button>
            <button type="button" value="|&gt;" id="playBtn" title="<?php echo translate('PlayCycle') ?>" class="inactive" disabled="disabled" data-on-click-true="cycleStart">|&gt;</button>
            <button type="button" value="&gt;" id="nextBtn" title="<?php echo translate('NextMonitor') ?>" class="active" data-on-click-true="cycleNext">&gt;&gt;</button>
          </div>

        </div>
      </div>
    </div>
<script src="<?php echo cache_bust('js/adapter.min.js') ?>"></script>
<?php
if ( $monitor and $monitor->JanusEnabled() ) {
?>
  <script src="/javascript/janus/janus.js"></script>
<?php
}
?>
<?php
if ( $monitor and $monitor->RTSP2WebEnabled() and $monitor->RTSP2WebType == "HLS") {
?>
  <script src="<?php echo cache_bust('js/hls-1.6.13/hls.min.js') ?>"></script>
<?php
}
?>
  <script src="<?php echo cache_bust('js/MonitorStream.js') ?>"></script>
<?php xhtmlFooter() ?>
