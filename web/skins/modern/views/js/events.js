'use strict';

const CFG = window.ZM_EVENTS_CFG || {};
const CAN_EDIT = Boolean(CFG.canEdit);
const CAN_VIEW_STREAM = Boolean(CFG.canViewStream);
const SHOW_THUMBS = Boolean(CFG.listThumbs);
const SHOW_EVENT_DISK_SPACE = CFG.showEventDiskSpace !== false;
const THUMB_WIDTH = Number(CFG.listThumbWidth) || 160;
const PAGE_SIZE = Number(CFG.eventsPerPage) || 25;
const USE_GEOLOCATION = Boolean(CFG.useGeolocation);
const PARSED_URL = new URL(window.location.href);

window.i18n = Object.assign(window.i18n || {}, CFG.i18n || {});

let eventsTable = null;
let quickSearchVal = '';

const SERVER_UTC_OFFSET = Number(CFG.serverUtcOffset) || 0;
let isProgrammaticFilterReset = false;

const FILTER_FIELD_MAP = [
  {id: 'fGroup', attr: 'Group', op: '=', type: 'multi'},
  {id: 'fMonitor', attr: 'Monitor', op: '=', type: 'multi'},
  {id: 'fName', attr: 'Name', op: 'LIKE', type: 'text'},
  {id: 'fCause', attr: 'Cause', op: 'LIKE', type: 'text'},
  {id: 'fNotes', attr: 'Notes', op: 'LIKE', type: 'text'},
  {id: 'fStorage', attr: 'StorageId', op: '=', type: 'multi'},
  {id: 'fTags', attr: 'Tags', op: '=', type: 'multi'},
  {id: 'fArchived', attr: 'Archived', op: '=', type: 'select'},
  {id: 'fEmailed', attr: 'Emailed', op: '=', type: 'select'},
  {id: 'fAlarmed', attr: 'AlarmFrames', op: '>', type: 'alarm_bool'},
  {id: 'fEventFrom', attr: 'StartDateTime', op: '>=', type: 'datetime'},
  {id: 'fEventTo', attr: 'StartDateTime', op: '<=', type: 'datetime'}
];

function formatServerDateTimeParam(localIsoStr) {
  if (!localIsoStr) return '';
  const localMs = new Date(localIsoStr).getTime();
  if (!Number.isFinite(localMs)) return '';
  const tzDiffMs = ((-1 * new Date().getTimezoneOffset() * 60) - SERVER_UTC_OFFSET) * 1000;
  const serverDate = new Date(localMs - tzDiffMs);
  const padNum = (numVal) => String(numVal).padStart(2, '0');
  return `${serverDate.getFullYear()}-${padNum(serverDate.getMonth() + 1)}-${padNum(serverDate.getDate())} ${padNum(serverDate.getHours())}:${padNum(serverDate.getMinutes())}:${padNum(serverDate.getSeconds())}`;
}

function formatLocalDateTimeInput(serverDateStr) {
  if (!serverDateStr) return '';
  const rawStr = String(serverDateStr).trim();
  const padNum = (numVal) => String(numVal).padStart(2, '0');
  const toInputIso = (dateObj) => `${dateObj.getFullYear()}-${padNum(dateObj.getMonth() + 1)}-${padNum(dateObj.getDate())}T${padNum(dateObj.getHours())}:${padNum(dateObj.getMinutes())}`;

  const relMatch = rawStr.match(/^([+-]?\d+)\s*(second|minute|hour|day|week|month|year)s?$/i);
  if (relMatch) {
    const amount = Number(relMatch[1]);
    const unit = relMatch[2].toLowerCase();
    const targetDate = new Date();
    if (unit === 'second') targetDate.setSeconds(targetDate.getSeconds() + amount);
    else if (unit === 'minute') targetDate.setMinutes(targetDate.getMinutes() + amount);
    else if (unit === 'hour') targetDate.setHours(targetDate.getHours() + amount);
    else if (unit === 'day') targetDate.setDate(targetDate.getDate() + amount);
    else if (unit === 'week') targetDate.setDate(targetDate.getDate() + amount * 7);
    else if (unit === 'month') targetDate.setMonth(targetDate.getMonth() + amount);
    else if (unit === 'year') targetDate.setFullYear(targetDate.getFullYear() + amount);
    return toInputIso(targetDate);
  }

  const normalized = rawStr.replace(' ', 'T');
  const parsedMs = Date.parse(normalized);
  if (!Number.isFinite(parsedMs)) return '';
  const tzDiffMs = ((-1 * new Date().getTimezoneOffset() * 60) - SERVER_UTC_OFFSET) * 1000;
  return toInputIso(new Date(parsedMs + tzDiffMs));
}

function getFilterTermsFromForm() {
  const terms = [];
  FILTER_FIELD_MAP.forEach((fieldCfg) => {
    const fieldEl = document.getElementById(fieldCfg.id);
    if (!fieldEl) return;
    let valStr = '';
    if (fieldCfg.type === 'multi') {
      valStr = Array.from(fieldEl.selectedOptions).map((optEl) => optEl.value).filter(Boolean).join(',');
    } else if (fieldCfg.type === 'datetime') {
      valStr = formatServerDateTimeParam(fieldEl.value);
    } else {
      valStr = String(fieldEl.value || '').trim();
    }
    if (!valStr) return;
    if (fieldCfg.type === 'alarm_bool') {
      if (valStr === '1') {
        terms.push({cnj: 'and', attr: 'AlarmFrames', op: '>', val: '0'});
      } else if (valStr === '0') {
        terms.push({cnj: 'and', attr: 'AlarmFrames', op: '=', val: '0'});
      }
      return;
    }
    const formattedVal = fieldCfg.op === 'LIKE' && !valStr.includes('%') ? `%${valStr}%` : valStr;
    const effectiveOp = fieldCfg.type === 'multi' && formattedVal.includes(',') ? 'IN' : fieldCfg.op;
    terms.push({cnj: 'and', attr: fieldCfg.attr, op: effectiveOp, val: formattedVal});
  });
  return terms;
}

const EVENTS_FILTER_STORAGE_KEY = 'zm_modern_events_filters';

