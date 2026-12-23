'use strict';

const monitors = [];
let monitorsContainer = null;
let idleTimeoutTriggered = false;
let monitorInitComplete = false;
let resizeInterval = null;

const VIEWING = 0;
const EDITING = 1;

let mode = VIEWING;
let editingLayoutId = null;
let objGridStack = null;

const layoutColumns = 48;
const changedMonitors = [];

const scrollBarExists = null;
const movableMonitorData = [];
let timerHideShow = null;
const webSiteReloadTimers = [];
let waitingMonitorsPlacedInterval = null;
let statsPollInterval = null;

const workspaceState = {
  autoStart: (typeof workspaceConfig !== 'undefined' && workspaceConfig.autoStartStreams) ? true : false,
  statsMode: (typeof workspaceConfig !== 'undefined' && workspaceConfig.statsDisplayMode) ? workspaceConfig.statsDisplayMode : 'overlay',
  pageMode: (typeof workspaceConfig !== 'undefined' && workspaceConfig.workspaceMode) ? workspaceConfig.workspaceMode : 'live',
  allMuted: true,
  allStarted: false,
  manualStarted: new Map(),
  archiveSelected: new Set(),
  archivePlaying: false,
  archiveTimer: null,
  archiveTimestamp: Math.floor(Date.now() / 1000) - 3600,
  archiveSpeed: 1,
};

const presetRatio = new Map([
  ['auto', ''],
  ['real', ''],
  ['1:1', '1.000'],
  ['5:4', '1.250'],
  ['4:3', '1.333'],
  ['43:32', '1.344'],
  ['11:8', '1.375'],
  ['3:2', '1.500'],
  ['25:16', '1.563'],
  ['16:10', '1.600'],
  ['5:3', '1.667'],
  ['16:9', '1.778'],
  ['50:27', '1.852'],
  ['18:9', '2.000'],
  ['11:5', '2.200'],
  ['21:9', '2.333'],
  ['64:27', '2.370'],
  ['12:5', '2.400'],
  ['64:25', '2.560'],
  ['13:5', '2.600'],
  ['11:4', '2.750'],
]);

const defaultPresetRatio = 'auto';
let averageMonitorsRatio = 16 / 9;

function isPresetLayout(name) {
  return ZM_PRESET_LAYOUT_NAMES.indexOf(name) !== -1;
}

function getCurrentNameLayout() {
  const layoutVal = parseInt(document.getElementById('zmMontageLayout').value, 10);
  return layouts[layoutVal] ? layouts[layoutVal].Name : 'Auto';
}

function getStream(monitorId) {
  return document.getElementById('liveStream' + monitorId);
}

function getSelected(selectEl) {
  if (!selectEl || selectEl.selectedIndex === -1) return '';
  return selectEl.options[selectEl.selectedIndex].value;
}

function setSelected(selectEl, value) {
  if (!selectEl) return;
  for (let idx = 0; idx < selectEl.options.length; idx++) {
    const option = selectEl.options[idx];
    if (option.value == value) {
      option.selected = true;
      $j(selectEl).trigger('chosen:updated');
      return;
    }
  }
}

function cancelSelected(selectEl) {
  if (!selectEl) return;
  selectEl.value = 0;
  $j(selectEl).trigger('chosen:updated');
}

/**
 * called when the layoutControl select element is changed, or the page
 * is rendered
 * @param {*} new_layout_id - the id of a layout to switch to
 */
function selectLayout(new_layout_id) {
  if (mode == EDITING) {
    changedMonitors.length = 0;
    // Save writes to the selected layout, so keep it on the one being edited
    $j('#zmMontageLayout').val(editingLayoutId).trigger('chosen:updated');
    return;
  }
  const ddm = $j('#zmMontageLayout');
  if (new_layout_id && (typeof(new_layout_id) != 'object')) {
    ddm.val(new_layout_id);
  }
  const layout_id = parseInt(ddm.val());
  if (!layout_id) {
    console.log("No layout_id?!");
    changedMonitors.length = 0;
    return;
  }

  const layout = layouts[layout_id];
  if (!layout) {
    console.log("No layout found for " + layout_id);
    changedMonitors.length = 0;
    return;
  }

  const nameLayout = layout.Name;
  const containerW = (monitorsContainer && monitorsContainer[0] && monitorsContainer[0].clientWidth > 0)
    ? monitorsContainer[0].clientWidth
    : window.innerWidth;
  const rawCols = Math.max(1, stringToNumber(nameLayout === 'Auto' ? autoLayoutName : nameLayout) || 1);
  const maxAllowedCols = containerW < 520 ? 1 : (containerW < 820 ? 2 : rawCols);
  const effectiveCols = Math.min(rawCols, maxAllowedCols);
  const widthFrame = layoutColumns / effectiveCols;

  if (objGridStack) {
    objGridStack.destroy(false);
  }

  if (isPresetLayout(nameLayout)) { //PRESET
    document.getElementById("btnDeleteLayout").setAttribute('disabled', '');
    setSelected(document.getElementById("ratio"), getCookie('zmMontageRatioForAll'));
    changeRatioForAll();

    for (let i = 0, length = monitors.length; i < length; i++) {
      const monitor = monitors[i];
      // Need to clear the current positioning, and apply the new
      const monitor_frame = $j('#monitor'+monitor.id);
      if (!monitor_frame) {
        console.log('Error finding frame for ' + monitor.id);
        continue;
      }
      const monitor_wrapper = monitor_frame.closest('[gs-id="' + monitor.id + '"]');

      const curRatio = (monitor.width > 0 && monitor.height > 0) ? (monitor.height / monitor.width) : 0.5625;
      const estTileW = Math.max(160, (containerW - 40) / Math.max(1, effectiveCols));
      const estGsH = Math.max(48, Math.ceil(estTileW * curRatio + 30));
      monitor_wrapper.attr('gs-w', widthFrame).attr('gs-h', estGsH).removeAttr('gs-x').removeAttr('gs-y');
      setRatioForMonitor(getStream(monitors[i].id), monitors[i].id);
    }
    initGridStack();
  } else { //CUSTOM
    document.getElementById("btnDeleteLayout").removeAttribute('disabled');
    if (layout.Positions && layout.Positions.monitorStatusPosition) {
      const statusSelect = document.getElementById('monitorStatusPosition');
      const savedStatusPosition = layout.Positions.monitorStatusPosition;
      const isKnownOption = statusSelect && Array.prototype.some.call(
          statusSelect.options, (option) => option.value === savedStatusPosition);
      if (isKnownOption) {
        setSelected(statusSelect, savedStatusPosition);
        changeMonitorStatusPosition();
        observeMonitorStatusBars();
      }
    }
    for (let i = 0, length = monitors.length; i < length; i++) {
      const monitor = monitors[i];
      // Need to clear the current positioning, and apply the new
      const monitor_frame = $j('#monitor'+monitor.id);
      if (!monitor_frame) {
        console.log('Error finding frame for ' + monitor.id);
        continue;
      }
      const monitor_wrapper = monitor_frame.closest('[gs-id="' + monitor.id + '"]');
      monitor_wrapper.attr('gs-w', 12).removeAttr('gs-x').removeAttr('gs-y').removeAttr('gs-h');
      $j('#liveStream'+monitor.id).css('height', '');
      setRatioForMonitor(getStream(monitors[i].id), monitors[i].id);
    }

    if (layout.Positions.gridStack) {
      if (layout.Positions.monitorRatio) {
        for (const [key, value] of Object.entries(layout.Positions.monitorRatio)) {
          const select = document.getElementById("ratio"+key);
          //Monitor may not be in the saved Layout, because for example, the monitor was removed from the group, etc.
          if (select) {
            setSelected(select, value);
          }
        }
      } else {
        const selected = getSelected(document.getElementById("ratio"));
        setSelectedRatioForAllMonitors(selected ? selected : defaultPresetRatio);
      }

      checkRatioForAllMonitors();
      initGridStack(layout.Positions.gridStack);
    } else { //Probably the layout was saved in the old (until May 2024) version of ZM
      initGridStack();
      $j('#messageModal').modal('show');
    }
  }

  /* Probably unnecessary, because... we have ResizeObserver running
  changeMonitorStatusPosition(); //!!! After loading the saved layer, you must execute.
  monitorsSetScale();
  */
  setTimeout(on_scroll, 100);
  setCookie('zmMontageLayout', layout_id);
} // end function selectLayout(element)
function setSelectedRatioForAllMonitors(value) {
  $j('.select-ratio').each(function f() {
    setSelected(this, value);
  });
}

function changeRatioForAll() {
  const value = getSelected(document.getElementById('ratio'));
  setCookie('zmMontageRatioForAll', value);
  setSelectedRatioForAllMonitors(value);
  setTriggerChangedMonitors();
  waitingMonitorsPlaced('changeRatio');
}

function changeRatio(el) {
  const objSelect = el.target;
  checkRatioForAllMonitors();
  setTriggerChangedMonitors(stringToNumber(objSelect.id));
}

function checkRatioForAllMonitors() {
  let prevValue = '';
  let allRatiosSame = getSelected(document.getElementById('ratio'));
  if (!allRatiosSame) {
    setSelected(document.getElementById('ratio'), defaultPresetRatio);
    allRatiosSame = defaultPresetRatio;
  }

  $j('.select-ratio').each(function checkEach() {
    const currValue = getSelected(this);
    if (prevValue === '') {
      prevValue = currValue;
    }
    if (currValue !== prevValue) {
      allRatiosSame = false;
      return;
    }
  });

  if (allRatiosSame) {
    setSelected(document.getElementById('ratio'), prevValue);
  } else {
    cancelSelected(document.getElementById('ratio'));
  }
}

function setRatioForMonitor(objStream, id = null) {
  if (!id && objStream) {
    id = stringToNumber(objStream.id);
  }
  const _imageFeed = document.getElementById('imageFeed' + id);
  if (_imageFeed && _imageFeed.getAttribute('data-not-display-video') === 'true') {
    console.debug(`Setting the ratio is not required because the monitor ID=${id} is not displayed.`);
    return;
  }

  const ratioSelect = document.getElementById('ratio' + id);
  if (!ratioSelect) {
    return;
  }
  const value = getSelected(ratioSelect);
  const currentMonitor = monitors.find((o) => {
    return parseInt(o['id'], 10) === parseInt(id, 10);
  });

  if (!currentMonitor) {
    console.log(`Monitor with ID=${id} not found in 'monitors' object.`);
    return;
  }

  let ratio;
  if (value == 'real') {
    ratio = (currentMonitor.width / currentMonitor.height > 1) ? currentMonitor.width / currentMonitor.height : currentMonitor.height / currentMonitor.width;
  } else {
    const partsRatio = value.split(':');
    ratio = (value == 'auto') ? averageMonitorsRatio : partsRatio[0] / partsRatio[1];
  }

  if (!objStream) {
    return;
  }
  const height = ((currentMonitor.width / currentMonitor.height > 1) ? (objStream.clientWidth / ratio) : (objStream.clientWidth * ratio)).toFixed(0);
  const numericHeight = Number(height);
  if (!Number.isFinite(numericHeight) || numericHeight <= 0) {
    console.log('0 height from ', currentMonitor.width, currentMonitor.height, (currentMonitor.width / currentMonitor.height > 1), objStream.clientWidth / ratio);
  } else {
    objStream.style['height'] = (objStream.naturalHeight === undefined || objStream.naturalHeight > 20) ? height + 'px' : 'auto';
    objStream.parentNode.style['height'] = height + 'px';
  }
}
function edit_layout() {
  mode = EDITING;
  editingLayoutId = document.getElementById('zmMontageLayout').value;
  $j('.grid-stack-item-content').addClass('modeEditingMonitor');
  if (objGridStack) objGridStack.enable();

  $j('.btn-view-watch').addClass('hidden');
  $j('.btn-edit-monitor').addClass('hidden');
  $j('.btn-fullscreen').addClass('hidden');

  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    monitors[idx].disable_onclick();
    if (typeof panZoomEnabled !== 'undefined' && panZoomEnabled) {
      zmPanZoom.action('disable', {id: monitors[idx].id});
    }
  }

  $j('#SaveLayout').removeClass('hidden').addClass('d-inline-flex');
  $j('#EditLayout').hide();

  const layout = layouts[document.getElementById('zmMontageLayout').value];
  if (user.Id && layout && (layout.UserId == 0 || layout.UserId != user.Id)) {
    alert('You may not edit this layout, but you can create a new one from it. Please give it a name.');
  }
}

function save_layout(button) {
  const form = button.form;
  let name = form.elements.Name.value;
  const layout = layouts[form.zmMontageLayout.value];

  if (!name) {
    name = form.elements.zmMontageLayout.options[form.elements.zmMontageLayout.selectedIndex].text;
    if (isPresetLayout(name)) {
      alert('You cannot edit the built in layouts. Please give the layout a new name.');
      return;
    } else if (user.Id && layout && (layout.UserId != user.Id) && !canEdit.System) {
      alert('You cannot edit someone else\'s layouts. Please give the layout a new name.');
      return;
    }
  } else if (isPresetLayout(name)) {
    alert('You cannot use that name. It conflicts with the built in layouts. Please give the layout a new name.');
    return;
  }

  mode = VIEWING;

  const positions = {};
  positions.gridStack = objGridStack.save(false, false);
  positions.monitorStatusPosition = document.getElementById('monitorStatusPosition').value;
  positions.monitorRatio = {};
  $j('.select-ratio').each(function collectRatio() {
    positions.monitorRatio[stringToNumber(this.id)] = getSelected(this);
  });
  form.Positions.value = JSON.stringify(positions, null, '  ');
  document.getElementById('action').setAttribute('value', 'Save');
  form.submit();
}

function cancel_layout() {
  mode = VIEWING;
  $j('.grid-stack-item-content').removeClass('modeEditingMonitor');
  if (objGridStack) objGridStack.disable();
  $j('.btn-view-watch').removeClass('hidden');
  $j('.btn-edit-monitor').removeClass('hidden');
  $j('.btn-fullscreen').removeClass('hidden');

  if (typeof panZoomEnabled !== 'undefined' && panZoomEnabled) {
    zmPanZoom.init();
  }

  $j('#SaveLayout').addClass('hidden').removeClass('d-inline-flex');
  $j('#EditLayout').show();
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    monitors[idx].setup_onclick(handleClick);
  }
  selectLayout();
}

function delete_layout() {
  if (!canEdit.System) {
    enoperm();
    return;
  }
  if (!document.getElementById('deleteConfirm')) {
    $j.getJSON(thisUrl + '?request=modal&modal=delconfirm', {
      key: 'ConfirmDeleteLayout',
    })
        .done(function onDelConfirmLoaded(data) {
          insertModalHtml('deleteConfirm', data.html);
          manageDelConfirmModalBtns();
          $j('#deleteConfirm').modal('show');
        })
        .fail(function onDelConfirmFailed(jqXHR) {
          logAjaxFail(jqXHR);
        });
  } else {
    $j('#deleteConfirm').modal('show');
  }
}

function manageDelConfirmModalBtns() {
  const confirmBtn = document.getElementById('delConfirmBtn');
  if (confirmBtn) {
    confirmBtn.addEventListener('click', function onDelConfirmClick(evt) {
      if (!canEdit.System) {
        enoperm();
        return;
      }
      confirmBtn.disabled = true;
      evt.preventDefault();
      const form = document.getElementById('btnDeleteLayout').form;
      document.getElementById('action').setAttribute('value', 'Delete');
      form.submit();
    });
  }

  const cancelBtn = document.getElementById('delCancelBtn');
  if (cancelBtn) {
    cancelBtn.addEventListener('click', function onDelCancelClick() {
      $j('#deleteConfirm').modal('hide');
    });
  }
}

