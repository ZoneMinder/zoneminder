<?php
if (!canView('Events') || (!empty($_REQUEST['execute']) && !canEdit('Events'))) {
  $view = 'error';
  return;
}

require_once('includes/Event.php');
require_once('includes/Filter.php');
if ($filtersFile = getSkinFile('views/_monitor_filters.php')) require_once($filtersFile);

$canEditEvents = canEdit('Events');
$canViewStream = canView('Stream');
$tz = ini_get('date.timezone') ?: 'UTC';
$TimeZone = new DateTimeZone($tz);
$serverUtcOffset = $TimeZone->getOffset(new DateTime('now', $TimeZone));
$baseWebPath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');

$filter = ModernLayout::initFilter(['defaultStartOffset' => -3600]);

parseSort();
$filterQuery = $filter->querystring();
$presetsConfig = ['1h' => date('Y-m-d H:i:s', time() - 3600),
  '24h' => date('Y-m-d H:i:s', time() - 86400),
  '7d'=> date('Y-m-d H:i:s', time() - 604800),
  'today' => date('Y-m-d 00:00:00'),
];

$jsConfig = [
  'baseUrl' => $baseWebPath,
  'canEdit' => $canEditEvents,
  'canViewStream' => $canViewStream,
  'listThumbs' => (bool)(defined('ZM_WEB_LIST_THUMBS') && ZM_WEB_LIST_THUMBS),
  'listThumbWidth' => defined('ZM_WEB_LIST_THUMB_WIDTH') ? (int)ZM_WEB_LIST_THUMB_WIDTH : 160,
  'eventsPerPage' => defined('ZM_WEB_EVENTS_PER_PAGE') ? (int)ZM_WEB_EVENTS_PER_PAGE : 25,
  'showEventDiskSpace' => (bool)(defined('ZM_WEB_EVENT_DISK_SPACE') && ZM_WEB_EVENT_DISK_SPACE),
  'eventsView' => defined('ZM_WEB_EVENTS_VIEW') ? ZM_WEB_EVENTS_VIEW : 'events',
  'useGeolocation' => (bool)(defined('ZM_OPT_USE_GEOLOCATION') && ZM_OPT_USE_GEOLOCATION),
  'serverUtcOffset' => $serverUtcOffset,
  'filterId' => (int)$filter->Id(),
  'filterQuery' => $filterQuery,
  'filterTerms' => $filter->terms(),
  'sortField' => $filter->sort_field(),
  'defaultSortOrder' => isset($_REQUEST['order'])
    ? (strtolower((string)$_REQUEST['order']) === 'asc' ? 'asc' : 'desc')
    : ((isset($_REQUEST['filter_id']) || isset($_REQUEST['filter']['sort_asc'])) && $filter->sort_asc() ? 'asc' : 'desc'),
  'presets' => $presetsConfig,
  'dateTimeFormat' => defined('ZM_DATETIME_FORMAT_PATTERN') ? ZM_DATETIME_FORMAT_PATTERN : '',
  'i18n' => [
    'all' => translate('All'),
    'last1Hour' => translate('Last1Hour'),
    'today' => translate('Today'),
    'last24Hours' => translate('Last24Hours'),
    'last7Days' => translate('Last7Days'),
    'archived' => translate('Archived'),
    'yes' => translate('Yes'),
    'no' => translate('No'),
    'emailed' => translate('Emailed'),
    'noActiveFilters' => translate('NoActiveFilters'),
    'selected' => translate('SelectedCount'),
    'colThumbnail' => translate('Thumbnail'),
    'colEvent' => translate('Name'),
    'colMonitor' => translate('Monitor'),
    'colCause' => translate('Cause'),
    'colNotes' => translate('Notes'),
    'colTags' => translate('Tags'),
    'addTag' => translate('AddTag'),
    'removeTag' => translate('RemoveTag'),
    'recording' => translate('Recording'),
    'colTime' => translate('DateTime'),
    'colDuration' => translate('Duration'),
    'year' => translate('year'),
    'month' => translate('month'),
    'day' => translate('day'),
    'hour' => translate('hour'),
    'minute' => translate('minute'),
    'second' => translate('second'),
    'colFrames' => translate('Frames'),
    'colAlarm' => translate('Alarm'),
    'colScore' => translate('Score'),
    'colStorage' => translate('Storage'),
    'colDiskSpace' => translate('DiskSpace'),
    'colLocation' => translate('Location'),
    'colActions' => translate('Actions'),
    'view' => translate('View'),
    'watch' => translate('Watch'),
    'edit' => translate('Edit'),
    'archive' => translate('Archive'),
    'unarchive' => translate('Unarchive'),
    'export' => translate('Export'),
    'download' => translate('DownloadVideo'),
    'delete' => translate('Delete'),
    'total' => translate('Total'),
    'noData' => translate('NoEventsFound'),
    'loading' => translate('Loading'),
    'error' => translate('Error'),
    'firstPage' => translate('First'),
    'lastPage' => translate('Last'),
    'confirmDelete' => translate('ConfirmDeleteSelectedEvents'),
  ],
];