function persistEventsFilters() {
  const filterQueryStr = buildFilterQueryString();
  const nextUrl = new URL(window.location.href);
  Array.from(nextUrl.searchParams.keys()).forEach((paramKey) => {
    if (paramKey.startsWith('filter[') || paramKey === 'filter_id') {
      nextUrl.searchParams.delete(paramKey);
    }
  });
  if (filterQueryStr) {
    const extraParams = new URLSearchParams(filterQueryStr.replace(/^&/, ''));
    extraParams.forEach((paramVal, paramKey) => {
      nextUrl.searchParams.append(paramKey, paramVal);
    });
  }
  history.replaceState(null, '', nextUrl.toString());

  const getFieldVal = (elId) => {
    const fieldEl = document.getElementById(elId);
    if (!fieldEl) return '';
    if (fieldEl.tagName === 'SELECT' && fieldEl.multiple) {
      return Array.from(fieldEl.selectedOptions).map((optEl) => optEl.value).filter(Boolean).join(',');
    }
    return String(fieldEl.value || '').trim();
  };

  const getMultiJson = (elId) => {
    const fieldEl = document.getElementById(elId);
    if (!fieldEl) return '';
    const selectedVals = Array.from(fieldEl.selectedOptions).map((optEl) => optEl.value).filter(Boolean);
    return selectedVals.length ? JSON.stringify(selectedVals) : '';
  };

  const cookiePairs = [
    ['zmFilter_GroupId', getMultiJson('fGroup')],
    ['zmFilter_MonitorId', getMultiJson('fMonitor')],
    ['eventsNotes', getFieldVal('fNotes')],
    ['eventsTags', getFieldVal('fTags')],
    ['zmFilterArchived', getFieldVal('fArchived')],
    ['zmFilter_StartDateTime', formatServerDateTimeParam(getFieldVal('fEventFrom'))],
    ['zmFilter_EndDateTime', formatServerDateTimeParam(getFieldVal('fEventTo'))]
  ];

  cookiePairs.forEach(([cookieName, cookieVal]) => {
    setCookie(cookieName, cookieVal, cookieVal ? undefined : -1);
  });
  zmFilterStorage.save(EVENTS_FILTER_STORAGE_KEY);
}
function applyEventsFilterChange() {
  renderFilterTokens();
  persistEventsFilters();
  if (!eventsTable) return;
  eventsTable.options.paginationInitialPage = 1;
  eventsTable.replaceData();
}

function buildFilterQueryString() {
  const terms = getFilterTermsFromForm();
  if (!terms.length) {
    return CFG.filterId ? '&filter_id=' + encodeURIComponent(String(CFG.filterId)) : '';
  }
  const params = new URLSearchParams();
  if (CFG.filterId) params.set('filter_id', String(CFG.filterId));
  terms.forEach((termItem, idx) => {
    if (idx > 0) params.set(`filter[Query][terms][${idx}][cnj]`, termItem.cnj);
    params.set(`filter[Query][terms][${idx}][attr]`, termItem.attr);
    params.set(`filter[Query][terms][${idx}][op]`, termItem.op);
    params.set(`filter[Query][terms][${idx}][val]`, termItem.val);
  });
  return '&' + params.toString();
}

function applyInitialFilterTerms() {
  const terms = Array.isArray(CFG.filterTerms) ? CFG.filterTerms : [];
  isProgrammaticFilterReset = true;
  terms.forEach((termItem) => {
    const attrName = String(termItem.attr || '');
    const opStr = String(termItem.op || '=');
    const rawVal = String(termItem.val || '');
    if (!rawVal) return;

    const fieldCfg = FILTER_FIELD_MAP.find((item) => item.attr === attrName && (item.attr !== 'StartDateTime' || item.op === opStr));
    if (!fieldCfg) return;
    const fieldEl = document.getElementById(fieldCfg.id);
    if (!fieldEl) return;

    if (fieldCfg.type === 'multi') {
      const valSet = new Set(rawVal.split(','));
      Array.from(fieldEl.options).forEach((optEl) => {
        optEl.selected = valSet.has(optEl.value);
      });
      fieldEl.dispatchEvent(new Event('change', {bubbles: true}));
    } else if (fieldCfg.type === 'datetime') {
      fieldEl.value = formatLocalDateTimeInput(rawVal);
    } else if (fieldCfg.type === 'alarm_bool') {
      fieldEl.value = (opStr === '>' && Number(rawVal) >= 0) ? '1' : ((opStr === '=' && Number(rawVal) === 0) ? '0' : '');
    } else {
      fieldEl.value = rawVal;
    }
  });
  isProgrammaticFilterReset = false;
}

function clearAllFilterControls() {
  isProgrammaticFilterReset = true;
  FILTER_FIELD_MAP.forEach((fieldCfg) => {
    const fieldEl = document.getElementById(fieldCfg.id);
    if (!fieldEl) return;
    if (fieldCfg.type === 'multi') {
      Array.from(fieldEl.options).forEach((optEl) => {
        optEl.selected = false;
      });
      fieldEl.dispatchEvent(new Event('change', {bubbles: true}));
    } else {
      fieldEl.value = '';
    }
  });
  isProgrammaticFilterReset = false;
}


