<?php

if (!canView('Stream')) {
  $view = 'error';
  return;
}

require_once('includes/MontageLayout.php');
require_once('includes/Zone.php');
require_once('includes/log_redact.php');
if ($filtersFile = getSkinFile('views/_monitor_filters.php')) {
  require_once($filtersFile);
}

$showControl = false;
$showZones = false;
if (isset($_REQUEST['showZones'])) {
  $showZones = $_SESSION['zmWorkspaceShowZones'] = ($_REQUEST['showZones'] == 1);
} elseif (isset($_COOKIE['zmWorkspaceShowZones'])) {
  $showZones = $_SESSION['zmWorkspaceShowZones'] = ($_COOKIE['zmWorkspaceShowZones'] == 1);
} elseif (isset($_SESSION['zmWorkspaceShowZones'])) {
  $showZones = $_SESSION['zmWorkspaceShowZones'];
}

$autoStartStreams = false;
if (isset($_REQUEST['autoStart'])) {
  $autoStartStreams = ($_REQUEST['autoStart'] == '1');
} elseif (isset($_COOKIE['zmWorkspaceAutoStart'])) {
  $autoStartStreams = ($_COOKIE['zmWorkspaceAutoStart'] == '1');
} elseif (defined('ZM_WORKSPACE_AUTOSTART')) {
  $autoStartStreams = (bool)ZM_WORKSPACE_AUTOSTART;
}

$statsDisplayModes = [
  'overlay' => translate('Show') . ' (i)',
  'side' => translate('Side by side'),
];
$statsDisplayModeSelected = 'overlay';
if (isset($_REQUEST['statsDisplayMode']) && isset($statsDisplayModes[$_REQUEST['statsDisplayMode']])) {
  $statsDisplayModeSelected = $_REQUEST['statsDisplayMode'];
} elseif (isset($_COOKIE['zmWorkspaceStatsMode']) && isset($statsDisplayModes[$_COOKIE['zmWorkspaceStatsMode']])) {
  $statsDisplayModeSelected = $_COOKIE['zmWorkspaceStatsMode'];
}

$workspaceModes = [
  'live' => translate('Live'),
  'archive' => translate('Archive'),
];
$workspaceModeSelected = 'live';
$reqMode = $_REQUEST['workspaceMode'] ?? ($_REQUEST['mode'] ?? null);
if ($reqMode !== null && isset($workspaceModes[$reqMode])) {
  $workspaceModeSelected = $reqMode;
} elseif (isset($_COOKIE['zmWorkspaceMode']) && isset($workspaceModes[$_COOKIE['zmWorkspaceMode']])) {
  $workspaceModeSelected = $_COOKIE['zmWorkspaceMode'];
}

$monitorStatusPosition = [
  'insideImgBottom' => translate('Inside bottom'),
  'outsideImgBottom' => translate('Outside bottom'),
  'hidden' => translate('Hidden'),
  'showOnHover' => translate('Show on hover'),
];

$monitorStatusPositionSelected = ZM_WEB_COMPACT_MONTAGE ? 'hidden' : 'outsideImgBottom';
if (isset($_REQUEST['monitorStatusPositionSelected'])) {
  $monitorStatusPositionSelected = $_REQUEST['monitorStatusPositionSelected'];
} elseif (isset($_COOKIE['zmMonitorStatusPositionSelected'])) {
  $monitorStatusPositionSelected = $_COOKIE['zmMonitorStatusPositionSelected'];
}

$layouts = ZM\MontageLayout::find(null, ['order' => 'lower(Name)']);
$layoutsById = [];
$presetLayoutsNames = [
  'Auto',
  '1 Wide',
  '2 Wide',
  '3 Wide',
  '4 Wide',
  '6 Wide',
  '8 Wide',
  '12 Wide',
  '16 Wide',
  '24 Wide',
  '48 Wide',
];

$layoutsByName = [];
foreach ($layouts as $layoutObj) {
  if ($layoutObj->Name() == 'Freeform') {
    $layoutObj->Name('Auto');
  }
  $layoutsByName[$layoutObj->Name()] = $layoutObj;
}

foreach ($presetLayoutsNames as $presetName) {
  if (array_key_exists($presetName, $layoutsByName)) {
    $layoutsById[$layoutsByName[$presetName]->Id()] = $layoutsByName[$presetName];
  }
}