function setupMonitorCardItem(dataItem, cardEl, {initPanZoom = true, initIdleSnapshot = true} = {}) {
  const mid = parseInt(dataItem.id, 10);
  if (!cardEl) cardEl = document.getElementById('m' + mid);
  if (!cardEl) return null;

  const ratioSel = cardEl.querySelector('#ratio' + mid);
  if (ratioSel && typeof buildRatioSelect === 'function') {
    buildRatioSelect(ratioSel);
  }

  const monitorObj = new MonitorStream(dataItem);
  monitorObj.controlMute('on');
  if (objGridStack) {
    monitorObj.setGridStack(objGridStack);
  }
  enhanceMonitorCard(monitorObj);
  movableMonitorData[mid] = {'width': 0, 'stop': false};

  if (initIdleSnapshot && !shouldMonitorRun(monitorObj)) {
    showStaticIdleSnapshot(monitorObj);
  }

  if (typeof observerMontage !== 'undefined') {
    const streamEl = getStream(mid);
    if (streamEl) observerMontage.observe(streamEl);
    const whatSel = document.getElementById('whatDisplay');
    if (!whatSel || whatSel.value.indexOf('OnlyVideo') === -1) {
      const audioEl = cardEl.querySelector('audio-motion');
      if (audioEl) observerMontage.observe(audioEl);
    }
  }

  if (typeof handleClick === 'function') {
    monitorObj.setup_onclick(handleClick);
  }
  if (initPanZoom && typeof zmPanZoom !== 'undefined') {
    zmPanZoom.init({objString: '#imageFeed' + mid + ' .zoompan'});
  }

  return monitorObj;
}
function enhanceMonitorCard(monitorObj) {
  const monitorId = parseInt(monitorObj.id, 10);
  const cardEl = document.getElementById('m' + monitorId);
  if (!cardEl || cardEl.dataset.workspaceEnhanced === '1') return;
  cardEl.dataset.workspaceEnhanced = '1';

  const existingAudioCtrlPanel = cardEl.querySelector('#audioControlPanel' + monitorId);
  if (existingAudioCtrlPanel) existingAudioCtrlPanel.remove();

  const monitorName = monitorObj.name || ('Monitor ' + monitorId);

  const cardHeader = document.createElement('div');
  cardHeader.className = 'workspace-card-header';
  cardHeader.innerHTML =
    '<span class="workspace-card-title" title="' + escapeHtml(monitorName) + '">#' + monitorId + ' ' + escapeHtml(monitorName) + '</span>' +
    '<div class="workspace-card-controls">' +
      '<input type="checkbox" id="wsArchiveChk' + monitorId + '" data-on-change-this="wsCardArchiveChkChange" class="form-check-input m-0 workspace-archive-chk' + (workspaceState.pageMode === 'archive' ? '' : ' hidden') + '" data-mid="' + monitorId + '" title="Archive sync" checked/>' +
      '<button type="button" id="btnWsPlay' + monitorId + '" data-on-click-this="wsCardPlayClick" class="workspace-card-btn btn-ws-play" data-mid="' + monitorId + '" title="Play / Stop"><i class="material-icons">play_arrow</i></button>' +
      '<span id="volumeControls' + monitorId + '" class="workspace-volume-wrap disabled volume">' +
        '<span class="workspace-volume-popup"><div id="volumeSlider' + monitorId + '" data-volume="50" data-muted="true" class="volumeSlider noUi-horizontal noUi-base noUi-round"></div></span>' +
        '<button type="button" id="btnWsMute' + monitorId + '" data-on-click-this="wsCardMuteClick" class="workspace-card-btn btn-ws-mute" data-mid="' + monitorId + '" title="Mute / Unmute"><i id="controlMute' + monitorId + '" class="audio-control-mute material-icons"></i></button>' +
      '</span>' +
      '<button type="button" id="btnWsForceAlarm' + monitorId + '" data-on-click-this="wsCardAlarmClick" class="workspace-card-btn btn-force-alarm" data-mid="' + monitorId + '" title="Force Alarm"><i class="material-icons">notifications_active</i></button>' +
      '<button type="button" id="btnWsOpenEvent' + monitorId + '" data-on-click-this="wsCardOpenEventClick" class="workspace-card-btn btn-ws-open-event" data-mid="' + monitorId + '" title="Open Event" disabled><i class="material-icons">open_in_new</i></button>' +
      '<button type="button" id="btnWsInfo' + monitorId + '" data-on-click-this="wsCardInfoClick" class="workspace-card-btn btn-ws-info" data-mid="' + monitorId + '" title="Info"><i class="material-icons">info_outline</i></button>' +
    '</div>';

  const bodyWrap = document.createElement('div');
  bodyWrap.className = 'workspace-card-body';

  const videoArea = document.createElement('div');
  videoArea.className = 'workspace-video-area';

  while (cardEl.firstChild) {
    const childNode = cardEl.firstChild;
    if (childNode.classList) {
      childNode.classList.remove('grid-stack-item-content');
    }
    videoArea.appendChild(childNode);
  }


  const triggerBadge = document.createElement('div');
  triggerBadge.id = 'wsTriggerBadge' + monitorId;
  triggerBadge.className = 'workspace-trigger-badge';
  const imageFeedEl = videoArea.querySelector('#imageFeed' + monitorId) || videoArea;
  imageFeedEl.appendChild(triggerBadge);

  const statsPanel = document.createElement('aside');
  statsPanel.id = 'wsStatsPanel' + monitorId;
  statsPanel.className = 'workspace-stats-panel';
  statsPanel.innerHTML =
    '<div class="workspace-stats-counters">' +
      '<a class="workspace-stat-box" href="' + buildZmEventsFilterUrl([{attr: 'Monitor', op: '=', val: monitorId}, {cnj: 'and', attr: 'StartDateTime', op: '>=', relSec: -3600}]) + '" data-rel-sec="-3600" data-mid="' + monitorId + '" target="_blank"><span class="workspace-stat-label">1h</span><span class="workspace-stat-value" id="wsStatHour' + monitorId + '">0</span></a>' +
      '<a class="workspace-stat-box" href="' + buildZmEventsFilterUrl([{attr: 'Monitor', op: '=', val: monitorId}, {cnj: 'and', attr: 'StartDateTime', op: '>=', relSec: -86400}]) + '" data-rel-sec="-86400" data-mid="' + monitorId + '" target="_blank"><span class="workspace-stat-label">24h</span><span class="workspace-stat-value" id="wsStatDay' + monitorId + '">0</span></a>' +
      '<a class="workspace-stat-box" href="' + buildZmEventsFilterUrl([{attr: 'Monitor', op: '=', val: monitorId}, {cnj: 'and', attr: 'StartDateTime', op: '>=', relSec: -604800}]) + '" data-rel-sec="-604800" data-mid="' + monitorId + '" target="_blank"><span class="workspace-stat-label">7d</span><span class="workspace-stat-value" id="wsStatWeek' + monitorId + '">0</span></a>' +
      '<a class="workspace-stat-box" href="' + buildZmEventsFilterUrl([{attr: 'Monitor', op: '=', val: monitorId}]) + '" target="_blank"><span class="workspace-stat-label">All</span><span class="workspace-stat-value" id="wsStatTotal' + monitorId + '">0</span></a>' +
    '</div>' +
    '<div class="workspace-triggers-title">' + escapeHtml((workspaceConfig.i18n && workspaceConfig.i18n.triggersZones) || 'Triggers / Zones') + '</div>' +
    '<ul class="workspace-triggers-list" id="wsTriggersList' + monitorId + '"></ul>' +
    '<div class="workspace-hourly-header">' +
      '<span class="workspace-triggers-title">' + escapeHtml((workspaceConfig.i18n && workspaceConfig.i18n.activity24h) || '24h Activity') + '</span>' +
      '<span class="workspace-hourly-max" id="wsHourlyMax' + monitorId + '">0</span>' +
    '</div>' +
    '<div class="workspace-hourly-chart" id="wsHourlyChart' + monitorId + '"></div>' +
    '<div class="workspace-hourly-axis">' +
      '<span>-24' + escapeHtml((workspaceConfig.i18n && workspaceConfig.i18n.hourShort) || 'h') + '</span>' +
      '<span>-16' + escapeHtml((workspaceConfig.i18n && workspaceConfig.i18n.hourShort) || 'h') + '</span>' +
      '<span>-8' + escapeHtml((workspaceConfig.i18n && workspaceConfig.i18n.hourShort) || 'h') + '</span>' +
      '<span>' + escapeHtml((workspaceConfig.i18n && workspaceConfig.i18n.now) || 'Now') + '</span>' +
    '</div>';

  const gsContent = document.createElement('div');
  gsContent.className = 'grid-stack-item-content';
  const initFeedEl = document.getElementById('imageFeed' + monitorId);
  if (initFeedEl && monitorObj.width > 0 && monitorObj.height > 0) {
    initFeedEl.style.aspectRatio = monitorObj.width + ' / ' + monitorObj.height;
  }
  applyWhatDisplayToMonitor(monitorObj);
  const cardShell = document.createElement('div');
  cardShell.className = 'workspace-card-shell';
  bodyWrap.appendChild(videoArea);
  bodyWrap.appendChild(statsPanel);
  cardShell.appendChild(cardHeader);
  cardShell.appendChild(bodyWrap);
  gsContent.appendChild(cardShell);
  cardEl.appendChild(gsContent);

  const cardControlsEl = cardHeader.querySelector('.workspace-card-controls');
  if (cardControlsEl) {
    let ratioCtrl = cardEl.querySelector('#ratioControl' + monitorId);
    if (!ratioCtrl) {
      ratioCtrl = document.createElement('div');
      ratioCtrl.id = 'ratioControl' + monitorId;
      ratioCtrl.className = 'ratioControl';
      const createdSel = document.createElement('select');
      createdSel.name = 'ratio' + monitorId;
      createdSel.id = 'ratio' + monitorId;
      createdSel.className = 'select-ratio';
      createdSel.setAttribute('data-on-change', 'changeRatio');
      ratioCtrl.appendChild(createdSel);
    }
    ratioCtrl.classList.remove('hidden');
    const ratioSel = ratioCtrl.querySelector('select');
    if (ratioSel) {
      ratioSel.classList.add('form-select', 'form-select-sm', 'workspace-card-ratio');
      if (ratioSel.options.length === 0 && typeof buildRatioSelect === 'function') {
        buildRatioSelect(ratioSel);
      }
      if (!ratioSel.dataset.wsRatioBound) {
        ratioSel.dataset.wsRatioBound = '1';
        ratioSel.addEventListener('change', changeRatio);
      }
    }
    cardControlsEl.insertBefore(ratioCtrl, cardControlsEl.firstChild);
  }


  workspaceState.archiveSelected.add(monitorId);
  bindCardControlEvents(monitorId, cardEl, monitorObj);
}

function bindCardControlEvents(monitorId) {
  const initialCardSlider = document.getElementById('volumeSlider' + monitorId);
  if (initialCardSlider && !initialCardSlider.noUiSlider && typeof createVolumeSlider === 'function') {
    createVolumeSlider(initialCardSlider);
    if (typeof changeStateIconMute === 'function') changeStateIconMute(monitorId, 'off');
    if (typeof changeVolumeSlider === 'function') changeVolumeSlider(monitorId, 'off');
    if (typeof setVolumeControlsEnabled === 'function') setVolumeControlsEnabled(monitorId, false);
  }
  if (typeof dataOnClickThis === 'function') dataOnClickThis();
  if (typeof dataOnChangeThis === 'function') dataOnChangeThis();
}
function wsCardPlayClick(btnEl) {
  const mid = parseInt(btnEl.getAttribute('data-mid'), 10);
  const monObj = monitors.find((m) => m && parseInt(m.id, 10) === mid);
  if (monObj) toggleSingleMonitorStream(mid, monObj);
}
function wsCardMuteClick(btnEl, evt) {
  const mid = parseInt(btnEl.getAttribute('data-mid'), 10);
  if ((!evt || evt.target === btnEl) && typeof controlMute === 'function') controlMute(mid);
}
function wsCardAlarmClick(btnEl) {
  triggerForceAlarm(parseInt(btnEl.getAttribute('data-mid'), 10), btnEl);
}
function wsCardOpenEventClick(btnEl) {
  const eid = parseInt(btnEl.dataset.eid || '0', 10);
  if (eid > 0) window.open('?view=event&eid=' + eid, '_blank');
}
function wsCardInfoClick(btnEl) {
  const mid = parseInt(btnEl.getAttribute('data-mid'), 10);
  const cardEl = document.getElementById('m' + mid);
  if (!cardEl) return;
  const isOpen = cardEl.classList.toggle('stats-open');
  btnEl.classList.toggle('is-active', isOpen);
  if (isOpen) fetchWorkspaceStats([mid]);
}
function wsCardArchiveChkChange(chkEl) {
  const mid = parseInt(chkEl.getAttribute('data-mid'), 10);
  if (chkEl.checked) workspaceState.archiveSelected.add(mid);
  else workspaceState.archiveSelected.delete(mid);
  if (workspaceState.pageMode === 'archive') syncArchiveToTimestamp(workspaceState.archiveTimestamp, true);
}
function wsToggleToolbarClick(btnEl) {
  const nextCollapsed = !document.body.classList.contains('ws-toolbar-collapsed');
  setCookie('zmWorkspaceToolbarCollapsed', nextCollapsed ? '1' : '0');
  document.body.classList.toggle('ws-toolbar-collapsed', nextCollapsed);
  const icon = btnEl ? btnEl.querySelector('.material-icons') : null;
  if (icon) icon.textContent = 'expand_less';
}
function wsPlayAllClick() {
  if (workspaceState.pageMode === 'archive') return;
  startAllVisibleMonitors();
  updatePauseAllButtonUI();
}
function wsStopAllClick() {
  if (workspaceState.pageMode === 'archive') return;
  stopAllMonitorsClean();
  updatePauseAllButtonUI();
}
function wsAutoStartToggleClick(btnEl) {
  workspaceState.autoStart = !workspaceState.autoStart;
  setCookie('zmWorkspaceAutoStart', workspaceState.autoStart ? '1' : '0');
  btnEl.classList.toggle('btn-primary', workspaceState.autoStart);
  btnEl.classList.toggle('btn-outline-secondary', !workspaceState.autoStart);
  const icon = btnEl.querySelector('.material-icons');
  if (icon) icon.textContent = workspaceState.autoStart ? 'autoplay' : 'motion_photos_paused';
}
function wsMuteAllClick() {
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const monitorObj = monitors[idx];
    const monitorId = parseInt(monitorObj.id, 10);
    monitorObj.controlMute('on');
    const cardEl = document.getElementById('m' + monitorId);
    if (cardEl) {
      const cardMuteBtn = cardEl.querySelector('.btn-ws-mute');
      const icon = cardMuteBtn ? cardMuteBtn.querySelector('.material-icons') : null;
      if (icon) icon.textContent = 'volume_off';
      if (cardMuteBtn) cardMuteBtn.classList.remove('is-active');
    }
  }
}
function updateCardPlayButton(monitorId, isRunning) {
  const cardEl = document.getElementById('m' + monitorId);
  if (!cardEl) return;
  const playBtn = cardEl.querySelector('.btn-ws-play');
  if (!playBtn) return;
  const icon = playBtn.querySelector('.material-icons');
  cardEl.classList.toggle('is-streaming', isRunning);
  playBtn.classList.toggle('is-active', isRunning);
  if (icon) {
    icon.textContent = isRunning ? 'stop' : 'play_arrow';
  }
  if (!isRunning) syncAlarmVisualState();
  updatePauseAllButtonUI();
}

function showStaticIdleSnapshot(monitorObj) {
  if (!monitorObj || typeof monitorObj.writeTextInfoBlock !== 'function') return;
  if (!monitorObj._origSetSrcInfoBlock && typeof monitorObj.setSrcInfoBlock === 'function') {
    monitorObj._origSetSrcInfoBlock = monitorObj.setSrcInfoBlock.bind(monitorObj);
  }
  if (monitorObj._origSetSrcInfoBlock) {
    monitorObj.setSrcInfoBlock = monitorObj._origSetSrcInfoBlock;
  }
  const stoppedTxt = (typeof translate !== 'undefined' && translate['Stopped']) ? translate['Stopped'] : 'Stopped';
  monitorObj.writeTextInfoBlock(stoppedTxt, {showImg: true});
  // Freeze setSrcInfoBlock while idle so background timers never blank stream.src = ''
  monitorObj.setSrcInfoBlock = function noopIdleSetSrc() {
    return null;
  };
}

function restoreLiveInfoBlock(monitorObj) {
  if (monitorObj && monitorObj._origSetSrcInfoBlock) {
    monitorObj.setSrcInfoBlock = monitorObj._origSetSrcInfoBlock;
  }
}
function toggleSingleMonitorStream(monitorId, monitorObj) {
  if (workspaceState.pageMode === 'archive') return;
  const isCurrentlyRunning = Boolean(monitorObj.started);
  if (isCurrentlyRunning) {
    workspaceState.manualStarted.set(monitorId, false);
    restoreLiveInfoBlock(monitorObj);
    monitorObj.stop({showImg: true});
    showStaticIdleSnapshot(monitorObj);
    updateCardPlayButton(monitorId, false);
  } else {
    workspaceState.manualStarted.set(monitorId, true);
    restoreLiveInfoBlock(monitorObj);
    monitorObj.start();
    updateCardPlayButton(monitorId, true);
  }
}