function formatEventRow(rowData, filterQueryStr) {
  const eventId = Number(rowData.Id);
  const hrefEvent = `?view=event&eid=${eventId}${filterQueryStr}`;

  const rawStart = String(rowData.StartDateTime || '');
  const rawEnd = String(rowData.EndDateTime || '');
  let startFormatted = rawStart;
  let endHtml = '';

  if (rawStart && window.DateTime) {
    const startDt = DateTime.fromSQL(rawStart);
    if (startDt.isValid && CFG.dateTimeFormat) {
      startFormatted = startDt.toFormat(CFG.dateTimeFormat);
    }
    if (rawEnd) {
      const endDt = DateTime.fromSQL(rawEnd);
      if (endDt.isValid) {
        const sameDay = startDt.isValid && startDt.hasSame(endDt, 'day');
        const endStr = sameDay
          ? endDt.toFormat('HH:mm:ss')
          : (CFG.dateTimeFormat ? endDt.toFormat(CFG.dateTimeFormat) : rawEnd);
        endHtml = `<span class="zm-ev-sub zm-ev-end-time" title="${escapeHTML(rawEnd)}">&rarr; ${escapeHTML(endStr)}</span>`;
      } else {
        endHtml = `<span class="zm-ev-sub zm-ev-end-time">&rarr; ${escapeHTML(rawEnd)}</span>`;
      }
    } else {
      endHtml = `<span class="badge text-bg-danger zm-ev-recording-badge">${escapeHTML(i18n.recording || 'Recording')}</span>`;
    }
  } else if (rawEnd) {
    endHtml = `<span class="zm-ev-sub zm-ev-end-time">&rarr; ${escapeHTML(rawEnd)}</span>`;
  } else if (rawStart) {
    endHtml = `<span class="badge text-bg-danger zm-ev-recording-badge">${escapeHTML(i18n.recording || 'Recording')}</span>`;
  }

  const baseCauseHtml = zmFormatEventCauseHtml(rowData.Cause, rowData.Notes, eventId, {cause: i18n.colCause, notes: i18n.colNotes});
  const editNotesBtn = CAN_EDIT
    ? `<button type="button" class="btn btn-link btn-sm p-0 text-secondary zm-ev-note-edit-btn" data-eid="${eventId}" title="${escapeHTML(i18n.edit || i18n.colNotes || 'Edit')}"><i class="material-icons">edit</i></button>`
    : '';
  const causeWrappedHtml = `<div class="zm-ev-cause-wrap"><div class="flex-grow-1 min-w-0">${baseCauseHtml}</div>${editNotesBtn}</div>`;

  return Object.assign({}, rowData, {
    rawId: eventId,
    isArchived: Boolean(rowData.Archived) && String(rowData.Archived) !== '0' && rowData.Archived !== 'No' && (!i18n.no || rowData.Archived !== i18n.no),
    isEmailed: Boolean(rowData.Emailed) && String(rowData.Emailed) !== '0' && rowData.Emailed !== 'No' && (!i18n.no || rowData.Emailed !== i18n.no),
    ThumbnailHtml: (SHOW_THUMBS && CAN_VIEW_STREAM && rowData.imgHtml)
      ? `<a href="${hrefEvent}&page=1" class="zm-ev-thumb">${rowData.imgHtml}</a>`
      : '',
    EventInfo: `<div class="zm-ev-stack"><a href="${hrefEvent}" class="zm-ev-title">${escapeHTML(rowData.Name || '')}</a><span class="zm-ev-sub">#${eventId}</span><span class="zm-ev-sub">${Number(rowData.MonitorId) > 0 ? `<a href="?view=watch&mid=${Number(rowData.MonitorId)}" class="zm-ev-monitor-link" title="${escapeHTML(i18n.watch || i18n.view || 'Watch')}"><i class="material-icons">videocam</i><span>${escapeHTML(rowData.Monitor || '')}</span></a>` : escapeHTML(rowData.Monitor || '')}</span></div>`,
    CauseInfo: causeWrappedHtml,
    TimeInfo: `<div class="zm-ev-stack"><span class="zm-ev-main">${escapeHTML(startFormatted)}</span>${endHtml}<span class="zm-ev-sub zm-ev-icon-line" title="${escapeHTML(String(rowData.Length || ''))}s"><i class="material-icons">schedule</i> ${escapeHTML(typeof window.zmFormatDuration === 'function' ? window.zmFormatDuration(rowData.Length) : String(rowData.Length || ''))}</span></div>`,
    StatsInfo: zmFormatEventStatsHtml(rowData, {frames: i18n.colFrames, alarm: i18n.colAlarm, score: i18n.colScore}),
  });
}

let activeSortField = CFG.sortField || 'StartDateTime';
let activeSortDir = CFG.defaultSortOrder || 'desc';

function syncEventsSortUi(field, dir) {
  const sortSelectEl = document.getElementById('eventsSortSelect');
  if (sortSelectEl) {
    const key = `${field}:${dir}`;
    const hasOpt = Array.from(sortSelectEl.options).some((opt) => opt.value === key);
    sortSelectEl.value = hasOpt ? key : '';
  }

  const colMap = {
    Length: 'StartDateTime',
    AlarmFrames: 'Frames',
    MaxScore: 'Frames'
  };
  const targetColField = colMap[field] || field;
  const applyClasses = () => {
    document.querySelectorAll('#eventsTable .tabulator-col[tabulator-field]').forEach((colEl) => {
      const colField = colEl.getAttribute('tabulator-field');
      const isMatch = colField === targetColField;
      colEl.classList.toggle('zm-col-sorted', isMatch);
      colEl.setAttribute('aria-sort', isMatch ? (dir === 'asc' ? 'ascending' : 'descending') : 'none');
    });
  };
  applyClasses();
  requestAnimationFrame(applyClasses);
}

function fetchEventsPage(url, config, params) {
  const filterQueryStr = buildFilterQueryString();
  syncEventsSortUi(activeSortField, activeSortDir);

  const pageNum = params.page || 1;
  const pageSize = params.size || PAGE_SIZE;
  const offset = (pageNum - 1) * pageSize;

  const requestUrl = `${thisUrl}?view=request&request=events&task=query`
    + `&sort=${encodeURIComponent(activeSortField)}`
    + `&order=${encodeURIComponent(activeSortDir)}`
    + `&limit=${pageSize}&offset=${offset}`
    + filterQueryStr;

  return new Promise((resolve, reject) => {
    $j.getJSON(requestUrl)
        .done((resp) => {
          const rows = Array.isArray(resp.rows) ? resp.rows : [];
          const total = Number(resp.total) || 0;
          resolve({
            last_page: Math.max(1, Math.ceil(total / pageSize)),
            last_row: total,
            data: rows.map((row) => formatEventRow(row, filterQueryStr))
          });
        })
        .fail((jqxhr) => {
          if (typeof logAjaxFail === 'function') logAjaxFail(jqxhr);
          reject(jqxhr);
        });
  });
}

