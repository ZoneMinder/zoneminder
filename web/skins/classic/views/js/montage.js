"use strict";
const monitors = new Array();
var monitors_ul = null;
var idleTimeoutTriggered = false; /* Timer ZM_WEB_VIEWING_TIMEOUT has been triggered */
var monitorInitComplete = false;
var resizeInterval = null;

const VIEWING = 0;
const EDITING = 1;

var mode = 0; // start up in viewing mode
var editingLayoutId = null; // layout the grid was loaded from when editing started

var objGridStack;

var layoutColumns = 48; //Maximum number of columns (items per row) for GridStack
var changedMonitors = []; //Monitor IDs that were changed in the DOM

var scrollBarExists = null;
var movableMonitorData = []; //Monitor data (id, width, stop (true - stop moving))
var TimerHideShow = null;
var webSiteReloadTimers = []; // intervals reloading WebSite monitors
var waitingMonitorsPlacedInterval = null; // pending waitingMonitorsPlaced() poll
var monitorsPaused = false; // whether the pause-all toolbar toggle has paused the streams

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

var defaultPresetRatio = 'auto';

var averageMonitorsRatio;
var selectorWhatDisplay = null;

function isPresetLayout(name) {
  return ((ZM_PRESET_LAYOUT_NAMES.indexOf(name) != -1) ? true : false);
}

function getCurrentNameLayout() {
  return layouts[parseInt($j('#zmMontageLayout').val())].Name;
}

function setSpeed(newSpeed) {
  lastSpeed = currentSpeed;
  currentSpeed = newSpeed;
  setCookie('speed', String(currentSpeed), 3600);
  for (let i=0, length = monitors.length; i < length; i++) {
    const monitorStream = monitors[i];
    if (lastSpeed != '0' && currentSpeed != '0') {
      monitorStream.setMaxFPS(currentSpeed);
    } else if (lastSpeed != '0') {
      monitorStream.pause();
      // pause
    } else {
      // play
      monitorStream.play();
    }
    this.started = true;
  }
}

function speedChange(ddm) {
  lastSpeed = $j(ddm).val();
  if (lastSpeed == '0') {
    pausedClicked();
  } else {
    playClicked();
  }
}

function pauseClicked() {
  console.log('pauseClicked');
  setSpeed('0');
  $j('#playBtn').show();
  $j('#pauseBtn').hide();
  $j('#speed').val(speed);
}

function playClicked() {
  console.log(lastSpeed);
  if (!lastSpeed) lastSpeed = 'auto';
  setSpeed(lastSpeed);
  $j('#playBtn').hide();
  $j('#pauseBtn').show();
  $j('#speed').val(speed);
}