$pageHeaderActions = '
  <button type="button" class="btn btn-outline-secondary btn-sm" id="btnViewEvents" disabled>
    <i class="material-icons">play_circle</i><span>' . translate('View') . '</span>
  </button>
  <button type="button" class="btn btn-outline-secondary btn-sm" id="btnArchiveEvents" disabled>
    <i class="material-icons">archive</i><span>' . translate('Archive') . '</span>
  </button>
  <button type="button" class="btn btn-outline-secondary btn-sm" id="btnUnarchiveEvents" disabled>
    <i class="material-icons">unarchive</i><span>' . translate('Unarchive') . '</span>
  </button>
  <button type="button" class="btn btn-outline-secondary btn-sm" id="btnEditEvents" disabled>
    <i class="material-icons">edit</i><span>' . translate('Edit') . '</span>
  </button>
  <button type="button" class="btn btn-outline-secondary btn-sm" id="btnExportEvents" disabled>
    <i class="material-icons">ios_share</i><span>' . translate('Export') . '</span>
  </button>
  <button type="button" class="btn btn-outline-secondary btn-sm" id="btnDownloadEvents" disabled>
    <i class="material-icons">download</i><span>' . translate('DownloadVideo') . '</span>
  </button>
  <button type="button" class="btn btn-outline-danger btn-sm" id="btnDeleteEvents" disabled>
    <i class="material-icons">delete</i><span>' . translate('Delete') . '</span>
  </button>
  <button type="button" class="btn btn-outline-secondary btn-sm" id="btnTimeline">
    <i class="material-icons">timeline</i><span>' . translate('ShowTimeline') . '</span>
  </button>
  <button type="button" class="btn btn-outline-secondary btn-sm" id="btnManageTags">
    <i class="material-icons">sell</i><span>' . translate('ManageTags') . '</span>
  </button>
  <a class="btn btn-outline-secondary btn-sm" href="' . validHtmlStr('?view=events&skin=classic') . '">
    <i class="material-icons">history</i><span>Classic</span>
  </a>
  ' . ModernLayout::filterToggleButton();

ModernLayout::start(translate('Events'), $pageHeaderActions);
echo '<script nonce="' . $cspNonce . '">';
echo 'window.ZM_EVENTS_CFG = ' . json_encode($jsConfig, JSON_UNESCAPED_SLASHES) . ';';
echo '</script>' . "\n";
?>
<div class="zm-toolbar">
  <div class="zm-token-strip mb-0" id="tokenStrip"></div>
  <?php echo ModernLayout::searchInputWithRefresh(null, '<select id="eventsSortSelect" class="form-select form-select-sm w-auto" title="' . validHtmlStr(translate('SortBy')) . '">'
  . '<option value="" disabled hidden>' . validHtmlStr(translate('SortBy')) . '</option>'
  . '<option value="StartDateTime:desc">' . validHtmlStr(translate('DateTime')) . ' ↓</option>'
  . '<option value="StartDateTime:asc">' . validHtmlStr(translate('DateTime')) . ' ↑</option>'
  . '<option value="Length:desc">' . validHtmlStr(translate('Duration')) . ' ↓</option>'
  . '<option value="Length:asc">' . validHtmlStr(translate('Duration')) . ' ↑</option>'
  . '<option value="Frames:desc">' . validHtmlStr(translate('Frames')) . ' ↓</option>'
  . '<option value="Frames:asc">' . validHtmlStr(translate('Frames')) . ' ↑</option>'
  . '<option value="AlarmFrames:desc">' . validHtmlStr(translate('AlarmFrames')) . ' ↓</option>'
  . '<option value="AlarmFrames:asc">' . validHtmlStr(translate('AlarmFrames')) . ' ↑</option>'
  . '<option value="MaxScore:desc">' . validHtmlStr(translate('Score')) . ' ↓</option>'
  . '<option value="MaxScore:asc">' . validHtmlStr(translate('Score')) . ' ↑</option>'
  . '<option value="DiskSpace:desc">' . validHtmlStr(translate('DiskSpace')) . ' ↓</option>'
  . '<option value="DiskSpace:asc">' . validHtmlStr(translate('DiskSpace')) . ' ↑</option>'
  . '</select>', 'ms-auto'); ?>