function buildColumns() {
  const cols = [
    {formatter: 'rowSelection', titleFormatter: 'rowSelection', hozAlign: 'center', headerSort: false, width: 36, widthShrink: 0, widthGrow: 0}
  ];

  if (SHOW_THUMBS && CAN_VIEW_STREAM) {
    cols.push({
      title: i18n.colThumbnail,
      field: 'ThumbnailHtml',
      formatter: 'html',
      cssClass: 'colThumbnail',
      headerSort: false,
      width: THUMB_WIDTH + 24,
      widthShrink: 0,
      widthGrow: 0
    });
  }

  cols.push(
      {
        title: i18n.colEvent,
        field: 'Name',
        minWidth: 165,
        widthGrow: 1.6,
        formatter: (cell) => cell.getRow().getData().EventInfo
      },
      {
        title: `${i18n.colCause} / ${i18n.colNotes}`,
        field: 'Cause',
        minWidth: 185,
        widthGrow: 2,
        formatter: (cell) => cell.getRow().getData().CauseInfo
      },
      {
        title: `${i18n.colTime} / ${i18n.colDuration}`,
        field: 'StartDateTime',
        minWidth: 170,
        widthGrow: 1.1,
        formatter: (cell) => cell.getRow().getData().TimeInfo
      },
      {
        title: i18n.colFrames,
        field: 'Frames',
        width: 120,
        widthShrink: 0,
        widthGrow: 0,
        formatter: (cell) => cell.getRow().getData().StatsInfo
      },
      {
        title: i18n.colTags,
        field: 'Tags',
        cssClass: 'zm-col-nowrap',
        minWidth: 105,
        widthGrow: 0.7,
        formatter: (cell) => {
          const rowData = cell.getRow().getData();
          const rawTags = String(cell.getValue() || '').trim();
          const tagBadges = rawTags
            ? rawTags.split(',').map((rawTag) => rawTag.trim()).filter(Boolean).map((tagName) => {
              return `<button type="button" class="badge text-bg-secondary border-0 zm-tag-filter-btn" data-tag-name="${escapeHTML(tagName)}">${escapeHTML(tagName)}</button>`;
            })
            : [];
          const addBtn = CAN_EDIT
            ? `<button type="button" class="badge border border-secondary text-secondary bg-transparent zm-tag-quick-btn" data-eid="${Number(rowData.Id)}" title="${escapeHTML(i18n.addTag || 'Add tag')}">+</button>`
            : '';
          return `<div class="d-flex flex-wrap align-items-center gap-1">${tagBadges.join('')}${addBtn}</div>`;
        },
        cellClick: (event) => {
          const addBtn = event.target.closest('.zm-tag-quick-btn');
          if (addBtn) {
            event.stopPropagation();
            openEventTagModal(Number(addBtn.dataset.eid));
            return;
          }

          const btnEl = event.target.closest('.zm-tag-filter-btn');
          if (!btnEl) return;
          event.stopPropagation();

          const targetName = btnEl.dataset.tagName || '';
          const tagsSelectEl = document.getElementById('fTags');
          if (!tagsSelectEl || !targetName) return;

          const matchedOption = Array.from(tagsSelectEl.options).find(
              (optEl) => optEl.value !== '0' && optEl.value !== '-1' && optEl.textContent.trim() === targetName
          );
          if (!matchedOption) return;

          Array.from(tagsSelectEl.options).forEach((optEl) => {
            optEl.selected = (optEl === matchedOption);
          });
          tagsSelectEl.dispatchEvent(new Event('change', {bubbles: true}));
        }
      },
      {
        title: CFG.showEventDiskSpace ? `${i18n.colDiskSpace} / ${i18n.colStorage}` : i18n.colStorage,
        field: CFG.showEventDiskSpace ? 'DiskSpace' : 'Storage',
        headerSort: Boolean(CFG.showEventDiskSpace),
        headerWordWrap: true,
        width: 135,
        widthShrink: 0,
        widthGrow: 0,
        formatter: (cell) => {
          const rowData = cell.getRow().getData();
          const storageName = String(rowData.Storage || '').trim();
          const storageId = String(rowData.StorageId || '').trim();
          const diskHtml = CFG.showEventDiskSpace
            ? `<span class="small font-monospace">${escapeHTML(rowData.DiskSpace || '')}</span>`
            : '';
          const storageHtml = storageName
            ? `<button type="button" class="badge text-bg-secondary border-0 zm-storage-filter-btn" data-storage-id="${escapeHTML(storageId)}" data-storage-name="${escapeHTML(storageName)}">${escapeHTML(storageName)}</button>`
            : '';
          return `<div class="zm-ev-stack">${diskHtml}${storageHtml}</div>`;
        },
        cellClick: (event) => {
          const btnEl = event.target.closest('.zm-storage-filter-btn');
          if (!btnEl) return;
          event.stopPropagation();

          const targetId = btnEl.dataset.storageId || '';
          const targetName = btnEl.dataset.storageName || '';
          const storageSelectEl = document.getElementById('fStorage');
          if (!storageSelectEl) return;

          const matchedOption = Array.from(storageSelectEl.options).find(
              (optEl) => (targetId && optEl.value === targetId) || (targetName && optEl.textContent.trim() === targetName)
          );
          if (!matchedOption) return;

          Array.from(storageSelectEl.options).forEach((optEl) => {
            optEl.selected = (optEl === matchedOption);
          });
          storageSelectEl.dispatchEvent(new Event('change', {bubbles: true}));
        }
      },
      {
        title: i18n.archived,
        field: 'Archived',
        hozAlign: 'center',
        width: 110,
        widthShrink: 0,
        widthGrow: 0,
        formatter: (cell) => {
          const isArch = cell.getRow().getData().isArchived;
          return isArch
          ? `<button type="button" class="badge text-bg-warning border-0 zm-archived-filter-btn" data-archived-label="${escapeHTML(i18n.archived || 'Archived')}">${escapeHTML(i18n.yes || 'Yes')}</button>`
          : `<span class="text-secondary small">${escapeHTML(i18n.no || 'No')}</span>`;
        },
        cellClick: (event) => {
          const btnEl = event.target.closest('.zm-archived-filter-btn');
          if (!btnEl) return;
          event.stopPropagation();

          const archSelectEl = document.getElementById('fArchived');
          if (!archSelectEl) return;

          archSelectEl.value = '1';
          archSelectEl.dispatchEvent(new Event('change', {bubbles: true}));
        }
      },
      {
        title: i18n.emailed || 'Emailed',
        field: 'Emailed',
        hozAlign: 'center',
        width: 100,
        widthShrink: 0,
        widthGrow: 0,
        formatter: (cell) => {
          const isEmailed = cell.getRow().getData().isEmailed;
          return isEmailed
            ? `<button type="button" class="badge text-bg-info border-0 zm-emailed-filter-btn">${escapeHTML(i18n.yes || 'Yes')}</button>`
            : `<span class="text-secondary small">${escapeHTML(i18n.no || 'No')}</span>`;
        },
        cellClick: (event) => {
          const btnEl = event.target.closest('.zm-emailed-filter-btn');
          if (!btnEl) return;
          event.stopPropagation();

          const emailSelectEl = document.getElementById('fEmailed');
          if (!emailSelectEl) return;

          emailSelectEl.value = '1';
          emailSelectEl.dispatchEvent(new Event('change', {bubbles: true}));
        }
      }
  );

  return cols;
}

