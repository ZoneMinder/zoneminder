<?php

if (!canView('Stream')) {
  $view = 'error';
  return;
}

require_once('includes/Monitor.php');
require_once('includes/MonitorAction.php');
if ($filtersFile = getSkinFile('views/_monitor_filters.php')) require_once($filtersFile);

$resultMonitorFilters = buildMonitorsFilters();
$displayMonitors = $resultMonitorFilters['displayMonitors'];

if (!isset($scales) || !is_array($scales)) {
  $scales = [
    '0' => translate('Auto'),
    '100' => translate('Actual'),
    'fit_to_width' => 'Fit to width',
    '480px' => 'Max 480px',
    '640px' => 'Max 640px',
    '800px' => 'Max 800px',
    '1024px' => 'Max 1024px',
    '1280px' => 'Max 1280px',
    '1600px' => 'Max 1600px',
  ];
}

$mid = isset($_REQUEST['mid']) ? intval($_REQUEST['mid']) : 0;
$monitors = [];
$monitor_index = -1;

foreach ($displayMonitors as &$row) {
  if ($row['Capturing'] == 'None') {
    continue;
  }
  if ($mid && ($row['Id'] == $mid)) {
    $monitor_index = count($monitors);
  }
  $monitors[] = new ZM\Monitor($row);
}
unset($row);

if ($mid && ($monitor_index == -1)) {
  $monitor = ZM\Monitor::find_one(['Id' => $mid]);
  if (!$monitor) {
    ZM\Error("No monitor found for $mid");
  } else {
    $monitor_index = count($monitors);
    $monitors[] = $monitor;
  }
}

if (count($monitors)) {
  if (!$mid) { $mid = $monitors[0]->Id(); $monitor_index = 0; }
  if (!visibleMonitor($mid)) { $view = 'error'; return; }
  $monitor = new ZM\Monitor($mid);
} else $monitor = new ZM\Monitor();

$makeBtn = static function (string $id, string $cls, string $icon, string $title, bool $disabled = false): string {
  $disAttr = $disabled ? ' disabled' : '';
  return sprintf(
    '<button type="button" id="%s" class="btn %s btn-sm" title="%s"%s><i class="material-icons">%s</i></button>',
    $id,
    $cls,
    validHtmlStr($title),
    $disAttr,
    $icon
  );
};

$classicHref = validHtmlStr('?view=watch&mid=' . $mid . '&skin=classic');

$headerBtns = [
  $makeBtn('editBtn', 'btn-outline-secondary', 'edit', translate('Edit')),
  $makeBtn('settingsBtn', 'btn-outline-secondary', 'tune', translate('Settings'), true),
  $makeBtn('enableAlmBtn', 'btn-outline-secondary', 'notifications', translate('DisableAlarms'), true),
  $makeBtn('forceAlmBtn', 'btn-outline-danger', 'warning', translate('ForceAlarm'), true),
  '<a class="btn btn-outline-secondary btn-sm" href="' . $classicHref . '"><i class="material-icons">history</i><span>Classic</span></a>',
  ModernLayout::filterToggleButton(),
];

$pageHeaderActions = implode(PHP_EOL, $headerBtns);

$cycle = (isset($_REQUEST['cycle']) && ($_REQUEST['cycle'] == 'true'));
$showCycle = $cycle;
if (!$cycle && isset($_COOKIE['zmCycleShow'])) {
  $showCycle = ($_COOKIE['zmCycleShow'] == 'true');
}

// Check PTZ control and manual actions availability based on monitor permissions
$hasPtzControls = false;
foreach ($monitors as $m) {
  if (ZM_OPT_CONTROL && ($m->Controllable() || count(ZM\MonitorAction::find(['MonitorId' => $m->Id(), 'TriggerOn' => 'Manual', 'Enabled' => 1])) > 0) && canView('Control') && ($m->Type() != 'WebSite')) {
    $hasPtzControls = true;
    break;
  }
}