function triggerForceAlarm(monitorId, alarmBtn) {
  const isActive = alarmBtn.classList.contains('is-triggered');
  const command = isActive ? 'cancelForcedAlarm' : 'forceAlarm';
  const reqUrl = (typeof zmAuth !== 'undefined' && typeof zmAuth.appendTo === 'function')
    ? zmAuth.appendTo(thisUrl)
    : thisUrl;
  $j.ajax({
    url: reqUrl,
    xhrFields: {withCredentials: true},
    data: {
      view: 'request',
      request: 'alarm',
      command: command,
      id: monitorId,
    },
    dataType: 'json',
  }).done(function onForceAlarmDone(resp) {
    if (resp && resp.result === 'Ok') {
      alarmBtn.classList.toggle('is-triggered', !isActive);
      const badgeEl = document.getElementById('wsTriggerBadge' + monitorId);
      const cardEl = document.getElementById('m' + monitorId);
      const monFrame = document.getElementById('monitor' + monitorId);
      if (isActive) {
        const parts = badgeEl
          ? badgeEl.textContent.split(';').map((part) => part.trim().replace(/:\s*$/, '')).filter((part) => part && part !== 'Forced Web')
          : [];
        if (badgeEl) badgeEl.textContent = parts.join('; ');
        if (parts.length === 0) {
          if (cardEl) cardEl.classList.remove('is-alarm');
          if (monFrame) monFrame.classList.remove('alarm');
        }
        fetchWorkspaceStats([monitorId]);
      } else {
        if (badgeEl) badgeEl.textContent = 'Forced Web';
        if (cardEl) cardEl.classList.add('is-alarm');
        if (monFrame) monFrame.classList.add('alarm');
      }
      setTimeout(function refreshAfterAlarmToggle() {
        fetchWorkspaceStats([monitorId]);
      }, 800);
    }
  });
}

let alarmSyncQueued = false;
function scheduleAlarmVisualSync() {
  if (alarmSyncQueued) return;
  alarmSyncQueued = true;
  requestAnimationFrame(function runQueuedAlarmSync() {
    alarmSyncQueued = false;
    syncAlarmVisualState();
  });
}
const stateAlarmObserver = (typeof window.MutationObserver === 'function')
  ? new window.MutationObserver(scheduleAlarmVisualSync)
  : null;
function initStateAlarmObservers() {
  if (!stateAlarmObserver) return;
  stateAlarmObserver.disconnect();
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const stateValEl = document.getElementById('stateValue' + parseInt(monitors[idx].id, 10));
    if (stateValEl) stateAlarmObserver.observe(stateValEl, {attributes: true, attributeFilter: ['class']});
  }
}
function syncAlarmVisualState() {
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const m = monitors[idx];
    if (!m || typeof m.volumeControlsHandler !== 'function') continue;
    const vcEl = document.getElementById('volumeControls' + m.id);
    if (vcEl && workspaceState.pageMode !== 'archive') {
      const shouldEnable = Boolean(m.started && m.audioTrack);
      const isDisabled = vcEl.classList.contains('disabled');
      if (shouldEnable && isDisabled) {
        m.volumeControlsHandler('enable');
      } else if (!shouldEnable && !isDisabled && !m.started) {
        m.volumeControlsHandler('disable');
      }
    }
  }
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const monitorObj = monitors[idx];
    const monitorId = parseInt(monitorObj.id, 10);
    const monitorFrame = document.getElementById('monitor' + monitorId);
    const cardEl = document.getElementById('m' + monitorId);
    if (!monitorFrame || !cardEl) continue;

    const stateValEl = document.getElementById('stateValue' + monitorId);
    const isRunningNow = Boolean(monitorObj.started && workspaceState.manualStarted.get(monitorId) !== false);
    if (!isRunningNow) {
      monitorFrame.classList.remove('alarm', 'alert');
      if (stateValEl) {
        if (stateValEl.classList.contains('alarm') || stateValEl.classList.contains('alert')) {
          stateValEl.classList.remove('alarm', 'alert');
        }
        if (stateValEl.textContent.trim() !== stateStrings[STATE_IDLE] && stateValEl.textContent.trim() !== '') {
          stateValEl.textContent = stateStrings[STATE_IDLE];
        }
      }
    }
    const isAlarm = isRunningNow && Boolean(
      monitorFrame.classList.contains('alarm') ||
      (stateValEl && stateValEl.classList.contains('alarm'))
    );
    const isAlert = isRunningNow && Boolean(
      monitorFrame.classList.contains('alert') ||
      (stateValEl && stateValEl.classList.contains('alert'))
    );
    const wasAlarm = cardEl.classList.contains('is-alarm');
    cardEl.classList.toggle('is-alarm', isAlarm);
    cardEl.classList.toggle('is-alert', !isAlarm && isAlert);
    const badgeEl = document.getElementById('wsTriggerBadge' + monitorId);
    if (!isAlarm) {
      if (badgeEl) badgeEl.textContent = '';
    } else if (!wasAlarm || (badgeEl && !badgeEl.textContent.trim())) {
      fetchWorkspaceStats([monitorId]);
    }
  }
}

function escapeHtml(rawStr) {
  return String(rawStr)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
}

function formatZmDateTime(unixSec) {
  const d = new Date(unixSec * 1000);
  const pad = (n) => String(n).padStart(2, '0');
  return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) +
    ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
}

function buildZmEventsFilterUrl(terms) {
  const resolvedTerms = terms.map((t) => {
    if (typeof t.relSec === 'number') {
      const nowSec = Math.floor(Date.now() / 1000);
      return Object.assign({}, t, {val: formatZmDateTime(nowSec + t.relSec)});
    }
    return t;
  });
  if (typeof filterTermsQueryString === 'function') {
    return '?view=events' + filterTermsQueryString(resolvedTerms);
  }
  const params = ['view=events'];
  resolvedTerms.forEach((t, idx) => {
    params.push('filter%5BQuery%5D%5Bterms%5D%5B' + idx + '%5D%5Bcnj%5D=' + encodeURIComponent(t.cnj || 'and'));
    params.push('filter%5BQuery%5D%5Bterms%5D%5B' + idx + '%5D%5Battr%5D=' + encodeURIComponent(t.attr));
    params.push('filter%5BQuery%5D%5Bterms%5D%5B' + idx + '%5D%5Bop%5D=' + encodeURIComponent(t.op));
    params.push('filter%5BQuery%5D%5Bterms%5D%5B' + idx + '%5D%5Bval%5D=' + encodeURIComponent(t.val));
  });
  params.push('filter%5BQuery%5D%5Bsort_asc%5D=0');
  params.push('filter%5BQuery%5D%5Bsort_field%5D=StartDateTime');
  params.push('sort_field=StartDateTime');
  params.push('sort_asc=0');
  return '?' + params.join('&');
}
function fetchWorkspaceStats(specificIds = null) {
  const ids = specificIds || monitors.map((item) => parseInt(item.id, 10));
  if (!ids.length) return;

  $j.getJSON(thisUrl + '?view=request&request=workspace_stats', {'monitor_ids[]': ids})
      .done(function onStatsLoaded(response) {
        if (!response || !response.stats) return;
        for (const [rawId, info] of Object.entries(response.stats)) {
          const monitorId = parseInt(rawId, 10);
          const hourEl = document.getElementById('wsStatHour' + monitorId);
          const dayEl = document.getElementById('wsStatDay' + monitorId);
          const weekEl = document.getElementById('wsStatWeek' + monitorId);
          const totalEl = document.getElementById('wsStatTotal' + monitorId);
          if (hourEl) hourEl.textContent = info.hour;
          if (dayEl) dayEl.textContent = info.day;
          if (weekEl) weekEl.textContent = info.week;
          if (totalEl) totalEl.textContent = info.total;

          const triggersListEl = document.getElementById('wsTriggersList' + monitorId);
          if (triggersListEl && Array.isArray(info.triggers)) {
            triggersListEl.innerHTML = info.triggers.map((trig) =>
              '<li class="workspace-trigger-item">' +
                '<a class="workspace-trigger-link" href="?view=event&amp;eid=' + parseInt(trig.id, 10) + '" target="_blank" title="' + escapeHtml(trig.source) + '">' +
                  '<span class="workspace-trigger-source">' + escapeHtml(trig.source) + '</span>' +
                  '<span class="workspace-trigger-time">' + escapeHtml(trig.time) + '</span>' +
                '</a>' +
              '</li>'
            ).join('');
          }

          const maxEl = document.getElementById('wsHourlyMax' + monitorId);
          const chartEl = document.getElementById('wsHourlyChart' + monitorId);
          const t = workspaceConfig.i18n || {};
          const hLbl = t.hourShort || 'h';
          const mLbl = t.minShort || 'm';
          const sLbl = t.secShort || 's';
          const maxLbl = (t.maxShort || 'max').toLowerCase();
          if (maxEl) {
            maxEl.textContent = maxLbl + ' ' + (info.maxHourly || 0) + '/' + hLbl;
          }
          if (chartEl && Array.isArray(info.hourly)) {
            const peak = Math.max(1, parseInt(info.maxHourly, 10) || 0);
            chartEl.innerHTML = info.hourly.map((slot) => {
              const tot = parseInt(slot.total, 10) || 0;
              const almFrames = parseInt(slot.alarmFrames, 10) || 0;
              const rawAlmPct = parseInt(slot.alarmPct, 10) || 0;
              const durSec = parseInt(slot.durationSec, 10) || 0;
              const totPct = tot > 0 ? Math.max(8, Math.round((tot / peak) * 100)) : 0;
              const almPct = (tot > 0 && almFrames > 0) ? Math.max(8, Math.min(100, rawAlmPct)) : 0;
              const durMin = Math.floor(durSec / 60);
              const durRem = durSec % 60;
              const durText = durMin > 0 ? (durMin + mLbl + ' ' + durRem + sLbl) : (durRem + sLbl);
              const eventsUrl = '?view=events'
                + '&filter[Query][terms][0][attr]=Monitor&filter[Query][terms][0][op]=%3D&filter[Query][terms][0][val]=' + monitorId
                + '&filter[Query][terms][1][cnj]=and&filter[Query][terms][1][attr]=StartDateTime&filter[Query][terms][1][op]=%3E%3D&filter[Query][terms][1][val]=' + encodeURIComponent(slot.start)
                + '&filter[Query][terms][2][cnj]=and&filter[Query][terms][2][attr]=StartDateTime&filter[Query][terms][2][op]=%3C%3D&filter[Query][terms][2][val]=' + encodeURIComponent(slot.end) + '&filter[Query][sort_asc]=0&filter[Query][sort_field]=StartDateTime&filter[Query][skip_locked]=&filter[Query][limit]=0';
              const tip = escapeHtml(
                  slot.label + ': ' + tot + ' ' + (t.eventsWord || 'events') + ' (' + durText + '), ' +
                (t.alarmWord || 'alarm') + ' ' + rawAlmPct + '% (' + almFrames + ' ' + (t.framesWord || 'frames') + ')'
              );
              return '<a class="ws-hbar-col' + (tot === 0 ? ' is-empty' : '') + '" href="' + eventsUrl + '" target="_blank" title="' + tip + '">' +
                '<span class="ws-hbar-total" style="height:' + totPct + '%">' +
                  (almPct > 0 ? '<span class="ws-hbar-alarm" style="height:' + almPct + '%"></span>' : '') +
                '</span>' +
              '</a>';
            }).join('');
          }

          const badgeEl = document.getElementById('wsTriggerBadge' + monitorId);
          const cardEl = document.getElementById('m' + monitorId);
          const monFrame = document.getElementById('monitor' + monitorId);
          const stateValEl = document.getElementById('stateValue' + monitorId);
          const inAlarm = Boolean(
            (cardEl && cardEl.classList.contains('is-alarm')) ||
            (monFrame && monFrame.classList.contains('alarm')) ||
            (stateValEl && stateValEl.classList.contains('alarm'))
          );
          if (badgeEl) {
            const forceBtn = cardEl ? cardEl.querySelector('.btn-force-alarm') : null;
            const forceActive = Boolean(forceBtn && forceBtn.classList.contains('is-triggered'));
            if (inAlarm && Array.isArray(info.triggers) && info.triggers.length > 0) {
              const rawSource = String(info.triggers[0].source || info.triggers[0].cause || '').replace(/:\s*$/, '');
              const cleanParts = rawSource.split(';').map((part) => part.trim().replace(/:\s*$/, '')).filter((part) => part && (forceActive || part !== 'Forced Web'));
              badgeEl.textContent = cleanParts.join('; ');
            } else if (!inAlarm) {
              badgeEl.textContent = '';
            }
          }
        }
        syncAlarmVisualState();
      });
}

function shouldMonitorRun(monitorObj) {
  if (workspaceState.pageMode === 'archive') return false;
  const monitorId = parseInt(monitorObj.id, 10);
  if (workspaceState.manualStarted.has(monitorId)) {
    return workspaceState.manualStarted.get(monitorId) === true;
  }
  return workspaceState.autoStart || workspaceState.allStarted;
}

function startVisibleMonitors() {
  if (workspaceState.pageMode === 'archive') return;
  startWebSiteRefresh();
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const monitorObj = monitors[idx];
    const monitorId = parseInt(monitorObj.id, 10);
    const isVisible = isElementReallyVisible(document.getElementById('m' + monitorId));
    if (isVisible && shouldMonitorRun(monitorObj) && !monitorObj.started) {
      monitorObj.start();
      updateCardPlayButton(monitorId, true);
    }
  }
}

function startMonitors() {
  if (workspaceState.pageMode === 'archive') {
    for (let i = 0; i < monitors.length; i++) monitors[i].setup_onclick(handleClick);
    return;
  }
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const monitorObj = monitors[idx];
    const monitorId = parseInt(monitorObj.id, 10);
    const isVisible = isElementReallyVisible(document.getElementById('m' + monitorId));
    if (isVisible && shouldMonitorRun(monitorObj)) {
      monitorObj.start();
      updateCardPlayButton(monitorId, true);
    } else {
      updateCardPlayButton(monitorId, false);
    }
    monitorObj.setup_onclick(handleClick);
  }
  startWebSiteRefresh();
}

function stopAllMonitorsClean() {
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const monitorObj = monitors[idx];
    const monitorId = parseInt(monitorObj.id, 10);
    workspaceState.manualStarted.set(monitorId, false);
    if (monitorObj.started) {
      restoreLiveInfoBlock(monitorObj);
      monitorObj.stop({showImg: true});
    }
    showStaticIdleSnapshot(monitorObj);
    updateCardPlayButton(monitorId, false);
  }
  workspaceState.allStarted = false;
}

function startAllVisibleMonitors() {
  workspaceState.allStarted = true;
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const monitorObj = monitors[idx];
    const monitorId = parseInt(monitorObj.id, 10);
    workspaceState.manualStarted.set(monitorId, true);
    const isVisible = isElementReallyVisible(document.getElementById('m' + monitorId));
    if (isVisible && !monitorObj.started) {
      monitorObj.start();
    }
    updateCardPlayButton(monitorId, isVisible);
  }
}

function updatePauseAllButtonUI() {
  const playBtn = document.getElementById('playAllBtn');
  const stopBtn = document.getElementById('stopAllBtn');
  const totalCount = monitors.length;
  const runningCount = monitors.filter((item) => {
    if (!item) return false;
    const monitorId = parseInt(item.id, 10);
    return Boolean(item.started || workspaceState.manualStarted.get(monitorId));
  }).length;
  if (playBtn) playBtn.disabled = (totalCount === 0 || runningCount >= totalCount);
  if (stopBtn) stopBtn.disabled = (runningCount === 0);
}