function getSelectedEventIds() {
  if (!eventsTable) return [];
  return eventsTable.getSelectedData()
      .map((row) => Number(row.Id))
      .filter((id) => Number.isFinite(id) && id > 0);
}

function runBulkTask(taskName, eidsList) {
  const queue = Array.isArray(eidsList) ? eidsList.slice() : [];
  if (!queue.length) return;

  const sendChunk = () => {
    const chunk = queue.splice(0, 10);
    if (!chunk.length) {
      if (eventsTable) {
        eventsTable.deselectRow();
        eventsTable.replaceData();
      }
      return;
    }
    const query = new URLSearchParams();
    query.set('request', 'events');
    query.set('task', taskName);
    chunk.forEach((id) => query.append('eids[]', String(id)));
    if (typeof csrfMagicToken !== 'undefined' && csrfMagicToken) {
      query.set('__csrf_magic', csrfMagicToken);
    }

    fetch('?' + query.toString(), {credentials: 'include', cache: 'no-store'})
        .then((res) => res.json())
        .then((data) => {
          if (data && data.message) {
            alert(Array.isArray(data.message) ? data.message.join('\n') : data.message);
          }
          sendChunk();
        })
        .catch((err) => {
          console.error('Bulk task error:', err);
          if (eventsTable) eventsTable.replaceData();
        });
  };

  sendChunk();
}
function openEventsModal(modalName, eidsList) {
  const ids = Array.isArray(eidsList) ? eidsList : [];
  const formData = new URLSearchParams();
  ids.forEach((id) => formData.append('eids[]', String(id)));
  if (typeof csrfMagicToken !== 'undefined' && csrfMagicToken) {
    formData.set('__csrf_magic', csrfMagicToken);
  }

  fetch('?request=modal&modal=' + encodeURIComponent(modalName), {
    method: 'POST',
    credentials: 'include',
    headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
    body: formData.toString()
  })
      .then((res) => res.json())
      .then((data) => {
        if (!data || !data.html) return;
        const modalIdMap = {
          eventdetail: 'eventDetailModal',
          export: 'exportModal',
          download: 'downloadModal',
          managetags: 'manageTagsModal'
        };
        const targetId = modalIdMap[modalName] || (modalName + 'Modal');
        if (typeof insertModalHtml === 'function') {
          insertModalHtml(targetId, data.html);
        }
        const modalEl = document.getElementById(targetId) || document.querySelector('.modal:last-of-type');
        if (!modalEl) return;

        if (modalName === 'eventdetail') {
          const saveBtn = modalEl.querySelector('#eventDetailSaveBtn');
          const formEl = modalEl.querySelector('#eventDetailForm');
          if (saveBtn && formEl) {
            saveBtn.addEventListener('click', (evt) => {
              evt.preventDefault();
              formEl.submit();
            });
          }
        } else if (modalName === 'export' || modalName === 'download') {
          const expBtn = modalEl.querySelector('#exportButton');
          if (expBtn && typeof exportEvent === 'function') {
            expBtn.addEventListener('click', exportEvent);
          }
        }

        if (window.bootstrap && window.bootstrap.Modal) {
          window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        } else if (typeof $j === 'function') {
          $j(modalEl).modal('show');
        }
      })
      .catch((err) => {
        console.error('Modal load error:', err);
      });
}

function openObjDetectModal(eid) {
  fetch('?request=modal&modal=objdetect&eid=' + encodeURIComponent(String(eid)), {
    credentials: 'include',
    cache: 'no-store'
  })
      .then((res) => res.json())
      .then((data) => {
        if (!data || !data.html) return;
        if (typeof insertModalHtml === 'function') {
          insertModalHtml('objdetectModal', data.html);
        }
        const modalEl = document.getElementById('objdetectModal');
        if (!modalEl) return;
        if (window.bootstrap && window.bootstrap.Modal) {
          window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        } else if (typeof $j === 'function') {
          $j(modalEl).modal('show');
        }
      })
      .catch((err) => {
        console.error('Objdetect modal error:', err);
      });
}
function updateBulkActions(selectedRows) {
  const rows = Array.isArray(selectedRows) ? selectedRows : [];
  const c = rows.length;
  const ed = Boolean(CFG.canEdit);
  const set = (id, en) => {
    const b = document.getElementById(id); if (b) b.disabled = !en;
  };
  set('btnViewEvents', c > 0);
  set('btnArchiveEvents', c > 0 && ed && rows.some((r) => !r.isArchived));
  set('btnUnarchiveEvents', c > 0 && ed && rows.some((r) => r.isArchived));
  set('btnEditEvents', c > 0 && ed);
  set('btnExportEvents', c > 0);
  set('btnDownloadEvents', c > 0);
  set('btnDeleteEvents', c > 0 && ed);
}