foreach ($layouts as $layoutObj) {
  $layoutsById[$layoutObj->Id()] = $layoutObj;
}

zm_session_start();

$layout_id = 0;
if (isset($_REQUEST['zmMontageLayout'])) {
  $layout_id = $_SESSION['zmMontageLayout'] = validCardinal($_REQUEST['zmMontageLayout']);
} elseif (isset($_COOKIE['zmMontageLayout'])) {
  $layout_id = $_SESSION['zmMontageLayout'] = validCardinal($_COOKIE['zmMontageLayout']);
} elseif (isset($_SESSION['zmMontageLayout'])) {
  $layout_id = validCardinal($_SESSION['zmMontageLayout']);
}

if (!$layout_id || !isset($layoutsById[$layout_id])) {
  if (isset($layoutsByName['Auto'])) {
    $layout_id = $layoutsByName['Auto']->Id();
  } elseif ($layoutsById) {
    $layout_id = array_key_first($layoutsById);
  } else {
    $layout_id = 0;
  }
}

if ($layout_id && isset($layoutsById[$layout_id])) {
  $layout = $layoutsById[$layout_id];
} else {
  $layout = new ZM\MontageLayout();
  $layout->Name('Auto');
}
$layout_is_preset = array_search($layout->Name(), $presetLayoutsNames) !== false;
$options = [];
$scale = '';
if (isset($_REQUEST['scale'])) {
  $scale = $_REQUEST['scale'];
} elseif (isset($_COOKIE['zmMontageScale'])) {
  $scale = $_COOKIE['zmMontageScale'];
}
if ($scale != 'fixed' && $scale != 'auto') {
  $scale = validNum($scale);
}

$streamQualitySelected = '0';
if (isset($_REQUEST['streamQuality'])) {
  $streamQualitySelected = $_REQUEST['streamQuality'];
} elseif (isset($_COOKIE['zmStreamQuality'])) {
  $streamQualitySelected = $_COOKIE['zmStreamQuality'];
} elseif (isset($_SESSION['zmStreamQuality'])) {
  $streamQualitySelected = $_SESSION['zmStreamQuality'];
}

if (!empty($_REQUEST['maxfps']) && is_numeric($_REQUEST['maxfps']) && ($_REQUEST['maxfps'] > 0)) {
  $options['maxfps'] = validHtmlStr($_REQUEST['maxfps']);
} elseif (isset($_COOKIE['zmMontageRate'])) {
  $options['maxfps'] = validHtmlStr($_COOKIE['zmMontageRate']);
} else {
  $options['maxfps'] = '';
}

session_write_close();

$resultMonitorFilters = buildMonitorsFilters();
$filterbar = $resultMonitorFilters['filterBar'] ?? '';
$displayMonitors = $resultMonitorFilters['displayMonitors'] ?? [];
usort($displayMonitors, function ($itemA, $itemB) {
  $seqCmp = ((int)($itemA['Sequence'] ?? 0)) <=> ((int)($itemB['Sequence'] ?? 0));
  return $seqCmp !== 0 ? $seqCmp : (((int)($itemA['Id'] ?? 0)) <=> ((int)($itemB['Id'] ?? 0)));
});

$players = ['' => translate('Auto'), 'zms' => 'ZMS MJPEG'];
$players['go2rtc'] = 'Go2RTC Auto';
$players['go2rtc_webrtc'] = 'Go2RTC WEBRTC';
$players['go2rtc_mse'] = 'Go2RTC MSE';
$players['go2rtc_hls'] = 'Go2RTC HLS';
$players['rtsp2web_webrtc'] = 'RTSP2Web WEBRTC';
$players['rtsp2web_mse'] = 'RTSP2Web MSE';
$players['rtsp2web_hls'] = 'RTSP2Web HLS';
$players['janus'] = 'Janus';