function setupGlobalHeaderControls() {
  const modeSelect = document.getElementById('workspaceMode');
  if (modeSelect && !modeSelect.dataset.wsBound) {
    modeSelect.dataset.wsBound = '1';
    modeSelect.addEventListener('change', changeWorkspaceMode);
  }
  const statsSelect = document.getElementById('statsDisplayMode');
  if (statsSelect && !statsSelect.dataset.wsBound) {
    statsSelect.dataset.wsBound = '1';
    statsSelect.addEventListener('change', changeStatsDisplayMode);
  }
  const filterCanvas = document.getElementById('filterCanvas');
  const filterForm = filterCanvas ? filterCanvas.querySelector('form') : null;
  let filterFetchSeq = 0;

  function syncWorkspaceFilterCookies() {
    if (!filterForm || typeof monitorFilterOnChange !== 'function') return;
    const formCtrl = filterForm.querySelector('select[name], input[name]');
    if (formCtrl) {
      monitorFilterOnChange(formCtrl);
    }
  }

  window.refreshWorkspaceMonitorsAjax = applyWorkspaceFilterAjax;
  function applyWorkspaceFilterAjax() {
    syncWorkspaceFilterCookies();
    const seq = ++filterFetchSeq;

    fetch('?view=workspace', {
      credentials: 'same-origin',
      headers: {'X-Requested-With': 'XMLHttpRequest'},
    })
        .then((resp) => resp.text())
        .then((html) => {
          if (seq !== filterFetchSeq) return;
          const parser = new DOMParser();
          const doc = parser.parseFromString(html, 'text/html');
          const newMonitorsEl = doc.getElementById('monitors');
          const curMonitorsEl = document.getElementById('monitors');
          if (!newMonitorsEl || !curMonitorsEl) return;

          let newMonitorData = [];
          const monMatch = html.match(/var monitorData\s*=\s*(\[[\s\S]*?\]);/);
          if (monMatch && monMatch[1]) {
            try {
              newMonitorData = JSON.parse(monMatch[1]);
            } catch {
              console.warn('Failed to parse updated monitorData:', e);
              return;
            }
          }

          const newIds = new Set(newMonitorData.map((d) => parseInt(d.id, 10)));
          const existingMap = new Map();
          monitors.forEach((m) => {
            if (m) existingMap.set(parseInt(m.id, 10), m);
          });

          // 1. Remove only monitors that are no longer in the filtered list
          for (let idx = monitors.length - 1; idx >= 0; idx--) {
            const m = monitors[idx];
            if (!m) continue;
            const mid = parseInt(m.id, 10);
            if (!newIds.has(mid)) {
              const oldStream = getStream(mid);
              if (oldStream && typeof observerMontage !== 'undefined') {
                try {
                  observerMontage.unobserve(oldStream);
                } catch {}
              }
              try {
                m.kill();
              } catch {}
              const oldCard = document.getElementById('m' + mid);
              if (oldCard) {
                if (objGridStack && oldCard.gridstackNode) {
                  try {
                    objGridStack.removeWidget(oldCard, false);
                  } catch {}
                }
                oldCard.remove();
              }
              delete movableMonitorData[mid];
              if (typeof workspaceConfig !== 'undefined' && workspaceConfig.stillMap) {
                delete workspaceConfig.stillMap[mid];
              }
            }
          }

          // Parse new stillMap from server workspaceConfig and merge newly added monitors into workspaceConfig.stillMap
          let parsedStillMap = {};
          const sm = html.match(/stillMap\s*:\s*(\{[\s\S]*?\})\s*,/);
          if (sm && sm[1]) {
            try {
              parsedStillMap = JSON.parse(sm[1]);
            } catch {}
          }
          if (typeof workspaceConfig !== 'undefined') {
            if (!workspaceConfig.stillMap || Array.isArray(workspaceConfig.stillMap)) {
              workspaceConfig.stillMap = {};
            }
            for (let idx = 0; idx < newMonitorData.length; idx++) {
              const dItem = newMonitorData[idx];
              const mId = parseInt(dItem.id, 10);
              if (!workspaceConfig.stillMap[mId]) {
                workspaceConfig.stillMap[mId] = parsedStillMap[mId] || dItem.url_to_snapshot || '';
              }
            }
          }

          const preservedHeights = new Map();
          existingMap.forEach((mObj, mId) => {
            const cEl = document.getElementById('m' + mId);
            if (cEl && cEl.offsetHeight > 40) {
              preservedHeights.set(mId, cEl.offsetHeight);
              cEl.style.minHeight = cEl.offsetHeight + 'px';
            }
          });

          if (objGridStack) {
            try {
              objGridStack.destroy(false);
            } catch {}
            objGridStack = null;
          }

          // 2. Rebuild ordered monitors list, keeping existing streams alive & adding only new ones
          monitorData = newMonitorData;
          const nextMonitors = [];
          const addedMonitorIds = [];
          const arrRatioMonitors = [];

          for (let idx = 0; idx < monitorData.length; idx++) {
            const dataItem = monitorData[idx];
            const mid = parseInt(dataItem.id, 10);
            let monitorObj = existingMap.get(mid);

            if (monitorObj) {
              nextMonitors.push(monitorObj);
            } else {
              const fetchedCard = doc.getElementById('m' + mid);
              if (!fetchedCard) continue;
              const importedCard = document.importNode(fetchedCard, true);
              curMonitorsEl.appendChild(importedCard);

              monitorObj = setupMonitorCardItem(dataItem, importedCard, {initPanZoom: false, initIdleSnapshot: true});
              if (!monitorObj) continue;
              addedMonitorIds.push(mid);
              nextMonitors.push(monitorObj);
            }

            const ratioVal = monitorObj.width / monitorObj.height;
            arrRatioMonitors.push(ratioVal > 1 ? ratioVal : 1 / ratioVal);
          }

          // 3. Reorder existing DOM cards in #monitors to match server sort order
          for (let idx = 0; idx < nextMonitors.length; idx++) {
            const cardEl = document.getElementById('m' + nextMonitors[idx].id);
            if (cardEl) curMonitorsEl.appendChild(cardEl);
          }

          monitors.length = 0;
          Array.prototype.push.apply(monitors, nextMonitors);
          changedMonitors.length = 0;

          const nextAutoLayout = newMonitorsEl.getAttribute('data-auto-layout');
          if (nextAutoLayout && typeof autoLayoutName !== 'undefined') {
            autoLayoutName = nextAutoLayout;
          }
          calculateAverageMonitorsRatio(arrRatioMonitors);
          selectLayout();
          preservedHeights.forEach((h, mId) => {
            const cEl = document.getElementById('m' + mId);
            if (cEl) cEl.style.minHeight = '';
          });
          changeMonitorStatusPosition();
        observeMonitorStatusBars();

          if (typeof dataOnClick === 'function') dataOnClick();
          if (typeof dataOnClickThis === 'function') dataOnClickThis();
          if (typeof dataOnChangeThis === 'function') dataOnChangeThis();
          if (typeof zmPanZoom !== 'undefined') {
            for (let i = 0; i < addedMonitorIds.length; i++) {
              const addMid = addedMonitorIds[i];
              zmPanZoom.init({objString: '#imageFeed' + addMid + ' .zoompan'});
            }
          }
          if (typeof setupNativeStreamHoverControls === 'function') {
            setupNativeStreamHoverControls();
          }

          if (workspaceState.pageMode === 'archive') {
            if (workspaceState.archiveSelected) {
              for (const existingMid of Array.from(workspaceState.archiveSelected)) {
                if (!newIds.has(existingMid)) {
                  workspaceState.archiveSelected.delete(existingMid);
                }
              }
            }
            if (workspaceTimeline && typeof workspaceTimeline.refreshMonitors === 'function') {
              workspaceTimeline.refreshMonitors();
            }
            if (typeof archiveCache !== 'undefined') {
              archiveCache.loadedKey = '';
            }
            if (typeof syncArchiveToTimestamp === 'function') {
              syncArchiveToTimestamp(workspaceState.archiveTimestamp || Math.floor(Date.now() / 1000) - 300, true);
            }
          }

          startWebSiteRefresh();
          setTimeout(on_scroll, 100);
          initStateAlarmObservers();
  fetchWorkspaceStats();
        })
        .catch((err) => {
          console.error('Workspace AJAX filter failed:', err);
        });
  }
  if (filterForm && !filterForm.dataset.wsFilterBound) {
    filterForm.dataset.wsFilterBound = '1';

    // Prevent legacy skin.js monitorFilterOnChange() from submitting the form with GET reload
    filterForm.submit = function noopWorkspaceFilterSubmit() {};

    filterForm.addEventListener('submit', function onWorkspaceFilterSubmit(evt) {
      evt.preventDefault();
      applyWorkspaceFilterAjax();
    });

    let filterDebounceTimer = null;
    const scheduleLiveFilter = function() {
      clearTimeout(filterDebounceTimer);
      filterDebounceTimer = setTimeout(applyWorkspaceFilterAjax, 300);
    };

    filterForm.addEventListener('change', scheduleLiveFilter);
    filterForm.addEventListener('input', scheduleLiveFilter);
  }

  if (window.location.search.indexOf('MonitorId') !== -1 || window.location.search.indexOf('MonitorName') !== -1 || window.location.search.indexOf('filtering=') !== -1) {
    window.history.replaceState(null, '', '?view=workspace');
  }
}

function changeStatsDisplayMode() {
  const selectEl = document.getElementById('statsDisplayMode');
  if (!selectEl) return;
  const newMode = selectEl.value;
  workspaceState.statsMode = newMode;
  setCookie('zmWorkspaceStatsMode', newMode);
  if (monitorsContainer) {
    monitorsContainer.toggleClass('stats-side-mode', newMode === 'side');
    monitorsContainer.attr('data-stats-mode', newMode);
  }
  setTriggerChangedMonitors();
}

function changeWorkspaceMode(isInitialBoot = false) {
  const selectEl = document.getElementById('workspaceMode');
  if (!selectEl) return;
  const newMode = selectEl.value;
  workspaceState.pageMode = newMode;
  setCookie('zmWorkspaceMode', newMode);
  document.body.classList.toggle('is-archive-mode', newMode === 'archive');
  if (monitorsContainer) {
    monitorsContainer.attr('data-workspace-mode', newMode);
  }

  const timelinePanel = document.getElementById('workspaceTimelinePanel');
  const archiveChecks = document.querySelectorAll('.workspace-archive-chk');

  if (newMode === 'archive') {
    stopAllMonitorsClean();
    updatePauseAllButtonUI();
    if (timelinePanel) timelinePanel.classList.remove('hidden');
    archiveChecks.forEach((chk) => chk.classList.remove('hidden'));
    if (!isInitialBoot && typeof window.refreshWorkspaceMonitorsAjax === 'function') {
      window.refreshWorkspaceMonitorsAjax();
    } else {
      if (workspaceTimeline && typeof workspaceTimeline.refreshMonitors === 'function') {
        workspaceTimeline.refreshMonitors();
      }
      syncArchiveToTimestamp(workspaceState.archiveTimestamp, true);
    }
  } else {
    stopArchivePlayback();
    clearAllArchivePlayers();
    if (timelinePanel) timelinePanel.classList.add('hidden');
    archiveChecks.forEach((chk) => chk.classList.add('hidden'));
    if (!isInitialBoot && typeof window.refreshWorkspaceMonitorsAjax === 'function') {
      window.refreshWorkspaceMonitorsAjax();
    } else if (workspaceState.autoStart) {
      startAllVisibleMonitors();
      updatePauseAllButtonUI();
    }
  }
}

let workspaceTimeline = null;
const archiveCache = {
  events: [],
  loadedKey: '',
  didAutoJump: false,
};

function clearAllArchivePlayers() {
  document.querySelectorAll('[id^="videoFeedStream"]').forEach((el) => {
    el.querySelectorAll('video, img').forEach((media) => {
      try {
        if (typeof media.pause === 'function') media.pause();
      } catch {}
      media.removeAttribute('src');
      if (typeof media.load === 'function') media.load();
    });
    el.dataset.eid = '';
    el.innerHTML = '';
    el.classList.add('hidden');
  });
  document.querySelectorAll('[id^="monitorStatus"]').forEach((statusEl) => {
    if (statusEl.dataset.liveHtml) {
      statusEl.innerHTML = statusEl.dataset.liveHtml;
      delete statusEl.dataset.liveHtml;
    }
  });
  if (typeof zmPanZoom !== 'undefined' && panZoomEnabled) {
    zmPanZoom.init();
  }
}

function stopArchivePlayback() {
  workspaceState.archivePlaying = false;
  if (workspaceState.archiveTimer) {
    clearInterval(workspaceState.archiveTimer);
    workspaceState.archiveTimer = null;
  }
  document.querySelectorAll('[id^="videoFeedStream"] video').forEach((vid) => {
    try {
      vid.pause();
    } catch {}
  });
  let hadZms = false;
  document.querySelectorAll('[id^="videoFeedStream"]').forEach((holder) => {
    if (holder.dataset.mode === 'zms') {
      hadZms = true;
      const zmsImg = holder.querySelector('img');
      if (zmsImg) {
        zmsImg.removeAttribute('src');
      }
      holder.dataset.mode = '';
    }
  });
  if (workspaceTimeline) {
    workspaceTimeline.setPlaying(false);
  }
  if (hadZms && workspaceState.pageMode === 'archive') {
    syncArchiveToTimestamp(workspaceState.archiveTimestamp, false);
  } else {
    updateArchivePausedOverlay();
  }
}

function updateArchivePausedOverlay() {
  const pausedTxt = (workspaceConfig.i18n && workspaceConfig.i18n.pausedWord) ? workspaceConfig.i18n.pausedWord : 'Paused';
  document.querySelectorAll('[id^="videoFeedStream"]').forEach((holder) => {
    const hasActiveEvent = Boolean(holder.dataset.eid && holder.dataset.eid !== 'none');
    let badge = holder.querySelector('.workspace-archive-paused');
    if (hasActiveEvent && !workspaceState.archivePlaying) {
      if (!badge) {
        badge = document.createElement('div');
        badge.className = 'stream-info-block workspace-archive-paused';
        badge.textContent = pausedTxt;
        holder.appendChild(badge);
        if (typeof setTextSizeOnInfoBlock === 'function') {
          setTextSizeOnInfoBlock(badge);
        }
      }
    } else if (badge) {
      badge.remove();
    }
  });
}

function getWorkspaceAudioCookieNames(mode) {
  const m = (mode === 'archive') ? 'Archive' : 'Live';
  return {
    volKey: 'zmWorkspace' + m + 'Volume',
    muteKey: 'zmWorkspace' + m + 'Muted',
  };
}

function saveWorkspaceGlobalAudioCookies(mode, volPct, isMuted) {
  const keys = getWorkspaceAudioCookieNames(mode || workspaceState.pageMode);
  if (typeof volPct === 'number' && !Number.isNaN(volPct)) {
    setCookie(keys.volKey, String(Math.max(0, Math.min(100, Math.round(volPct)))));
  }
  if (typeof isMuted === 'boolean') {
    setCookie(keys.muteKey, isMuted ? 'true' : 'false');
  }
}

function restoreWorkspaceGlobalAudioFromCookies(mode) {
  const keys = getWorkspaceAudioCookieNames(mode || workspaceState.pageMode);
  const rawVol = getCookie(keys.volKey);
  const vol = (rawVol !== '' && !Number.isNaN(parseInt(rawVol, 10)))
    ? Math.max(0, Math.min(100, parseInt(rawVol, 10)))
    : 50;
  const muted = true;

  const globalSlider = (typeof getVolumeSlider === 'function') ? getVolumeSlider() : document.getElementById('volumeSlider');
  if (globalSlider) {
    globalSlider.setAttribute('data-volume', String(vol));
    globalSlider.setAttribute('data-muted', muted ? 'true' : 'false');
    if (globalSlider.noUiSlider) {
      globalSlider.noUiSlider.set(vol);
    }
  }
  const state = (muted || vol === 0) ? 'off' : 'on';
  if (typeof changeStateIconMute === 'function') {
    changeStateIconMute(null, state);
  }
  if (typeof changeVolumeSlider === 'function') {
    changeVolumeSlider(null, state);
  }
}
let wsGlobalSliderDragging = false;
let wsGlobalMuteSyncRaf = 0;
function syncGlobalVolumeMuteIndicator() {
  if (wsGlobalSliderDragging || wsGlobalMuteSyncRaf) return;
  wsGlobalMuteSyncRaf = requestAnimationFrame(() => {
    wsGlobalMuteSyncRaf = 0;
    if (wsGlobalSliderDragging) return;
    const globalControls = (typeof getVolumeControls === 'function') ? getVolumeControls() : document.getElementById('volumeControls');
    if (!globalControls || globalControls.classList.contains('disabled')) return;

    let anyUnmuted = false;
    if (typeof monitors !== 'undefined' && Array.isArray(monitors)) {
      for (let i = 0; i < monitors.length; i++) {
        const m = monitors[i];
        if (!m) continue;
        const vc = (typeof getVolumeControls === 'function') ? getVolumeControls(m.id) : null;
        if (vc && vc.classList.contains('disabled')) continue;
        const rawAv = (typeof getAVStream === 'function') ? getAVStream(m.id) : null;
        const mediaEl = (rawAv && rawAv.tagName !== 'VIDEO' && typeof rawAv.querySelector === 'function')
          ? (rawAv.querySelector('video') || rawAv)
          : rawAv;
        if (mediaEl && typeof mediaEl.muted === 'boolean' && !mediaEl.muted && mediaEl.volume > 0) {
          anyUnmuted = true;
          break;
        }
      }
    }
    const state = anyUnmuted ? 'on' : 'off';
    if (typeof changeStateIconMute === 'function') {
      changeStateIconMute(null, state);
    }
    if (typeof changeVolumeSlider === 'function') {
      changeVolumeSlider(null, state);
    }
  });
}
function syncArchiveCardMeta(monitorId, activeInfo) {
  const cardEl = document.getElementById('m' + monitorId);
  if (cardEl) {
    const evBtn = cardEl.querySelector('.btn-ws-open-event');
    if (evBtn) {
      if (activeInfo && activeInfo.eid) {
        evBtn.dataset.eid = String(activeInfo.eid);
        evBtn.disabled = false;
      } else {
        evBtn.dataset.eid = '';
        evBtn.disabled = true;
      }
    }
  }

  const statusEl = document.getElementById('monitorStatus' + monitorId);
  if (statusEl && workspaceState.pageMode === 'archive') {
    if (!statusEl.dataset.liveHtml) statusEl.dataset.liveHtml = statusEl.innerHTML;
    if (activeInfo && activeInfo.eid) {
      const d = new Date(activeInfo.start * 1000);
      const dur = Math.max(1, (activeInfo.end || activeInfo.start) - activeInfo.start);
      const causePart = activeInfo.cause ? (' · ' + activeInfo.cause) : '';
      if (!statusEl.dataset.liveHtml) statusEl.dataset.liveHtml = statusEl.innerHTML;
      statusEl.textContent = 'Event #' + activeInfo.eid + ' · ' + d.toLocaleTimeString() + ' (' + dur + 's)' + causePart;
    } else {
      if (!statusEl.dataset.liveHtml) statusEl.dataset.liveHtml = statusEl.innerHTML;
      statusEl.textContent = (workspaceConfig.i18n && workspaceConfig.i18n.noRecording) ? workspaceConfig.i18n.noRecording : 'No recording';
    }
  }

  if (!activeInfo || !activeInfo.hasMp4) {
    const feedStreamEl = document.getElementById('videoFeedStream' + monitorId);
    if (feedStreamEl) {
      feedStreamEl.audioTrack = null;
      feedStreamEl.mediaStream = null;
      feedStreamEl.audioPossible = false;
    }
    if (typeof setVolumeControlsEnabled === 'function') {
      setVolumeControlsEnabled(monitorId, false);
    }
    if (typeof updateMontageGlobalVolumeControls === 'function') {
      updateMontageGlobalVolumeControls();
    }
  }
}