function renderFilterTokens() {
  const strip = document.getElementById('tokenStrip');
  const countBadge = document.getElementById('filterCount');
  if (!strip) return;

  const tokens = [];
  FILTER_FIELD_MAP.forEach((fieldCfg) => {
    const fieldEl = document.getElementById(fieldCfg.id);
    if (!fieldEl) return;

    let valueText = '';
    if (fieldCfg.type === 'multi') {
      const selectedLabels = Array.from(fieldEl.selectedOptions)
          .filter((optEl) => optEl.value !== '')
          .map((optEl) => optEl.textContent.trim());
      if (selectedLabels.length) valueText = selectedLabels.join(', ');
    } else if (fieldCfg.type === 'select' || fieldCfg.type === 'alarm_bool') {
      const selectedOpt = fieldEl.selectedOptions[0];
      if (selectedOpt && selectedOpt.value !== '') valueText = selectedOpt.textContent.trim();
    } else if (fieldCfg.type === 'datetime') {
      const rawVal = String(fieldEl.value || '').trim();
      if (rawVal) valueText = rawVal.replace('T', ' ');
    } else {
      const rawVal = String(fieldEl.value || '').trim();
      if (rawVal) valueText = rawVal;
    }

    if (valueText) {
      tokens.push({
        fieldCfg,
        label: zmGetFieldLabel(fieldEl, fieldCfg.attr),
        valueText
      });
    }
  });

  if (countBadge) countBadge.textContent = String(tokens.length);

  strip.innerHTML = '';
  if (!tokens.length) {
    const emptyEl = document.createElement('span');
    emptyEl.className = 'text-secondary small';
    emptyEl.textContent = i18n.noActiveFilters || '';
    strip.appendChild(emptyEl);
    return;
  }

  tokens.forEach(({fieldCfg, label, valueText}) => {
    const tokenEl = document.createElement('span');
    tokenEl.className = 'zm-token d-inline-flex align-items-center gap-1';

    const textWrap = document.createElement('span');
    textWrap.textContent = `${label}: `;
    const boldVal = document.createElement('b');
    boldVal.textContent = valueText;
    textWrap.appendChild(boldVal);

    const removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'btn-close btn-close-white';
    removeBtn.style.fontSize = '9px';
    removeBtn.addEventListener('click', () => {
      const fieldEl = document.getElementById(fieldCfg.id);
      if (!fieldEl) return;
      isProgrammaticFilterReset = true;
      if (fieldCfg.type === 'multi') {
        Array.from(fieldEl.options).forEach((optEl) => {
          optEl.selected = false;
        });
        fieldEl.dispatchEvent(new Event('change', {bubbles: true}));
      } else {
        fieldEl.value = '';
      }
      isProgrammaticFilterReset = false;
      applyEventsFilterChange();
    });

    tokenEl.append(textWrap, removeBtn);
    strip.appendChild(tokenEl);
  });
}

function applyDatePreset(presetKey) {
  if (typeof window.zmApplyDatePreset === 'function') {
    window.zmApplyDatePreset(presetKey, 'fEventFrom', 'fEventTo');
  }
}

function applyQuickPreset(presetKey) {
  clearAllFilterControls();
  if (presetKey === 'archived') {
    const archSelect = document.getElementById('fArchived');
    if (archSelect) archSelect.value = '1';
  } else if (presetKey !== 'all') {
    applyDatePreset(presetKey);
  }

  document.querySelectorAll('[data-preset]').forEach((btnEl) => {
    btnEl.classList.toggle('active', btnEl.dataset.preset === presetKey);
  });

  renderFilterTokens();
  applyEventsFilterChange();
}

function initEventsTable() {
  const tableEl = document.getElementById('eventsTable');
  if (!tableEl || typeof Tabulator === 'undefined') return;

  const startPage = Math.max(1, Number(PARSED_URL.searchParams.get('page')) || 1);

  eventsTable = new Tabulator('#eventsTable', {
    height: zmGetTabulatorHeight(),
    layout: 'fitColumns',
    autoResize: false,
    renderVertical: 'basic',
    selectableRows: 'highlight',
    pagination: true,
    paginationMode: 'remote',
    paginationSize: PAGE_SIZE,
    paginationInitialPage: startPage,
    paginationSizeSelector: [10, 25, 50, 100, 200, 500, 1000],
    paginationCounter: (pageSize, currentRow, currentPage, totalRows) => {
      const totalLabel = escapeHTML(i18n.total || 'Total');
      if (!totalRows) return `${totalLabel}: 0`;
      const endRow = Math.min(currentRow + pageSize - 1, totalRows);
      return `${currentRow}–${endRow} / ${totalLabel}: ${totalRows}`;
    },
    sortMode: 'remote',
    ajaxURL: thisUrl,
    ajaxRequestFunc: fetchEventsPage,
    placeholder: i18n.noData || 'No events found',
    langs: {
      default: {
        data: {
          loading: i18n.loading || 'Loading...',
          error: i18n.error || 'Error'
        },
        pagination: {
          page_size: '',
          first: '«',
          first_title: i18n.firstPage || 'First',
          last: '»',
          last_title: i18n.lastPage || 'Last',
          prev: '‹',
          prev_title: i18n.prevPage || 'Prev',
          next: '›',
          next_title: i18n.nextPage || 'Next'
        }
      }
    },
    columnDefaults: {
      resizable: false
    },
    columns: buildColumns()
  });

  zmBindTabulatorResponsive(eventsTable);
  zmBindTabulatorRowSelection(eventsTable);

  eventsTable.on('rowSelectionChanged', (selectedRows) => {
    updateBulkActions(selectedRows);
  });

  eventsTable.on('dataProcessed', () => {
    updateBulkActions(eventsTable.getSelectedData());
  });

  eventsTable.on('renderComplete', () => {
    syncEventsSortUi(activeSortField, activeSortDir);
    tableEl.querySelectorAll('.objDetectLink').forEach((linkEl) => {
      linkEl.addEventListener('click', (evt) => {
        evt.preventDefault();
        openObjDetectModal(linkEl.dataset.eid);
      });
    });
    tableEl.querySelectorAll('.zm-ev-note-edit-btn').forEach((btnEl) => {
      btnEl.addEventListener('click', (evt) => {
        evt.preventDefault();
        evt.stopPropagation();
        openEventDetailModal(Number(btnEl.dataset.eid));
      });
    });
    if (typeof initThumbAnimation === 'function') {
      initThumbAnimation();
    }
  });
}

