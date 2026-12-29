<?php
if (!canView('Monitors')) {
  $view = 'error';
  return;
}

$canEditMonitors = canEdit('Monitors');
$canCreateMonitors = canCreate('Monitors');
$canViewEvents = canView('Events');
$canViewStream = canView('Stream');

$tz = ini_get('date.timezone') ?: 'UTC';
$TimeZone = new DateTimeZone($tz);
$serverUtcOffset = $TimeZone->getOffset(new DateTime('now', $TimeZone));

$baseWebPath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
$skinAssetsPath = $baseWebPath . '/' . ltrim(ZM_SKIN_PATH, '/');
$thumbW = defined('ZM_WEB_LIST_THUMB_WIDTH') ? (int)ZM_WEB_LIST_THUMB_WIDTH : 160;
$thumbH = defined('ZM_WEB_LIST_THUMB_HEIGHT') ? (int)ZM_WEB_LIST_THUMB_HEIGHT : 0;

$mediaMap = [];
if (defined('ZM_WEB_LIST_THUMBS') && ZM_WEB_LIST_THUMBS && $canViewStream) {
  foreach (ZM\Monitor::find(['Deleted' => false]) as $Monitor) {
    if (!visibleMonitor($Monitor->Id())) continue;
    if ($Monitor->Capturing() == 'None') continue;
    $ratio = $Monitor->ViewWidth() ? ($Monitor->ViewHeight() / $Monitor->ViewWidth()) : 0.5625;
    $h = $thumbH ?: (int)round($thumbW * $ratio);
    $scale = $Monitor->ViewWidth() ? max(10, min(100, (int)(100 * $thumbW / $Monitor->ViewWidth()))) : 100;

    $stillSrc = $Monitor->getStreamSrc(['width' => $thumbW, 'height' => $h, 'scale' => $scale, 'mode' => 'single'], '&');
    $streamSrc = $Monitor->getStreamSrc(['scale' => 60, 'mode' => 'jpeg', 'maxfps' => ZM_WEB_VIDEO_MAXFPS], '&');
    $videoSrc = '';

    if ($Monitor->Analysing() == 'None' && $Monitor->Decoding() == 'None') {
      $lastEvent = ZM\Event::findOne(['MonitorId' => $Monitor->Id()], ['order' => 'Id DESC']);
      if ($lastEvent) {
        $stillSrc = $lastEvent->getThumbnailSrc([], '&');
        $streamSrc = $lastEvent->getStreamSrc(['mode' => 'jpeg', 'scale' => 60, 'maxfps' => ZM_WEB_VIDEO_MAXFPS, 'replay' => 'single', 'rate' => '400'], '&');
        if ($lastEvent->DefaultVideo()) {
          $videoSrc = $lastEvent->getStreamSrc(['mode' => 'mp4'], '&');
        }
      }
    }

    $mediaMap[$Monitor->Id()] = [
      'name' => $Monitor->Name(),
      'stillSrc' => $stillSrc,
      'streamSrc' => $streamSrc,
      'videoSrc' => $videoSrc,
      'go2rtc' => ($Monitor->Go2RTCEnabled() && defined('ZM_GO2RTC_PATH') && ZM_GO2RTC_PATH) ? (canEdit('System') ? ZM_GO2RTC_PATH : ZM\configValueWithoutCredentials(ZM_GO2RTC_PATH)) : '',
      'rtsp2web' => ($Monitor->RTSP2WebEnabled() && defined('ZM_RTSP2WEB_PATH') && ZM_RTSP2WEB_PATH) ? (canEdit('System') ? ZM_RTSP2WEB_PATH : ZM\configValueWithoutCredentials(ZM_RTSP2WEB_PATH)) : ''
    ];
  }
}