// Determine control panel visibility from request parameters or cookies
$showPtzControls = false;
if ($hasPtzControls) {
  $showPtzControls = true;
  if (isset($_REQUEST['ptzShow'])) {
    $showPtzControls = ($_REQUEST['ptzShow'] !== 'false');
  } elseif (isset($_COOKIE['ptzShow'])) {
    $showPtzControls = ($_COOKIE['ptzShow'] == 'true');
  }
}

$showZones = false;
if (isset($_REQUEST['showZones'])) {
  $showZones = $_SESSION['zmWatchShowZones'] = ($_REQUEST['showZones'] == 1);
} elseif (isset($_COOKIE['zmWatchShowZones'])) {
  $showZones = $_SESSION['zmWatchShowZones'] = ($_COOKIE['zmWatchShowZones'] == 1);
} elseif (isset($_SESSION['zmWatchShowZones'])) {
  $showZones = $_SESSION['zmWatchShowZones'];
}

$options = [
  'mode' => 'single',
  'scale' => 0,
  'width' => 'auto',
  'height' => 'auto',
  'zones' => canView('System'),
];

$maxfpsParam = filter_input(INPUT_GET, 'maxfps');
if (!empty($maxfpsParam) && validNum($maxfpsParam) && ($maxfpsParam > 0)) {
  $options['maxfps'] = validNum($maxfpsParam);
} elseif (isset($_COOKIE['zmWatchRate'])) {
  $options['maxfps'] = validNum($_COOKIE['zmWatchRate']);
} else {
  $options['maxfps'] = '';
}

$period = ZM_WEB_REFRESH_CYCLE;
$periodParam = filter_input(INPUT_GET, 'period');
if ($periodParam !== null) {
  $period = validInt($periodParam);
} elseif (isset($_COOKIE['zmCyclePeriod'])) {
  $period = validInt($_COOKIE['zmCyclePeriod']);
}

$scaleParam = filter_input(INPUT_GET, 'scale');
if (is_string($scaleParam)) {
  $scale = $scaleParam;
} elseif (isset($_COOKIE['zmWatchScaleNew' . $mid])) {
  $scale = $_COOKIE['zmWatchScaleNew' . $mid];
} else {
  $scale = $monitor->DefaultScale();
}

if (!isset($scales[$scale])) {
  zm_setcookie('zmWatchScaleNew' . $mid, 0);
  $scale = 0;
}

$streamQualitySelected = filter_input(INPUT_GET, 'streamQuality')
  ?? ($_COOKIE['zmStreamQuality'] ?? ($_SESSION['zmStreamQuality'] ?? '0'));
$streamQualitySelected = validHtmlStr($streamQualitySelected);

$streamChannelSelected = filter_input(INPUT_GET, 'streamChannel')
  ?? ($_COOKIE['zmStreamChannel'] ?? ($_SESSION['zmStreamChannel'] ?? $monitor->StreamChannel()));
$streamChannelSelected = validHtmlStr($streamChannelSelected);

$players = [
  '' => translate('Auto'),
  'zms' => 'ZMS MJPEG',
  'go2rtc' => 'Go2RTC Auto',
  'go2rtc_webrtc' => 'Go2RTC WEBRTC',
  'go2rtc_mse' => 'Go2RTC MSE',
  'go2rtc_hls' => 'Go2RTC HLS',
  'rtsp2web_webrtc' => 'RTSP2Web WEBRTC',
  'rtsp2web_mse' => 'RTSP2Web MSE',
  'rtsp2web_hls' => 'RTSP2Web HLS',
  'janus' => 'Janus',
];

$player = validHtmlStr($monitor->DefaultPlayer());
$playerParam = filter_input(INPUT_GET, 'player');
if (is_string($playerParam) && isset($players[$playerParam])) {
  $player = validHtmlStr($playerParam);
} elseif (isset($_COOKIE['zmWatchPlayer']) && isset($players[$_COOKIE['zmWatchPlayer']])) {
  $player = validHtmlStr($_COOKIE['zmWatchPlayer']);
}

$displayModes = [
  'Default' => translate('Default'),
  'OnlyVideo' => translate('Only video'),
  'OnlyAudioVisualization' => translate('Only audio visualization'),
  'VideoAudioVisualization' => translate('Video and audio visualization'),
];