function bindEventsHandlers() {
  const filterCanvasEl = document.getElementById('filterCanvas');
  if (filterCanvasEl) {
    let filterDebounceTimer = null;
    filterCanvasEl.addEventListener('change', () => {
      if (isProgrammaticFilterReset) return;
      applyEventsFilterChange();
    });
    filterCanvasEl.addEventListener('input', (event) => {
      if (event.target.closest('.zm-ms-menu')) return;
      clearTimeout(filterDebounceTimer);
      filterDebounceTimer = setTimeout(applyEventsFilterChange, 180);
    });
    filterCanvasEl.addEventListener('hide.bs.offcanvas', () => {
      applyEventsFilterChange();
    });
  }

  document.getElementById('resetFiltersBtn')?.addEventListener('click', () => {
    clearAllFilterControls();
    applyEventsFilterChange();
  });

  zmBindDateRangeControls(applyEventsFilterChange);

  document.querySelectorAll('[data-date-preset]').forEach((btnEl) => {
    btnEl.addEventListener('click', () => {
      zmApplyDatePreset(btnEl.dataset.datePreset);
      applyEventsFilterChange();
    });
  });

  document.getElementById('btnTableRefresh')?.addEventListener('click', (evt) => {
    evt.preventDefault();
    if (!eventsTable) return;
    const btn = evt.currentTarget;
    const icon = btn.querySelector('.material-icons');
    btn.disabled = true;
    if (icon) icon.classList.add('zm-spin');

    Promise.resolve(eventsTable.replaceData()).finally(() => {
      btn.disabled = false;
      if (icon) icon.classList.remove('zm-spin');
    });
  });

  document.getElementById('btnTimeline')?.addEventListener('click', () => {
    window.location.assign('?view=timeline' + buildFilterQueryString());
  });

  document.getElementById('btnManageTags')?.addEventListener('click', () => {
    window.location.assign('?view=tags');
  });

  document.getElementById('btnOpenAdvancedFilter')?.addEventListener('click', () => {
    window.location.assign('?view=filter' + buildFilterQueryString());
  });

  document.getElementById('eventsTable')?.addEventListener('click', (evt) => {
    const colEl = evt.target.closest('.tabulator-col[tabulator-field]');
    if (!colEl || evt.target.closest('input[type="checkbox"]') || evt.target.closest('.tabulator-col-resize-handle')) return;
    const field = colEl.getAttribute('tabulator-field');
    if (!field || field === 'ThumbnailHtml' || field === 'Tags') return;
    evt.preventDefault();
    evt.stopPropagation();
    const nextDir = (activeSortField === field && activeSortDir === 'desc') ? 'asc' : 'desc';
    activeSortField = field;
    activeSortDir = nextDir;
    syncEventsSortUi(activeSortField, activeSortDir);
    if (eventsTable) eventsTable.replaceData();
  }, true);

  document.getElementById('eventsSortSelect')?.addEventListener('change', (evt) => {
    if (!eventsTable) return;
    const [field, dir] = String(evt.target.value || 'StartDateTime:desc').split(':');
    if (!field || !dir) return;
    activeSortField = field;
    activeSortDir = dir;
    syncEventsSortUi(activeSortField, activeSortDir);
    eventsTable.replaceData();
  });

  document.getElementById('btnApplyFilters')?.addEventListener('click', () => {
    renderFilterTokens();
    applyEventsFilterChange();
  });

  document.querySelectorAll('[data-preset]').forEach((btnEl) => {
    btnEl.addEventListener('click', () => {
      applyQuickPreset(btnEl.dataset.preset);
    });
  });

  let searchTimer = null;
  document.getElementById('quickSearch')?.addEventListener('input', (evt) => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
      quickSearchVal = evt.target.value.trim();
      applyEventsFilterChange();
    }, 250);
  });

  document.getElementById('btnViewEvents')?.addEventListener('click', () => {
    const eidsList = getSelectedEventIds();
    if (!eidsList.length) return;
    const queryParams = eidsList.map((eidVal) => 'eids[]=' + encodeURIComponent(String(eidVal))).join('&');
    window.location.assign('?view=event&' + queryParams + buildFilterQueryString());
  });

  document.getElementById('btnArchiveEvents')?.addEventListener('click', () => {
    runBulkTask('archive', getSelectedEventIds());
  });

  document.getElementById('btnUnarchiveEvents')?.addEventListener('click', () => {
    runBulkTask('unarchive', getSelectedEventIds());
  });

  document.getElementById('btnEditEvents')?.addEventListener('click', () => {
    const eidsList = getSelectedEventIds();
    if (eidsList.length) openEventsModal('eventdetail', eidsList);
  });

  document.getElementById('btnExportEvents')?.addEventListener('click', () => {
    const eidsList = getSelectedEventIds();
    if (eidsList.length) openEventsModal('export', eidsList);
  });

  document.getElementById('btnDownloadEvents')?.addEventListener('click', () => {
    const eidsList = getSelectedEventIds();
    if (eidsList.length) openEventsModal('download', eidsList);
  });

  document.getElementById('btnDeleteEvents')?.addEventListener('click', () => {
    const eidsList = getSelectedEventIds();
    if (!eidsList.length) return;
    if (typeof window.zmConfirm === 'function') {
      window.zmConfirm('ConfirmDeleteSelectedEvents', () => {
        runBulkTask('delete', eidsList);
      });
    } else {
      runBulkTask('delete', eidsList);
    }
  });

  if (typeof window.zmBindTabulatorResize === 'function') {
    window.zmBindTabulatorResize(eventsTable);
  }
}

function initPage() {
  const hasUrlFilter = Array.from(PARSED_URL.searchParams.keys()).some(
      (paramKey) => paramKey.startsWith('filter[') || paramKey === 'filter_id'
  );
  if (hasUrlFilter) {
    applyInitialFilterTerms();
  } else {
    const isRestored = zmFilterStorage.restore(EVENTS_FILTER_STORAGE_KEY, '#filterCanvas', (stateFlag) => {
      isProgrammaticFilterReset = stateFlag;
    });
    if (!isRestored) {
      applyInitialFilterTerms();
    }
    isProgrammaticFilterReset = true;
    zmSyncSharedMultiSelect('fGroup', 'zmFilter_GroupId');
    zmSyncSharedMultiSelect('fMonitor', 'zmFilter_MonitorId');
    isProgrammaticFilterReset = false;
    zmFilterStorage.save(EVENTS_FILTER_STORAGE_KEY);
  }
  renderFilterTokens();
  initEventsTable();
  bindEventsHandlers();
}