$jsConfig = [
  'baseUrl' => $baseWebPath,
  'canEdit' => $canEditMonitors,
  'canCreate' => $canCreateMonitors,
  'canViewEvents' => $canViewEvents,
  'listThumbs' => (bool)(defined('ZM_WEB_LIST_THUMBS') && ZM_WEB_LIST_THUMBS),
  'listThumbWidth' => $thumbW,
  'listThumbHeight' => $thumbH,
  'showId' => (bool)(defined('ZM_WEB_ID_ON_CONSOLE') && ZM_WEB_ID_ON_CONSOLE),
  'showEventDiskSpace' => (bool)(defined('ZM_WEB_EVENT_DISK_SPACE') && ZM_WEB_EVENT_DISK_SPACE),
  'eventsView' => defined('ZM_WEB_EVENTS_VIEW') ? ZM_WEB_EVENTS_VIEW : 'events',
  'refreshTimeout' => defined('ZM_WEB_REFRESH_MAIN') ? (int)ZM_WEB_REFRESH_MAIN * 1000 : 10000,
  'serverUtcOffset' => $serverUtcOffset,
  'filterSource' => defined('ZM_WEB_FILTER_SOURCE') ? ZM_WEB_FILTER_SOURCE : 'Hostname',
  'i18n' => [
    'online' => translate('Online'),
    'issues' => translate('Issues'),
    'stopped' => translate('Disabled'),
    'for7Days' => translate('For7Days'),
    'avgFps' => translate('AvgFPS'),
    'archive' => translate('Archive'),
    'all' => translate('All'),
    'running' => translate('Running'),
    'selected' => translate('SelectedCount'),
    'noActiveFilters' => translate('NoActiveFilters'),
    'confirmDelete' => translate('ConfirmDeleteSelectedMonitors'),
    'colMonitor' => translate('MonitorNode'),
    'colProcesses' => translate('Processes'),
    'colFunction' => translate('Function'),
    'colStream' => translate('Stream'),
    'colStorage' => translate('Storage'),
    'colEvents' => translate('EventsAndDisk'),
    'colActions' => translate('Actions'),
    'noGroup' => translate('NoGroup'),
    'total' => translate('Total'),
    'period1h' => translate('Period1h'),
    'period24h' => translate('Period24h'),
    'period7d' => translate('Period7d'),
    'archShort' => translate('ArchShort'),
    'disabled' => translate('Disabled'),
    'connected' => translate('StatusConnected'),
    'notRunning' => translate('StatusNotRunning'),
    'reasonNoResponse' => translate('ReasonNoResponse'),
    'reasonNoFrames' => translate('ReasonNoFrames'),
    'fnModect' => translate('FnModect'),
    'fnMocord' => translate('FnMocord'),
    'fnRecord' => translate('FnRecord'),
    'fnMonitor' => translate('FnMonitor'),
    'fnNodect' => translate('FnNodect'),
    'fnNone' => translate('None'),
    'watch' => translate('Watch'),
    'zones' => translate('Zones'),
  ]
];

$pageHeaderActions = '
  <button type="button" class="btn btn-primary btn-sm" id="btnAddMonitor">
    <i class="material-icons">add_circle</i><span>' . translate('AddNewMonitor') . '</span>
  </button>
  <button type="button" class="btn btn-outline-secondary btn-sm" id="btnScanNetwork">
    <i class="material-icons">radar</i><span>' . translate('NetworkScan') . '</span>
  </button>
  <button type="button" class="btn btn-outline-secondary btn-sm" id="btnCloneMonitor" disabled>
    <i class="material-icons">content_copy</i><span>' . translate('CloneMonitor') . '</span>
  </button>
  <button type="button" class="btn btn-outline-secondary btn-sm" id="btnEditMonitor" disabled>
    <i class="material-icons">edit</i><span>' . translate('Edit') . '</span>
  </button>
  <button type="button" class="btn btn-outline-danger btn-sm" id="btnDeleteMonitor" disabled>
    <i class="material-icons">delete</i><span>' . translate('Delete') . '</span>
  </button>
  <button type="button" class="btn btn-outline-secondary btn-sm" id="btnExportMonitors">
    <i class="material-icons">download</i><span>' . translate('Export') . '</span>
  </button>
  <a class="btn btn-outline-secondary btn-sm" href="?view=montage">
    <i class="material-icons">grid_view</i><span>' . translate('Montage') . '</span>
  </a>
  <a class="btn btn-outline-secondary btn-sm" href="?view=events">
    <i class="material-icons">event_note</i><span>' . translate('Events') . '</span>
  </a>
  <a class="btn btn-outline-secondary btn-sm" href="?view=console&skin=classic">
    <i class="material-icons">history</i><span>Classic</span>
  </a>
  ' . ModernLayout::filterToggleButton();

$showKpiCards = !isset($_COOKIE['zmConsoleShowKpi']) || $_COOKIE['zmConsoleShowKpi'] !== '0';

