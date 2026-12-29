<?php
global $monitor, $monitors, $monitor_index, $monitorsExtraData, $options, $streamQuality, $streamChannelSelected, $scale, $scales, $players, $player, $period, $cycle, $showCycle, $showPtzControls, $displayModeSelected, $streamMode, $labels;

$control = ($monitor && is_object($monitor)) ? $monitor->Control() : null;
$portArg = ($monitor && is_object($monitor) && ZM_MIN_STREAMING_PORT) ? ($monitor->Id() + ZM_MIN_STREAMING_PORT) : '';

$imageControlMode = '';
if (!empty($control)) {
  if ($control->CanMoveMap()) {
    $imageControlMode = 'moveMap';
  } elseif ($control->CanMoveRel()) {
    $imageControlMode = 'movePseudoMap';
  } elseif ($control->CanMoveCon()) {
    $imageControlMode = 'moveConMap';
  }
}

$labels = [];
if ($monitor && is_object($monitor)) {
  foreach (dbFetchAll('SELECT * FROM ControlPresets WHERE MonitorId = ?', null, [$monitor->Id()]) as $row) $labels[(int)validInt($row['Preset'])] = $row['Label'];
}

$watchJsConfig = [
  'POPUP_ON_ALARM' => (int)validInt(ZM_WEB_POPUP_ON_ALARM),
  'LIST_THUMBS' => (bool)ZM_WEB_LIST_THUMBS,
  'LIST_THUMB_WIDTH' => (int)validInt(ZM_WEB_LIST_THUMB_WIDTH),
  'streamQuality' => $streamQuality,
  'streamChannel' => (string)$streamChannelSelected,
  'scales' => $scales,
  'players' => $players,
  'streamMode' => (string)($streamMode ?? ''),
  'showMode' => ($showPtzControls && !empty($control)) ? 'control' : 'events',
  'ptzVisible' => (bool)$showPtzControls,
  'showPtzControls' => (bool)$showPtzControls,
  'cycle' => (bool)$cycle,
  'showCycle' => (bool)$showCycle,
  'player' => (string)$player,
  'scale' => (string)$scale,
  'period' => (int)validInt($period),
  'maxFPS' => (string)($options['maxfps'] ?? ''),
  'whatDisplay' => (string)$displayModeSelected,
  'maxDisplayEvents' => 2 * (int)MAX_EVENTS,
  'monitorId' => ($monitor && is_object($monitor)) ? (int)validInt($monitor->Id()) : 0,
  'monitorUrl' => ($monitor && is_object($monitor)) ? $monitor->UrlToIndex($portArg) : '',
  'monIdx' => (int)validInt($monitor_index),
  'monitorIndex' => (int)validInt($monitor_index),
  'mode' => (string)($options['mode'] ?? 'single'),
  'statusRefreshTimeout' => 1000 * (int)validInt(ZM_WEB_REFRESH_STATUS),
  'eventsRefreshTimeout' => 1000 * (int)validInt(ZM_WEB_REFRESH_EVENTS),
  'imageRefreshTimeout' => 1000 * (int)validInt(ZM_WEB_REFRESH_IMAGE),
  'canStream' => (bool)canStream(),
  'imageControlMode' => $imageControlMode,
  'labels' => $labels,
  'deleteString' => translate('Delete'),
  'enableAlarmsStr' => translate('EnableAlarms'),
  'disableAlarmsStr' => translate('DisableAlarms'),
  'forceAlarmStr' => translate('ForceAlarm'),
  'cancelForcedAlarmStr' => translate('CancelForcedAlarm'),
  'translate' => [
    'seconds' => translate('seconds'),
    'Fullscreen' => translate('Fullscreen'),
    'Exit Fullscreen' => translate('Exit Fullscreen'),
    'Showing Analysis' => translate('Showing Analysis'),
    'Show Analysis' => translate('Show Analysis'),
    'Not Showing Analysis' => translate('Not Showing Analysis'),
    'DateTime' => translate('DateTime'),
    'Duration' => translate('Duration'),
    'Name' => translate('Name'),
    'Notes' => translate('Notes'),
    'Cause' => translate('Cause'),
    'Start' => translate('Start'),
    'Frames' => translate('Frames'),
    'Alarm' => translate('Alarm'),
    'Score' => translate('Score'),
    'Thumbnail' => translate('Thumbnail'),
    'Delete' => translate('Delete'),
    'All' => translate('A'),
  ],
  'modernWatch' => true,
];