function openEventDetailModal(eid) {
  if (!eid) return;
  $j.getJSON(`${thisUrl}?request=modal&modal=eventdetail&eid=${encodeURIComponent(eid)}`)
      .done((data) => {
        if (!data || !data.html) return;
        insertModalHtml('eventDetailModal', data.html);
        const modalEl = document.getElementById('eventDetailModal');
        if (!modalEl) return;

        modalEl.querySelectorAll('[data-dismiss="modal"]').forEach((btn) => {
          btn.setAttribute('data-bs-dismiss', 'modal');
          if (btn.classList.contains('close')) {
            btn.className = 'btn-close';
            btn.innerHTML = '';
          }
        });
        modalEl.querySelectorAll('input[type="text"], textarea').forEach((el) => {
          el.classList.add('form-control', 'form-control-sm');
        });
        const tbl = modalEl.querySelector('table');
        if (tbl) tbl.classList.add('table', 'table-borderless', 'mb-0');

        const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl);
        bsModal.show();
        const saveBtn = document.getElementById('eventDetailSaveBtn');
        if (saveBtn) {
          saveBtn.addEventListener('click', (evt) => {
            evt.preventDefault();
            const formEl = modalEl.querySelector('form');
            if (!formEl) return;
            $j.post(thisUrl, $j(formEl).serialize())
                .done(() => {
                  bsModal.hide();
                  if (eventsTable) eventsTable.replaceData();
                })
                .fail((jqxhr) => {
                  if (typeof logAjaxFail === 'function') logAjaxFail(jqxhr);
                });
          });
        }
      })
      .fail((jqxhr) => {
        if (typeof logAjaxFail === 'function') logAjaxFail(jqxhr);
      });
}

function openEventTagModal(eid) {
  if (!eid) return;
  const modalId = 'zmQuickTagModal';
  document.getElementById(modalId)?.remove();

  const modalHtml = `
    <div class="modal fade" id="${modalId}" tabindex="-1" aria-hidden="true">
      <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content">
          <div class="modal-header py-2">
            <h6 class="modal-title">${escapeHTML(i18n.colTags || 'Tags')} #${Number(eid)}</h6>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <div class="mb-2">
              <div class="small text-secondary mb-1">${escapeHTML(i18n.colTags || 'Tags')}:</div>
              <div id="zmQuickAssignedTags" class="d-flex flex-wrap gap-1"></div>
            </div>
            <div class="input-group input-group-sm mb-2">
              <input type="text" id="zmQuickTagInput" class="form-control" maxlength="64" placeholder="${escapeHTML(i18n.addTag || 'Add tag')}...">
              <button type="button" id="zmQuickTagCreateBtn" class="btn btn-primary">+</button>
            </div>
            <div id="zmQuickAvailableTags" class="d-flex flex-wrap gap-1"></div>
          </div>
        </div>
      </div>
    </div>`;

  document.body.insertAdjacentHTML('beforeend', modalHtml);
  const modalEl = document.getElementById(modalId);
  const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl);
  let changed = false;

  const refreshLists = () => {
    Promise.all([
      $j.getJSON(`${thisUrl}?request=event&action=getselectedtags&id=${encodeURIComponent(eid)}`),
      $j.getJSON(`${thisUrl}?request=tags&action=getavailabletags`)
    ]).then(([selRes, availRes]) => {
      const assigned = Array.isArray(selRes?.response) ? selRes.response : [];
      const available = Array.isArray(availRes?.response) ? availRes.response : [];
      const assignedIds = new Set(assigned.map((t) => String(t.Id)));

      const assignedBox = document.getElementById('zmQuickAssignedTags');
      if (assignedBox) {
        assignedBox.innerHTML = assigned.length
          ? assigned.map((t) => `<span class="badge text-bg-primary d-inline-flex align-items-center gap-1">${escapeHTML(t.Name)}<button type="button" class="btn-close btn-close-white ms-1" style="font-size:0.55rem;" data-remove-tid="${escapeHTML(String(t.Id))}" aria-label="Remove"></button></span>`).join('')
          : `<span class="text-secondary small">—</span>`;
      }

      const availBox = document.getElementById('zmQuickAvailableTags');
      if (availBox) {
        const unused = available.filter((t) => !assignedIds.has(String(t.Id)));
        availBox.innerHTML = unused.map((t) => `<button type="button" class="badge text-bg-secondary border-0" data-add-tid="${escapeHTML(String(t.Id))}">+ ${escapeHTML(t.Name)}</button>`).join('');
      }
    });
  };

  modalEl.addEventListener('click', (evt) => {
    const remBtn = evt.target.closest('[data-remove-tid]');
    if (remBtn) {
      $j.getJSON(`${thisUrl}?request=event&action=removetag&id=${encodeURIComponent(eid)}&tid=${encodeURIComponent(remBtn.dataset.removeTid)}`)
          .done(() => {
            changed = true;
            refreshLists();
          });
      return;
    }
    const addBtn = evt.target.closest('[data-add-tid]');
    if (addBtn) {
      $j.getJSON(`${thisUrl}?request=event&action=addtag&id=${encodeURIComponent(eid)}&tid=${encodeURIComponent(addBtn.dataset.addTid)}`)
          .done(() => {
            changed = true;
            refreshLists();
          });
    }
  });

  const submitNewTag = () => {
    const inputEl = document.getElementById('zmQuickTagInput');
    const tagName = String(inputEl?.value || '').trim();
    if (!tagName) return;
    $j.getJSON(`${thisUrl}?request=tags&action=createtag&tname=${encodeURIComponent(tagName)}`)
        .done((res) => {
          const created = Array.isArray(res?.response) ? res.response[0] : null;
          if (!created?.Id) return;
          $j.getJSON(`${thisUrl}?request=event&action=addtag&id=${encodeURIComponent(eid)}&tid=${encodeURIComponent(created.Id)}`)
              .done(() => {
                if (inputEl) inputEl.value = '';
                changed = true;
                refreshLists();
              });
        });
  };

  document.getElementById('zmQuickTagCreateBtn')?.addEventListener('click', submitNewTag);
  document.getElementById('zmQuickTagInput')?.addEventListener('keydown', (evt) => {
    if (evt.key === 'Enter') {
      evt.preventDefault();
      submitNewTag();
    }
  });

  modalEl.addEventListener('hidden.bs.modal', () => {
    modalEl.remove();
    if (changed && eventsTable) {
      eventsTable.replaceData();
    }
  });

  bsModal.show();
  refreshLists();
}

$j(document).ready(initPage);