function computeArchiveTileScale(monitorId, imageFeedEl) {
  const tileW = (imageFeedEl && imageFeedEl.clientWidth) ? imageFeedEl.clientWidth : 360;
  const monObj = monitors.find((m) => m && parseInt(m.id, 10) === parseInt(monitorId, 10));
  const monW = (monObj && monObj.width) ? parseInt(monObj.width, 10) : 1920;
  return Math.max(10, Math.min(100, Math.round((tileW / monW) * 100)));
}

function buildScaledStillUrl(rawUrl, targetScale) {
  if (!rawUrl) return '';
  let cleanUrl = rawUrl.replace(/([?&])(width|height)=[^&]*/g, '$1').replace(/\?&/, '?').replace(/&&+/g, '&').replace(/[?&]$/, '');
  if (typeof setUrlParam === 'function') {
    cleanUrl = setUrlParam(cleanUrl, 'scale', String(targetScale));
  }
  return (typeof zmAuth !== 'undefined' && typeof zmAuth.applyTo === 'function')
    ? zmAuth.applyTo(cleanUrl)
    : cleanUrl;
}

function refreshVisibleArchiveStillScales() {
  if (workspaceState.pageMode !== 'archive' || workspaceState.archivePlaying) return;
  workspaceState.archiveSelected.forEach((monitorId) => {
    const cardEl = document.getElementById('m' + monitorId);
    if (!cardEl || (typeof isElementReallyVisible === 'function' && !isElementReallyVisible(cardEl))) return;
    const imageFeedEl = document.getElementById('imageFeed' + monitorId);
    const feedStreamEl = document.getElementById('videoFeedStream' + monitorId);
    if (!imageFeedEl || !feedStreamEl) return;

    const baseStill = feedStreamEl.dataset.baseStillUrl || '';
    if (!baseStill) return;

    const targetScale = computeArchiveTileScale(monitorId, imageFeedEl);
    const appliedScale = parseInt(feedStreamEl.dataset.appliedScale || '0', 10);
    if (appliedScale && Math.abs(targetScale - appliedScale) < 2) return;

    const img = feedStreamEl.querySelector('img#evtStream' + monitorId + ', img.workspace-archive-empty-bg');
    if (img) {
      feedStreamEl.dataset.appliedScale = String(targetScale);
      img.src = buildScaledStillUrl(baseStill, targetScale);
    }
  });
}
function updateArchivePlayerForMonitor(monitorId, activeInfo, unixTs) {
  const imageFeedEl = document.getElementById('imageFeed' + monitorId);
  if (!imageFeedEl) return;

  const zoompanEl = imageFeedEl.querySelector('.zoompan') || imageFeedEl;
  let feedStreamEl = document.getElementById('videoFeedStream' + monitorId);
  if (!workspaceState.archiveSelected.has(monitorId)) {
    if (feedStreamEl) {
      feedStreamEl.innerHTML = '';
      feedStreamEl.dataset.eid = '';
      feedStreamEl.classList.add('hidden');
    }
    return;
  }

  if (!feedStreamEl) {
    feedStreamEl = document.createElement('div');
    feedStreamEl.id = 'videoFeedStream' + monitorId;
    feedStreamEl.className = 'workspace-archive-player';
    if (imageFeedEl.getAttribute('data-not-display-video') === 'true') {
      feedStreamEl.setAttribute('data-not-display-video', 'true');
    }
    zoompanEl.appendChild(feedStreamEl);
    feedStreamEl.addEventListener('zm:tracksReceived', () => {
      const monObj = monitors.find((m) => m && parseInt(m.id, 10) === parseInt(monitorId, 10));
      const effDisp = getEffectiveWhatDisplay(monObj || {id: monitorId});
      const allowAudioVis = (effDisp.toLowerCase().indexOf('audiovisualization') !== -1);
      if (allowAudioVis && typeof connectAudioMotion === 'function') {
        connectAudioMotion(monitorId);
        setTimeout(() => configureModernAudioMotion(monitorId), 0);
      } else {
        const amEl = document.getElementById('audioVisualization' + monitorId);
        if (amEl && typeof amEl.hide === 'function') amEl.hide();
      }
      const sliderEl = (typeof getVolumeSlider === 'function') ? getVolumeSlider(monitorId) : null;
      const curVid = feedStreamEl.querySelector('video');
      if (sliderEl && curVid && typeof createVolumeSlider === 'function') {
        const curVol = sliderEl.noUiSlider ? Math.round(parseFloat(sliderEl.noUiSlider.get())) : parseInt(sliderEl.getAttribute('data-volume') || '50', 10);
        const safeVol = Number.isNaN(curVol) ? 50 : curVol;
        const muteIconEl = (typeof getIconMute === 'function') ? getIconMute(monitorId) : null;
        const isUnmuted = muteIconEl ? (muteIconEl.textContent.trim() === 'volume_up') : !curVid.muted;
        sliderEl.setAttribute('data-volume', String(safeVol));
        sliderEl.setAttribute('data-muted', isUnmuted ? 'false' : 'true');
        if (sliderEl.noUiSlider && typeof destroyVolumeSlider === 'function') {
          destroyVolumeSlider(sliderEl);
        }
        createVolumeSlider(sliderEl, curVid);
        if (typeof changeStateIconMute === 'function') {
          changeStateIconMute(monitorId, isUnmuted ? 'on' : 'off');
        }
        if (typeof changeVolumeSlider === 'function') {
          changeVolumeSlider(monitorId, isUnmuted ? 'on' : 'off');
        }
      }
      if (typeof setVolumeControlsEnabled === 'function') {
        setVolumeControlsEnabled(monitorId, Boolean(feedStreamEl.audioPossible));
      }
      if (typeof updateMontageGlobalVolumeControls === 'function') {
        updateMontageGlobalVolumeControls();
      }
      syncGlobalVolumeMuteIndicator();
    });
  }
  feedStreamEl.classList.remove('hidden');

  if (!activeInfo) {
    if (feedStreamEl.dataset.eid !== 'none') {
      feedStreamEl.dataset.eid = 'none';
      feedStreamEl.dataset.mode = 'empty';
      const noRecTxt = (typeof workspaceConfig !== 'undefined' && workspaceConfig.i18n && workspaceConfig.i18n.noRecording)
        ? workspaceConfig.i18n.noRecording
        : 'No recording';
      const monFallback = (typeof monitors !== 'undefined') ? monitors.find((m) => m && parseInt(m.id, 10) === parseInt(monitorId, 10)) : null;
      const fallbackStill = ((typeof workspaceConfig !== 'undefined' && workspaceConfig.stillMap && workspaceConfig.stillMap[monitorId]) || (monFallback && monFallback.url_to_snapshot)) || '';
      const targetScale = computeArchiveTileScale(monitorId, imageFeedEl);
      feedStreamEl.dataset.baseStillUrl = fallbackStill;
      feedStreamEl.dataset.appliedScale = fallbackStill ? String(targetScale) : '';
      const scaledFallback = fallbackStill ? buildScaledStillUrl(fallbackStill, targetScale) : '';
      const bgImgHtml = scaledFallback
        ? '<img class="workspace-archive-empty-bg" src="' + escapeHtml(scaledFallback) + '" alt=""/>'
        : '';
      feedStreamEl.innerHTML = bgImgHtml + '<div class="stream-info-block workspace-archive-3d">' + escapeHtml(noRecTxt) + '</div>';
      const blk = feedStreamEl.querySelector('.workspace-archive-3d');
      if (blk && typeof setTextSizeOnInfoBlock === 'function') {
        setTextSizeOnInfoBlock(blk);
      }
    }
    syncArchiveCardMeta(monitorId, null);
    return;
  }
  syncArchiveCardMeta(monitorId, activeInfo);

  const eidStr = String(activeInfo.eid);

  if (!workspaceState.archivePlaying) {
    const rawStill = activeInfo.stillUrl || activeInfo.zmsUrl || '';
    const targetScale = computeArchiveTileScale(monitorId, imageFeedEl);
    const finalStill = buildScaledStillUrl(rawStill, targetScale);
    const stillKey = 'still:' + eidStr;
    feedStreamEl.dataset.baseStillUrl = rawStill;
    let img = document.getElementById('evtStream' + monitorId);
    if (!img || img.tagName !== 'IMG' || feedStreamEl.dataset.mode !== 'still') {
      feedStreamEl.dataset.eid = eidStr;
      feedStreamEl.dataset.mode = 'still';
      feedStreamEl.dataset.stillKey = stillKey;
      feedStreamEl.dataset.appliedScale = String(targetScale);
      feedStreamEl.innerHTML = '';
      img = document.createElement('img');
      img.id = 'evtStream' + monitorId;
      img.src = finalStill;
      feedStreamEl.appendChild(img);
    } else {
      const appliedScale = parseInt(feedStreamEl.dataset.appliedScale || '0', 10);
      if (feedStreamEl.dataset.stillKey !== stillKey || Math.abs(targetScale - appliedScale) >= 2) {
        feedStreamEl.dataset.eid = eidStr;
        feedStreamEl.dataset.stillKey = stillKey;
        feedStreamEl.dataset.appliedScale = String(targetScale);
        img.src = finalStill;
      }
    }
    return;
  }

  if (activeInfo.hasMp4 && activeInfo.videoUrl) {
    let vid = document.getElementById('evtStream' + monitorId);
    if (!vid || vid.tagName !== 'VIDEO' || feedStreamEl.dataset.eid !== eidStr || feedStreamEl.dataset.mode !== 'mp4') {
      feedStreamEl.dataset.eid = eidStr;
      feedStreamEl.dataset.mode = 'mp4';
      feedStreamEl.innerHTML = '';
      vid = document.createElement('video');
      vid.id = 'evtStream' + monitorId;
      vid.src = (typeof zmAuth !== 'undefined' && typeof zmAuth.applyTo === 'function')
        ? zmAuth.applyTo(activeInfo.videoUrl)
        : activeInfo.videoUrl;
      const prevMuteIcon = (typeof getIconMute === 'function') ? getIconMute(monitorId) : null;
      const prevSlider = (typeof getVolumeSlider === 'function') ? getVolumeSlider(monitorId) : null;
      const globalMuteIcon = (typeof getIconMute === 'function') ? getIconMute() : document.getElementById('controlMute');
      const globalUnmuted = globalMuteIcon ? (globalMuteIcon.textContent.trim() === 'volume_up') : false;
      const cardUnmuted = prevMuteIcon ? (prevMuteIcon.textContent.trim() === 'volume_up') : (prevSlider && prevSlider.getAttribute('data-muted') === 'false');
      const keepUnmuted = Boolean(cardUnmuted || globalUnmuted);
      const globalSlider = (typeof getVolumeSlider === 'function') ? getVolumeSlider() : document.getElementById('volumeSlider');
      const globalVol = (globalSlider && globalSlider.noUiSlider) ? parseFloat(globalSlider.noUiSlider.get()) : 50;
      const rawCardVol = (prevSlider && prevSlider.noUiSlider) ? parseFloat(prevSlider.noUiSlider.get()) : parseInt((prevSlider && prevSlider.getAttribute('data-volume')) || '50', 10);
      const keepVol = (!cardUnmuted && rawCardVol === 50 && !Number.isNaN(globalVol)) ? globalVol : rawCardVol;
      vid.volume = Math.max(0, Math.min(1, (Number.isNaN(keepVol) ? 50 : keepVol) / 100));
      vid.muted = !keepUnmuted;
      if (keepUnmuted) {
        if (typeof changeStateIconMute === 'function') changeStateIconMute(monitorId, 'on');
        if (typeof changeVolumeSlider === 'function') changeVolumeSlider(monitorId, 'on');
      }
      vid.controls = false;
      vid.removeAttribute('controls');
      vid.playsInline = true;
      vid.preload = 'auto';
      feedStreamEl.appendChild(vid);

      const badge = document.createElement('span');
      badge.className = 'workspace-archive-player-badge is-mp4';
      badge.textContent = 'MP4';
      badge.title = 'HTML5 Video (MP4)';
      feedStreamEl.appendChild(badge);
      vid.addEventListener('playing', () => {
        if (typeof getTracksFromStream === 'function') {
          getTracksFromStream(feedStreamEl);
        }
      });
      vid.addEventListener('pause', () => {
        if (typeof pauseAudioMotion === 'function') {
          pauseAudioMotion(monitorId);
        }
      });

      const startVidAtOffset = () => {
        vid.currentTime = Math.max(0, unixTs - activeInfo.start);
        vid.playbackRate = workspaceState.archiveSpeed;
        if (workspaceState.archivePlaying) {
          vid.play().catch(() => {
            if (!vid.muted) {
              vid.muted = true;
              if (typeof controlMute === 'function') {
                controlMute(monitorId, 'on');
              }
              vid.play().catch(() => {});
            }
          });
        }
      };
      if (vid.readyState >= 1) {
        startVidAtOffset();
      } else {
        vid.addEventListener('loadedmetadata', startVidAtOffset, {once: true});
      }
    } else {
      vid.playbackRate = workspaceState.archiveSpeed;
      const desiredTime = Math.max(0, unixTs - activeInfo.start);
      if (Math.abs(vid.currentTime - desiredTime) > 1.5) {
        vid.currentTime = desiredTime;
      }
      if (workspaceState.archivePlaying && vid.paused) {
        vid.play().catch(() => {});
      } else if (!workspaceState.archivePlaying && !vid.paused) {
        vid.pause();
      }
    }
  } else if (activeInfo.zmsUrl) {
    let img = document.getElementById('evtStream' + monitorId);
    if (!img || img.tagName !== 'IMG' || feedStreamEl.dataset.eid !== eidStr || feedStreamEl.dataset.mode !== 'zms') {
      feedStreamEl.dataset.eid = eidStr;
      feedStreamEl.dataset.mode = 'zms';
      feedStreamEl.innerHTML = '';
      img = document.createElement('img');
      img.id = 'evtStream' + monitorId;
      const rawZms = activeInfo.zmsUrl + '&rate=' + (workspaceState.archiveSpeed * 100);
      img.src = (typeof zmAuth !== 'undefined' && typeof zmAuth.applyTo === 'function')
        ? zmAuth.applyTo(rawZms)
        : rawZms;
      feedStreamEl.appendChild(img);

      const badge = document.createElement('span');
      badge.className = 'workspace-archive-player-badge is-zms';
      badge.textContent = 'ZMS';
      badge.title = 'ZoneMinder Streamer (ZMS)';
      feedStreamEl.appendChild(badge);
      img.addEventListener('error', () => {
        if (workspaceState.pageMode === 'archive' && workspaceState.archivePlaying) {
          feedStreamEl.dataset.eid = '';
          feedStreamEl.dataset.mode = '';
          syncArchiveToTimestamp(workspaceState.archiveTimestamp, true);
        }
      }, {once: true});
    }
  }
}
function syncArchiveToTimestamp(unixTs, forceReloadRange = false) {
  workspaceState.archiveTimestamp = unixTs;
  if (workspaceTimeline) {
    workspaceTimeline.setSelectedMonitors(workspaceState.archiveSelected);
    workspaceTimeline.setCurrentTimestamp(unixTs);
  }

  const selectedIds = Array.from(workspaceState.archiveSelected);
  if (!selectedIds.length) {
    clearAllArchivePlayers();
    return;
  }

  const winStart = workspaceTimeline ? workspaceTimeline.startTs : (unixTs - 43200);
  const winEnd = workspaceTimeline ? workspaceTimeline.endTs : (unixTs + 43200);
  const reqSeq = (archiveCache.reqSeq = (archiveCache.reqSeq || 0) + 1);
  const fetchStart = Math.min(winStart, unixTs - 86400);
  const fetchEnd = Math.max(winEnd, unixTs + 3600);
  const rangeKey = selectedIds.join(',') + ':' + fetchStart + ':' + fetchEnd;

  const needEvents = forceReloadRange || (archiveCache.loadedKey !== rangeKey);
  $j.getJSON(thisUrl + '?view=request&request=workspace_archive', {
    'monitor_ids[]': selectedIds,
    "ts": unixTs,
    "start_ts": fetchStart,
    "end_ts": fetchEnd,
    "skip_events": needEvents ? 0 : 1,
  }).done(function onArchiveDataLoaded(resp) {
    if (!resp || reqSeq !== archiveCache.reqSeq) return;
    if (needEvents) {
      archiveCache.events = Array.isArray(resp.events) ? resp.events : [];
      archiveCache.loadedKey = rangeKey;
      if (workspaceTimeline) {
        workspaceTimeline.setEvents(archiveCache.events);
      }
    }

    const activeMap = resp.active || {};
    if (Object.keys(activeMap).length === 0 && !archiveCache.didAutoJump) {
      const jumpTarget = archiveCache.events.length > 0
        ? archiveCache.events[archiveCache.events.length - 1].start
        : resp.latestTs;
      if (jumpTarget) {
        archiveCache.didAutoJump = true;
        if (workspaceTimeline) {
          workspaceTimeline.centerOn(jumpTarget, false);
        }
        syncArchiveToTimestamp(jumpTarget, true);
        return;
      }
    }

    monitors.forEach((monObj) => {
      const mid = parseInt(monObj.id, 10);
      updateArchivePlayerForMonitor(mid, activeMap[mid] || null, unixTs);
    });
    updateArchivePausedOverlay();
  });
}