function getStream(id) {
  return document.getElementById('liveStream'+id);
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
  const widthFrame = layoutColumns / stringToNumber(nameLayout);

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

      if (nameLayout == 'Auto') {
        monitor_wrapper.attr('gs-w', layoutColumns / stringToNumber(autoLayoutName)).removeAttr('gs-x').removeAttr('gs-y').removeAttr('gs-h');
        //monitor_wrapper.attr('gs-w', 12).removeAttr('gs-x').removeAttr('gs-y').removeAttr('gs-h');
      } else {
        monitor_wrapper.attr('gs-w', widthFrame).removeAttr('gs-x').removeAttr('gs-y').removeAttr('gs-h');
      }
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
      setTriggerChangedMonitors();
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

/*
* objSel: object <select>
*/
function getSelected(objSel) {
  return (objSel.selectedIndex != -1) ? objSel.options[objSel.selectedIndex].value : '';
}

/*
* objSel: object <select>
*/
function setSelected(objSel, value) {
  for (let i=0; i<objSel.options.length; i++) {
    const option = objSel.options[i];
    if (option.value == value) {
      option.selected = true;
      $j(objSel).trigger("chosen:updated");
      return;
    }
  }
}

/*
* objSel: object <select>
*/
function cancelSelected(objSel) {
  objSel.value = 0;
  $j(objSel).trigger("chosen:updated");
}

function setSelectedRatioForAllMonitors(value) {
  $j('.select-ratio').each(function f() {
    setSelected(this, value);
  });
}

/*Called from a form*/
function changeRatioForAll() {
  const value = getSelected(document.getElementById("ratio"));

  setCookie('zmMontageRatioForAll', value);
  setSelectedRatioForAllMonitors(value);
  setTriggerChangedMonitors();
  waitingMonitorsPlaced('changeRatio');
}

/*Called from a form*/
function changeRatio(el) {
  const objSelect = el.target;

  checkRatioForAllMonitors();
  setTriggerChangedMonitors(stringToNumber(objSelect.id));
}

/*
* Checks ratio for all monitors.
* If the ratio is the same, set it in the main Select.
* Otherwise clears the selected value in the main Select.
*/
function checkRatioForAllMonitors() {
  let prev_value = '';
  let allRatiosSame = getSelected(document.getElementById("ratio"));
  if (!allRatiosSame) {
    //Ratio in Select was not set. Let's install it by default.
    setSelected(document.getElementById("ratio"), defaultPresetRatio);
    allRatiosSame = defaultPresetRatio;
  }

  $j('.select-ratio').each(function() {
    const curr_value = getSelected(this);
    if (prev_value == '') {
      prev_value = curr_value;
    }
    if (curr_value != prev_value) {
      allRatiosSame = false;
      return;
    }
  });

  if (allRatiosSame) {
    setSelected(document.getElementById("ratio"), prev_value);
  } else {
    cancelSelected(document.getElementById("ratio"));
  }
}

function setRatioForMonitor(objStream, id=null) {
  if (!id) {
    id = stringToNumber(objStream.id);
  }
  const _imageFeed = document.getElementById('imageFeed'+id);
  if (_imageFeed && _imageFeed.getAttribute('data-not-display-video') === 'true') {
    console.debug(`Setting the ratio is not required because the monitor ID=${id} is not displayed.`);
    return;
  }

  const ratioSelect = document.getElementById("ratio"+id);
  if (!ratioSelect) {
    // A WebSite monitor is not wrapped in a grid item, so it has no ratio select
    return;
  }
  const value = getSelected(ratioSelect);
  const currentMonitor = monitors.find((o) => {
    return parseInt(o["id"]) === id;
  });

  if (!currentMonitor) {
    console.log(`Monitor with ID=${id} not found in 'monitors' object.`);
    return;
  }

  // Auto gives the tiles one shape; alone on the screen the picture keeps its camera's
  const seen = currentMonitor.width > 0 && currentMonitor.height > 0;
  const fullscreen = !!document.fullscreenElement && document.fullscreenElement.id == 'monitor'+id;
  var ratio;
  if (value == 'real' || (value == 'auto' && fullscreen && seen)) {
    ratio = (currentMonitor.width / currentMonitor.height > 1) ? currentMonitor.width / currentMonitor.height : currentMonitor.height / currentMonitor.width;
  } else {
    const partsRatio = value.split(':');
    ratio = (value == 'auto') ? averageMonitorsRatio : partsRatio[0]/partsRatio[1];
  }

  // A camera that has not been seen yet gets a landscape box
  const landscape = !seen || (currentMonitor.width / currentMonitor.height > 1);
  fitFeedToFullscreen(objStream, id, landscape ? ratio : 1 / ratio);
  const height = (landscape ? (objStream.clientWidth / ratio) /* landscape */ : (objStream.clientWidth * ratio)).toFixed(0);
  const numericHeight = Number(height);
  if (!Number.isFinite(numericHeight) || numericHeight <= 0) {
    console.log("0 height from ", currentMonitor.width, currentMonitor.height, (currentMonitor.width / currentMonitor.height > 1), objStream.clientWidth / ratio);
  } else {
    //console.log('good height', height, objStream);
    objStream.style['height'] = (objStream.naturalHeight === undefined || objStream.naturalHeight > 20) ? height + 'px' : 'auto';
    objStream.parentNode.style['height'] = height + 'px';
  }
}

// The stream's height follows its width. When one monitor is fullscreen on a screen wider
// than the picture, the full width would make it taller than the screen: narrow the feed
// so the picture fits both ways. Outside fullscreen the feed takes the tile's width again.
function fitFeedToFullscreen(objStream, id, widthToHeight) {
  const monitorDiv = document.getElementById('monitor'+id);
  const feed = objStream.closest('.imageFeed');
  if (!monitorDiv || !feed) return;
  if (document.fullscreenElement !== monitorDiv || !(widthToHeight > 0)) {
    feed.style.width = '';
    feed.style.margin = '';
    return;
  }
  let otherHeight = 0; // the status line, unless it is laid over the picture
  for (const child of monitorDiv.children) {
    if (child !== feed && getComputedStyle(child).position !== 'absolute') otherHeight += child.offsetHeight;
  }
  const borderX = feed.offsetWidth - feed.clientWidth;
  const borderY = feed.offsetHeight - feed.clientHeight;
  const availHeight = monitorDiv.clientHeight - otherHeight - borderY;
  const width = Math.floor(Math.min(monitorDiv.clientWidth - borderX, availHeight * widthToHeight));
  if (width > 0) {
    feed.style.width = (width + borderX) + 'px';
    feed.style.margin = '0 auto';
  }
}

// Makes monitors draggable.
function edit_layout(button) {
  mode = EDITING;
  editingLayoutId = $j('#zmMontageLayout').val();
  $j('.grid-stack-item-content').addClass('modeEditingMonitor');
  objGridStack.enable(); //Enable move
  // objGridStack.float(true);

  $j('.btn-view-watch').addClass('hidden');
  $j('.btn-edit-monitor').addClass('hidden');
  $j('.btn-fullscreen').addClass('hidden');

  // Turn off the onclick & disable panzoom on the image.
  for ( let i = 0, length = monitors.length; i < length; i++ ) {
    const monitor = monitors[i];
    monitor.disable_onclick();
    if (panZoomEnabled) {
      zmPanZoom.action('disable', {id: monitors[i].id}); //Disable zoom and pan
    }
  };

  $j('#SaveLayout').show();
  $j('#EditLayout').hide();

  const layout = layouts[document.getElementById('zmMontageLayout').value];
  if (user.Id && (layout.UserId == 0 || layout.UserId != user.Id)) {
    alert('You may not edit this layout, but you can create a new one from it. Please give it a name.');
  }
} // end function edit_layout

function save_layout(button) {
  const form = button.form;
  let name = form.elements['Name'].value;
  const layout = layouts[form.zmMontageLayout.value];

  if (!name) {
    name = form.elements['zmMontageLayout'].options[form.elements['zmMontageLayout'].selectedIndex].text;
    if (isPresetLayout(name)) {
      alert('You cannot edit the built in layouts.  Please give the layout a new name.');
      return;
    } else if (user.Id && (layout.UserId != user.Id) && !canEdit.System) {
      alert('You cannot edit someone else\'s layouts.  Please give the layout a new name.');
      return;
    }
  } else if (isPresetLayout(name)) {
    alert('You cannot use that name. It conflicts with the built in layouts.  Please give the layout a new name.');
    return;
  }

  mode = VIEWING;

  const Positions = {};
  Positions['gridStack'] = objGridStack.save(false, false);
  Positions['monitorStatusPosition'] = $j('#monitorStatusPosition').val();
  Positions['monitorRatio'] = {};
  $j('.select-ratio').each(function f() {
    Positions['monitorRatio'][stringToNumber(this.id)] = getSelected(this);
  });
  form.Positions.value = JSON.stringify(Positions, null, '  ');
  $j('#action').attr('value', 'Save');
  form.submit();
} // end function save_layout

function cancel_layout(button) {
  mode = VIEWING;
  //$j(monitors_ul).removeClass('modeEditingMonitor');
  $j('.grid-stack-item-content').removeClass('modeEditingMonitor');
  objGridStack.disable(); //Disable move
  $j('.btn-view-watch').removeClass('hidden');
  $j('.btn-edit-monitor').removeClass('hidden');
  $j('.btn-fullscreen').removeClass('hidden');

  if (panZoomEnabled) {
    zmPanZoom.init(); //Enable zoom and pan
  }

  $j('#SaveLayout').hide();
  $j('#EditLayout').show();
  for ( let i = 0, length = monitors.length; i < length; i++ ) {
    const monitor = monitors[i];
    monitor.setup_onclick(handleClick);
  };
  selectLayout();
}

function delete_layout(button) {
  if (!canEdit.System) {
    enoperm();
    return;
  }
  if (!document.getElementById('deleteConfirm')) {
    // Load the delete confirmation modal into the DOM
    // $j.getJSON(thisUrl + '?request=modal&modal=delconfirm')
    $j.getJSON(thisUrl + '?request=modal&modal=delconfirm', {
      key: 'ConfirmDeleteLayout',
    })
        .done(function(data) {
          insertModalHtml('deleteConfirm', data.html);
          manageDelConfirmModalBtns();
          $j('#deleteConfirm').modal('show');
        })
        .fail(function(jqXHR) {
          console.log('error getting delconfirm', jqXHR);
          logAjaxFail(jqXHR);
        });
    return;
  } else {
    $j('#deleteConfirm').modal('show');
  }
} // end function delete_layout

// Manage the DELETE CONFIRMATION modal button
function manageDelConfirmModalBtns() {
  document.getElementById('delConfirmBtn').addEventListener('click', function onDelConfirmClick(evt) {
    if (!canEdit.System) {
      enoperm();
      return;
    }
    document.getElementById('delConfirmBtn').disabled = true; // prevent double click
    evt.preventDefault();

    const form = $j('#btnDeleteLayout')[0].form;
    $j('#action').attr('value', 'Delete');
    form.submit();
  });

  // Manage the CANCEL modal button
  document.getElementById('delCancelBtn').addEventListener('click', function onDelCancelClick(evt) {
    $j('#deleteConfirm').modal('hide');
  });
}

function startVisibleMonitors() {
  startWebSiteRefresh();
  for (let i = 0, length = monitors.length; i < length; i++) {
    const monitor = monitors[i];
    const isOut = isOutOfViewport(monitor.getElement());
    if ((!isOut.all) && !monitor.started) {
      monitor.setPlayer(monitor.player);
      monitor.start();
    }
  }
}

function reloadWebSite(ndx) {
  const feed = document.getElementById('imageFeed'+ndx);
  if (feed) {
    feed.innerHTML = feed.innerHTML;
    return;
  }
  // montage.php prints a WebSite monitor as a bare <object>, with no imageFeed wrapper
  const obj = document.getElementById('liveStream'+ndx);
  if (obj) obj.setAttribute('data', obj.getAttribute('data'));
}

function stopWebSiteRefresh() {
  webSiteReloadTimers.forEach(clearInterval);
  webSiteReloadTimers.length = 0;
}

function startWebSiteRefresh() {
  stopWebSiteRefresh();
  for (let i = 0, length = monitors.length; i < length; i++) {
    const monitor = monitors[i];
    if ((monitor.type == 'WebSite') && (monitor.refresh > 0)) {
      webSiteReloadTimers.push(setInterval(reloadWebSite, monitor.refresh*1000, monitor.id));
    }
  }
}

function takeSnapshot() {
  for (let i = 0, length = monitors.length; i < length; i++) {
    monitors[i].kill();
  }
  const monitor_ids = monitorData.map((monitor)=>{
    return monitor.id;
  });
  post('?view=snapshot', {'action': 'create', 'monitor_ids[]': monitor_ids});
}

function handleClick(evt) {
  evt.preventDefault();
  managePanZoomButton(evt);
}

function startMonitors() {
  for (let i = 0, length = monitors.length; i < length; i++) {
    const monitor = monitors[i];
    const isOut = isOutOfViewport(monitor.getElement());
    if (!isOut.all) {
      monitor.setPlayer(monitor.player);
      monitor.start();
    }
    monitor.setup_onclick(handleClick);
  }
  startWebSiteRefresh();
}

function stopMonitors() { //Not working yet.
  console.log("stop monitoirs");
  for (let i = 0, length = monitors.length; i < length; i++) {
    //monitors[i].stop();
    monitors[i].kill();
    //monitors[i].streamCommand(CMD_QUIT);
  }
  monitors.length = 0;
}

function pauseMonitors() {
  for (let i = 0, length = monitors.length; i < length; i++) {
    monitors[i].pause();
  }
}

function playMonitors() {
  for (let i = 0, length = monitors.length; i < length; i++) {
    monitors[i].play();
  }
}

function setupPauseAllMonitors() {
  const btn = document.getElementById('pauseAllBtn');
  if (!btn) return;
  btn.addEventListener('click', function() {
    const icon = btn.querySelector('.material-icons');
    if (monitorsPaused) {
      playMonitors();
      monitorsPaused = false;
      if (icon) icon.textContent = 'pause';
      btn.setAttribute('title', btn.getAttribute('data-title-pause-all') || 'Pause All');
    } else {
      pauseMonitors();
      monitorsPaused = true;
      if (icon) icon.textContent = 'play_arrow';
      btn.setAttribute('title', btn.getAttribute('data-title-play-all') || 'Resume All');
    }
  });
}

function buildRatioSelect(objSelect) {
  presetRatio.forEach(function(value, key) {
    if (key == "auto") {
      objSelect.options[objSelect.options.length] = new Option("Auto", key);
    } else if (key == "real") {
      objSelect.options[objSelect.options.length] = new Option("Real", key);
    } else {
      objSelect.options[objSelect.options.length] = new Option(key+" ("+value+")", key);
    }
  });
  $j(objSelect).trigger("chosen:updated");
}

function fullscreenchanged(event) {
  const objBtn = $j('.btn-fullscreen');
  // Size the monitor to the screen it entered or the tile it went back to
  const monitorId = stringToNumber(event.target.id);
  if (monitorId) setTriggerChangedMonitors(monitorId);
  if (document.fullscreenElement) {
    //console.log(`Element: ${document.fullscreenElement.id} entered fullscreen mode.`);
    if (objBtn) {
      objBtn.attr('title', 'Close full screen');
      objBtn.children('.material-icons').html('fullscreen_exit');
    }
  } else {
    if (objBtn) {
      objBtn.attr('title', 'Open full screen');
      objBtn.children('.material-icons').html('fullscreen');
    }
    //Sometimes the positioning is not correct, so it is better to reset Pan & Zoom
    if (monitorId && zmPanZoom.panZoom[monitorId]) {
      zmPanZoom.panZoom[monitorId].reset();
    } else {
      console.error("No panZoom found for ", monitorId, event);
    }
  }
} // end function fullscreenchanged(event)

// The feed of a fullscreen monitor has a width of its own, so it doesn't follow the screen when that turns or resizes
function resizeFullscreenMonitor() {
  const monitorId = document.fullscreenElement ? stringToNumber(document.fullscreenElement.id) : 0;
  if (monitorId) setTriggerChangedMonitors(monitorId);
}

function calculateAverageMonitorsRatio(arrRatioMonitors) {
  // Ignore monitors without a usable size (0, NaN, Infinity), e.g. WebSite monitors with no width/height
  const valid = arrRatioMonitors.filter((r) => Number.isFinite(r) && r > 0);
  const avg = valid.length ? valid.reduce((a, b) => a + b, 0) / valid.length : 16 / 9;

  // Closest preset ratio; presets 'auto' and 'real' have an empty value and must be skipped
  const arr = [];
  presetRatio.forEach(function(value, key) {
    if (value !== '') arr.push(value);
  });
  averageMonitorsRatio = arr.reduce(function(prev, curr) {
    return (Math.abs(curr - avg) < Math.abs(prev - avg) ? curr : prev);
  });
}

function initPage() {
  monitors_ul = $j('#monitors');

  //For select in header
  buildRatioSelect(document.getElementById('ratio'));

  //For select in each monitor
  $j('.grid-monitor').each(function() {
    buildRatioSelect($j(this).find("#ratio"+stringToNumber(this.id))[0]); //For each monitor
  });

  setupPauseAllMonitors();
  //if (getCookie('zmMontageLayout')) { //This is implemented in montage.php And the cookies may contain the number of a non-existent Layouts!!!
  //  $j('#zmMontageLayout').val(getCookie('zmMontageLayout'));
  //}

  document.querySelectorAll(".grid-monitor").forEach(function(el) {
    // Displaying & hiding "Scale" and other buttons, at the top of the monitor image,  monitor status information
    el.addEventListener('mouseout', function addListenerMouseover(event) {
      const id = stringToNumber(el.id);
      if (!(event.target && event.target.closest('#m'+id) && event.relatedTarget && event.relatedTarget.closest('#m'+id))) { // This will prevent the code below from being executed if we navigate within a single monitor block.
        if (!event.relatedTarget || (event.relatedTarget && !event.relatedTarget.closest('#m'+id))) {
          if ($j('#monitorStatusPosition').val() == 'showOnHover') {
            $j('#monitors').find('#monitorStatus'+id).addClass('hidden');
          }
          hideControlElementsOnStream(el);
        }
      }
    });

    el.addEventListener('mouseover', function addListenerMouseover(event) {
      const id = stringToNumber(el.id);
      if (!(event.target && event.target.closest('#m'+id) && event.relatedTarget && event.relatedTarget.closest('#m'+id))) {
        if (event.target.closest('#m'+id)) {
          if ($j('#monitorStatusPosition').val() == 'showOnHover') {
            $j('#monitors').find('#monitorStatus'+id).removeClass('hidden');
          }
          showControlElementsOnStream(el);
        }
      }
    });
  });

  const arrRatioMonitors = [];
  selectorWhatDisplay = document.getElementById('whatDisplay');
  for (let i = 0, length = monitorData.length; i < length; i++) {
    const monitor = monitors[i] = new MonitorStream(monitorData[i]);
    monitor.controlMute('on'); // Default to no audio. User can toggle audio for individual streams manually
    monitor.setGridStack(objGridStack);
    monitor.onresize = (width, height) => {
      monitorData[i].width = width;
      monitorData[i].height = height;
      calculateAverageMonitorsRatio(monitors.map((m) => Math.max(m.width / m.height, m.height / m.width)));
      setTriggerChangedMonitors(monitor.id);
    };
    //Create a Ratio array for each monitor
    const r = monitor.width / monitor.height;
    arrRatioMonitors.push(r > 1 ? r : 1/r); //landscape or portret orientation

    //Prepare the array.
    movableMonitorData[monitor.id] = {'width': 0, 'stop': false};
    // When displaying only the audio visualization, "#ratioControl" does not need to be displayed
    if (selectorWhatDisplay && -1 === selectorWhatDisplay.value.toLowerCase().indexOf('video')) {
      $j('#ratioControl' + monitor.id).css('visibility', 'hidden');
    }
  }

  calculateAverageMonitorsRatio(arrRatioMonitors);

  document.addEventListener("fullscreenchange", fullscreenchanged);

  // If you click on the navigation links, shut down streaming so the browser can process it
  document.querySelectorAll('#main-header-nav a.nav-link').forEach(function(el) {
    el.onclick = function() {
      for (let i = 0, length = monitors.length; i < length; i++) {
        if (monitors[i]) monitors[i].kill();
      }
    };
  });

  if (ZM_WEB_VIEWING_TIMEOUT > 0) {
    var inactivityTime = function() {
      var time;
      resetTimer();
      document.onmousemove = resetTimer;
      document.onkeydown = resetTimer;

      function stopPlayback() {
        idleTimeoutTriggered = true;
        stopWebSiteRefresh();
        for (let i=0, length = monitors.length; i < length; i++) {
          monitors[i].stop();
        }
        let ayswModal = $j('#AYSWModal');
        if (!ayswModal.length) {
          $j.getJSON('?request=modal&modal=areyoustillwatching')
              .done(function(data) {
                ayswModal = insertModalHtml('AYSWModal', data.html);
                ayswModal.on('hidden.bs.modal', function() {
                  idleTimeoutTriggered = false;
                  // The modal may have sat here for hours with the monitors -
                  // and their status polls - stopped, so the auth hash baked
                  // into their srcs can be dead (auth-helpers.js).
                  whenAuthFresh(startVisibleMonitors);
                });
                ayswModal.modal('show');
              })
              .fail(logAjaxFail);
        } else {
          ayswModal.modal('show');
        }
      }

      function resetTimer() {
        clearTimeout(time);
        time = setTimeout(stopPlayback, ZM_WEB_VIEWING_TIMEOUT * 1000);
      }
    };
    inactivityTime();
  }

  resizeInterval = setInterval(processChangedMonitors, 200);

  selectLayout();
  monitors_ul.removeClass('hidden-shift');
  changeMonitorStatusPosition();
  zmPanZoom.init();

  // Registering an observer on an element
  if (selectorWhatDisplay && -1 !== selectorWhatDisplay.value.indexOf('OnlyVideo')) {
    $j('[id ^= "liveStream"]').each(function() {
      observerMontage.observe(this);
    });
  } else {
    // This is a temporary, experimental setting, only available if audio visualization is used. Just in case, I don't want to mess anything up.
    $j('[id ^= "liveStream"], [id ^= "monitorStatus"], audio-motion').each(function() {
      observerMontage.observe(this);
    });
  }

  //You can immediately call startMonitors() here, but in this case the height of the monitor will initially be minimal, and then become normal, but this is not pretty.
  //Check if the monitor arrangement is complete
  waitingMonitorsPlaced('startMonitors');

  if ('onscrollend' in window) {
    document.addEventListener('scrollend', on_scroll); // for non-sticky
    document.getElementById('content').addEventListener('scrollend', on_scroll);
  } else {
    console.log('Browser does not support onscrollend');
    document.onscroll = () => {
      clearTimeout(window.scrollEndTimer);
      window.scrollEndTimer = setTimeout(on_scroll, 100);
    };
    document.getElementById('content').onscroll = () => {
      clearTimeout(window.scrollEndTimer);
      window.scrollEndTimer = setTimeout(on_scroll, 100);
    };
  }

  createVolumeSlider(getVolumeSlider());
  updateMontageGlobalVolumeControls();
  controlMute(null, 'on');
  window.addEventListener('resize', on_scroll);
  window.addEventListener('resize', resizeFullscreenMonitor);
} // end initPage

// Updating GridStack resizeToContent, Scale & Ratio
function processChangedMonitors() {
  if (changedMonitors.length > 0) {
    const pending = changedMonitors.length;
    changedMonitors.slice().reverse().forEach(function(item, index, object) {
      if (item) {
        const img = getStream(item);
        const _imageFeed = document.getElementById('imageFeed'+item);
        const noVideo = (_imageFeed && _imageFeed.getAttribute('data-not-display-video') === 'true') ? true : false;
        if ((noVideo === true || img.offsetHeight > 20) && objGridStack) { //Required for initial page loading
          setRatioForMonitor(img, item);
          if (objGridStack) objGridStack.resizeToContent(document.getElementById('m'+item), true);
          changedMonitors.splice(object.length - 1 - index, 1);
        }
        monitorsSetScale(item);
        if (selectorWhatDisplay && -1 === selectorWhatDisplay.value.indexOf('OnlyVideo')) {
          // Experimental setting only if audio visualization is used. Blank spaces will be filled.
          //objGridStack.column(1, 'compact');
          //objGridStack.column(layoutColumns, 'compact');
          objGridStack.column(1, 'list'); // This is likely a bug or a GridStack feature. If this isn't called, the rebuild won't occur.
          objGridStack.column(layoutColumns, 'list');
        }
      } else {
        changedMonitors.splice(object.length - 1 - index, 1);
      }
    });
    // Resized monitors may have moved into or out of the viewport without a scroll,
    // so start the ones now visible and stop the ones that left.
    if (changedMonitors.length < pending) setTimeout(on_scroll, 100);
  }
}

function hideControlElementsOnStream(stream) {
  const id = stringToNumber(stream.id);
  $j('#button_zoom' + id).stop(true, true).slideUp('fast');
  $j('#ratioControl' + id).stop(true, true).slideUp('fast');
}

function showControlElementsOnStream(stream) {
  const id = stringToNumber(stream.id);
  $j('#button_zoom' + id).stop(true, true).slideDown('fast');
  $j('#ratioControl' + id).stop(true, true).slideDown('fast');
  $j('#ratioControl' + id).css({top: document.getElementById('btn-zoom-in' + id).offsetHeight + 10 + 'px'});
}

function on_scroll() {
  if (!monitorInitComplete || idleTimeoutTriggered) return;

  for (let i = 0, length = monitors.length; i < length; i++) {
    const monitor = monitors[i];

    const isOut = isOutOfViewport(monitor.getElement());
    //console.log(isOut, monitor.id);
    if (!isOut.all) {
      if (!monitor.started) monitor.start();
    } else if (monitor.started) {
      monitor.stop(); // does not work without replacing SRC to stop ZMS
      //monitor.kill();
    }
  } // end foreach monitor
} // end function on_scsroll

function isOutOfViewport(elem) {
  // Get element's bounding
  const bounding = elem.getBoundingClientRect();
  const headerHeight = (parseInt(ZM_WEB_NAVBAR_STICKY) == 1) ? document.getElementById('navbar-container').offsetHeight + document.getElementById('header').offsetHeight : 0;
  //console.log( 'top: ' + bounding.top + ' left: ' + bounding.left + ' bottom: '+bounding.bottom + ' right: '+bounding.right);

  // Check if it's out of the viewport on each side
  const out = {};
  out.topUp = (bounding.top < headerHeight);
  out.topDown = ( bounding.top > (window.innerHeight || document.documentElement.clientHeight) );
  out.top = (out.topUp || out.topDown);
  out.left = (bounding.left < 0) || (bounding.left > (window.innerWidth || document.documentElement.clientWidth));
  out.bottomUp = (bounding.bottom < headerHeight);
  out.bottomDown = (bounding.bottom > (window.innerHeight-headerHeight || document.documentElement.clientHeight-headerHeight) );
  out.bottom = (out.bottomUp || out.bottomDown);
  out.right = (bounding.right > (window.innerWidth || document.documentElement.clientWidth) ) || (bounding.right < 0);
  out.any = out.top || out.left || out.bottom || out.right;
  // A monitor wider than the viewport has left < 0 and right > width, but still fills it
  out.all = (out.topUp && out.bottomUp ) || (out.topDown && out.bottomDown ) || (bounding.right < 0) || (bounding.left > (window.innerWidth || document.documentElement.clientWidth));
  //console.log( 'top: ' + out.top + ' left: ' + out.left + ' bottom: '+out.bottom + ' right: '+out.right);

  return out;
};

function formSubmit(form) {
  clearInterval(resizeInterval);
  console.log("Killing streaming");
  for (let i = 0, length = monitors.length; i < length; i++) {
    if (monitors[i]) {
      monitors[i].kill();
    }
  }
  return true;
}

function watchFullscreen() {
  const content = document.getElementById('content');
  openFullscreen(content);
}

function initGridStack(grid=null) {
  const opts = {
    margin: '0 1px 0 1px',
    cellHeight: '4px', //Required for correct use of objGridStack.resizeToContent
    sizeToContent: true, // default to make them all fit
    resizable: {handles: 'all'}, // do all sides
    float: false,
    disableDrag: true,
    disableResize: true,
    column: layoutColumns,
  };

  if (grid) {
    objGridStack = GridStack.init({...opts}).load(grid, false);
    // When loading, we leave all monitors (according to the filters), and not just those that were saved!
  } else {
    objGridStack = GridStack.init({...opts});
    objGridStack.compact('list', true); //When reading a saved custom Layout, the monitors are not always positioned as before saving. The problem is in GridStack. Let's leave the option only for preset layout. Without this option, there may be problems with sorting monitors.
  }

  addEvents(objGridStack);
};

function addEvents(grid, id) {
  //let g = (id !== undefined ? 'grid' + id + ' ' : '');
  grid.on('resizestop', function(event, el) {
    //const width = parseInt(el.getAttribute('gs-w')) || 0;
    // or all values...
    const node = el.gridstackNode; // {x, y, width, height, id, ....}
    //let rec = el.getBoundingClientRect();
    //console.log("INFO==>", `${g} resizestop ${node.content || ''} size: (${node.w}x${node.h}) = (${Math.round(rec.width)}x${Math.round(rec.height)})px`);

    const currentMonitorId = stringToNumber(node.el.id); //We received the ID of the monitor whose size was changed
    const currentMonitor = monitors.find((o) => {
      return parseInt(o["id"]) === currentMonitorId;
    });
    //currentMonitor.setScale(0, node.el.offsetWidth + 'px', null, false);
    setTriggerChangedMonitors(currentMonitorId); //For mode=EDITING
    currentMonitor.setScale(0, node.el.offsetWidth + 'px', null, {resizeImg: false});
  });
}

function panZoomIn(el) {
  zmPanZoom.zoomIn(el);
}

function panZoomOut(el) {
  zmPanZoom.zoomOut(el);
}

function toggleZones(button) {
  // Zone overlays are always in the DOM; #monitors.hide-zones controls them.
  const hidden = document.getElementById('monitors').classList.toggle('hide-zones');
  setCookie('zmMontageShowZones', hidden ? '0' : '1');
  button.setAttribute('title', hidden ? showZonesString : hideZonesString);
  button.classList.toggle('btn-normal', !hidden);
  button.classList.toggle('btn-secondary', hidden);
  $j(button).find('.material-icons').text(hidden ? 'layers' : 'layers_clear');
}

function changeStreamQuality() {
  const streamQuality = $j('#streamQuality').val();
  setCookie('zmStreamQuality', streamQuality);
  monitorsSetScale();
}

function changeMonitorRate() {
  const rate = $j('#changeRate').val();
  monitorsSetRate(rate);
  setCookie('zmMontageRate', rate);
}

function monitorsSetRate(fps, id=null) {
  if (id) {
    var currentMonitor = monitors.find((o) => {
      return parseInt(o["id"]) === id;
    });
    currentMonitor.setMaxFPS(fps);
  } else {
    for ( let i = 0, length = monitors.length; i < length; i++ ) {
      monitors[i].setMaxFPS(fps);
    }
  }
}

/*
* Sets the monitor image change flag for positioning recalculation
*/
function setTriggerChangedMonitors(id=null) {
  if (id) {
    if (!changedMonitors.includes(id)) {
      changedMonitors.push(id);
    }
  } else {
    $j('[id ^= "liveStream"]').each(function f() {
      const i = stringToNumber(this.id);
      if (!changedMonitors.includes(i)) {
        changedMonitors.push(i);
      }
    });
  }
}

function checkEndMonitorsPlaced() {
  for (let i = 0, length = monitors.length; i < length; i++) {
    const id = monitors[i].id;

    if (!movableMonitorData[id].stop) {
      //Monitor is still moving
      const stream = document.getElementById('liveStream'+monitors[i].id);
      if (stream) {
        const objWidth = stream.clientWidth;
        if (objWidth == movableMonitorData[id].width && objWidth !=0 ) {
          movableMonitorData[id].stop = true; //The size does not change, which means it’s already in its place!
        } else {
          movableMonitorData[id].width = objWidth;
        }
      }
    }
  }
  let monitorsEndMoving = true;
  //Check if all monitors are in their places
  for (let i = 0, length = movableMonitorData.length; i < length; i++) {
    if (movableMonitorData[i]) { //There may be empty elements
      if (!movableMonitorData[i].stop) {
        //Monitor is still moving
        monitorsEndMoving = false;
        return;
      }
    }
  }
  if (monitorsEndMoving) {
    for (let i = 0, length = monitors.length; i < length; i++) {
      //Clean for later use
      movableMonitorData[monitors[i].id] = {'width': 0, 'stop': false};
    }
  }
  return monitorsEndMoving;
}

function waitingMonitorsPlaced(action = null) {
  // Only one poll at a time: changeRatioForAll() calls this on every change.
  clearInterval(waitingMonitorsPlacedInterval);
  let attempts = 0;
  waitingMonitorsPlacedInterval = setInterval(() => {
    attempts++;
    // A stream that never reports a width would poll forever, so after 10s
    // (100 ticks) run the action anyway: the changeRatio step is what
    // repositions the grid, and skipping it leaves the monitors misplaced.
    if (!checkEndMonitorsPlaced() && attempts < 100) {
      return;
    }
    clearInterval(waitingMonitorsPlacedInterval);
    waitingMonitorsPlacedInterval = null;
    // This code may not be executed, because when opening the page we still end up in "action == 'changeRatio'"
    //if (isPresetLayout(getCurrentNameLayout())) {
    //  objGridStack.compact('list', true);
    //}
    if (action == 'startMonitors') {
      startMonitors();
      monitorInitComplete = true;
    } else if (action == 'changeRatio') {
      if (!isPresetLayout(getCurrentNameLayout())) {
        return;
      }
      if (objGridStack) {
        objGridStack.destroy(false);
      }

      for (let i = 0, length = monitors.length; i < length; i++) {
        const monitor = monitors[i];
        // Need to clear the current positioning "X". Otherwise, the order of the monitors will be disrupted
        const monitor_frame = $j('#monitor'+monitor.id);
        if (!monitor_frame) {
          console.log('Error finding frame for ' + monitor.id);
          continue;
        }
        //monitor_wrapper
        monitor_frame.closest('[gs-id="' + monitor.id + '"]').removeAttr('gs-x');
      }
      initGridStack();
      // You could use "objGridStack.compact('list', true)" instead of all this code, but that would mess up the monitor sorting. Because The "compact" algorithm in GridStack is not perfect.
    }
  }, 100);
}

function changeMonitorStatusPosition() {
  const monitorStatusPosition = $j('#monitorStatusPosition').val();
  $j('.monitorStatus').each(function updateStatusPosition() {
    if (monitorStatusPosition == 'insideImgBottom' || monitorStatusPosition == 'showOnHover') {
      $j(this).addClass('bottom');
      if (monitorStatusPosition == 'showOnHover') {
        $j(this).addClass('hidden');
      } else {
        $j(this).removeClass('hidden');
      }
    } else if (monitorStatusPosition == 'outsideImgBottom') {
      $j(this).removeClass('bottom');
      $j(this).removeClass('hidden');
    } else if (monitorStatusPosition == 'hidden') {
      $j(this).addClass('hidden');
    }
    setTriggerChangedMonitors(stringToNumber(this.id));
  });
  setCookie('zmMonitorStatusPositionSelected', monitorStatusPosition);
}

// Creating a ResizeObserver Instance
const observerMontage = new ResizeObserver((objResizes) => {
  const blockContent = document.getElementById('content');

  const currentScrollBarExists = blockContent.scrollHeight > blockContent.clientHeight;
  if (scrollBarExists === null) {
    scrollBarExists = currentScrollBarExists;
  } else if (currentScrollBarExists != scrollBarExists) {
    scrollBarExists = currentScrollBarExists;
    return;
  }
  objResizes.forEach((obj) => {
    const id = stringToNumber(obj.target.id);
    if (mode != EDITING && !changedMonitors.includes(id)) {
      changedMonitors.push(id);
    }
  });
});

function changeWhatDisplay() {
  setCookie('zmWhatDisplay', $j('#whatDisplay').val());
  location.reload();
}

// Kick everything off
$j(window).on('load', () => initPage());

document.onvisibilitychange = () => {
  if (document.visibilityState === "hidden") {
    TimerHideShow = clearTimeout(TimerHideShow);
    TimerHideShow = setTimeout(function() {
      //Stop monitors when hiding page
      //closing should kill, hiding should stop/pause
      stopWebSiteRefresh();
      for (let i = 0, length = monitors.length; i < length; i++) {
        // Stop instead of pause because we don't want buffering in zms
        monitors[i].stop();
      }
    }, 15*1000);
  } else {
    TimerHideShow = clearTimeout(TimerHideShow);
    if (!idleTimeoutTriggered) {
      // Refresh auth hash before restarting streams, since browsers throttle
      // timers for hidden tabs and the auth hash may have gone stale.
      whenAuthFresh(startVisibleMonitors);
    } // end if not AYSW
  }
};


window.onbeforeunload = function(e) {
  console.log('unload');
  clearInterval(resizeInterval);
  /*
  //event.preventDefault();
  for (let i = 0, length = monitorData.length; i < length; i++) {
    monitors[i].kill();
  }
  var e = e || window.event;

  // For IE and Firefox
  if (e) {
    e.returnValue = undefined;
  }

*/
  // For Safari
  return undefined;
};