ModernLayout::start(translate('Console'), $pageHeaderActions);

echo '<script nonce="' . $cspNonce . '">
window.ZM_CONSOLE_CFG = ' . json_encode($jsConfig, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';
window.ZM_MEDIA_MAP = ' . json_encode($mediaMap, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';
</script>';
?>
<div class="collapse<?php echo $showKpiCards ? ' show' : ''; ?>" id="kpiCollapse">
  <section class="zm-kpi-grid" id="kpiGrid">
    <div class="zm-kpi-card">
      <div class="zm-kpi-label"><?php echo translate('MonitorsOnline'); ?></div>
      <div class="zm-kpi-value text-success" id="kpiOnline">0 / 0</div>
      <div class="zm-kpi-sub" id="kpiIssuesSub">—</div>
    </div>
    <div class="zm-kpi-card">
      <div class="zm-kpi-label"><?php echo translate('Events1h24h'); ?></div>
      <div class="zm-kpi-value" id="kpiEvents">0 / 0</div>
      <div class="zm-kpi-sub" id="kpiEvents7d"><?php echo translate('For7Days'); ?>: 0</div>
    </div>
    <div class="zm-kpi-card">
      <div class="zm-kpi-label"><?php echo translate('IncomingStream'); ?></div>
      <div class="zm-kpi-value" id="kpiBandwidth">0.0 Mbps</div>
      <div class="zm-kpi-sub" id="kpiAvgFps"><?php echo translate('AvgFPS'); ?>: 0.0</div>
    </div>
    <div class="zm-kpi-card">
      <div class="zm-kpi-label"><?php echo translate('LoadAndStorage'); ?></div>
      <div class="zm-kpi-value" id="kpiLoad">—</div>
      <div class="zm-kpi-sub" id="kpiStorage"><?php echo translate('Storage'); ?>: —</div>
    </div>
  </section>
</div>

<div class="zm-toolbar">
  <div class="btn-group btn-group-sm">
    <button class="btn btn-outline-secondary active" data-preset="all" id="presetAll"><?php echo translate('All'); ?> (0)</button>
    <button class="btn btn-outline-secondary" data-preset="running" id="presetRunning"><?php echo translate('Running'); ?> (0)</button>
    <button class="btn btn-outline-secondary" data-preset="stopped" id="presetStopped"><?php echo translate('Disabled'); ?> (0)</button>
    <button class="btn btn-outline-secondary" data-preset="issues" id="presetIssues"><?php echo translate('Issues'); ?> (0)</button>
  </div>
  <?php
  $kpiToggleBtn = '<button type="button" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center" id="btnToggleKpi" data-bs-toggle="collapse" data-bs-target="#kpiCollapse" aria-expanded="' . ($showKpiCards ? 'true' : 'false') . '" aria-controls="kpiCollapse" title="' . validHtmlStr(translate('Statistics')) . '"><i class="material-icons md-18">expand_less</i></button>';
  echo ModernLayout::searchInputWithRefresh(translate('SearchByNameOrId'), $kpiToggleBtn);
  ?>
</div>

<div class="zm-token-strip" id="tokenStrip"></div>

<div class="zm-table-card">
  <div id="monitorsTable"></div>
</div>

<div class="zm-bulk-dock" id="bulkDock">
  <span class="fw-semibold small" id="bulkCount"><?php echo translate('SelectedCount'); ?>: 0</span>
  <select class="form-select form-select-sm w-auto" id="bulkModeSelect">
    <option value=""><?php echo translate('ChangeModePrompt'); ?></option>
    <option value="Modect">Modect</option>
    <option value="Mocord">Mocord</option>
    <option value="Record">Record</option>
    <option value="Monitor">Monitor</option>
    <option value="None">None</option>
  </select>
  <button class="btn btn-primary btn-sm" id="applyBulkBtn"><?php echo translate('Apply'); ?></button>
</div>

<?php
$datePresetsHtml = '<div class="d-flex flex-wrap gap-1 mt-1">'
  . '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" data-date-preset="1h">' . validHtmlStr(translate('Last1Hour')) . '</button>'
  . '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" data-date-preset="today">' . validHtmlStr(translate('Today')) . '</button>'
  . '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" data-date-preset="24h">' . validHtmlStr(translate('Last24Hours')) . '</button>'
  . '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" data-date-preset="7d">' . validHtmlStr(translate('Last7Days')) . '</button>'
  . '</div>';