$displayModeSelected = 'Default';
$displayModeParam = filter_input(INPUT_GET, 'whatDisplay');
if (is_string($displayModeParam) && isset($displayModes[$displayModeParam])) {
  $displayModeSelected = validHtmlStr($displayModeParam);
} elseif (isset($_COOKIE['zmWhatDisplay']) && isset($displayModes[$_COOKIE['zmWhatDisplay']])) {
  $displayModeSelected = validHtmlStr($_COOKIE['zmWhatDisplay']);
}

// Check monitor type and include PTZ controls if supported
if ($monitor->Type() != 'WebSite') {
  $options['state'] = true;
}
$options['player'] = $player;

$monitorsExtraData = [];
$monitorJanusUsed = false;

if ($hasPtzControls) {
  require_once(getSkinFile('includes/control_functions.php'));
}

// Build query parameters for each monitor using http_build_query
foreach ($monitors as $m) {
  $mId = $m->Id();
  $eventsQuery = http_build_query([
    'view' => 'events',
    'page' => 1,
    'filter' => [
      'Query' => [
        'terms' => [['attr' => 'Monitor', 'op' => '=', 'val' => $mId]],
        'sort_asc' => 1,
        'sort_field' => 'StartDateTime',
        'skip_locked' => '',
        'limit' => 0,
      ],
    ],
  ]);

  $monitorsExtraData[$mId] = [
    'StreamHTML' => $m->getStreamHTML($options),
    'urlForAllEvents' => '?' . $eventsQuery,
    'ptzControls' => $hasPtzControls ? ptzControls($m) : '',
  ];

  if ($m->JanusEnabled()) {
    $monitorJanusUsed = true;
  }
}

$ptzBtnCls = $showPtzControls ? 'btn-primary' : 'btn-outline-secondary';
$monitorHasActions = count(ZM\MonitorAction::find(['MonitorId' => $monitor->Id(), 'TriggerOn' => 'Manual', 'Enabled' => 1])) > 0;
$ptzCanUse = ($monitor->Controllable() || $monitorHasActions) && canView('Control') && ($monitor->Type() != 'WebSite');
$ptzAttr = $ptzCanUse
  ? 'title="' . validHtmlStr(translate('Toggle PTZ Controls')) . '"'
  : 'disabled title="' . validHtmlStr(translate('PTZ Not available')) . '"';

$stageClasses = ['zm-watch-stage'];
if ($scale === '0' || $scale === 0 || $scale === '') {
  $stageClasses[] = 'is-auto-scale';
} elseif ($scale === '100' || $scale === 100) {
  $stageClasses[] = 'is-actual-scale';
} else {
  $stageClasses[] = 'is-fixed-scale';
}

if (!$showCycle) {
  $stageClasses[] = 'no-left-sidebar';
}
if (!$hasPtzControls || !$showPtzControls || !$ptzCanUse) {
  $stageClasses[] = 'no-right-sidebar';
}

if (!count($monitors)) $stageClasses[] = 'd-none';
$out = '<div id="noMonitorsAlert" class="alert alert-warning m-3' . (count($monitors) ? ' d-none' : '') . '">There are no monitors to display</div>' . PHP_EOL;
$out .= '<section id="watchStage" class="' . implode(' ', $stageClasses) . '">' . PHP_EOL;
$out .= '  <div class="zm-watch-grid">' . PHP_EOL;

$cyclePeriodOptions = [
  5 => '5 ' . translate('seconds'),
  10 => '10 ' . translate('seconds'),
  30 => '30 ' . translate('seconds'),
  60 => '1 ' . translate('minute'),
  120 => '2 ' . translate('minutes'),
  300 => '5 ' . translate('minutes'),
];

if (!isset($cyclePeriodOptions[ZM_WEB_REFRESH_CYCLE])) {
  $cyclePeriodOptions[ZM_WEB_REFRESH_CYCLE] = ZM_WEB_REFRESH_CYCLE . ' ' . translate('seconds');
}

