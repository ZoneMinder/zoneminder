<?php
ini_set('display_errors', '0');

$task = isset($_REQUEST['task']) && is_string($_REQUEST['task']) ? $_REQUEST['task'] : '';

if ($task === 'monitors_with_events') {
  global $user;

  if (!canView('Events')) {
    ajaxError('Insufficient permissions for user ' . validHtmlStr($user->Username()));
    return;
  }

  $from = isset($_REQUEST['from']) && is_string($_REQUEST['from']) ? trim($_REQUEST['from']) : '';
  $to = isset($_REQUEST['to']) && is_string($_REQUEST['to']) ? trim($_REQUEST['to']) : '';

  $dtPattern = '/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}(?::\d{2})?)?$/';
  if (($from !== '' && !preg_match($dtPattern, $from)) || ($to !== '' && !preg_match($dtPattern, $to))) {
    ajaxError('Invalid date format');
    return;
  }

  $where = ['M.Deleted = false'];
  $params = [];

  $unviewableIds = $user->unviewableMonitorIds();
  if (count($unviewableIds)) {
    $viewableIds = $user->viewableMonitorIds();
    if (!count($viewableIds)) {
      ajaxResponse(['monitorIds' => []]);
      return;
    }
    $placeholders = implode(',', array_fill(0, count($viewableIds), '?'));
    $where[] = "E.MonitorId IN ($placeholders)";
    foreach ($viewableIds as $vid) {
      $params[] = (int)$vid;
    }
  }

  if ($from !== '') {
    $where[] = 'E.StartDateTime >= ?';
    $params[] = $from;
  }
  if ($to !== '') {
    $where[] = 'E.StartDateTime <= ?';
    $params[] = $to;
  }

  $sql = 'SELECT DISTINCT E.MonitorId'
    . ' FROM `Events` AS E'
    . ' INNER JOIN `Monitors` AS M ON E.MonitorId = M.Id'
    . ' WHERE ' . implode(' AND ', $where);

  $rows = dbFetchAll($sql, 'MonitorId', $params);
  if ($rows === false) {
    ajaxError('Database query failed');
    return;
  }

  $monitorIds = array_map('intval', $rows);
  ajaxResponse(['monitorIds' => $monitorIds]);
  return;
}

// Все остальные штатные задачи (export и др.) передаём в стандартный обработчик ZoneMinder
require_once(__DIR__ . '/../../../ajax/console.php');
?>