$monitorJanusUsed = false;
$monitors = [];
$hasStatusFilter = !empty($_REQUEST['Status']) || !empty($_COOKIE['zmFilterStatus']);
foreach ($displayMonitors as &$row) {
  if ($row['Capturing'] == 'None' && $workspaceModeSelected !== 'archive' && !$hasStatusFilter) {
    continue;
  }
  $row['Scale'] = $scale;
  if (ZM_OPT_CONTROL && $row['ControlId'] && $row['Controllable']) {
    $showControl = true;
  }
  $monitorObj = $monitors[] = new ZM\Monitor($row);
  if ($monitorObj->JanusEnabled()) {
    $monitorJanusUsed = true;
  }
}
unset($row);
$seqRows = dbFetchAll('SELECT Id, Sequence FROM Monitors');
$seqMap = [];
if ($seqRows) {
  foreach ($seqRows as $seqRow) {
    $seqMap[(int)$seqRow['Id']] = (int)$seqRow['Sequence'];
  }
}
usort($monitors, function ($monA, $monB) use ($seqMap) {
  $idA = (int)$monA->Id();
  $idB = (int)$monB->Id();
  $seqA = $seqMap[$idA] ?? 0;
  $seqB = $seqMap[$idB] ?? 0;
  return $seqA !== $seqB ? ($seqA <=> $seqB) : ($idA <=> $idB);
});

$monitorCount = count($monitors);
if ($monitorCount <= 3) {
  $default_layout = $monitorCount . ' Wide';
} elseif ($monitorCount <= 4) {
  $default_layout = '2 Wide';
} elseif ($monitorCount <= 6) {
  $default_layout = '3 Wide';
} elseif ($monitorCount % 4 == 0) {
  $default_layout = '4 Wide';
} elseif ($monitorCount % 6 == 0) {
  $default_layout = '6 Wide';
} else {
  $default_layout = '4 Wide';
}
$AutoLayoutName = $default_layout;

$maxfpsOptions = [
  '' => translate('Unlimited'),
  '0.10' => '1/10 ' . translate('FPS'),
  '0.50' => '1/2 ' . translate('FPS'),
  '1' => '1 ' . translate('FPS'),
  '2' => '2 ' . translate('FPS'),
  '5' => '5 ' . translate('FPS'),
  '10' => '10 ' . translate('FPS'),
  '20' => '20 ' . translate('FPS'),
];

$headerBtns = [
  '<button type="button" id="playAllBtn" data-on-click-this="wsPlayAllClick" class="btn btn-outline-secondary btn-sm" title="'.validHtmlStr(translate('StartAll')).'"><i class="material-icons">play_arrow</i></button>',
  '<button type="button" id="stopAllBtn" data-on-click-this="wsStopAllClick" class="btn btn-outline-secondary btn-sm" disabled="disabled" title="'.validHtmlStr(translate('PauseAll')).'"><i class="material-icons">stop</i></button>',
  '<button type="button" id="toggleWorkspaceToolbarBtn" data-on-click-this="wsToggleToolbarClick" class="btn btn-outline-secondary btn-sm" title="' . validHtmlStr(translate('Toggle toolbar')) . '"><i class="material-icons">expand_less</i></button>',
  '<button type="button" id="fullscreenBtn" class="btn btn-outline-secondary btn-sm" title="' . validHtmlStr(translate('Fullscreen')) . '" data-on-click="watchFullscreen"><i class="material-icons">fullscreen</i></button>',
];

if (canView('System')) {
  $headerBtns[] = '<button type="button" id="toggleZonesButton" class="btn ' . ($showZones ? 'btn-primary' : 'btn-outline-secondary') . ' btn-sm" title="' . validHtmlStr(translate(($showZones ? 'Hide' : 'Show') . ' Zones')) . '" data-on-click-this="toggleZones"><i class="material-icons">' . ($showZones ? 'layers_clear' : 'layers') . '</i></button>';
}
if (defined('ZM_FEATURES_SNAPSHOTS') && ZM_FEATURES_SNAPSHOTS && canEdit('Snapshots')) {
  $headerBtns[] = '<button type="button" name="snapshotBtn" class="btn btn-outline-secondary btn-sm" title="' . validHtmlStr(translate('Snapshot')) . '" data-on-click-this="takeSnapshot"><i class="material-icons">camera_enhance</i></button>';
}
if ($showControl && canView('Control')) {
  $headerBtns[] = '<a class="btn btn-outline-secondary btn-sm" href="?view=control"><i class="material-icons">gamepad</i><span>' . validHtmlStr(translate('Control')) . '</span></a>';
}
$headerBtns[] = ModernLayout::filterToggleButton();

