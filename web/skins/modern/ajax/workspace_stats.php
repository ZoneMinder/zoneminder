<?php
if (!canView('Events')) {
  ajaxError('Insufficient privileges');
  return;
}

$rawIds = $_REQUEST['monitor_ids'] ?? [];
if (!is_array($rawIds)) {
  $rawIds = [$rawIds];
}

$monitorIds = [];
foreach ($rawIds as $rawId) {
  $mid = validCardinal($rawId);
  if ($mid && visibleMonitor($mid)) {
    $monitorIds[] = $mid;
  }
}

if (empty($monitorIds)) {
  ajaxResponse(['stats' => []]);
  return;
}

$currentHourTs = (int)(floor(time() / 3600) * 3600);
$firstHourTs = $currentHourTs - (23 * 3600);

$stats = [];
foreach ($monitorIds as $mid) {
  $stats[$mid] = [
    'hour' => 0,
    'day' => 0,
    'week' => 0,
    'total' => 0,
    'triggers' => [],
    'hourly' => [],
    'maxHourly' => 0,
  ];
}

$placeholders = implode(',', array_fill(0, count($monitorIds), '?'));

$countsSql = "SELECT MonitorId,
  COUNT(*) AS total_cnt,
  SUM(CASE WHEN StartDateTime >= DATE_SUB(NOW(), INTERVAL 1 HOUR) THEN 1 ELSE 0 END) AS hour_cnt,
  SUM(CASE WHEN StartDateTime >= DATE_SUB(NOW(), INTERVAL 1 DAY) THEN 1 ELSE 0 END) AS day_cnt,
  SUM(CASE WHEN StartDateTime >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS week_cnt
  FROM Events
  WHERE MonitorId IN ($placeholders)
  GROUP BY MonitorId";

$countRows = dbFetchAll($countsSql, null, $monitorIds);
if ($countRows) {
  foreach ($countRows as $row) {
    $mid = (int)$row['MonitorId'];
    if (isset($stats[$mid])) {
      $stats[$mid]['hour'] = (int)$row['hour_cnt'];
      $stats[$mid]['day'] = (int)$row['day_cnt'];
      $stats[$mid]['week'] = (int)$row['week_cnt'];
      $stats[$mid]['total'] = (int)$row['total_cnt'];
    }
  }
}

// 24-hour per-hour event & alarm distribution
$firstHourStr = date('Y-m-d H:i:s', $firstHourTs);
$hourlySql = "SELECT MonitorId,
  (FLOOR(UNIX_TIMESTAMP(StartDateTime) / 3600) * 3600) AS hour_ts,
  COUNT(*) AS total_cnt,
  COALESCE(SUM(Frames), 0) AS frames_sum,
  COALESCE(SUM(AlarmFrames), 0) AS alarm_frames_sum,
  COALESCE(SUM(Length), 0) AS length_sum
  FROM Events
  WHERE MonitorId IN ($placeholders)
    AND StartDateTime >= ?
  GROUP BY MonitorId, hour_ts";

$hourlyParams = array_merge($monitorIds, [$firstHourStr]);
$hourlyRows = dbFetchAll($hourlySql, null, $hourlyParams);
$hourlyMap = [];
if ($hourlyRows) {
  foreach ($hourlyRows as $hRow) {
    $mid = (int)$hRow['MonitorId'];
    $hts = (int)$hRow['hour_ts'];
    $framesSum = (int)$hRow['frames_sum'];
    $alarmFramesSum = (int)$hRow['alarm_frames_sum'];
    $alarmRatio = ($framesSum > 0) ? min(100, (int)round(($alarmFramesSum / $framesSum) * 100)) : 0;
    $hourlyMap[$mid][$hts] = [
      'total' => (int)$hRow['total_cnt'],
      'alarmFrames' => $alarmFramesSum,
      'alarmPct' => $alarmRatio,
      'durationSec' => (int)round((float)$hRow['length_sum']),
    ];
  }
}

foreach ($monitorIds as $mid) {
  $maxH = 0;
  $slots = [];
  for ($i = 0; $i < 24; $i++) {
    $slotTs = $firstHourTs + ($i * 3600);
    $tot = $hourlyMap[$mid][$slotTs]['total'] ?? 0;
    $almFrames = $hourlyMap[$mid][$slotTs]['alarmFrames'] ?? 0;
    $almPct = $hourlyMap[$mid][$slotTs]['alarmPct'] ?? 0;
    $durSec = $hourlyMap[$mid][$slotTs]['durationSec'] ?? 0;
    if ($tot > $maxH) {
      $maxH = $tot;
    }
    $slots[] = [
      'ts' => $slotTs,
      'label' => date('H:00', $slotTs),
      'start' => date('Y-m-d H:00:00', $slotTs),
      'end' => date('Y-m-d H:59:59', $slotTs),
      'total' => $tot,
      'alarmFrames' => $almFrames,
      'alarmPct' => $almPct,
      'durationSec' => $durSec,
    ];
  }
  $stats[$mid]['hourly'] = $slots;
  $stats[$mid]['maxHourly'] = $maxH;

  $eventsSql = "SELECT Id, TIME_FORMAT(StartDateTime, '%H:%i:%s') AS event_time, Cause, Notes
    FROM Events
    WHERE MonitorId = ?
    ORDER BY Id DESC
    LIMIT 3";
  $eventRows = dbFetchAll($eventsSql, null, [$mid]);
  if ($eventRows) {
    foreach ($eventRows as $evRow) {
      $sourceLabel = trim((string)$evRow['Notes']);
      if ($sourceLabel === '') {
        $sourceLabel = trim((string)$evRow['Cause']);
      }
      $stats[$mid]['triggers'][] = [
        'id' => (int)$evRow['Id'],
        'time' => (string)$evRow['event_time'],
        'cause' => (string)$evRow['Cause'],
        'source' => $sourceLabel !== '' ? $sourceLabel : 'Event',
      ];
    }
  }
}

ajaxResponse(['stats' => $stats]);