$sidebarStyle = $showCycle ? '' : ' style="display:none;"';
$out .= '    <aside id="sidebar" class="zm-watch-sidebar"' . $sidebarStyle . '>' . PHP_EOL;
$out .= '      <div class="zm-cycle-header">' . PHP_EOL;
$out .= '        <div class="zm-cycle-top">' . PHP_EOL;
$out .= '          ' . htmlSelect('cyclePeriod', $cyclePeriodOptions, $period, ['id' => 'cyclePeriod', 'class' => 'form-select form-select-sm']) . PHP_EOL;
$out .= '          <span id="secondsToCycle" class="badge text-bg-secondary"></span>' . PHP_EOL;
$out .= '        </div>' . PHP_EOL;

$cycleBtns = [
  ['id' => 'cyclePrevBtn', 'title' => translate('PreviousMonitor'), 'icon' => 'skip_previous'],
  ['id' => 'cyclePauseBtn', 'title' => translate('PauseCycle'), 'icon' => 'pause'],
  ['id' => 'cyclePlayBtn', 'title' => translate('PlayCycle'), 'icon' => 'play_arrow'],
  ['id' => 'cycleNextBtn', 'title' => translate('NextMonitor'), 'icon' => 'skip_next'],
];

$out .= '        <div id="cycleButtons" class="btn-group btn-group-sm w-100">' . PHP_EOL;
foreach ($cycleBtns as $btn) {
  $out .= '          <button type="button" id="' . $btn['id'] . '" class="btn btn-outline-secondary" title="' . validHtmlStr($btn['title']) . '">' . PHP_EOL;
  $out .= '            <i class="material-icons">' . $btn['icon'] . '</i>' . PHP_EOL;
  $out .= '          </button>' . PHP_EOL;
}
$out .= '        </div>' . PHP_EOL;
$out .= '      </div>' . PHP_EOL;

$out .= '      <ul id="monitorNavList" class="nav nav-pills flex-column zm-monitor-list">' . PHP_EOL;
$dataMonIdx = 0;
foreach ($monitors as $m) {
  $mId = $m->Id();
  $activeCls = ($mId == $monitor->Id()) ? ' active' : '';
  $out .= '        <li id="nav-item-cycle' . $mId . '" class="nav-item">' . PHP_EOL;
  $out .= '          <a id="nav-link' . $mId . '" class="nav-link' . $activeCls . '" data-monIdx="' . $dataMonIdx++ . '" href="#">' . validHtmlStr($m->Name()) . '</a>' . PHP_EOL;
  $out .= '        </li>' . PHP_EOL;
}
$out .= '      </ul>' . PHP_EOL;
$out .= '    </aside>' . PHP_EOL;

$cycleBtnCls = $showCycle ? 'btn-primary' : 'btn-outline-secondary';

$maxfpsOptions = [
  '' => translate('Unlimited'),
  '0.10' => '1/10 ' . translate('FPS'),
  '0.50' => '1/2 ' . translate('FPS'),
  '1' => '1 ' . translate('FPS'),
  '2' => '2 ' . translate('FPS'),
  '5' => '5 ' . translate('FPS'),
  '8' => '8 ' . translate('FPS'),
  '10' => '10 ' . translate('FPS'),
  '15' => '15 ' . translate('FPS'),
  '20' => '20 ' . translate('FPS'),
];

$audioControlHtml = '';
if (defined('AUDIO_MOTION_ENABLED') && AUDIO_MOTION_ENABLED) {
  $audioControlHtml = '        <div id="whatDisplayControl" class="zm-ctrl-group">
          <label for="whatDisplay" class="form-label mb-0 small text-secondary">' . translate('Show') . '</label>
          ' . htmlSelect('whatDisplay', $displayModes, $displayModeSelected, ['data-on-change' => 'changeWhatDisplay', 'id' => 'whatDisplay', 'class' => 'form-select form-select-sm']) . '
        </div>' . PHP_EOL;
}

$volumeParam = filter_input(INPUT_GET, 'volume');
$volume = ($volumeParam !== null) ? validInt($volumeParam) : (isset($_COOKIE['zmWatchVolume']) ? validInt($_COOKIE['zmWatchVolume']) : 50);