$pageHeaderActions = implode(PHP_EOL, $headerBtns);

$whatDisplayOptions = [
  'Default' => translate('Default'),
  'OnlyVideo' => translate('Only video'),
  'OnlyAudioVisualization' => translate('Only audio visualization'),
  'VideoAudioVisualization' => translate('Video and audio visualization'),
];
$whatDisplaySelected = 'Default';
if (defined('AUDIO_MOTION_ENABLED') && AUDIO_MOTION_ENABLED) {
  if (isset($_REQUEST['whatDisplay']) && isset($whatDisplayOptions[$_REQUEST['whatDisplay']])) {
    $whatDisplaySelected = $_REQUEST['whatDisplay'];
  } elseif (isset($_COOKIE['zmWhatDisplay']) && isset($whatDisplayOptions[$_COOKIE['zmWhatDisplay']])) {
    $whatDisplaySelected = $_COOKIE['zmWhatDisplay'];
  }
} else {
  $whatDisplaySelected = 'OnlyVideo';
}

$out = '<div id="workspaceCollapsibleChrome" class="workspace-collapsible-chrome"><div class="workspace-collapsible-inner"><div class="zm-toolbar"><div class="zm-token-strip mb-0" id="tokenStrip" data-empty-text="' . validHtmlStr(translate('NoActiveFilters')) . '"></div></div>
<form id="workspaceLayoutForm" action="?view=workspace" method="post" class="workspace-toolbar" autocomplete="off">
  <input type="hidden" name="object" value="MontageLayout"/>
  <input id="action" type="hidden" name="action" value=""/>
  <input type="hidden" name="Positions"/>
  <div class="workspace-toolbar-group" id="workspaceModeControl">
    <label for="workspaceMode">' . validHtmlStr(translate('Mode')) . '</label>
    ' . htmlSelect('workspaceMode', $workspaceModes, $workspaceModeSelected, ['id' => 'workspaceMode', 'data-on-change-this' => 'changeWorkspaceMode', 'class' => 'form-select form-select-sm']) . '
  </div>
  <div class="workspace-toolbar-group" id="statsDisplayModeControl">
    <label for="statsDisplayMode">' . validHtmlStr(translate('Stats')) . '</label>
    ' . htmlSelect('statsDisplayMode', $statsDisplayModes, $statsDisplayModeSelected, ['id' => 'statsDisplayMode', 'data-on-change-this' => 'changeStatsDisplayMode', 'class' => 'form-select form-select-sm']) . '
  </div>
  <div class="workspace-toolbar-group" id="monitorStatusPositionControl">
    <label for="monitorStatusPosition">' . validHtmlStr(translate('Monitor status position')) . '</label>
    ' . htmlSelect('monitorStatusPosition', $monitorStatusPosition, $monitorStatusPositionSelected, ['id' => 'monitorStatusPosition', 'data-on-change' => 'changeMonitorStatusPosition', 'class' => 'form-select form-select-sm']) . '
  </div>
  <div class="workspace-toolbar-group" id="rateControl">
    <label for="changeRate">' . validHtmlStr(translate('Rate')) . ':</label>
    ' . htmlSelect('changeRate', $maxfpsOptions, $options['maxfps'], ['id' => 'changeRate', 'data-on-change' => 'changeMonitorRate', 'class' => 'form-select form-select-sm']) . '
  </div>
  <div class="workspace-toolbar-group" id="ratioControl">
    <label for="ratio">' . validHtmlStr(translate('Ratio')) . '</label>
    ' . htmlSelect('ratio', [], '', ['id' => 'ratio', 'data-on-change' => 'changeRatioForAll', 'class' => 'form-select form-select-sm']) . '
  </div>
  <div class="workspace-toolbar-group" id="streamQualityControl">
    <label for="streamQuality">' . validHtmlStr(translate('Stream quality')) . '</label>
    ' . htmlSelect('streamQuality', $streamQuality, $streamQualitySelected, ['id' => 'streamQuality', 'data-on-change' => 'changeStreamQuality', 'class' => 'form-select form-select-sm']) . '
  </div>
  <div class="workspace-toolbar-group" id="whatDisplayControl">
    <label for="whatDisplay">' . validHtmlStr(translate('Show')) . '</label>
    ' . htmlSelect('whatDisplay', $whatDisplayOptions, $whatDisplaySelected, ['id' => 'whatDisplay', 'data-on-change' => 'changeWhatDisplay', 'class' => 'form-select form-select-sm']) . '
  </div>
  <span id="audioControlPanel" class="audio-control-panel">
    <div id="volumeControls" class="disabled volume">
      <div id="volumeSlider" data-volume="50" data-muted="true" class="volumeSlider noUi-horizontal noUi-base noUi-round"></div>
      <i id="controlMute" class="audio-control-mute material-icons md-22">volume_off</i>
    </div>
  </span>
  <div class="workspace-toolbar-group" id="layoutControl">
    <label for="zmMontageLayout">' . validHtmlStr(translate('Layout')) . '</label>
    ' . htmlSelect('zmMontageLayout', $layoutsById, $layout_id, ['id' => 'zmMontageLayout', 'data-on-change' => 'selectLayout', 'autocomplete' => 'off', 'class' => 'form-select form-select-sm']) . '
    <button type="button" id="EditLayout" class="btn btn-outline-secondary btn-sm" data-on-click-this="edit_layout">' . validHtmlStr(translate('EditLayout')) . '</button>
    <button type="button" id="btnDeleteLayout" class="btn btn-outline-danger btn-sm" value="Delete" data-on-click-this="delete_layout" title="' . validHtmlStr(translate('Delete layout')) . '" disabled><i class="material-icons">delete</i></button>
    <span id="SaveLayout" class="hidden align-items-center gap-1">
      <input type="text" name="Name" class="form-control form-control-sm" placeholder="' . validHtmlStr(translate('Enter new name for layout if desired')) . '" autocomplete="off"/>
      <button type="button" class="btn btn-primary btn-sm" value="Save" data-on-click-this="save_layout">' . validHtmlStr(translate('Save')) . '</button>
      <button type="button" class="btn btn-outline-secondary btn-sm" value="Cancel" data-on-click-this="cancel_layout">' . validHtmlStr(translate('Cancel')) . '</button>
    </span>
  </div>
