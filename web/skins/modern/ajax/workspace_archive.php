<?php
if (!canView('Events')) {
  ajaxError(translate('InsufficientPrivileges'));
  return;
}

$monitorIds = [];
if (!empty($_REQUEST['monitor_ids']) && is_array($_REQUEST['monitor_ids'])) {
  foreach ($_REQUEST['monitor_ids'] as $rawId) {
    $mid = (int)$rawId;
    if ($mid > 0 && visibleMonitor($mid)) {
      $monitorIds[] = $mid;
    }
  }
}

if (empty($monitorIds)) {
  ajaxResponse(['events' => [], 'active' => new stdClass()]);
  return;
}

$centerTs = isset($_REQUEST['ts']) ? (int)$_REQUEST['ts'] : time();
$inList = implode(',', $monitorIds);

if (!empty($_REQUEST['find_nearest'])) {
  $dir = ($_REQUEST['find_nearest'] === 'next') ? 'next' : 'prev';
  $centerStr = date('Y-m-d H:i:s', $centerTs);
  $op = ($dir === 'next') ? '>' : '<';
  $ord = ($dir === 'next') ? 'ASC' : 'DESC';
  $af = $_REQUEST['alarm_filter'] ?? 'all';
  $afSql = ($af === 'alarm') ? ' AND AlarmFrames > 0' : (($af === 'no_alarm') ? ' AND AlarmFrames = 0' : '');
  $row = dbFetchOne(
    "SELECT UNIX_TIMESTAMP(StartDateTime) AS ts FROM Events WHERE MonitorId IN ($inList)$afSql AND StartDateTime $op ? ORDER BY StartDateTime $ord LIMIT 1",
    null,
    [$centerStr]
  );
  ajaxResponse(['nearestTs' => ($row && !empty($row['ts'])) ? (int)$row['ts'] : null]);
  return;
}
$skipEvents = !empty($_REQUEST['skip_events']);
$rangeStart = isset($_REQUEST['start_ts']) ? (int)$_REQUEST['start_ts'] : ($centerTs - 43200);
$rangeEnd = isset($_REQUEST['end_ts']) ? (int)$_REQUEST['end_ts'] : ($centerTs + 43200);

$startStr = date('Y-m-d H:i:s', $rangeStart);
$endStr = date('Y-m-d H:i:s', $rangeEnd);

$rows = dbFetchAll(
  "SELECT Id, MonitorId, StartDateTime, EndDateTime, Length, Frames, AlarmFrames, Cause, DefaultVideo
   FROM Events
   WHERE MonitorId IN ($inList)
     AND StartDateTime <= ?
     AND COALESCE(EndDateTime, DATE_ADD(StartDateTime, INTERVAL FLOOR(COALESCE(Length, 0)) SECOND)) >= ?
   ORDER BY StartDateTime ASC",
  null,
  [$endStr, $startStr]
);

$eventsOut = [];
$activeMap = [];
$alarmEventIds = [];