$mutedParam = filter_input(INPUT_GET, 'muted');
$muted = ($mutedParam === 'true') || (isset($_COOKIE['zmWatchMuted']) && $_COOKIE['zmWatchMuted'] === 'true');

$isZmsPlayer = ($player === 'zms');
$streamChannelClass = 'form-select form-select-sm' . ($isZmsPlayer ? ' hidden-shift' : '');
$streamQualityClass = 'form-select form-select-sm' . ($isZmsPlayer ? '' : ' hidden-shift');

$out .= '    <div id="wrapperMonitor" class="zm-watch-center">
      <div id="sizeControl" class="zm-stream-toolbar">
        <button type="button" id="cycleToggle" class="zm-edge-toggle is-left" title="' . validHtmlStr(translate('Toggle cycle sidebar')) . '">
          <i class="material-icons">chevron_left</i>
        </button>
        <div id="playerControl" class="zm-ctrl-group">
          <label for="player" class="form-label mb-0 small text-secondary">' . translate('Player') . '</label>
          ' . htmlSelect('codec', $players, $player, ['data-on-change' => 'changePlayer', 'id' => 'player', 'class' => 'form-select form-select-sm']) . '
        </div>
        <div id="streamQualityControl" class="zm-ctrl-group">
          <label for="streamQuality" class="form-label mb-0 small text-secondary">' . translate('Stream quality') . '</label>
          ' . htmlSelect('streamChannel', ZM\Monitor::getStreamChannelOptions(), $streamChannelSelected, ['data-on-change' => 'monitorChangeStreamChannel', 'id' => 'streamChannel', 'class' => $streamChannelClass]) . '
          ' . htmlSelect('streamQuality', $streamQuality, $streamQualitySelected, ['data-on-change' => 'changeStreamQuality', 'id' => 'streamQuality', 'class' => $streamQualityClass]) . '
        </div>
        <div id="rateControl" class="zm-ctrl-group">
          <label class="form-label mb-0 small text-secondary">' . translate('Rate') . ':</label>
          ' . htmlSelect('changeRate', $maxfpsOptions, $options['maxfps'], ['class' => 'form-select form-select-sm']) . '
        </div>
        <div id="scaleControl" class="zm-ctrl-group">
          <label for="scale" class="form-label mb-0 small text-secondary">' . translate('Scale') . ':</label>
          ' . htmlSelect('scale', $scales, $scale, ['id' => 'scale', 'data-on-change-this' => 'changeScale', 'class' => 'form-select form-select-sm']) . '
        </div>
        <div class="form-check form-switch mb-0 zm-ctrl-group">
          <input id="use-old-zoom-pan" class="form-check-input" type="checkbox">
          <label class="form-check-label small" for="use-old-zoom-pan">' . translate('Use old ZoomPan') . '</label>
        </div>