</form></div></div>
';
$gridClasses = 'grid-stack hidden-shift' . ($showZones ? '' : ' hide-zones') . ($statsDisplayModeSelected == 'side' ? ' stats-side-mode' : '');
$out .= '<div id="monitors" class="' . $gridClasses . '" data-auto-start="' . ($autoStartStreams ? '1' : '0') . '" data-auto-layout="' . validHtmlStr($AutoLayoutName) . '" data-stats-mode="' . validHtmlStr($statsDisplayModeSelected) . '" data-workspace-mode="' . validHtmlStr($workspaceModeSelected) . '">' . PHP_EOL;

$workspaceStillMap = [];
$browser_width = 1920;
if (isset($_COOKIE['zmBrowserSizes'])) {
  $zmBrowserSizes = jsonDecode($_COOKIE['zmBrowserSizes']);
  $browser_width = validInt($zmBrowserSizes['innerWidth']);
  if (!$browser_width) {
    $workspaceStillMap = [];
$browser_width = 1920;
  }
}

foreach ($monitors as $monitorItem) {
  $monitor_options = $options;
  $monitor_options['scale'] = 50;

  if ($monitorItem->Type() == 'WebSite') {
    $out .= getWebSiteUrl(
      'liveStream' . $monitorItem->Id(),
      $monitorItem->canEdit() ? $monitorItem->Path() : ZM\removeUserinfo($monitorItem->Path()),
      reScale($monitorItem->ViewWidth(), $scale) . 'px',
      reScale($monitorItem->ViewHeight(), $scale) . 'px',
      $monitorItem->Name()
    );
  } else {
    $monitor_options['state'] = true;
    $monitor_options['zones'] = canView('System');
    $monitor_options['mode'] = 'single';
    $monitor_options['connkey'] = $monitorItem->connKey();

    if (!$scale && ($layout->Name() != 'Auto') && $layout_is_preset && preg_match('/^(\d+) Wide$/', $layout->Name(), $matches) && $matches[1]) {
      $monitor_options['scale'] = intval(100 * (($browser_width / $matches[1]) / max(1, $monitorItem->Width())));
    } else {
      $divisor = max(2, count($monitors) / 2);
      $monitor_options['scale'] = intval(100 * (($browser_width / $divisor) / max(1, $monitorItem->Width())));
    }
    $monitor_options['scale'] = max(10, min(100, $monitor_options['scale']));
    $monitorItem->initial_scale($monitor_options['scale']);
    $ratio = $monitorItem->ViewWidth() ? ($monitorItem->ViewHeight() / $monitorItem->ViewWidth()) : 0.5625;
    $thumbW = 480;
    $thumbH = (int)round($thumbW * $ratio);
    $stillScale = $monitorItem->ViewWidth() ? max(10, min(100, (int)(100 * $thumbW / $monitorItem->ViewWidth()))) : 50;
    $stillSrc = $monitorItem->getStreamSrc(['width' => $thumbW, 'height' => $thumbH, 'scale' => $stillScale, 'mode' => 'single'], '&');
    if ($monitorItem->Analysing() == 'None' && $monitorItem->Decoding() == 'None') {
      $lastEvent = ZM\Event::find_one(['MonitorId' => $monitorItem->Id(), 'EndDateTime' => 'NOT NULL'], ['order' => 'Id DESC']);
      if ($lastEvent) {
        $stillSrc = $lastEvent->getThumbnailSrc([], '&');
      }
    }
    $workspaceStillMap[$monitorItem->Id()] = $stillSrc;
    $cardHtml = $monitorItem->getStreamHTML($monitor_options);
    $presetCols = ($layout_is_preset && preg_match('/^(\d+) Wide$/', $layout->Name(), $colMatches) && $colMatches[1])
      ? (int)$colMatches[1]
      : max(1, min(4, (int)ceil(sqrt(max(1, count($monitors))))));
    $initGsW = max(1, (int)round(12 / max(1, $presetCols)));
    $estTileW = max(180, ($browser_width - 80) / max(1, $presetCols));
    $estTileH = (int)round($estTileW * $ratio + 30);
    $initGsH = max(12, (int)ceil($estTileH / 4));
    $cardHtml = preg_replace(
      '/gs-w="12"\s+gs-auto-position="true"/',
      'gs-w="' . $initGsW . '" gs-h="' . $initGsH . '" gs-auto-position="true"',
      $cardHtml,
      1
    );
    $out .= $cardHtml;
  }
}