function initArchiveTimeline() {
  if (typeof WorkspaceTimeline !== 'function') return;
  workspaceTimeline = new WorkspaceTimeline({
    onSeek: (ts, forceRange) => {
      syncArchiveToTimestamp(ts, forceRange);
    },
    onJumpBoundary: (direction, curTs) => {
      const selIds = Array.from(workspaceState.archiveSelected);
      if (!selIds.length) return;
      $j.getJSON(thisUrl + '?view=request&request=workspace_archive', {
        'monitor_ids[]': selIds,
        "ts": curTs,
        "find_nearest": direction > 0 ? 'next' : 'prev',
        "alarm_filter": (workspaceTimeline && workspaceTimeline.alarmFilter) ? workspaceTimeline.alarmFilter : 'all',
      }).done((resp) => {
        if (resp && resp.nearestTs && workspaceTimeline) {
          workspaceTimeline.syncDateInput(resp.nearestTs);
          workspaceTimeline.centerOn(resp.nearestTs, false);
          syncArchiveToTimestamp(resp.nearestTs, true);
        }
      });
    },
    onRangeChange: () => {
      syncArchiveToTimestamp(workspaceState.archiveTimestamp, true);
    },
    onSpeedChange: (speed) => {
      workspaceState.archiveSpeed = speed;
      document.querySelectorAll('[id^="videoFeedStream"] video').forEach((vid) => {
        vid.playbackRate = speed;
      });
    },
    onPlayToggle: () => {
      if (workspaceState.archivePlaying) {
        stopArchivePlayback();
      } else {
        workspaceState.archivePlaying = true;
        if (workspaceTimeline) {
          workspaceTimeline.setPlaying(true);
          const snappedTs = workspaceTimeline.snapToNearestIfEmpty(workspaceState.archiveTimestamp);
          if (snappedTs !== workspaceState.archiveTimestamp) {
            workspaceState.archiveTimestamp = snappedTs;
            workspaceTimeline.setCurrentTimestamp(snappedTs);
          }
        }
        syncArchiveToTimestamp(workspaceState.archiveTimestamp, false);
        workspaceState.archiveTimer = setInterval(function tickArchive() {
          let nextTs = workspaceState.archiveTimestamp + workspaceState.archiveSpeed;
          const activeNow = archiveCache.events.some(
              (ev) => workspaceState.archiveSelected.has(ev.mid) && nextTs >= ev.start && nextTs <= ev.end
          );
          if (!activeNow) {
            const upcoming = archiveCache.events.find(
                (ev) => workspaceState.archiveSelected.has(ev.mid) && ev.start > nextTs
            );
            if (upcoming) nextTs = upcoming.start;
          }
          syncArchiveToTimestamp(nextTs, false);
        }, 1000);
      }
    },
  });
}
let workspacePageStopped = false;


function on_scroll() {
  refreshVisibleArchiveStillScales();
  if (!monitorInitComplete || idleTimeoutTriggered || workspaceState.pageMode === 'archive') return;

  for (let i = 0, length = monitors.length; i < length; i++) {
    const monitor = monitors[i];
    if (!monitor) continue;
    const monitorId = parseInt(monitor.id, 10);
    const cardEl = document.getElementById('m' + monitorId);
    const isVisible = isElementReallyVisible(cardEl);
    const wantRun = shouldMonitorRun(monitor);

    if (isVisible && wantRun) {
      if (!monitor.started && !monitor.starting) {
        restoreLiveInfoBlock(monitor);
        monitor.start();
        updateCardPlayButton(monitorId, true);
      }
    } else if (!isVisible && (monitor.started || monitor.starting)) {
      restoreLiveInfoBlock(monitor);
      monitor.stop({showImg: true});
      showStaticIdleSnapshot(monitor);
      updateCardPlayButton(monitorId, false);
    }
  }
}
function reloadWebSite(monitorId) {
  const feed = document.getElementById('imageFeed' + monitorId);
  if (feed) {
    feed.innerHTML = feed.innerHTML;
    return;
  }
  const objEl = document.getElementById('liveStream' + monitorId);
  if (objEl) {
    objEl.setAttribute('data', objEl.getAttribute('data'));
  }
}

function stopWebSiteRefresh() {
  webSiteReloadTimers.forEach(clearInterval);
  webSiteReloadTimers.length = 0;
}

function startWebSiteRefresh() {
  stopWebSiteRefresh();
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const monitorObj = monitors[idx];
    if ((monitorObj.type === 'WebSite') && (monitorObj.refresh > 0) && shouldMonitorRun(monitorObj)) {
      webSiteReloadTimers.push(setInterval(reloadWebSite, monitorObj.refresh * 1000, monitorObj.id));
    }
  }
}

function takeSnapshot() {
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    monitors[idx].kill();
  }
  const monitorIds = monitorData.map((item) => item.id);
  post('?view=snapshot', {'action': 'create', 'monitor_ids[]': monitorIds});
}

function handleClick(evt) {
  evt.preventDefault();
  if (typeof managePanZoomButton === 'function') {
    managePanZoomButton(evt);
  }
}

function buildRatioSelect(objSelect) {
  if (!objSelect) return;
  presetRatio.forEach((value, key) => {
    if (key === 'auto') {
      objSelect.options[objSelect.options.length] = new Option('Auto', key);
    } else if (key === 'real') {
      objSelect.options[objSelect.options.length] = new Option('Real', key);
    } else {
      objSelect.options[objSelect.options.length] = new Option(key + ' (' + value + ')', key);
    }
  });
  objSelect.value = defaultPresetRatio;
  $j(objSelect).trigger('chosen:updated');
}

function calculateAverageMonitorsRatio(arrRatioMonitors) {
  const valid = arrRatioMonitors.filter((ratioVal) => Number.isFinite(ratioVal) && ratioVal > 0);
  const avg = valid.length ? valid.reduce((acc, val) => acc + val, 0) / valid.length : 16 / 9;

  const arr = [];
  presetRatio.forEach((value) => {
    if (value !== '') arr.push(value);
  });
  averageMonitorsRatio = Number(arr.reduce((prev, curr) => (Math.abs(Number(curr) - avg) < Math.abs(Number(prev) - avg) ? Number(curr) : Number(prev))));
}


function initGridStack(grid = null) {
  const opts = {
    margin: '0 1px 0 1px',
    cellHeight: '1px',
    sizeToContent: false,
    resizable: {handles: 'all'},
    float: false,
    disableDrag: true,
    disableResize: true,
    column: layoutColumns,
  };

  if (grid) {
    objGridStack = GridStack.init({...opts}).load(grid, false);
  } else {
    objGridStack = GridStack.init({...opts});

    for (let idx = 0, length = monitors.length; idx < length; idx++) {
      const monObj = monitors[idx];
      if (monObj && !shouldMonitorRun(monObj)) {
        showStaticIdleSnapshot(monObj);
      }
    }
  }

  if (objGridStack && typeof objGridStack.batchUpdate === 'function') {
    objGridStack.batchUpdate();
  }
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const monObj = monitors[idx];
    if (!monObj) continue;
    const mid = parseInt(monObj.id, 10);
    const cardEl = document.getElementById('m' + mid);
    if (cardEl && objGridStack) {
      const img = getStream(mid);
      if (img && typeof setRatioForMonitor === 'function') {
        setRatioForMonitor(img, mid);
      }
      objGridStack.resizeToContent(cardEl, true);
    }
  }
  if (objGridStack && typeof objGridStack.commit === 'function') {
    objGridStack.commit();
  }

  objGridStack.on('resizestop', function onGridResizeStop(event, el) {
    const node = el.gridstackNode;
    const currentMonitorId = stringToNumber(node.el.id);
    const currentMonitor = monitors.find((item) => parseInt(item.id, 10) === currentMonitorId);
    setTriggerChangedMonitors(currentMonitorId);
    if (currentMonitor) {
      currentMonitor.setScale(0, node.el.offsetWidth + 'px', null, {resizeImg: false});
    }
  });
}

function toggleZones(button) {
  const hidden = document.getElementById('monitors').classList.toggle('hide-zones');
  setCookie('zmWorkspaceShowZones', hidden ? '0' : '1');
  button.classList.toggle('btn-primary', !hidden);
  button.classList.toggle('btn-outline-secondary', hidden);
  const icon = button.querySelector('.material-icons');
  if (icon) {
    icon.textContent = hidden ? 'layers' : 'layers_clear';
  }
}

function getEffectiveWhatDisplay(monitorObj) {
  const selectEl = document.getElementById('whatDisplay');
  const globalMode = selectEl ? selectEl.value : 'Default';
  if (globalMode && globalMode.toLowerCase() !== 'default') {
    return globalMode;
  }
  const monWhat = (monitorObj && monitorObj.whatDisplay)
    ? monitorObj.whatDisplay
    : ((Array.isArray(monitorData) && monitorObj)
      ? ((monitorData.find((d) => parseInt(d.id, 10) === parseInt(monitorObj.id, 10)) || {}).whatDisplay || '')
      : '');
  return monWhat || 'VideoAudioVisualization';
}

/**
 * Override AudioMotionAnalyzer palette and resize repaint from the modern skin
 * without modifying the shared audioMotionAnalyzer.js module.
 *
 * When the container width changes, audioMotion-analyzer updates canvas.width,
 * which per the HTML5 Canvas spec immediately clears the backing store to
 * transparent until the next requestAnimationFrame draw. If the CSS background
 * under the canvas differs from the analyzer gradient background, that single
 * cleared frame flashes as visible flickering during window resize.
 *
 * Repainting the canvas synchronously inside onCanvasResize with the same
 * theme token used for the gradient background eliminates the blank frame.
 */
function configureModernAudioMotion(monitorId) {
  const hostEl = document.getElementById('audioVisualization' + monitorId);
  const instance = hostEl && hostEl.audioMotion && hostEl.audioMotion.audioMotion;
  if (!instance || instance._modernConfigured) {
    return;
  }
  instance._modernConfigured = true;

  // Read palette colors from active skin CSS variables so dark and light themes
  // stay in sync without hardcoded hex values.
  const styles = getComputedStyle(hostEl);
  const bgColor = styles.getPropertyValue('--zm-elevated').trim();
  const highColor = styles.getPropertyValue('--zm-alarm').trim();
  const midColor = styles.getPropertyValue('--zm-alert').trim();
  const lowColor = styles.getPropertyValue('--zm-success').trim();

  // registerGradient() requires at least two colorStops; vertical order maps
  // pos: 0 to peak amplitude (top) and pos: 1 to the baseline (bottom).
  instance.registerGradient('modernTheme', {
    bgColor,
    colorStops: [
      {color: highColor, pos: 0},
      {color: midColor, pos: 0.45},
      {color: lowColor, pos: 1},
    ],
  });

  // Fill the newly resized canvas immediately before the browser composites
  // the frame so there is no transparent flash before the next rAF tick.
  const prevOnResize = instance.onCanvasResize;
  instance.onCanvasResize = function onModernAudioMotionResize(reason, am) {
    const ctx = am.canvasCtx;
    if (ctx && am.canvas) {
      ctx.save();
      ctx.fillStyle = bgColor;
      ctx.fillRect(0, 0, am.canvas.width, am.canvas.height);
      ctx.restore();
    }
    if (typeof prevOnResize === 'function') {
      prevOnResize(reason, am);
    }
  };

  instance.setOptions({
    gradient: 'modernTheme',
    overlay: true,
    bgAlpha: 1,
    showBgColor: true,
  });

  // Recalculate GridStack row height once the analyzer canvas is configured,
  // avoiding stale extra space below the canvas until the next window resize.
  const parsedMonId = parseInt(monitorId, 10);
  if (parsedMonId && mode !== EDITING && !changedMonitors.includes(parsedMonId)) changedMonitors.push(parsedMonId);
}
function applyWhatDisplayToMonitor(monitorObj) {
  if (!monitorObj) return;
  const mid = parseInt(monitorObj.id, 10);
  const effMode = getEffectiveWhatDisplay(monitorObj);
  const effLower = effMode.toLowerCase();
  const hideVideo = (effLower.indexOf('video') === -1);
  const showAudioVis = (effLower.indexOf('audiovisualization') !== -1);

  const feedEl = document.getElementById('imageFeed' + mid);
  if (feedEl) {
    feedEl.setAttribute('data-not-display-video', hideVideo ? 'true' : 'false');
    if (hideVideo) {
      feedEl.style.aspectRatio = '';
    } else if (monitorObj.width > 0 && monitorObj.height > 0) {
      feedEl.style.aspectRatio = monitorObj.width + ' / ' + monitorObj.height;
    }
    const videoArea = feedEl.closest('.workspace-video-area');
    if (videoArea) {
      videoArea.setAttribute('data-what-display', effMode);
    }
  }
  const fsEl = document.getElementById('videoFeedStream' + mid);
  if (fsEl) {
    fsEl.setAttribute('data-not-display-video', hideVideo ? 'true' : 'false');
  }

  const amEl = document.getElementById('audioVisualization' + mid);
  if (amEl) {
    amEl.dataset.disabledByDisplay = showAudioVis ? '0' : '1';
    if (!showAudioVis) {
      if (typeof pauseAudioMotion === 'function') pauseAudioMotion(mid);
      if (typeof amEl.hide === 'function') {
        amEl.hide();
      } else {
        amEl.classList.add('hidden');
      }
    } else {
      const activeStream = (typeof getMonitorStream === 'function') ? getMonitorStream(mid) : monitorObj;
      if (activeStream && activeStream.audioTrack) {
        if (typeof amEl.show === 'function') {
          amEl.show();
        } else {
          amEl.classList.remove('hidden');
        }
        if (typeof connectAudioMotion === 'function') {
          connectAudioMotion(mid);
          setTimeout(() => configureModernAudioMotion(mid), 0);
        }
      }
    }
  }
}

function changeWhatDisplay() {
  const selectEl = document.getElementById('whatDisplay');
  if (!selectEl) return;
  setCookie('zmWhatDisplay', selectEl.value);

  if (typeof monitors !== 'undefined' && Array.isArray(monitors)) {
    for (let i = 0; i < monitors.length; i++) {
      const m = monitors[i];
      if (!m) continue;
      const mid = parseInt(m.id, 10);
      applyWhatDisplayToMonitor(m);
      const cardEl = document.getElementById('m' + mid);
      if (!changedMonitors.includes(mid)) changedMonitors.push(mid);
    }
  }
}