' . $audioControlHtml . '
        <button type="button" id="ptzToggle" class="zm-edge-toggle is-right" ' . $ptzAttr . '>
          <i class="material-icons">chevron_right</i>
        </button>
      </div>
      <div id="monitorViewport" class="zm-monitor-viewport">
        <div id="monitor" class="monitor hidden-shift' . ($showZones ? '' : ' hide-zones') . '">
          ' . $monitor->getStreamHTML($options) . '
        </div>
      </div>
      <div id="bottomBlock" class="zm-player-dock">
        <div class="buttons" id="dvrControls">
          <button type="button" id="fastRevBtn" title="' . validHtmlStr(translate('Rewind')) . '" class="unavail" disabled data-on-click-true="streamCmdFastRev"><i class="material-icons md-18">fast_rewind</i></button>
          <button type="button" id="slowRevBtn" title="' . validHtmlStr(translate('StepBack')) . '" class="unavail" disabled data-on-click-true="streamCmdSlowRev"><i class="material-icons md-18">chevron_left</i></button>
          <button type="button" id="stopBtn" title="' . validHtmlStr(translate('Stop')) . '" class="unavail" disabled data-on-click-true="streamCmdStop"><i class="material-icons md-18">stop</i></button>
          <button type="button" id="pauseBtn" title="' . validHtmlStr(translate('Pause')) . '" class="active" data-on-click-true="streamCmdPause"><i class="material-icons md-18">pause</i></button>
          <button type="button" id="playBtn" title="' . validHtmlStr(translate('Play')) . '" class="hidden" disabled data-on-click-true="streamCmdPlay"><i class="material-icons md-18">play_arrow</i></button>
          <button type="button" id="slowFwdBtn" title="' . validHtmlStr(translate('StepForward')) . '" class="unavail" disabled data-on-click-true="streamCmdSlowFwd"><i class="material-icons md-18">chevron_right</i></button>
          <button type="button" id="fastFwdBtn" title="' . validHtmlStr(translate('FastForward')) . '" class="unavail" disabled data-on-click-true="streamCmdFastFwd"><i class="material-icons md-18">fast_forward</i></button>
          <button type="button" id="zoomOutBtn" title="' . validHtmlStr(translate('ZoomOut')) . '" class="avail" data-on-click="zoomOutClick"><i class="material-icons md-18">zoom_out</i></button>
        </div>
        <div class="buttons" id="extButton">
          ' . (canView('System') ? '<button type="button" id="toggleZonesButton" class="' . ($showZones ? 'active' : '') . '" title="' . validHtmlStr(translate(($showZones ? 'Hide' : 'Show') . ' Zones')) . '"><i class="material-icons md-18">' . ($showZones ? 'layers_clear' : 'layers') . '</i></button>' : '') . '
          <button type="button" id="analyseBtn" title="' . validHtmlStr(translate('Show Analysis')) . '" data-on-click="toggleAnalyseFrames"><i class="material-icons md-18">assessment</i></button>
          <button type="button" id="fullscreenBtn" title="' . validHtmlStr(translate('Fullscreen')) . '" class="avail" data-on-click="watchFullscreen"><i class="material-icons md-18">fullscreen</i></button>
          <button type="button" id="allEventsBtn" title="' . validHtmlStr(translate('All Events')) . '" class="avail" data-on-click="watchAllEvents">' . validHtmlStr(translate('All Events')) . '</button>
          <div id="volumeControls' . $mid . '" class="volume disabled">
            <div id="volumeSlider' . $mid . '" data-volume="' . $volume . '" data-muted="' . ($muted ? 'true' : 'false') . '" class="volumeSlider noUi-horizontal noUi-base noUi-round"></div>
            <i id="controlMute' . $mid . '" class="audio-control-mute material-icons md-22"></i>
          </div>
        </div>
      </div>
    </div>
';

$ptzHtml = '';
if ($hasPtzControls) {
  $ptzClass = 'zm-watch-ptz ptzControls' . (($showPtzControls && $ptzCanUse) ? '' : ' hidden-shift');
  $ptzHtml = '  <aside id="ptzControls" class="' . $ptzClass . '"></aside>' . PHP_EOL;
}

$out .= $ptzHtml . '</section>' . PHP_EOL;

if (canView('Events') && count($monitors) && ($monitor->Type() != 'WebSite')) {
  $out .= '<section id="events" class="zm-watch-events-card mt-3">
  <div class="zm-events-header">
    <h6 class="mb-0">' . validHtmlStr(translate('Events')) . '</h6>
  </div>
  <div id="eventList"></div>
</section>
';
}

ModernLayout::start($monitor->Name() ? validHtmlStr($monitor->Name()) : translate('Watch'), $pageHeaderActions);
echo '<div class="zm-toolbar"><div class="zm-token-strip mb-0" id="tokenStrip" data-empty-text="' . validHtmlStr(translate('NoActiveFilters')) . '"></div></div>' . PHP_EOL;
echo $out;
ModernLayout::end(ModernLayout::filterOffcanvas($resultMonitorFilters['filterBar'] ?? '', '', [
  'resetId' => 'resetWatchFiltersBtn',
  'applyId' => 'applyWatchFiltersBtn',
]));
?>