if ($rows) {
  foreach ($rows as $row) {
    if ((int)$row['AlarmFrames'] > 0) {
      $alarmEventIds[] = (int)$row['Id'];
    }
  }

  // Group contiguous Alarm frames per EventId so long Mocord recordings show exact alarm bursts instead of whole 10-min blocks
  $alarmBurstsByEvent = [];
  if (!$skipEvents && !empty($alarmEventIds) && ($rangeEnd - $rangeStart) <= 21600 && count($alarmEventIds) <= 250) {
    $evIn = implode(',', $alarmEventIds);
    $frameRows = dbFetchAll(
      "SELECT EventId, MIN(UNIX_TIMESTAMP(TimeStamp)) AS f_ts
       FROM Frames
       WHERE EventId IN ($evIn) AND Type = 'Alarm'
       GROUP BY EventId, FLOOR(UNIX_TIMESTAMP(TimeStamp) / 5)
       ORDER BY EventId ASC, f_ts ASC"
    );
    if ($frameRows) {
      foreach ($frameRows as $fr) {
        $feid = (int)$fr['EventId'];
        $fts = (int)$fr['f_ts'];
        if ($fts <= 0) continue;
        if (!isset($alarmBurstsByEvent[$feid])) {
          $alarmBurstsByEvent[$feid] = [['start' => $fts, 'end' => $fts + 2]];
        } else {
          $lastIdx = count($alarmBurstsByEvent[$feid]) - 1;
          if ($fts - $alarmBurstsByEvent[$feid][$lastIdx]['end'] <= 2) {
            $alarmBurstsByEvent[$feid][$lastIdx]['end'] = max($alarmBurstsByEvent[$feid][$lastIdx]['end'], $fts + 2);
          } else {
            $alarmBurstsByEvent[$feid][] = ['start' => $fts, 'end' => $fts + 2];
          }
        }
      }
    }
  }

  foreach ($rows as $row) {
    $eid = (int)$row['Id'];
    $mid = (int)$row['MonitorId'];
    $sTs = strtotime($row['StartDateTime']);
    $eTs = !empty($row['EndDateTime'])
      ? strtotime($row['EndDateTime'])
      : $sTs + (int)round((float)$row['Length']);
    if ($eTs <= $sTs) {
      $eTs = $sTs + 1;
    }
    $cause = (string)($row['Cause'] ?? '');
    $hasAlarm = ((int)$row['AlarmFrames'] > 0);

    if ($hasAlarm && !empty($alarmBurstsByEvent[$eid])) {
      // Base continuous/background recording segment (non-alarm blue bar)
      $eventsOut[] = [
        'id' => $eid,
        'mid' => $mid,
        'start' => $sTs,
        'end' => $eTs,
        'alarm' => false,
        'hasAlarm' => true,
        'cause' => $cause,
      ];
      // Exact alarm burst segments overlaid in red
      foreach ($alarmBurstsByEvent[$eid] as $burst) {
        $bStart = max($sTs, $burst['start']);
        $bEnd = min($eTs, max($bStart + 2, $burst['end']));
        $eventsOut[] = [
          'id' => $eid,
          'mid' => $mid,
          'start' => $bStart,
          'end' => $bEnd,
          'alarm' => true,
          'evStart' => $sTs,
          'cause' => $cause,
        ];
      }
    } else {
      $eventsOut[] = [
        'id' => $eid,
        'mid' => $mid,
        'start' => $sTs,
        'end' => $eTs,
        'alarm' => $hasAlarm,
        'evStart' => $sTs,
        'cause' => $cause,
      ];
    }

    if ($centerTs >= $sTs && $centerTs <= $eTs) {
      $offsetSec = max(0, $centerTs - $sTs);
      $hasMp4 = (!empty($row['DefaultVideo']) && strpos($row['DefaultVideo'], 'incomplete') === false && !empty($row['EndDateTime']));
      $eventObj = new ZM\Event($eid);
      $videoUrl = $hasMp4 ? $eventObj->getStreamSrc(['mode' => 'mp4'], '&') : '';
      $zmsUrl = $eventObj->getStreamSrc(['mode' => 'jpeg', 'scale' => 60, 'maxfps' => 15], '&');

      $stillUrl = $eventObj->getThumbnailSrc(['eid' => $eid, 'fid' => 'snapshot', 'width' => 0, 'height' => 0], '&');

      $activeMap[$mid] = [
        'eid' => $eid,
        'start' => $sTs,
        'end' => $eTs,
        'offset' => $offsetSec,
        'hasMp4' => $hasMp4,
        'videoUrl' => $videoUrl,
        'zmsUrl' => $zmsUrl,
        'stillUrl' => $stillUrl,
      ];
    }
  }
}

$latestRow = dbFetchOne(
  "SELECT UNIX_TIMESTAMP(StartDateTime) AS latest_ts FROM Events WHERE MonitorId IN ($inList) ORDER BY StartDateTime DESC LIMIT 1"
);
$latestTs = ($latestRow && !empty($latestRow['latest_ts'])) ? (int)$latestRow['latest_ts'] : null;

ajaxResponse([
  'startTs' => $rangeStart,
  'endTs' => $rangeEnd,
  'latestTs' => $latestTs,
  'events' => $eventsOut,
  'active' => empty($activeMap) ? new stdClass() : $activeMap,
]);