</div>

<div class="zm-table-card">
  <div id="eventsTable"></div>
</div>

<div class="zm-toolbar mt-2">
  <div class="btn-group btn-group-sm">
    <button type="button" class="btn btn-outline-secondary" data-preset="1_h" id="preset1H"><?php echo translate('Last1Hour'); ?></button>
    <button type="button" class="btn btn-outline-secondary" data-preset="today" id="presetToday"><?php echo translate('Today'); ?></button>
    <button type="button" class="btn btn-outline-secondary" data-preset="24_h" id="preset24H"><?php echo translate('Last24Hours'); ?></button>
    <button type="button" class="btn btn-outline-secondary" data-preset="7_d" id="preset7D"><?php echo translate('Last7Days'); ?></button>
    <button type="button" class="btn btn-outline-secondary" data-preset="all" id="presetAll"><?php echo translate('All'); ?></button>
    <button type="button" class="btn btn-outline-secondary" data-preset="archived" id="presetArchived"><?php echo translate('Archived'); ?></button>
  </div>
</div>

<?php
$boolOptions = ['' => translate('All'), '1' => translate('Yes'), '0' => translate('No')];
$filterOffcanvasHtml = ModernLayout::filterOffcanvas([
  ['type' => 'multiselect', 'id' => 'fGroup', 'name' => 'fGroup[]', 'label' => translate('Group'), 'options' => ModernLayout::getGroupOptions()],
  ['type' => 'multiselect', 'id' => 'fMonitor', 'name' => 'fMonitor[]', 'label' => translate('Monitor'), 'options' => ModernLayout::getMonitorOptions()],
  ['type' => 'text', 'id' => 'fName', 'name' => 'fName', 'label' => translate('Name')],
  ['type' => 'text', 'id' => 'fCause', 'name' => 'fCause', 'label' => translate('Cause')],
  ['type' => 'text', 'id' => 'fNotes', 'name' => 'fNotes', 'label' => translate('Notes')],
  ['type' => 'multiselect', 'id' => 'fStorage', 'name' => 'fStorage[]', 'label' => translate('Storage'), 'options' => ModernLayout::getStorageOptions()],
  ['type' => 'multiselect', 'id' => 'fTags', 'name' => 'fTags[]', 'label' => translate('Tags'), 'options' => ModernLayout::getTagOptions()],
  ['type' => 'row', 'fields' => [
    ['type' => 'select', 'id' => 'fArchived', 'name' => 'fArchived', 'label' => translate('Archived'), 'options' => $boolOptions],
    ['type' => 'select', 'id' => 'fEmailed', 'name' => 'fEmailed', 'label' => translate('Emailed'), 'options' => $boolOptions],
    ['type' => 'select', 'id' => 'fAlarmed', 'name' => 'fAlarmed', 'label' => translate('Alarm'), 'options' => $boolOptions],
  ]],
  ['type' => 'datetime', 'id' => 'fEventFrom', 'name' => 'fEventFrom', 'label' => translate('AttrStartTime')],
  ['type' => 'datetime', 'id' => 'fEventTo', 'name' => 'fEventTo', 'label' => translate('AttrEndTime')],
], translate('Filters'), [
  'wrapForm' => false,
  'resetId' => 'resetFiltersBtn',
  'applyId' => 'applyFiltersBtn',
]);

ModernLayout::end($filterOffcanvasHtml);
?>
