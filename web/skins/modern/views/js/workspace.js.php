<?php
global $monitors, $layouts, $presetLayoutsNames, $AutoLayoutName, $autoStartStreams, $statsDisplayModeSelected, $workspaceModeSelected, $workspaceStillMap, $players;

$monitorDataArr = [];
if (!empty($monitors)) {
  foreach ($monitors as $monitor) {
    $portArg = ZM_MIN_STREAMING_PORT ? ($monitor->Id() + ZM_MIN_STREAMING_PORT) : '';
    $zmsUrl = $monitor->UrlToZMS($portArg);
    $monitorDataArr[] = [
      'id' => (int)$monitor->Id(),
      'name' => $monitor->Name(),
      'server_id' => $monitor->ServerId(),
      'connKey' => $monitor->connKey(),
      'width' => (int)$monitor->ViewWidth(),
      'height' => (int)$monitor->ViewHeight(),
      'scale' => (string)$monitor->initial_scale(),
      'RTSP2WebEnabled' => (int)$monitor->RTSP2WebEnabled(),
      'DefaultPlayer' => (string)$monitor->DefaultPlayer(),
      'RTSPServer' => (bool)$monitor->RTSPServer(),
      'StreamChannel' => (string)$monitor->StreamChannel(),
      'Go2RTCEnabled' => (int)$monitor->Go2RTCEnabled(),
      'janusEnabled' => (int)$monitor->JanusEnabled(),
      'url' => $monitor->UrlToIndex($portArg),
      'url_to_zms' => $zmsUrl,
      'url_to_stream' => $zmsUrl . '&mode=jpeg&connkey=' . $monitor->connKey(),
      'url_to_snapshot' => $zmsUrl . '&mode=single',
      'type' => $monitor->Type(),
      'capturing' => $monitor->Capturing(),
      'refresh' => $monitor->Refresh(),
      'janus_pin' => $monitor->Janus_Pin(),
      'whatDisplay' => $monitor->WhatDisplay(),
    ];
  }
}

$layoutsJs = [0 => new stdClass()];
if (!empty($layouts)) {
  foreach ($layouts as $layoutItem) {
    $positions = $layoutItem->Positions();
    $layoutsJs[$layoutItem->Id()] = [
      'Name' => $layoutItem->Name(),
      'UserId' => $layoutItem->UserId(),
      'Positions' => is_string($positions) ? json_decode($positions, true) : $positions,
    ];
  }
}
?>
const COMPACT_MONTAGE = <?php echo (int)ZM_WEB_COMPACT_MONTAGE; ?>;
const POPUP_ON_ALARM = <?php echo (int)ZM_WEB_POPUP_ON_ALARM; ?>;
const statusRefreshTimeout = <?php echo 1000 * (int)ZM_WEB_REFRESH_STATUS; ?>;
const canStreamNative = <?php echo canStreamNative() ? 'true' : 'false'; ?>;
const showZonesString = '<?php echo validJsStr(translate('Show Zones')); ?>';
const hideZonesString = '<?php echo validJsStr(translate('Hide Zones')); ?>';

var monitorData = <?php echo json_encode($monitorDataArr, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG); ?>;
const layouts = <?php echo json_encode($layoutsJs, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG); ?>;
const ZM_PRESET_LAYOUT_NAMES = <?php echo json_encode($presetLayoutsNames ?? [], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG); ?>;
let autoLayoutName = '<?php echo validJsStr($AutoLayoutName ?? 'Auto'); ?>';
const players = <?php echo json_encode($players ?? [], JSON_UNESCAPED_SLASHES); ?>;

const workspaceConfig = {
  refreshTimeout: <?php echo (defined('ZM_WEB_REFRESH_MAIN') && (int)ZM_WEB_REFRESH_MAIN > 0) ? (int)ZM_WEB_REFRESH_MAIN * 1000 : 0; ?>,
  autoStartStreams: <?php echo !empty($autoStartStreams) ? 'true' : 'false'; ?>,
  statsDisplayMode: '<?php echo validJsStr($statsDisplayModeSelected ?? 'overlay'); ?>',
  workspaceMode: '<?php echo validJsStr($workspaceModeSelected ?? 'live'); ?>',
  stillMap: <?php echo json_encode($workspaceStillMap ?? [], JSON_UNESCAPED_SLASHES); ?>,
  i18n: {
    triggersZones: '<?php echo validJsStr(translate('Triggers') . ' / ' . translate('Zones')); ?>',
    activity24h: '<?php echo validJsStr(translate('24h Activity')); ?>',
    now: '<?php echo validJsStr(translate('Now')); ?>',
    maxShort: '<?php echo validJsStr(translate('Max')); ?>',
    eventsWord: '<?php echo validJsStr(mb_strtolower(translate('Events'))); ?>',
    alarmWord: '<?php echo validJsStr(mb_strtolower(translate('Alarm'))); ?>',
    framesWord: '<?php echo validJsStr(mb_strtolower(translate('Frames'))); ?>',
    secShort: '<?php echo validJsStr(translate('s')); ?>',
    panLeft: '<?php echo validJsStr(translate('Pan Left')); ?>',
    panRight: '<?php echo validJsStr(translate('Pan Right')); ?>',
    zoomIn: '<?php echo validJsStr(translate('Zoom In')); ?>',
    zoomOut: '<?php echo validJsStr(translate('Zoom Out')); ?>',
    interval: '<?php echo validJsStr(translate('Interval')); ?>',
    minShort: '<?php echo validJsStr(translate('min')); ?>',
    hourShort: '<?php echo validJsStr(translate('h')); ?>',
    dayShort: '<?php echo validJsStr(translate('d')); ?>',
    all: '<?php echo validJsStr(translate('All')); ?>',
    alarm: '<?php echo validJsStr(translate('Alarm')); ?>',
    noAlarm: '<?php echo validJsStr(translate('No') . ' ' . mb_strtolower(translate('Alarm'), 'UTF-8')); ?>',
    noRecording: '<?php echo validJsStr(translate('NoRecording')); ?>',
    pausedWord: '<?php echo validJsStr(translate('Paused')); ?>',
  },
};