$out .= '</div>
<div id="workspaceTimelinePanel" class="workspace-timeline-panel hidden">
  <div class="workspace-timeline-controls">
    <button type="button" id="archivePlayPauseBtn" class="btn btn-outline-secondary btn-sm" title="' . validHtmlStr(translate('Play')) . '">
      <i class="material-icons">play_arrow</i>
    </button>
    <input type="datetime-local" id="archiveDateTimeInput" class="form-control form-control-sm"/>
    <select id="archiveSpeedSelect" class="form-select form-select-sm">
      <option value="1">1x</option>
      <option value="2">2x</option>
      <option value="4">4x</option>
      <option value="8">8x</option>
    </select>
    <span id="archiveCurrentTimestamp" class="workspace-archive-time">--:--:--</span>
  </div>
  <div id="workspaceTimelineScrubber" class="workspace-timeline-scrubber"></div>
</div>
<div id="messageModal" class="modal fade" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">' . validHtmlStr(translate('Error reading Layout')) . '</h5>
        <button type="button" class="close" data-bs-dismiss="modal">&times;</button>
      </div>
      <div class="modal-body">
        <span id="message-error"></span>
        <span>' . validHtmlStr(translate('This Layout was saved in previous version of ZoneMinder!')) . '</span><br>
        <span>' . validHtmlStr(translate('It is necessary to place monitors again and resave the Layout.')) . '</span>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">' . validHtmlStr(translate('Close')) . '</button>
      </div>
    </div>
  </div>
</div>
';

ModernLayout::start(translate('Workspace'), $pageHeaderActions);
echo $out;
ModernLayout::end(ModernLayout::monitorFilterOffcanvas([
  'resetId' => 'resetWorkspaceFiltersBtn',
  'applyId' => 'applyWorkspaceFiltersBtn',
]));
?>