function changeStreamQuality() {
  const streamQuality = $j('#streamQuality').val();
  setCookie('zmStreamQuality', streamQuality);
  monitorsSetScale();
}
function changeMonitorRate() {
  const rate = document.getElementById('changeRate').value;
  setCookie('zmMontageRate', rate);
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    monitors[idx].setMaxFPS(rate);
  }
}

function setTriggerChangedMonitors(monitorId = null) {
  if (monitorId) {
    if (!changedMonitors.includes(monitorId)) {
      changedMonitors.push(monitorId);
    }
  } else {
    $j('[id ^= "liveStream"]').each(function collectStreamId() {
      const parsedId = stringToNumber(this.id);
      if (!changedMonitors.includes(parsedId)) {
        changedMonitors.push(parsedId);
      }
    });
  }
}

function checkEndMonitorsPlaced() {
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const monitorId = monitors[idx].id;
    if (!movableMonitorData[monitorId].stop) {
      const stream = document.getElementById('liveStream' + monitorId);
      if (stream) {
        const objWidth = stream.clientWidth;
        if (objWidth === movableMonitorData[monitorId].width && objWidth !== 0) {
          movableMonitorData[monitorId].stop = true;
        } else {
          movableMonitorData[monitorId].width = objWidth;
        }
      }
    }
  }
  for (let idx = 0, length = movableMonitorData.length; idx < length; idx++) {
    if (movableMonitorData[idx] && !movableMonitorData[idx].stop) {
      return false;
    }
  }
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    movableMonitorData[monitors[idx].id] = {'width': 0, 'stop': false};
  }
  return true;
}

function waitingMonitorsPlaced(action = null) {
  clearInterval(waitingMonitorsPlacedInterval);
  let attempts = 0;
  waitingMonitorsPlacedInterval = setInterval(function pollMonitorsPlaced() {
    attempts++;
    if (!checkEndMonitorsPlaced() && attempts < 100) {
      return;
    }
    clearInterval(waitingMonitorsPlacedInterval);
    waitingMonitorsPlacedInterval = null;
    if (action === 'startMonitors') {
      startMonitors();
      updatePauseAllButtonUI();
      monitorInitComplete = true;
    } else if (action === 'changeRatio') {
      if (!isPresetLayout(getCurrentNameLayout())) return;
      setTriggerChangedMonitors();
    }
  }, 100);
}

const monitorStatusHeights = new WeakMap();
const observerMonitorStatus = (typeof window.ResizeObserver === 'function')
  ? new window.ResizeObserver(function onMonitorStatusResize(entries) {
    const sb = document.getElementById('sidebarMain');
    if (sb && sb.dataset.zmTransitioning === '1') return;
    if (!objGridStack) return;
    for (let i = 0; i < entries.length; i++) {
      const statusEl = entries[i].target;
      const nextHeight = Math.round(entries[i].contentRect.height);
      const prevHeight = monitorStatusHeights.get(statusEl);
      monitorStatusHeights.set(statusEl, nextHeight);
      if (prevHeight === undefined || prevHeight === nextHeight) continue;
      if (statusEl.classList.contains('bottom') || statusEl.classList.contains('hidden')) continue;
      const cardEl = statusEl.closest('.grid-stack-item');
      if (cardEl) {
        const monId = stringToNumber(cardEl.id);
        if (monId && mode !== EDITING && !changedMonitors.includes(monId)) changedMonitors.push(monId);
      }
    }
  })
  : null;

function observeMonitorStatusBars(rootEl = document) {
  if (!observerMonitorStatus || !rootEl) return;
  rootEl.querySelectorAll('.monitorStatus').forEach((statusEl) => {
    if (statusEl.dataset.wsStatusObserved === '1') return;
    statusEl.dataset.wsStatusObserved = '1';
    observerMonitorStatus.observe(statusEl);
  });
}
function changeMonitorStatusPosition() {
  const posVal = document.getElementById('monitorStatusPosition').value;
  $j('.monitorStatus').each(function updateStatusPos() {
    const mid = stringToNumber(this.id);
    const feedEl = document.getElementById('imageFeed' + mid);
    const monitorEl = document.getElementById('monitor' + mid);
    if (posVal === 'insideImgBottom' || posVal === 'showOnHover') {
      if (feedEl && this.parentElement !== feedEl) {
        feedEl.appendChild(this);
      }
      $j(this).addClass('bottom');
      $j(this).toggleClass('hidden', posVal === 'showOnHover');
    } else if (posVal === 'outsideImgBottom') {
      if (monitorEl && feedEl && this.parentElement !== monitorEl) {
        feedEl.after(this);
      }
      $j(this).removeClass('bottom hidden');
    } else if (posVal === 'hidden') {
      $j(this).addClass('hidden');
    }
    setTriggerChangedMonitors(mid);
  });
  setCookie('zmMonitorStatusPositionSelected', posVal);
}

// Updating GridStack resizeToContent, Scale & Ratio
function processChangedMonitors() {
  if (changedMonitors.length > 0) {
    let needsReflow = false;
    const pending = changedMonitors.length;
    if (objGridStack && typeof objGridStack.batchUpdate === 'function') {
      objGridStack.batchUpdate();
    }
    changedMonitors.slice().reverse().forEach(function processItem(item, index, object) {
      const monExists = item && monitors.some((m) => m && parseInt(m.id, 10) === parseInt(item, 10));
      if (monExists) {
        const img = getStream(item);
        const imageFeedEl = document.getElementById('imageFeed' + item);
        const noVideo = (imageFeedEl && imageFeedEl.getAttribute('data-not-display-video') === 'true');
        const hasIdlePoster = Boolean(imageFeedEl && imageFeedEl.querySelector('.workspace-idle-poster'));
        const hasAspect = Boolean(imageFeedEl && imageFeedEl.style.aspectRatio);
        if ((noVideo || hasIdlePoster || hasAspect || (img && img.offsetHeight > 20)) && objGridStack) {
          setRatioForMonitor(img, item);
          objGridStack.resizeToContent(document.getElementById('m' + item), true);
          changedMonitors.splice(object.length - 1 - index, 1);
        }
        if (typeof monitorsSetScale === 'function' && monitors.length > 0) {
          monitorsSetScale(item);
        }
        needsReflow = true;
      } else {
        changedMonitors.splice(object.length - 1 - index, 1);
      }
    });
      const whatDisplayEl = document.getElementById('whatDisplay');
      if (needsReflow && objGridStack && whatDisplayEl && -1 === whatDisplayEl.value.indexOf('OnlyVideo')) {
        // Experimental setting only if audio visualization is used. Blank spaces will be filled.
        //objGridStack.column(1, 'compact');
        //objGridStack.column(layoutColumns, 'compact');
        // This is likely a bug or a GridStack feature. If this isn't called, the rebuild won't occur.
        if (objGridStack.engine && Array.isArray(objGridStack.engine.nodes)) {
          const orderMap = new Map(monitors.map((monItem, monIdx) => [String(monItem.id), monIdx]));
          const sortedNodes = objGridStack.engine.nodes.slice().sort((nodeA, nodeB) => {
            const idxA = orderMap.has(String(nodeA.id)) ? orderMap.get(String(nodeA.id)) : Number.MAX_SAFE_INTEGER;
            const idxB = orderMap.has(String(nodeB.id)) ? orderMap.get(String(nodeB.id)) : Number.MAX_SAFE_INTEGER;
            return idxA - idxB;
          });
          const colBottoms = new Array(layoutColumns).fill(0);
          let cursorCol = 0;
          sortedNodes.forEach((gridNode) => {
            const cardWidth = Math.min(layoutColumns, Math.max(1, gridNode.w || 1));
            const cardHeight = Math.max(1, gridNode.h || 1);
            const tolerance = Math.round(cardHeight * 0.45);
            let bestCol = 0;
            let minBottom = Infinity;
            for (let colIdx = 0; colIdx <= layoutColumns - cardWidth; colIdx++) {
              let spanBottom = 0;
              for (let offset = 0; offset < cardWidth; offset++) {
                if (colBottoms[colIdx + offset] > spanBottom) spanBottom = colBottoms[colIdx + offset];
              }
              if (spanBottom < minBottom) {
                minBottom = spanBottom;
                bestCol = colIdx;
              }
            }
            const nextCol = (cursorCol + cardWidth <= layoutColumns) ? cursorCol : 0;
            let nextBottom = 0;
            for (let offset = 0; offset < cardWidth; offset++) {
              if (colBottoms[nextCol + offset] > nextBottom) nextBottom = colBottoms[nextCol + offset];
            }
            const targetCol = ((nextBottom - minBottom) <= tolerance) ? nextCol : bestCol;
            const targetRow = (targetCol === nextCol) ? nextBottom : minBottom;
            const newBottom = targetRow + cardHeight;
            for (let offset = 0; offset < cardWidth; offset++) {
              colBottoms[targetCol + offset] = newBottom;
            }
            cursorCol = (targetCol + cardWidth) % layoutColumns;
            if (gridNode.el && (gridNode.x !== targetCol || gridNode.y !== targetRow)) {
              objGridStack.update(gridNode.el, {x: targetCol, y: targetRow});
            }
          });
        }
      }

    if (objGridStack && typeof objGridStack.commit === 'function') {
      objGridStack.commit();
    }
    // Resized monitors may have moved into or out of the viewport without a scroll,
    // so start the ones now visible and stop the ones that left.
    if (changedMonitors.length < pending) {
      setTimeout(on_scroll, 100);
    }
  }
}
const observerMontage = new ResizeObserver(function onStreamResize(entries) {
  const sb = document.getElementById('sidebarMain');
  if (sb && sb.dataset.zmTransitioning === '1') return;
  entries.forEach((entry) => {
    const parsedId = stringToNumber(entry.target.id);
    if (parsedId) {
      if (typeof setTextSizeOnInfoBlock === 'function') {
        const cardEl = document.getElementById('m' + parsedId);
        if (cardEl) {
          cardEl.querySelectorAll('.stream-info-block').forEach((blk) => {
            setTextSizeOnInfoBlock(blk);
          });
        }
      }
      if (mode !== EDITING && !changedMonitors.includes(parsedId)) {
        changedMonitors.push(parsedId);
      }
    }
  });
});

function panZoomIn(el) {
  if (typeof zmPanZoom !== 'undefined') {
    zmPanZoom.zoomIn(el);
  }
}

function panZoomOut(el) {
  if (typeof zmPanZoom !== 'undefined') {
    zmPanZoom.zoomOut(el);
  }
}

function watchFullscreen() {
  const content = document.getElementById('content');
  if (content && typeof openFullscreen === 'function') {
    openFullscreen(content);
  }
}


function refreshIdleSnapshotsSmoothly() {
  if (workspaceState.pageMode === 'archive') return;
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const monitorObj = monitors[idx];
    if (!monitorObj || monitorObj.started || monitorObj.starting) continue;
    const monitorId = parseInt(monitorObj.id, 10);
    const cardEl = document.getElementById('m' + monitorId);
    if (!cardEl || !isElementReallyVisible(cardEl)) continue;

    const targetImg = document.getElementById('img-stream-info-block' + monitorId) || getStream(monitorId);
    if (!targetImg || targetImg.tagName !== 'IMG') continue;

    const baseSrc = (typeof workspaceConfig !== 'undefined' && workspaceConfig.stillMap && workspaceConfig.stillMap[monitorId])
      ? workspaceConfig.stillMap[monitorId]
      : '';
    if (!baseSrc) continue;

    const sep = baseSrc.indexOf('?') !== -1 ? '&' : '?';
    const nextUrl = (typeof zmAuth !== 'undefined' && typeof zmAuth.applyTo === 'function')
      ? zmAuth.applyTo(baseSrc + sep + 'rand=' + Date.now())
      : (baseSrc + sep + '_t=' + Date.now());

    const loader = new Image();
    loader.onload = function onPreloadedFrame() {
      if (!monitorObj.started && !monitorObj.starting) {
        targetImg.src = nextUrl;
      }
    };
    loader.src = nextUrl;
  }
}
function hideControlElementsOnStream(stream) {
  const id = stringToNumber(stream.id);
  $j('#button_zoom' + id).stop(true, true).slideUp('fast');
}

function showControlElementsOnStream(stream) {
  const id = stringToNumber(stream.id);
  const bz = document.getElementById('button_zoom' + id);
  if (bz) {
    bz.classList.remove('hidden');
  }
  if (bz && workspaceState.pageMode === 'archive') {
    bz.querySelectorAll('.btn-zoom-in, .btn-zoom-out').forEach((btn) => {
      btn.style.setProperty('display', 'inline-block', 'important');
    });
  }
  $j('#button_zoom' + id).stop(true, true).slideDown('fast');
}

function setupNativeStreamHoverControls() {
  const root = document.getElementById('monitors');
  if (!root || root.dataset.wsHoverBound) return;
  root.dataset.wsHoverBound = '1';


  root.addEventListener('mouseover', function onGridMonitorMouseOver(event) {
    const el = event.target.closest('.grid-monitor');
    if (!el) return;
    const id = stringToNumber(el.id);
    if (!(event.target && event.target.closest('#m' + id) && event.relatedTarget && event.relatedTarget.closest('#m' + id))) {
      if (event.target.closest('#m' + id)) {
        if ($j('#monitorStatusPosition').val() == 'showOnHover') {
          $j('#monitors').find('#monitorStatus' + id).removeClass('hidden');
        }
        showControlElementsOnStream(el);
      }
    }
  });

  root.addEventListener('mouseout', function onGridMonitorMouseOut(event) {
    const el = event.target.closest('.grid-monitor');
    if (!el) return;
    const id = stringToNumber(el.id);
    if (!(event.target && event.target.closest('#m' + id) && event.relatedTarget && event.relatedTarget.closest('#m' + id))) {
      if (!event.relatedTarget || (event.relatedTarget && !event.relatedTarget.closest('#m' + id))) {
        if ($j('#monitorStatusPosition').val() == 'showOnHover') {
          $j('#monitors').find('#monitorStatus' + id).addClass('hidden');
        }
        hideControlElementsOnStream(el);
      }
    }
  });
}