$jsMonitors = [];
foreach ($monitors as $m) {
  $mId = (int)validInt($m->Id());
  $mPort = ZM_MIN_STREAMING_PORT ? ($mId + ZM_MIN_STREAMING_PORT) : '';
  $extra = $monitorsExtraData[$mId] ?? [];

  $item = [
    'id' => $mId,
    'name' => $m->Name(),
    'server_id' => (string)$m->ServerId(),
    'connKey' => (int)validInt($m->connKey()),
    'width' => (int)validInt($m->ViewWidth()),
    'height' => (int)validInt($m->ViewHeight()),
    'RTSP2WebEnabled' => (bool)$m->RTSP2WebEnabled(),
    'DefaultPlayer' => (string)$m->DefaultPlayer(),
    'RTSPServer' => (bool)$m->RTSPServer(),
    'StreamChannel' => (string)$m->StreamChannel(),
    'Go2RTCEnabled' => (bool)$m->Go2RTCEnabled(),
    'Path' => (string)($m->canEdit() ? $m->Path() : ZM\removeUrlCredentials($m->Path())),
    'SecondPath' => (string)($m->canEdit() ? $m->SecondPath() : ZM\removeUrlCredentials($m->SecondPath())),
    'Restream' => (bool)$m->Restream(),
    'janusEnabled' => (bool)$m->JanusEnabled(),
    'url' => $m->UrlToIndex($mPort),
    'url_to_zms' => $m->UrlToZMS($mPort),
    'type' => $m->Type(),
    'function' => $m->Capturing(),
    'capturing' => $m->Capturing(),
    'refresh' => (int)validInt($m->Refresh()),
    'janus_pin' => (string)$m->Janus_Pin(),
    'StreamHTML' => $extra['StreamHTML'] ?? '',
    'streamHTML' => str_replace(["\r\n", "\r", "\n"], '', $extra['StreamHTML'] ?? ''),
    'urlForAllEvents' => $extra['urlForAllEvents'] ?? '',
    'ptzControls' => str_replace(["\r\n", "\r", "\n"], '', $extra['ptzControls'] ?? ''),
    'controllable' => (bool)$m->Controllable(),
    'monitorWidth' => (int)validInt($m->ViewWidth()),
    'monitorHeight' => (int)validInt($m->ViewHeight()),
    'monitorType' => $m->Type(),
    'monitorRefresh' => (int)validInt($m->Refresh()),
    'monitorStreamReplayBuffer' => (int)validInt($m->StreamReplayBuffer()),
    'monitorControllable' => (bool)$m->Controllable(),
    'streamMode' => (string)$m->getStreamMode(),
    'whatDisplay' => (string)$m->WhatDisplay(),
  ];
  $jsMonitors[] = $item;
}
?>

'use strict';

const watchJsConfig = <?php echo json_encode($watchJsConfig, JSON_HEX_TAG | JSON_HEX_AMP); ?>;

var POPUP_ON_ALARM = watchJsConfig.POPUP_ON_ALARM;
var LIST_THUMBS = watchJsConfig.LIST_THUMBS;
var LIST_THUMB_WIDTH = watchJsConfig.LIST_THUMB_WIDTH;
const streamQuality = watchJsConfig.streamQuality;
const streamChannel = watchJsConfig.streamChannel;
const scales = watchJsConfig.scales;
var players = watchJsConfig.players;
var streamMode = watchJsConfig.streamMode;
var showMode = watchJsConfig.showMode;
var ptzVisible = watchJsConfig.ptzVisible;
var showPtzControls = watchJsConfig.showPtzControls;
var cycle = watchJsConfig.cycle;
var showCycle = watchJsConfig.showCycle;
var player = watchJsConfig.player;
var scale = watchJsConfig.scale;
var period = watchJsConfig.period;
var maxFPS = watchJsConfig.maxFPS;
var whatDisplay = watchJsConfig.whatDisplay;
var maxDisplayEvents = watchJsConfig.maxDisplayEvents;
var monitorId = watchJsConfig.monitorId;
var monitorUrl = watchJsConfig.monitorUrl;
var monIdx = watchJsConfig.monIdx;
var monitorIndex = watchJsConfig.monitorIndex;
var mode = watchJsConfig.mode;
const statusRefreshTimeout = watchJsConfig.statusRefreshTimeout;
const eventsRefreshTimeout = watchJsConfig.eventsRefreshTimeout;
const imageRefreshTimeout = watchJsConfig.imageRefreshTimeout;
const canStream = watchJsConfig.canStream;
var imageControlMode = watchJsConfig.imageControlMode;
var labels = watchJsConfig.labels;
var deleteString = watchJsConfig.deleteString;
var enableAlarmsStr = watchJsConfig.enableAlarmsStr;
var disableAlarmsStr = watchJsConfig.disableAlarmsStr;
var forceAlarmStr = watchJsConfig.forceAlarmStr;
var cancelForcedAlarmStr = watchJsConfig.cancelForcedAlarmStr;
var translate = watchJsConfig.translate;
const modernWatch = watchJsConfig.modernWatch;

const monitorData = <?php echo json_encode($jsMonitors, JSON_HEX_TAG | JSON_HEX_AMP); ?>;

monitorData.forEach(function(item) {
  item.onclick = function() {
    window.location.assign('?view=watch&mid=' + item.id);
  };
});