$filterOffcanvasHtml = ModernLayout::filterOffcanvas([
  ['type' => 'multiselect', 'id' => 'fGroup', 'name' => 'GroupId[]', 'label' => translate('Group'), 'options' => ModernLayout::getGroupOptions()],
  ['type' => 'multiselect', 'id' => 'fMonitor', 'name' => 'MonitorId[]', 'label' => translate('Monitor'), 'options' => ModernLayout::getMonitorOptions()],
  ['type' => 'text', 'id' => 'fName', 'name' => 'MonitorName', 'label' => translate('Name'), 'placeholder' => translate('RegexPlaceholder')],
  ['type' => 'text', 'id' => 'fSource', 'name' => 'Source', 'label' => translate('Source'), 'placeholder' => translate('RegexPlaceholder')],
  ['type' => 'multiselect', 'id' => 'fCapturing', 'name' => 'Capturing[]', 'label' => translate('Capturing'), 'options' => [
    'None' => translate('None'),
    'Always' => translate('Always'),
    'OnDemand' => translate('On Demand'),
  ]],
  ['type' => 'multiselect', 'id' => 'fAnalysing', 'name' => 'Analysing[]', 'label' => translate('Analysing'), 'options' => [
    'None' => translate('None'),
    'Always' => translate('Always'),
  ]],
  ['type' => 'multiselect', 'id' => 'fRecording', 'name' => 'Recording[]', 'label' => translate('Recording'), 'options' => [
    'None' => translate('None'),
    'OnMotion' => translate('OnMotion'),
    'Always' => translate('Always'),
  ]],
  ['type' => 'multiselect', 'id' => 'fStorage', 'name' => 'StorageId[]', 'label' => translate('Storage'), 'options' => ModernLayout::getStorageOptions()],
  ['type' => 'multiselect', 'id' => 'fStatus', 'name' => 'Status[]', 'label' => translate('Status'), 'options' => [
    'Unknown' => translate('StatusUnknown'),
    'NotRunning' => translate('StatusNotRunning'),
    'Running' => translate('StatusRunning'),
    'Connected' => translate('StatusConnected'),
    'Deleted' => translate('StatusDeleted'),
  ]],
  ['type' => 'multiselect', 'id' => 'fMode', 'name' => 'Mode[]', 'label' => translate('Function'), 'options' => [
    'Modect' => 'Modect',
    'Mocord' => 'Mocord',
    'Record' => 'Record',
    'Monitor' => 'Monitor',
    'Nodect' => 'Nodect',
    'None' => 'None',
  ]],
  ['type' => 'multiselect', 'id' => 'fProto', 'name' => 'Proto[]', 'label' => translate('StreamEngine'), 'options' => [
    'go2rtc' => 'go2rtc',
    'rtsp2web' => 'rtsp2web',
    'Ffmpeg' => 'Ffmpeg',
    'Libvlc' => 'Libvlc',
    'Remote' => 'Remote',
  ]],
  ['type' => 'multiselect', 'id' => 'fZmc', 'name' => 'Zmc[]', 'label' => translate('ZmcStatus'), 'options' => [
    'ok' => translate('Online'),
    'err' => translate('Error'),
    'off' => translate('Disabled'),
  ]],
  ['type' => 'row', 'fields' => [
    ['type' => 'number', 'id' => 'fMinFps', 'name' => 'minFps', 'label' => translate('MinFPS'), 'placeholder' => '0'],
    ['type' => 'number', 'id' => 'fMinEv1h', 'name' => 'minEv1h', 'label' => translate('Events1hGe'), 'placeholder' => '0'],
  ]],
  ['type' => 'datetime', 'id' => 'fEventFrom', 'name' => 'eventFrom', 'label' => translate('LastEventFrom')],
  ['type' => 'datetime', 'id' => 'fEventTo', 'name' => 'eventTo', 'label' => translate('LastEventTo'), 'afterHtml' => $datePresetsHtml],
], translate('MonitorFilters'), [
  'wrapForm' => false,
  'resetId' => 'resetFiltersBtn',
  'applyId' => 'applyFiltersBtn',
]);

ModernLayout::end($filterOffcanvasHtml);
?>