function initPage() {
  document.body.classList.add('workspace-page');
  if (!document.getElementById('wsFaFontWarmup')) {
    const faEl = document.createElement('i');
    faEl.id = 'wsFaFontWarmup';
    faEl.className = 'fa fa-circle';
    faEl.setAttribute('aria-hidden', 'true');
    faEl.style.cssText = 'position:fixed;left:-9999px;top:-9999px;width:1px;height:1px;opacity:0;pointer-events:none;';
    document.body.appendChild(faEl);
  }
  monitorsContainer = $j('#monitors');
  buildRatioSelect(document.getElementById('ratio'));

  setupGlobalHeaderControls();
  initArchiveTimeline();

  const arrRatioMonitors = [];
  for (let idx = 0, length = monitorData.length; idx < length; idx++) {
    const dataItem = monitorData[idx];
    const monitorObj = monitors[idx] = setupMonitorCardItem(dataItem, document.getElementById('m' + parseInt(dataItem.id, 10)), {
      initPanZoom: false,
      initIdleSnapshot: false,
    });
    if (!monitorObj) continue;

    const ratioVal = monitorObj.width / monitorObj.height;
    arrRatioMonitors.push(ratioVal > 1 ? ratioVal : 1 / ratioVal);
  }

  calculateAverageMonitorsRatio(arrRatioMonitors);

  resizeInterval = setInterval(processChangedMonitors, 200);
  selectLayout();
  monitorsContainer.removeClass('hidden-shift');
  changeMonitorStatusPosition();
  observeMonitorStatusBars();

  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const monObj = monitors[idx];
    if (monObj && !shouldMonitorRun(monObj)) {
      showStaticIdleSnapshot(monObj);
    }
  }

  if (typeof zmPanZoom !== 'undefined') {
    zmPanZoom.init();
  }

  const whatDisplayEl = document.getElementById('whatDisplay');
  const obsSelector = (whatDisplayEl && whatDisplayEl.value.indexOf('OnlyVideo') !== -1)
    ? '[id ^= "liveStream"]'
    : '[id ^= "liveStream"], audio-motion';
  $j(obsSelector).each(function observeStream() {
    observerMontage.observe(this);
  });

  waitingMonitorsPlaced('startMonitors');
  initStateAlarmObservers();
  fetchWorkspaceStats();
  if (typeof workspaceConfig !== 'undefined' && workspaceConfig.refreshTimeout > 0) {
    statsPollInterval = setInterval(function pollStats() {
      initStateAlarmObservers();
  fetchWorkspaceStats();
      syncAlarmVisualState();
      refreshIdleSnapshotsSmoothly();
    }, workspaceConfig.refreshTimeout);
  }

  let scrollDebounceTimer = null;
  const scheduleScrollCheck = function() {
    clearTimeout(scrollDebounceTimer);
    scrollDebounceTimer = setTimeout(on_scroll, 90);
  };
  if ('onscrollend' in window) {
    document.addEventListener('scrollend', on_scroll);
    const cEl = document.getElementById('content');
    if (cEl) cEl.addEventListener('scrollend', on_scroll);
    const mEl = document.getElementById('monitors');
    if (mEl) mEl.addEventListener('scrollend', on_scroll);
  }
  window.addEventListener('scroll', scheduleScrollCheck, {passive: true});
  const contentScrollEl = document.getElementById('content');
  if (contentScrollEl) contentScrollEl.addEventListener('scroll', scheduleScrollCheck, {passive: true});
  const monitorsScrollEl = document.getElementById('monitors');
  if (monitorsScrollEl) monitorsScrollEl.addEventListener('scroll', scheduleScrollCheck, {passive: true});
  window.addEventListener('resize', scheduleScrollCheck);


  // If you click on the navigation links, shut down streaming so the browser can process it
  document.querySelectorAll('#main-header-nav a.nav-link').forEach(function(el) {
    el.onclick = function() {
      for (let i = 0, length = monitors.length; i < length; i++) {
        if (monitors[i]) monitors[i].kill();
      }
    };
  });

  if (typeof createVolumeSlider === 'function' && typeof getVolumeSlider === 'function') {
    const globalSliderEl = getVolumeSlider();
    createVolumeSlider(globalSliderEl);
    const volumeControl = (typeof getVolumeControls === 'function') ? getVolumeControls() : document.getElementById('volumeControls');
    if (volumeControl) volumeControl.classList.remove('disabled');
    restoreWorkspaceGlobalAudioFromCookies(workspaceState.pageMode);

    if (globalSliderEl && globalSliderEl.noUiSlider && !globalSliderEl.dataset.wsCookieBound) {
      globalSliderEl.dataset.wsCookieBound = '1';
      globalSliderEl.noUiSlider.on('start', function onGlobalVolStart() {
        wsGlobalSliderDragging = true;
      });
      globalSliderEl.noUiSlider.on('end', function onGlobalVolEnd() {
        wsGlobalSliderDragging = false;
        syncGlobalVolumeMuteIndicator();
      });
      globalSliderEl.noUiSlider.on('change', function onGlobalVolChange(values) {
        const v = Math.round(parseFloat(values[0]));
        const muteIcon = (typeof getIconMute === 'function') ? getIconMute() : document.getElementById('controlMute');
        const isMuted = muteIcon ? (muteIcon.textContent.trim() !== 'volume_up') : (v === 0);
        saveWorkspaceGlobalAudioCookies(workspaceState.pageMode, v, isMuted);
      });
    }
    const globalMuteEl = (typeof getIconMute === 'function') ? getIconMute() : document.getElementById('controlMute');
    if (globalMuteEl && !globalMuteEl.dataset.wsCookieBound) {
      globalMuteEl.dataset.wsCookieBound = '1';
      globalMuteEl.addEventListener('click', function onGlobalMuteCookieSave() {
        setTimeout(() => {
          const curVol = (globalSliderEl && globalSliderEl.noUiSlider) ? Math.round(parseFloat(globalSliderEl.noUiSlider.get())) : 50;
          const isMuted = globalMuteEl.textContent.trim() !== 'volume_up';
          saveWorkspaceGlobalAudioCookies(workspaceState.pageMode, curVol, isMuted);
        }, 0);
      });
    }
  }
  if (!document.body.dataset.wsGlobalVolSyncBound) {
    document.body.dataset.wsGlobalVolSyncBound = '1';
    document.addEventListener('volumechange', function onAnyVideoVolumeChange(evt) {
      const targetEl = evt.target;
      if (targetEl && targetEl.id && targetEl.id.indexOf('evtStream') === 0) {
        const mid = stringToNumber(targetEl.id);
        const sliderEl = (!Number.isNaN(mid) && typeof getVolumeSlider === 'function') ? getVolumeSlider(mid) : null;
        if (sliderEl) {
          const volPct = Math.round(targetEl.volume * 100);
          sliderEl.setAttribute('data-muted', targetEl.muted ? 'true' : 'false');
          sliderEl.setAttribute('data-volume', String(volPct));
          if (sliderEl.noUiSlider && sliderEl.allowSetValue !== false) {
            sliderEl.noUiSlider.set(volPct);
          }
        }
      }
      syncGlobalVolumeMuteIndicator();
    }, true);
  }

  if (!document.body.dataset.wsTracksBound) {
    document.body.dataset.wsTracksBound = '1';
    document.addEventListener('tracksReceived', function onWsTracksReceived(evt) {
      const targetId = evt.target && evt.target.id ? stringToNumber(evt.target.id) : NaN;
      const monObj = !isNaN(targetId)
        ? monitors.find((m) => m && parseInt(m.id, 10) === targetId)
        : (evt.detail && evt.detail.monitor ? evt.detail.monitor : null);
      if (monObj && typeof monObj.volumeControlsHandler === 'function') {
        const videoEl = (typeof monObj.getElement === 'function') ? monObj.getElement() : null;
        const captureUnsupported = videoEl && !('captureStream' in videoEl) && !('mozCaptureStreamUntilEnded' in videoEl);
        monObj.volumeControlsHandler((monObj.audioTrack || captureUnsupported) ? 'enable' : 'disable');
      }
      if (!isNaN(targetId)) {
        setTimeout(() => configureModernAudioMotion(targetId), 0);
      }
    });
  }

  if (!document.body.dataset.wsStatLinkBound) {
    document.body.dataset.wsStatLinkBound = '1';
    document.addEventListener('mousedown', function onWsStatBoxMouseDown(evt) {
      const box = evt.target.closest('a.workspace-stat-box[data-rel-sec]');
      if (!box) return;
      const rel = parseInt(box.getAttribute('data-rel-sec'), 10);
      const mid = parseInt(box.getAttribute('data-mid'), 10);
      if (!isNaN(rel) && rel !== 0 && !isNaN(mid)) {
        box.href = buildZmEventsFilterUrl([
          {attr: 'Monitor', op: '=', val: mid},
          {cnj: 'and', attr: 'StartDateTime', op: '>=', relSec: rel},
        ]);
      }
    }, true);
  }


  const toggleToolbarBtn = document.getElementById('toggleWorkspaceToolbarBtn');
  if (toggleToolbarBtn && !toggleToolbarBtn.dataset.wsToolbarBound) {
    toggleToolbarBtn.dataset.wsToolbarBound = '1';
    const chromeWrap = document.getElementById('workspaceCollapsibleChrome');
    if (chromeWrap && !chromeWrap.dataset.wsTransitionBound) {
      chromeWrap.dataset.wsTransitionBound = '1';
      chromeWrap.addEventListener('transitionend', (evt) => {
        if (evt.propertyName === 'grid-template-rows' && typeof on_scroll === 'function') {
          on_scroll();
        }
      });
    }
    if (getCookie('zmWorkspaceToolbarCollapsed') === '1') {
      document.body.classList.add('ws-toolbar-collapsed');
    }
  }

  setupNativeStreamHoverControls();
  setupWorkspaceInactivityTimer();
  if (workspaceState.pageMode === 'archive') {
    changeWorkspaceMode(true);
  }
  let lastResponsiveCols = null;
  const checkResponsivePresetCols = () => {
    if (mode === EDITING || !isPresetLayout(getCurrentNameLayout())) return;
    const nameLayout = getCurrentNameLayout();
    const containerW = (monitorsContainer && monitorsContainer[0] && monitorsContainer[0].clientWidth > 0)
      ? monitorsContainer[0].clientWidth
      : window.innerWidth;
    const rawCols = Math.max(1, stringToNumber(nameLayout === 'Auto' ? autoLayoutName : nameLayout) || 1);
    const maxAllowedCols = containerW < 520 ? 1 : (containerW < 820 ? 2 : rawCols);
    const curCols = Math.min(rawCols, maxAllowedCols);
    if (lastResponsiveCols !== null && curCols !== lastResponsiveCols) {
      selectLayout();
    }
    lastResponsiveCols = curCols;
  };
  checkResponsivePresetCols();
  window.addEventListener('resize', () => {
    checkResponsivePresetCols();
    on_scroll();
  });
  const sidebarEl = document.getElementById('sidebarMain');
  if (sidebarEl && !sidebarEl.dataset.wsTransitionBound) {
    sidebarEl.dataset.wsTransitionBound = '1';
    sidebarEl.addEventListener('transitionstart', function onSidebarTransitionStart(evt) {
      if (evt.target === sidebarEl && (evt.propertyName === 'width' || evt.propertyName === 'min-width' || evt.propertyName === 'margin-left')) {
        sidebarEl.dataset.zmTransitioning = '1';
      }
    });
    sidebarEl.addEventListener('transitionend', function onSidebarTransitionEnd(evt) {
      if (evt.target === sidebarEl && (evt.propertyName === 'width' || evt.propertyName === 'min-width' || evt.propertyName === 'margin-left')) {
        delete sidebarEl.dataset.zmTransitioning;
        if (objGridStack && typeof objGridStack.onParentResize === 'function') {
          objGridStack.onParentResize();
        }
        setTriggerChangedMonitors();
        if (typeof endOfResize === 'function') {
          endOfResize();
        }
      }
    });
  }
}

$j(window).on('load', () => initPage());

function setupWorkspaceInactivityTimer() {
  if (typeof ZM_WEB_VIEWING_TIMEOUT === 'undefined' || ZM_WEB_VIEWING_TIMEOUT <= 0) return;
  let inactivityTimer = null;

  function triggerIdleStop() {
    idleTimeoutTriggered = true;
    stopWebSiteRefresh();
    for (let idx = 0, length = monitors.length; idx < length; idx++) {
      const m = monitors[idx];
      if (m && (m.started || m.starting)) {
        restoreLiveInfoBlock(m);
        m.stop({showImg: true});
        showStaticIdleSnapshot(m);
        updateCardPlayButton(parseInt(m.id, 10), false);
      }
    }
    updatePauseAllButtonUI();

    let ayswModal = $j('#AYSWModal');
    if (!ayswModal.length) {
      $j.getJSON('?request=modal&modal=areyoustillwatching')
          .done(function onAyswLoaded(data) {
            ayswModal = insertModalHtml('AYSWModal', data.html);
            ayswModal.on('hidden.bs.modal', function onAyswClosed() {
              idleTimeoutTriggered = false;
              if (typeof whenAuthFresh === 'function') {
                whenAuthFresh(function() {
                  startVisibleMonitors();
                  updatePauseAllButtonUI();
                });
              } else {
                startVisibleMonitors();
                updatePauseAllButtonUI();
              }
            });
            ayswModal.modal('show');
          })
          .fail(logAjaxFail);
    } else {
      ayswModal.modal('show');
    }
  }

  function resetInactivityTimer() {
    clearTimeout(inactivityTimer);
    inactivityTimer = setTimeout(triggerIdleStop, ZM_WEB_VIEWING_TIMEOUT * 1000);
  }

  resetInactivityTimer();
  document.addEventListener('mousemove', resetInactivityTimer, {passive: true});
  document.addEventListener('keydown', resetInactivityTimer, {passive: true});
}

function stopWorkspaceStreamsOnLeave() {
  timerHideShow = clearTimeout(timerHideShow);
  if (workspacePageStopped) return;
  workspacePageStopped = true;
  stopWebSiteRefresh();
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    const m = monitors[idx];
    if (m && (m.started || m.starting)) {
      restoreLiveInfoBlock(m);
      m.stop({showImg: true});
      showStaticIdleSnapshot(m);
      updateCardPlayButton(parseInt(m.id, 10), false);
    }
  }
  updatePauseAllButtonUI();
}

function resumeWorkspaceStreamsOnReturn() {
  timerHideShow = clearTimeout(timerHideShow);
  if (idleTimeoutTriggered || workspaceState.pageMode === 'archive') return;
  workspacePageStopped = false;
  if (typeof whenAuthFresh === 'function') {
    whenAuthFresh(function() {
      startVisibleMonitors();
      updatePauseAllButtonUI();
    });
  } else {
    startVisibleMonitors();
    updatePauseAllButtonUI();
  }
}

document.addEventListener('visibilitychange', function onVisibilityChange() {
  if (document.visibilityState === 'hidden') {
    timerHideShow = clearTimeout(timerHideShow);
    timerHideShow = setTimeout(stopWorkspaceStreamsOnLeave, 15 * 1000);
  } else {
    resumeWorkspaceStreamsOnReturn();
  }
});

document.addEventListener('freeze', stopWorkspaceStreamsOnLeave);
document.addEventListener('resume', function onPageResume() {
  setTimeout(function() {
    if (!document.hidden) resumeWorkspaceStreamsOnReturn();
  }, 100);
});
window.addEventListener('pagehide', stopWorkspaceStreamsOnLeave);
window.addEventListener('pageshow', function onPageShow() {
  setTimeout(function() {
    if (!document.hidden) resumeWorkspaceStreamsOnReturn();
  }, 100);
});

window.onbeforeunload = function onBeforeUnload() {
  clearInterval(resizeInterval);
  clearInterval(statsPollInterval);
  stopArchivePlayback();
  for (let idx = 0, length = monitors.length; idx < length; idx++) {
    if (monitors[idx]) monitors[idx].kill();
  }
  return undefined;
};

function resizeGridCardOnTheFly(cardEl, deltaSign) {
  if (!objGridStack || !cardEl || !document.body.contains(cardEl)) return false;
  const node = cardEl.gridstackNode;
  if (!node) return false;

  const totalCols = objGridStack.getColumn ? objGridStack.getColumn() : (typeof layoutColumns === 'number' ? layoutColumns : 12);
  const step = Math.max(1, Math.round(totalCols / 6));
  const minW = Math.max(1, Math.round(totalCols / 8));
  const curW = node.w || step;
  const curX = Number.isFinite(node.x) ? node.x : 0;
  const curY = Number.isFinite(node.y) ? node.y : 0;

  if (!cardEl.dataset.wsOrigW) {
    cardEl.dataset.wsOrigW = String(curW);
    cardEl.dataset.wsOrigX = String(curX);
    cardEl.dataset.wsOrigY = String(curY);
  }

  const origW = parseInt(cardEl.dataset.wsOrigW, 10) || curW;
  const origX = parseInt(cardEl.dataset.wsOrigX, 10) || 0;
  const origY = parseInt(cardEl.dataset.wsOrigY, 10) || 0;

  const nextW = Math.max(minW, Math.min(totalCols, curW + (deltaSign > 0 ? step : -step)));
  if (nextW === curW) return true;

  let nextX = curX;
  let nextY = curY;
  if (nextW === origW) {
    nextX = origX;
    nextY = origY;
    delete cardEl.dataset.wsOrigW;
    delete cardEl.dataset.wsOrigX;
    delete cardEl.dataset.wsOrigY;
  } else if (nextX + nextW > totalCols) {
    nextX = Math.max(0, totalCols - nextW);
  }

  objGridStack.batchUpdate();
  objGridStack.update(cardEl, {x: nextX, y: nextY, w: nextW});

  const mid = stringToNumber(cardEl.id);
  if (!Number.isNaN(mid)) {
    const img = getStream(mid);
    if (img && typeof setRatioForMonitor === 'function') {
      setRatioForMonitor(img, mid);
    }
    objGridStack.resizeToContent(cardEl, true);
    if (typeof monitorsSetScale === 'function') {
      monitorsSetScale(mid);
    }
    if (typeof refreshVisibleArchiveStillScales === 'function') {
      refreshVisibleArchiveStillScales();
    }
  }
  objGridStack.commit();
  return true;
}

if (!document.body.dataset.wsCtrlStreamZoomResizeBound) {
  document.body.dataset.wsCtrlStreamZoomResizeBound = '1';
  document.addEventListener('click', function onWsCtrlStreamZoomButtonClick(evt) {
    if (typeof ctrled === 'undefined' || !ctrled || (typeof alted !== 'undefined' && alted) || (typeof shifted !== 'undefined' && shifted)) {
      return;
    }
    const zoomBtn = evt.target && evt.target.closest ? evt.target.closest('.btn-zoom-in, .btn-zoom-out') : null;
    if (!zoomBtn) return;

    const cardEl = zoomBtn.closest('.grid-monitor');
    if (!cardEl) return;

    evt.preventDefault();
    evt.stopImmediatePropagation();
    const deltaSign = zoomBtn.classList.contains('btn-zoom-in') ? 1 : -1;
    resizeGridCardOnTheFly(cardEl, deltaSign);
  }, true);
}
