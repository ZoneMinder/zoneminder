var backBtn = $j('#backBtn');
var settingsBtn = $j('#settingsBtn');
var enableAlmBtn = $j('#enableAlmBtn');
var forceAlmBtn = $j('#forceAlmBtn');
var analyseBtn = $j('#analyseBtn');
var eventListTable = $j('#eventList');
var eventListAjax = null;
var sidebarView = $j('#sidebar');
var sidebarControls = $j('#ptzControls');
var wrapperMonitor = $j('#wrapperMonitor');
var streamPrepareInterval = null;
var filterQuery = '&filter[Query][terms][0][attr]=MonitorId&filter[Query][terms][0][op]=%3d&filter[Query][terms][0][val]='+monitorId;
var analyse_frames = false;
var idleCycleWas = false; /* Cycle was running when the idle timeout fired */
var idleTimeoutTriggered = false; /* Timer ZM_WEB_VIEWING_TIMEOUT has been triggered */
var monitorStream = false; /* Stream is not started */
var watchRate = null; /* Rate picked on this page, null until the user changes it */
var currentMonitor;

var classSidebarL = 'col-sm-3'; /* id="sidebar" */
var classSidebarR = 'col-sm-2'; /* id="ptzControls" */
var classMonitorW_SB_LR = 'col-sm-7'; /* id="wrapperMonitor" MINIMUM width */
var classMonitorW_SB_L = 'col-sm-9'; /* id="wrapperMonitor" ONLY WITH LEFT */
var classMonitorW_SB_R = 'col-sm-10'; /* id="wrapperMonitor" ONLY WITH RIGHT */
var classMonitorWO_SB = 'col-sm-12'; /* id="wrapperMonitor" MAXIMUM width */

var PrevCoordinatFrame = {x: null, y: null};
var coordinateMouse = {
  start_x: null, start_y: null,
  shiftMouse_x: null, shiftMouse_y: null,
  shiftMouseForTrigger_x: null, shiftMouseForTrigger_y: null
};
var leftBtnStatus = {Down: false, UpAfterDown: false};
var updateScale = false; //Scale needs to be updated
var TimerHideShow;
var observer;

/*
This is the format of the json object sent by bootstrap-table

var params =
{
"type":"get",
"data":
  {
  "search":"some search text",
  "sort":"StartDateTime",
  "order":"asc",
  "offset":0,
  "limit":25
  "filter":
    {
    "Name":"some advanced search text"
    "StartDateTime":"some more advanced search text"
    }
  },
"cache":true,
"contentType":"application/json",
"dataType":"json"
};
*/

// Called by bootstrap-table to retrieve zm event data
function ajaxRequest(params) {
  if (deferTableRequestWhileHidden(eventListTable)) return;
  // A late reply to an older request must not replace the newest rows.
  if (eventListAjax) eventListAjax.abort();
  // Maintain legacy behavior by statically setting these parameters
  const data = params.data;
  data.order = 'desc';
  data.limit = maxDisplayEvents;
  data.sort = 'Id';
  data.view = 'request';
  data.request = 'watch';
  data.mid = monitorId;
  if (zmAuth.hash) data.auth = zmAuth.hash;

  eventListAjax = $j.getJSON(thisUrl, data)
      .done(function(data) {
        eventListAjax = null;
        if (data.result == 'Error') {
          // ajaxError() answers 200 with result=Error, so params.success()
          // would never run and the table would load for ever.
          eventListTable.bootstrapTable('hideLoading');
          alert(data.message);
          return;
        }
        const rows = processRows(data.rows);
        params.success(rows);
      })
      .fail(function(jqXHR, textStatus, errorThrown) {
        // A superseded request is aborted; a newer request owns the loading overlay.
        if (jqXHR.statusText == 'abort') return;
        eventListAjax = null;
        // Without this the table stays on "Loading, please wait" for good.
        eventListTable.bootstrapTable('hideLoading');
        logAjaxFail(jqXHR, textStatus, errorThrown);
      });
}

function processRows(rows) {
  $j.each(rows, function(ndx, row) {
    const eid = row.Id;

    row.Delete = '<i class="fa fa-trash text-danger"></i>';
    row.Id = '<a href="?view=event&amp;eid=' + eid + filterQuery + '">' + eid + '</a>';
    row.Name = '<a href="?view=event&amp;eid=' + eid + filterQuery + '">' + row.Name + '</a>';
    row.Frames = '<a href="?view=frames&amp;eid=' + eid + '">' + row.Frames + '</a>';
    row.AlarmFrames = '<a href="?view=frames&amp;eid=' + eid + '">' + row.AlarmFrames + '</a>';
    row.MaxScore = '<a href="?view=frame&amp;eid=' + eid + '&amp;fid=0">' + row.MaxScore + '</a>';
    if ( LIST_THUMBS ) row.Thumbnail = '<a href="?view=event&amp;eid=' + eid + filterQuery + '&amp;page=1">' + row.imgHtml + '</a>';
    if ( row.Notes.indexOf('detected:') >= 0 ) {
      row.Notes = '<a href="#" class="objDetectLink" data-eid=' +eid+ '><div class="small text-muted">' + row.Notes + '</div></a>';
    } else if ( row.Notes != 'Forced Web: ' ) {
      row.Notes = '<div class="small text-muted">' + row.Notes + '</div>';
    }
    if (ZM_DATETIME_FORMAT_PATTERN) {
      if (window.DateTime) {
        row.StartDateTime = DateTime.fromSQL(row.StartDateTime)
        //.setZone(ZM_TIMEZONE)
            .toFormat(ZM_DATETIME_FORMAT_PATTERN);
        if (row.EndDateTime) {
          row.EndDateTime = DateTime.fromSQL(row.EndDateTime)
          //.setZone(ZM_TIMEZONE)
              .toFormat(ZM_DATETIME_FORMAT_PATTERN);
        }
      } else {
        console.log("DateTime is not defined");
      }
    } else {
      console.log("No ZM_DATETIME_FORMAT_PATTERN");
    }
  });

  return rows;
}

function showEvents() {
  $j('#ptzControls').addClass('hidden');
  $j('#events').removeClass('hidden');
  if ($j('#eventsControl')) {
    $j('#eventsControl').addClass('hidden');
  }
  if ($j('#controlControl')) {
    $j('#controlControl').removeClass('hidden');
  }
  showMode = 'events';
}

function showPtzControls() {
  $j('#events').addClass('hidden');
  $j('#ptzControls').removeClass('hidden');
  if ($j('#eventsControl')) {
    $j('#eventsControl').removeClass('hidden');
  }
  if ($j('#controlControl')) {
    $j('#controlControl').addClass('hidden');
  }
  showMode = 'control';
}

function changeScale() {
  const scale = $j('#scale').val();
  setCookie('zmWatchScaleNew'+monitorId, scale);
  setCookie('zmCycleScale', scale);
  monitorsSetScale(monitorId);
}

function changeStreamQuality() {
  const streamQuality = $j('#streamQuality').val();
  setCookie('zmStreamQuality', streamQuality);
  monitorsSetScale(monitorId);
}

function onPause() {
  setButtonStateWatch('pauseBtn', 'hidden');
  setButtonStateWatch('playBtn', 'active');
  setButtonState('stopBtn', 'inactive');
  if (currentMonitor.monitorStreamReplayBuffer) {
    setButtonState('fastFwdBtn', 'inactive');
    setButtonState('slowFwdBtn', 'inactive');
    setButtonState('slowRevBtn', 'inactive');
    setButtonState('fastRevBtn', 'inactive');
  }
}

function streamCmdPause(action) {
  onPause();
  if (action && monitorStream) {
    monitorStream.pause();
  }
}

function onPlay() {
  // streamCmdStop() clears the callback so a status reply does not undo the stopped
  // buttons, so put it back for the stream that is now playing.
  monitorStream.onplay = onPlay;
  //setButtonState('playBtn', 'active');
  setButtonStateWatch('pauseBtn', 'inactive');
  setButtonStateWatch('stopBtn', 'inactive');
  setButtonStateWatch('playBtn', 'hidden');
  if (monitorStream.status.delayed == true) {
    //setButtonState('stopBtn', 'inactive');
    if (currentMonitor.monitorStreamReplayBuffer) {
      setButtonState('fastFwdBtn', 'inactive');
      setButtonState('slowFwdBtn', 'inactive');
      setButtonState('slowRevBtn', 'inactive');
      setButtonState('fastRevBtn', 'inactive');
    }
  } else {
    //setButtonState('stopBtn', 'unavail');
    if (currentMonitor.monitorStreamReplayBuffer) {
      setButtonState('fastFwdBtn', 'unavail');
      setButtonState('slowFwdBtn', 'unavail');
      setButtonState('slowRevBtn', 'unavail');
      setButtonState('fastRevBtn', 'unavail');
    }
  }
}

function streamCmdPlay(action) {
  // A WebSite monitor has no stream
  if (!monitorStream) return;
  if (document.hidden && action) {
    // Defer autoplay until the tab becomes visible again.
    prevStateStarted = 'played';
    return;
  }
  onPlay();
  if (action) {
    monitorStream.isActive = true;
    if (monitorStream.started) {
      //Stream was on pause
      monitorStream.play();
    } else {
      //Stream has been stopped
      monitorStream.start(monitorStream.currentChannelStream);
    }
  }
}

function streamCmdStop() {
  // A WebSite monitor has no stream
  if (!monitorStream) return;
  monitorStream.isActive = false;
  monitorStream.stop();
  updatePlayerControls("stop");
}

function updatePlayerControls(state) {
  switch (state) {
    case 'play':
      break;

    case 'pause':
      break;

    case 'stop':
      monitorStream.onplay = false; //Without this line, "onPlay" is triggered immediately due to "if (this.onplay) this.onplay();" in MonitorStream.js
      //setButtonState('pauseBtn', 'inactive');
      //setButtonState('playBtn', 'unavail');
      //setButtonState('stopBtn', 'active');
      if (currentMonitor.monitorStreamReplayBuffer) {
        setButtonState('fastFwdBtn', 'unavail');
        setButtonState('slowFwdBtn', 'unavail');
        setButtonState('slowRevBtn', 'unavail');
        setButtonState('fastRevBtn', 'unavail');
      }
      //setButtonState('stopBtn', 'unavail');
      //setButtonState('playBtn', 'active');
      setButtonStateWatch('playBtn', 'inactive');
      setButtonStateWatch('stopBtn', 'unavail');
      setButtonStateWatch('pauseBtn', 'hidden');
      break;

    default:
      console.warn(`Unknown player control state: ${state}`);
  }
}

function streamCmdFastFwd(action) {
  setButtonState('pauseBtn', 'inactive');
  setButtonState('playBtn', 'inactive');
  setButtonState('stopBtn', 'inactive');
  if (currentMonitor.monitorStreamReplayBuffer) {
    setButtonState('fastFwdBtn', 'inactive');
    setButtonState('slowFwdBtn', 'inactive');
    setButtonState('slowRevBtn', 'inactive');
    setButtonState('fastRevBtn', 'inactive');
  }
  if (action) {
    monitorStream.streamCommand(CMD_FASTFWD);
  }
}

function streamCmdSlowFwd(action) {
  setButtonState('pauseBtn', 'inactive');
  setButtonState('playBtn', 'inactive');
  setButtonState('stopBtn', 'inactive');
  if (currentMonitor.monitorStreamReplayBuffer) {
    setButtonState('fastFwdBtn', 'inactive');
    setButtonState('slowFwdBtn', 'active');
    setButtonState('slowRevBtn', 'inactive');
    setButtonState('fastRevBtn', 'inactive');
  }
  if (action) {
    monitorStream.streamCommand(CMD_SLOWFWD);
  }
  setButtonState('pauseBtn', 'active');
  if (currentMonitor.monitorStreamReplayBuffer) {
    setButtonState('slowFwdBtn', 'inactive');
  }
}

function streamCmdSlowRev(action) {
  setButtonState('pauseBtn', 'inactive');
  setButtonState('playBtn', 'inactive');
  setButtonState('stopBtn', 'inactive');
  if (currentMonitor.monitorStreamReplayBuffer) {
    setButtonState('fastFwdBtn', 'inactive');
    setButtonState('slowFwdBtn', 'inactive');
    setButtonState('slowRevBtn', 'active');
    setButtonState('fastRevBtn', 'inactive');
  }
  if (action) {
    monitorStream.streamCommand(CMD_SLOWREV);
  }
  setButtonState('pauseBtn', 'active');
  if (currentMonitor.monitorStreamReplayBuffer) {
    setButtonState('slowRevBtn', 'inactive');
  }
}

function streamCmdFastRev(action) {
  setButtonState('pauseBtn', 'inactive');
  setButtonState('playBtn', 'inactive');
  setButtonState('stopBtn', 'inactive');
  if (currentMonitor.monitorStreamReplayBuffer) {
    setButtonState('fastFwdBtn', 'inactive');
    setButtonState('slowFwdBtn', 'inactive');
    setButtonState('slowRevBtn', 'inactive');
    setButtonState('fastRevBtn', 'inactive');
  }
  if (action) {
    monitorStream.streamCommand(CMD_FASTREV);
  }
}

function streamCmdZoomIn(x, y) {
  monitorStream.streamCommand({x: x, y: y, command: CMD_ZOOMIN});
}

function streamCmdZoomOut() {
  monitorStream.streamCommand(CMD_ZOOMOUT);
}
function streamCmdZoomStop() {
  monitorStream.streamCommand(CMD_ZOOMSTOP);
}

function streamCmdScale(scale) {
  monitorStream.streamCommand({command: CMD_SCALE, scale: scale});
}

function streamCmdPan(x, y) {
  monitorStream.streamCommand({x: x, y: y, command: CMD_PAN});
}

function cmdDisableAlarms() {
  monitorStream.alarmCommand('disableAlarms');
}

function cmdEnableAlarms() {
  monitorStream.alarmCommand('enableAlarms');
}

function cmdAlarm() {
  if (enableAlmBtn.hasClass('disabled')) {
    cmdEnableAlarms();
  } else {
    cmdDisableAlarms();
  }
}

function cmdForceAlarm() {
  monitorStream.alarmCommand('forceAlarm');
  if (window.event) window.event.preventDefault();
  return false;
}

function cmdCancelForcedAlarm() {
  monitorStream.alarmCommand('cancelForcedAlarm');
  if (window.event) window.event.preventDefault();
  return false;
}

function cmdForce() {
  if (forceAlmBtn.hasClass('disabled')) {
    cmdForceAlarm();
  } else {
    cmdCancelForcedAlarm();
  }
}

/**
 * Fire one of this monitor's manually-triggered actions. Only the action id
 * travels; the command and its target are rebuilt server side from the stored
 * row, so the browser cannot name an arbitrary control method.
 * @param {HTMLElement} el the button, carrying data-action-id
 */
function fireMonitorAction(el) {
  const actionId = el.getAttribute('data-action-id');
  if (!actionId) {
    console.error('Monitor action button has no data-action-id');
    return;
  }
  const data = {aid: actionId};
  if (zmAuth.hash) data.auth = zmAuth.hash;
  $j.getJSON(monitorUrl + '?view=request&request=control&action=monitorAction&id=' + monitorId, data)
      .done(getControlResponse)
      .fail(logAjaxFail);
}

function controlReq(data) {
  if (zmAuth.hash) data.auth = zmAuth.hash;
  $j.getJSON(monitorUrl + '?view=request&request=control&id='+monitorId, data)
      .done(getControlResponse)
      .fail(logAjaxFail);
}

function getControlResponse(respObj, respText) {
  if (!respObj) {
    return;
  }
  //console.log( respText );
  if (respObj.result != 'Ok') {
    alert("Control response was status = "+respObj.status+"\nmessage = "+respObj.message);
  }
}

// Query the camera's light state (opt-in two-way control command) and reflect
// it on the single light toggle button.
function lightStatusReq() {
  if (!$j('.lightToggleBtn').length) return;
  const data = {control: 'lightStatus', response: 1};
  if (zmAuth.hash) data.auth = zmAuth.hash;
  $j.getJSON(monitorUrl + '?view=request&request=control&id='+monitorId, data)
      .done(updateLightButton)
      .fail(logAjaxFail);
}

function updateLightButton(respObj) {
  const btn = $j('.lightToggleBtn');
  if (!btn.length) return;
  const state = (respObj && respObj.status) ? respObj.status.WhiteLight : null;
  if (state == 'On') {
    // Light is on: highlight the button; clicking turns it off.
    btn.addClass('active').val(btn.attr('data-off-cmd'));
  } else if (state == 'Off') {
    btn.removeClass('active').val(btn.attr('data-on-cmd'));
  }
  // Unknown state (no daemon reply / remote server): leave the default
  // (un-highlighted, sends the on command) as a plain toggle.
}

function indicatorLightStatusReq() {
  if (!$j('.indicatorLightToggleBtn').length) return;
  const data = {control: 'indicatorLightStatus', response: 1};
  if (zmAuth.hash) data.auth = zmAuth.hash;
  $j.getJSON(monitorUrl + '?view=request&request=control&id='+monitorId, data)
      .done(updateIndicatorLightButton)
      .fail(logAjaxFail);
}

function updateIndicatorLightButton(respObj) {
  const btn = $j('.indicatorLightToggleBtn');
  if (!btn.length) return;
  const state = (respObj && respObj.status) ? respObj.status.Enable : null;
  if (state == 'On') {
    btn.addClass('active').val(btn.attr('data-off-cmd'));
  } else if (state == 'Off') {
    btn.removeClass('active').val(btn.attr('data-on-cmd'));
  }
}

function controlCmd(event) {
  button = event.target;

  console.log(event);
  if (event.type !='mouseup') {
    control = button.getAttribute('value');
  } else {
    // A released continuous zoom/focus/iris button stops its own axis.
    const lens = /^(zoom|focus|iris)Con/.exec(button.getAttribute('value'));
    control = lens ? lens[1] + 'Stop' : 'moveStop';
  }
  xtell = parseInt(button.getAttribute('data-xtell')) || 0; // "0": that axis is not used
  ytell = parseInt(button.getAttribute('data-ytell')) || 0;

  var data = {};

  if (event && (xtell || ytell)) {
    const target = event.target;
    const offset = $j(target).offset();
    const width = $j(target).width();
    const height = $j(target).height();

    const x = event.pageX - offset.left;
    const y = event.pageY - offset.top;

    if (xtell) {
      let xge = parseInt((x*100)/width);
      if (xtell == -1) {
        xge = 100 - xge;
      } else if (xtell == 2) {
        xge = 2*(50 - xge);
      }
      data.xge = xge;
    }
    if (ytell) {
      let yge = parseInt((y*100)/height);
      if (ytell == -1) {
        yge = 100 - yge;
      } else if (ytell == 2) {
        yge = 2*(50 - yge);
      }
      data.yge = yge;
    }
  }

  data.control = control;
  controlReq(data);

  if (streamMode == 'single') {
    setTimeout(fetchImage, 1000, $j('#imageFeed img')[0]);
  }
}

function controlCmdImage(x, y) {
  const data = {};
  data.scale = SCALE_BASE; // x and y are already in monitor pixels
  data.control = imageControlMode;
  data.x = x;
  data.y = y;
  controlReq(data);

  if (streamMode == 'single') {
    setTimeout(fetchImage, 1000, $j('#imageFeed img')[0]);
  }
}

function fetchImage(streamImage) {
  refreshStreamSrc(streamImage, streamImage.src);
}

function handleClick(event) {
  const targetId = event.target.id;
  if (targetId.indexOf("nav-link") >= 0) { //Navigation through monitors
    cycleStop();
    monIdx = event.target.getAttribute('data-monIdx');
    const oldId = stringToNumber(document.querySelector('[id ^= "liveStream"]').id);
    const newId = stringToNumber(targetId);
    streamReStart(oldId, newId);
  } else if (event.target.closest('#dvrControls')) { //Controls DVR
    cyclePause();
  } else if (!event.target.closest('#wrapperMonitor')) {
    return;
  }

  if (panZoomEnabled) {
    event.preventDefault();
    managePanZoomButton(event);
  } else {
    // +++ Old ZoomPan algorithm.
    if (targetId.indexOf("liveStream") === -1 || !monitorStream || monitorStream.activePlayer.indexOf('zms') === -1) return;
    if (!(event.ctrlKey && (event.shift || event.shiftKey))) {
    // target should be the img tag
      const target = $j(event.target);
      const width = target.width();
      const height = target.height();

      const scaleX = parseFloat(currentMonitor.monitorWidth / width);
      const scaleY = parseFloat(currentMonitor.monitorHeight / height);
      const pos = target.offset();
      const x = parseInt((event.pageX - pos.left) * scaleX);
      const y = parseInt((event.pageY - pos.top) * scaleY);

      if (showMode == 'events' || !imageControlMode) {
        if (event.shift || event.shiftKey) {
          streamCmdPan(x, y);
          updatePrevCoordinatFrame(x, y); //Fixing current coordinates after scaling or shifting
        } else if (event.ctrlKey) {
          streamCmdZoomOut();
        } else {
          streamCmdZoomIn(x, y);
          updatePrevCoordinatFrame(x, y); //Fixing current coordinates after scaling or shifting
        }
      } else {
        controlCmdImage(x, y);
      }
    }
    // --- Old ZoomPan algorithm.
  }
}

function shiftImgFrame() { //We calculate the coordinates of the image displacement and shift the image
  let newPosX = parseInt(PrevCoordinatFrame.x - coordinateMouse.shiftMouse_x);
  let newPosY = parseInt(PrevCoordinatFrame.y - coordinateMouse.shiftMouse_y);

  if (newPosX < 0) newPosX = 0;
  if (newPosX > currentMonitor.monitorWidth) newPosX = currentMonitor.monitorWidth;
  if (newPosY < 0) newPosY = 0;
  if (newPosY > currentMonitor.monitorHeight) newPosY = currentMonitor.monitorHeight;

  streamCmdPan(newPosX, newPosY);
  updatePrevCoordinatFrame(newPosX, newPosY);
  coordinateMouse.shiftMouseForTrigger_x = coordinateMouse.shiftMouseForTrigger_y = 0;
}

function updateCoordinateMouse(x, y) { //We fix the coordinates when pressing the left mouse button
  coordinateMouse.start_x = x;
  coordinateMouse.start_y = y;
}

function updatePrevCoordinatFrame(x, y) { //Update the Frame's current coordinates
  PrevCoordinatFrame.x = x;
  PrevCoordinatFrame.y = y;
}

function getCoordinateMouse(event) { //We get the current cursor coordinates taking into account the scale relative to the frame size.
  const target = $j(event.target);

  const scaleX = parseFloat(currentMonitor.monitorWidth / target.width());
  const scaleY = parseFloat(currentMonitor.monitorHeight / target.height());
  const pos = target.offset();

  return {x: parseInt((event.pageX - pos.left) * scaleX), y: parseInt((event.pageY - pos.top) * scaleY)}; //The point of the mouse click relative to the dimensions of the real frame.
}

function handleMove(event) {
  if (panZoomEnabled) {
    return;
  }
  // +++ Old ZoomPan algorithm.
  if (event.ctrlKey && event.shiftKey) {
    document.ondragstart = function() {
      return false;
    }; //Allow drag and drop
  } else {
    document.ondragstart = function() {}; //Prevent drag and drop
    return false;
  }

  if (leftBtnStatus.Down) { //The left button was previously pressed and is now being held. Processing movement with a pressed button.
    var {x, y} = getCoordinateMouse(event);
    const k = Math.log(2.72) / Math.log(parseFloat($j('#zoomValue'+monitorId).html())) - 0.3; //Necessary for correctly shifting the image in accordance with the scaling proportions

    coordinateMouse.shiftMouse_x = parseInt((x - coordinateMouse.start_x) * k);
    coordinateMouse.shiftMouse_y = parseInt((y - coordinateMouse.start_y) * k);

    coordinateMouse.shiftMouseForTrigger_x = Math.abs(parseInt(x - coordinateMouse.start_x));
    coordinateMouse.shiftMouseForTrigger_y = Math.abs(parseInt(y - coordinateMouse.start_y));
  }
  if (event.buttons == 1 && leftBtnStatus.Down != true) { //Start of pressing left button
    const {x, y} = getCoordinateMouse(event);

    updateCoordinateMouse(x, y);
    leftBtnStatus.Down = true;
  } else if (event.buttons == 0 && leftBtnStatus.Down == true) { //Up left button after pressed
    leftBtnStatus.Down = false;
    leftBtnStatus.UpAfterDown = true;
  }

  if ((leftBtnStatus.UpAfterDown) || //The left button was raised or the cursor was moved more than 30 pixels relative to the actual size of the image
    ((coordinateMouse.shiftMouseForTrigger_x > 30) && leftBtnStatus.Down) ||
    ((coordinateMouse.shiftMouseForTrigger_y > 30) && leftBtnStatus.Down)) {
    //We perform frame shift
    shiftImgFrame();
    updateCoordinateMouse(x, y);
    leftBtnStatus.UpAfterDown = false;
  }
  // --- Old ZoomPan algorithm.
}

function zoomOutClick(event) {
  if (event.ctrlKey) {
    streamCmdZoomStop();
  } else {
    streamCmdZoomOut();
  }
}

var websiteRefreshTimer;

function reloadWebSite() {
  const feed = document.getElementById('imageFeed'+monitorId);
  if (feed) feed.innerHTML = feed.innerHTML;
}

function updatePresetLabels() {
  var lblNdx = $j('#ctrlPresetForm option:selected').val();
  $j('#newLabel').val(labels[lblNdx] || '');
}


function changeControl(e) {
  const input = e.target;
  // Where the slider goes back to if zmu could not apply the change
  const previous = ('zmApplied' in input) ? input.zmApplied : input.defaultValue;
  $j.getJSON(zmAuth.appendTo(monitorUrl+'?request=v4l2_settings&mid='+monitorId+'&'+input.name+'='+input.value))
      .done(function(evt) {
        if (evt.result == 'Error') {
          alert(evt.message);
          input.value = previous;
          return;
        }
        if (evt.result == 'Ok') {
          input.zmApplied = input.value;
          evt.controls.forEach(function(control) {
            // zmu printed nothing, so nothing was applied; keep the slider where it is
            if (control.value === '') return;
            const element = $j('#new'+control.control.charAt(0).toUpperCase() + control.control.slice(1));
            if (element.length) {
              element.val(control.value);
              element.attr('title', control.value);
            } else {
              console.error('Element not found for #new'+control.control.charAt(0).toUpperCase() + control.control.slice(1));
            }
          });
        }
      })
      .fail(logAjaxFail);
}

function getSettingsModal() {
  const mid = monitorId;
  $j.getJSON(zmAuth.appendTo(monitorUrl + '?request=modal&modal=settings&mid=' + mid))
      .done(function(data) {
        // The page switched monitors while loading; its Save would change the old one
        if (mid != monitorId) return;
        let modal = $j('#settingsModal');
        if (modal.length) modal.remove();
        insertModalHtml('settingsModal', data.html);
        modal = $j('#settingsModal');
        // Manage the Save button
        $j('#settingsSubmitModal').click(function(evt) {
          evt.preventDefault();
          $j('#settingsForm').submit();
        });
        $j('#newBrightness').change(changeControl);
        $j('#newContrast').change(changeControl);
        $j('#newHue').change(changeControl);
        $j('#newColour').change(changeControl);
      })
      .fail(logAjaxFail);
}

// ajax/events.php lists events it could not delete (archived, no edit rights,
// already gone) in notDeleted, and a refusal comes back as result Error.
function reportUndeletedEvents(data) {
  if (!data.message) return;
  if (data.result == 'Error' || (data.notDeleted && data.notDeleted.length)) {
    alert(Array.isArray(data.message) ? data.message.join("\n") : data.message);
  }
}

function processClicks(event, field, value, row, $element) {
  if (field == 'Delete') {
    if (window.event.shiftKey) {
      var eid = row.Id.replace(/(<([^>]+)>)/gi, '');
      $j.getJSON(thisUrl + '?request=events&task=delete&eids[]='+eid)
          .done(function(data) {
            reportUndeletedEvents(data);
            eventListTable.bootstrapTable('refresh');
          })
          .fail(logAjaxFail);
    } else {
      $j.getJSON(monitorUrl + '?request=modal&modal=delconfirm')
          .done(function(data) {
            insertModalHtml('deleteConfirm', data.html);
            manageDelConfirmModalBtns();
            $j('#deleteConfirm').data('eid', row.Id.replace(/(<([^>]+)>)/gi, ''));
            $j('#deleteConfirm').modal('show');
          })
          .fail(logAjaxFail);
    }
  }
}

// Manage the DELETE CONFIRMATION modal button
function manageDelConfirmModalBtns() {
  document.getElementById("delConfirmBtn").addEventListener("click", function onDelConfirmClick(evt) {
    if (!canEdit.Events) {
      enoperm();
      return;
    }

    var eid = $j('#deleteConfirm').data('eid');

    evt.preventDefault();
    $j.getJSON(thisUrl + '?request=events&task=delete&eids[]='+eid)
        .done(function(data) {
          reportUndeletedEvents(data);
          eventListTable.bootstrapTable('refresh');
          $j('#deleteConfirm').modal('hide');
        })
        .fail(logAjaxFail);
  });

  // Manage the CANCEL modal button
  document.getElementById("delCancelBtn").addEventListener("click", function onDelCancelClick(evt) {
    $j('#deleteConfirm').modal('hide');
  });
}

function refresh_events_table() {
  eventListTable.bootstrapTable('refresh');
}

function controlSetClicked() {
  console.log("Clicked");
  // Always reload: the modal is rendered for one monitor and the page can switch monitors.
  // Load the PTZ Preset modal into the DOM
  const mid = monitorId;
  $j.getJSON(zmAuth.appendTo(monitorUrl + '?request=modal&modal=controlpreset&mid=' + mid))
      .done(function(data) {
        // The page switched monitors while loading; its hidden mid and labels
        // belong to the old monitor.
        if (mid != monitorId) return;
        insertModalHtml('ctrlPresetModal', data.html);
        // The page's labels are those of the monitor it was loaded for; use this monitor's.
        labels = JSON.parse($j('#ctrlPresetForm').attr('data-labels') || '{}');
        updatePresetLabels();
        // Manage the Preset Select box
        $j('#preset').change(updatePresetLabels);
        // Manage the Save button
        $j('#cPresetSubmitModal').click(function(evt) {
          evt.preventDefault();
          $j('#ctrlPresetForm').submit();
        });
        $j('#ctrlPresetModal').modal('show');
      })
      .fail(logAjaxFail);
}

function streamPrepareStart(monitor=null) {
  // The previous monitor may have been a WebSite with a refresh timer
  clearInterval(websiteRefreshTimer);
  // Only enable the settings button for local cameras
  if (!canView.Control) {
    settingsBtn.prop('disabled', true);
    settingsBtn.prop('title', 'Disabled due to lack of Control View permission.');
  } else if (currentMonitor.monitorType != 'Local') {
    settingsBtn.prop('disabled', true);
    settingsBtn.prop('title', 'Settings only available for Local monitors.');
  } else {
    // Load the settings modal into the DOM
    settingsBtn.prop('disabled', false);
    getSettingsModal();
    // Manage the SETTINGS button
    settingsBtn.off('click');
    bindButton('#settingsBtn', 'click', null, function onSettingsClick(evt) {
      evt.preventDefault();
      $j('#settingsModal').modal('show');
    });
  }

  if ((currentMonitor.monitorType != 'WebSite') && monitorData.length) {
    streamStart(monitor);
    if (window.history.length == 1) {
      $j('#closeControl').html('');
    }
    document.querySelectorAll('select[name="scale"]').forEach(function(el) {
      el.onchange = window['changeScale'];
    });
    document.querySelectorAll('select[name="changeRate"]').forEach(function(el) {
      el.onchange = window['changeRate'].bind(el, el);
    });

    if (canView.Events) {
      // Init the bootstrap-table
      // destroy does not remove handlers, and this runs again on every monitor switch
      eventListTable.off('post-body.bs.table click-cell.bs.table all.bs.table');
      eventListTable.bootstrapTable({icons: icons});
      // Update table rows each time after new data is loaded
      eventListTable.on('post-body.bs.table', function(data) {
        $j('#eventList tr:contains("New Event")').addClass('recent');
        $j('.objDetectLink').click(function(evt) {
          evt.preventDefault();
          getObjdetectModal($j(this).data('eid'));
        });
      });

      // Take appropriate action when the user clicks on a cell
      eventListTable.on('click-cell.bs.table', processClicks);

      // Some toolbar events break the thumbnail animation, so re-init eventlistener
      eventListTable.on('all.bs.table', initThumbAnimation);

      // Update table links each time after new data is loaded
      eventListTable.on('post-body.bs.table', function(data) {
        const thumb_ndx = $j('#eventList tr th').filter(function() {
          return $j(this).attr('data-field').toLowerCase().trim() == 'thumbnail';
        }).index();
        eventListTable.find("tr td:nth-child(" + (thumb_ndx+1) + ")").addClass('colThumbnail');
      });
    } // end if canView.Events
  } else if (currentMonitor.monitorRefresh > 0) {
    websiteRefreshTimer = setInterval(reloadWebSite, currentMonitor.monitorRefresh*1000);
  }

  // Manage the generate Edit button
  $j('#editBtn').off('click');
  bindButton('#editBtn', 'click', null, function onEditClick(evt) {
    evt.preventDefault();
    window.location.assign("?view=monitor&mid="+monitorId);
  });

  const el = document.querySelector('.imageFeed');
  if (el) {
    el.addEventListener('mouseenter', handleMouseEnter);
    el.addEventListener('mouseleave', handleMouseLeave);
  }

  // One poller per page: a monitor switch calls this again before the last
  // stream appeared, and that poller would otherwise run forever.
  if (streamPrepareInterval) clearInterval(streamPrepareInterval);
  streamPrepareInterval = setInterval(function() {
    const livestream = document.querySelector('[id ^= "liveStream"]');

    if (!livestream) {
      console.log("No id matching liveStream");
    } else if (livestream.offsetHeight > 20) {
      //You need to wait until the image appears.
      clearInterval(streamPrepareInterval);
      streamPrepareInterval = null;
      document.getElementById('monitor').classList.remove('hidden-shift');
      monitorsSetScale(monitorId);
    }
  }, 100);
  setButtonStateWatch('stopBtn', 'active');
  setTimeout(dataOnClick, 100);
}

function handleMouseEnter(event) {
  //Displaying "Scale" and other buttons at the top of the monitor image
  const id = stringToNumber(this.id);
  //$j('#button_zoom' + id).stop(true, true).slideDown('fast');
  $j('#button_zoom' + id).removeClass('hidden');
}

function handleMouseLeave(event) {
  const id = stringToNumber(this.id);
  //$j('#button_zoom' + id).stop(true, true).slideUp('fast');
  $j('#button_zoom' + id).addClass('hidden');
}

function streamStart(monitor = null) {
  monitorStream = new MonitorStream(monitor ? monitor : monitorData[monIdx]);
  // The rate rendered into the other monitors' streams is the one from page load
  if (watchRate !== null && monitorStream.url_to_zms) {
    monitorStream.url_to_zms = monitorStream.url_to_zms.replace(/&maxfps=[^&]*/, '') + '&maxfps=' + watchRate;
  }

  monitorStream.manageAvailablePlayers(getCookie('zmWatchPlayer'));
  monitorStream.setBottomElement(document.getElementById('bottomBlock'));
  const cookieMuted = getCookie('zmWatchMuted');
  monitorStream.muted = (cookieMuted === null || cookieMuted === 'true') ? true : false; // default to muted
  setChannelStream();
  // Start the fps and status updates. give a random delay so that we don't assault the server
  //monitorStream.setScale($j('#scale').val(), $j('#width').val(), $j('#height').val());
  //monitorsSetScale(monitorId);
  streamCmdPlay(true);
  if (streamMode == 'single') {
    monitorStream.setup_onclick((evt) => {
      const img = (evt && evt.target && evt.target.closest) ? evt.target.closest('img') : null;
      if (img) fetchImage(img);
    });
  } else {
    monitorStream.setup_onmove(handleMove);
  }
  monitorStream.setup_onpause(onPause);
  monitorStream.setup_onplay(onPlay);
  monitorStream.onresize = (width, height) => {
    // Clicks are turned into camera positions with these
    const data = monitorData.find((m) => m.id == monitorStream.id);
    if (data) {
      data.width = data.monitorWidth = width;
      data.height = data.monitorHeight = height;
    }
    monitorsSetScale(monitorId);
  };
  monitorStream.setup_onalarm(refresh_events_table);

  monitorStream.setButton('enableAlarmButton', enableAlmBtn);
  monitorStream.setButton('forceAlarmButton', forceAlmBtn);
  // Only the old ZoomPan uses the button; setButtonState() would unhide it
  if (!panZoomEnabled) monitorStream.setButton('zoomOutBtn', $j('#zoomOutBtn'));
  monitorStream.setButton('analyseBtn', analyseBtn);
  if (canEdit.Monitors) {
    // Will be enabled by streamStatus ajax
    // streamStart() runs for every monitor switch and the buttons are not replaced
    enableAlmBtn.off('click', cmdAlarm).on('click', cmdAlarm);
    forceAlmBtn.off('click', cmdForce).on('click', cmdForce);
  } else {
    forceAlmBtn.prop('title', forceAlmBtn.prop('title') + ': disabled because cannot edit Monitors');
    enableAlmBtn.prop('title', enableAlmBtn.prop('title') + ': disabled because cannot edit Monitors');
  }
  manageStreamQualityVisibility(); // In order for the Auto mode AFTER the start to register the player value .activePlayer and based on this we select the correct "Stream quality", i.e. either the quality for ZMS, or the channel for go2rtc/RTSP2Web
}

function streamReStart(oldId, newId) {
  const monitor_div = document.getElementById('monitor');
  monitor_div.classList.add('hidden-shift');

  currentMonitor = monitorData.find((o) => {
    return parseInt(o["id"]) === newId;
  });
  monitorId = newId;
  filterQuery = '&filter[Query][terms][0][attr]=MonitorId&filter[Query][terms][0][op]=%3d&filter[Query][terms][0][val]='+monitorId;

  //const newMonitorName = document.getElementById('nav-item-cycle'+newId).querySelector('a').textContent;
  document.querySelector('title').textContent = currentMonitor.name;
  const url = new URL(document.location.href);
  url.searchParams.set('mid', monitorId);
  history.pushState(null, "", url);

  zmPanZoom.action('disable', {id: oldId});
  if (monitorStream) {
    monitorStream.isActive = false;
    monitorStream.kill();
  } else {
    console.log("No monitorStream?");
  }

  const el = document.querySelector('.imageFeed');
  el.removeEventListener('mouseenter', handleMouseEnter);
  el.removeEventListener('mouseleave', handleMouseLeave);

  //Change main monitor block
  monitor_div.innerHTML = currentMonitor.streamHTML;

  const volumeControls = document.getElementById('volumeControls'+oldId);
  if (volumeControls) volumeControls.id = 'volumeControls'+newId;
  const volumeSlider = document.getElementById('volumeSlider'+oldId);
  if (volumeSlider) {
    // A WebSite monitor opened directly never had a stream.
    if (monitorStream) monitorStream.destroyVolumeSlider();
    volumeSlider.id = 'volumeSlider'+newId;
  }
  const controlMute = document.getElementById('controlMute'+oldId);
  if (controlMute) controlMute.id = 'controlMute'+newId;

  //Change active element of the navigation menu
  document.getElementById('nav-item-cycle'+oldId).querySelector('a').classList.remove("active");
  document.getElementById('nav-item-cycle'+newId).querySelector('a').classList.add("active");

  //Set global variables from the current monitor
  streamMode = currentMonitor.streamMode;
  controlWhatDisplay(oldId, newId);
  eventListTable.bootstrapTable('destroy');
  // A WebSite monitor has no events to list
  // (css() rather than show() so the .hidden class of the PTZ/events toggle still applies)
  $j('#events').css('display', (currentMonitor.monitorType == 'WebSite') ? 'none' : '');
  applyMonitorControllable();
  //manageChannelStream();
  streamPrepareStart(currentMonitor);
  observeStreamElements();
  // IgorA100 ToDo: This isn't a duplicate initialization. We initialize different objects (in the first case, ".zoompan" is the default, in the second, ".imageFeed"),
  // but PanZoom wasn't fully implemented in panzoom.js for the second ".imageFeed" initialization line.
  zmPanZoom.init();
  zmPanZoom.init({objString: '.imageFeed', disablePan: true, contain: 'inside', additional: true});
  //document.getElementById('monitor').classList.remove('hidden-shift');

  // Remove Event listener for double click
  const elStream = document.querySelectorAll('[id = "wrapperMonitor"]');
  Array.prototype.forEach.call(elStream, (el) => {
    el.removeEventListener('touchstart', doubleTouch);
    el.removeEventListener('dblclick', doubleClickOnStream);
  });
}

function setChannelStream() {
  const streamChannel = document.getElementById('streamChannel');
  manageChannelStream();

  if (-1 === monitorStream.activePlayer.indexOf('zms')) {
    // When switching monitors, cookies may store a channel from the previous monitor that the current monitor does not have.
    let streamChannelValue = getCookie('zmStreamChannel') || currentMonitor.StreamChannel;
    streamChannel.value = streamChannelValue;

    // If the selected option is disabled, find the first enabled option
    if (streamChannel.options[streamChannel.selectedIndex] && streamChannel.options[streamChannel.selectedIndex].disabled) {
      const firstEnabled = streamChannel.querySelector('option:not([disabled])');
      streamChannelValue = firstEnabled ? firstEnabled.value : 'Restream';
    }
    monitorStream.currentChannelStream = streamChannelValue;
    streamChannel.value = streamChannelValue;
  }
}

function manageStreamQualityVisibility() {
  const streamQuality = document.getElementById('streamQuality');
  const streamChannel = document.getElementById('streamChannel');
  const rateControl = document.getElementById('rateControl');

  if (-1 === monitorStream.activePlayer.indexOf('zms')) {
    streamChannel.classList.remove("hidden-shift");
    streamQuality.classList.add("hidden-shift");
    rateControl.classList.add("hidden-shift");
  } else {
    streamQuality.classList.remove("hidden-shift");
    streamChannel.classList.add("hidden-shift");
    rateControl.classList.remove("hidden-shift");
  }
  applyChosen();
}

function applyMonitorControllable() {
  const ptzToggle = document.getElementById('ptzToggle');
  if (!ptzToggle) {
    console.log('ptz toggle is not present. Likely OPT_CONTROL is off');
    return;
  }
  // A monitor with manual actions gets a panel even when it has no control of its own
  if (currentMonitor.monitorControllable || currentMonitor.ptzControls) {
    ptzToggle.classList.remove("disabled");
    ptzToggle.disabled=false;
    sidebarControls.html(currentMonitor.ptzControls);
    // The buttons belong to this monitor's controls, so ask for their state now
    lightStatusReq();
    indicatorLightStatusReq();
    if (ptzVisible) {
      sidebarControls.show();
      ptzToggle.classList.remove("btn-secondary");
      ptzToggle.classList.add("btn-primary");
    } else {
      sidebarControls.hide();
      ptzToggle.classList.remove("btn-primary");
      ptzToggle.classList.add("btn-secondary");
    }
  } else {
    ptzToggle.classList.add("disabled");
    ptzToggle.disabled=true;
    sidebarControls.html('');
    sidebarControls.hide();
  }
  changeObjectClass();
}

// Registering an observer on the current stream and status elements; observing one twice is a no-op
function observeStreamElements() {
  if (!observer) return;
  document.querySelectorAll('[id ^= "liveStream"], .monitorStatus').forEach((el) => observer.observe(el));
}

function initPage() {
// +++ Support of old ZoomPan algorithm
  var useOldZoomPan = getCookie('zmUseOldZoomPan');
  const btnZoomOutBtn = document.getElementById('zoomOutBtn'); //Zoom out button below Frame. She may not
  if (useOldZoomPan) {
    panZoomEnabled = false;
    if (btnZoomOutBtn) {
      btnZoomOutBtn.classList.remove("hidden");
    }
  } else {
    if (btnZoomOutBtn) {
      btnZoomOutBtn.classList.add("hidden");
    }
  }
  $j("#use-old-zoom-pan").click(function() {
    useOldZoomPan = this.checked;
    setCookie('zmUseOldZoomPan', this.checked);
    location.reload();
  });
  document.getElementById('use-old-zoom-pan').checked = useOldZoomPan;
  // --- Support of old ZoomPan algorithm

  // Zone overlays are always in the DOM; #monitor.hide-zones controls them.
  const zonesCookie = getCookie('zmWatchShowZones');
  if (zonesCookie !== null && zonesCookie !== undefined) {
    setZonesVisible(zonesCookie == '1');
  } else {
    const zonesMonitor = document.getElementById('monitor');
    if (zonesMonitor) updateZonesButton(zonesMonitor.classList.contains('hide-zones'));
  }
  if (document.getElementById('toggleZonesButton')) {
    bindButton('#toggleZonesButton', 'click', null, toggleZones);
  }

  // IgorA100 ToDo: This isn't a duplicate initialization. We initialize different objects (in the first case, ".zoompan" is the default, in the second, ".imageFeed"),
  // but PanZoom wasn't fully implemented in panzoom.js for the second ".imageFeed" initialization line.
  zmPanZoom.init();
  zmPanZoom.init({objString: '.imageFeed', disablePan: true, contain: 'inside', additional: true});

  // Manage the BACK button
  bindButton('#backBtn', 'click', null, function onBackClick(evt) {
    evt.preventDefault();
    window.history.back();
  });

  // Don't enable the back button if there is no previous zm page to go back to
  backBtn.prop('disabled', !document.referrer.length);

  // Manage the REFRESH Button
  bindButton('#refreshBtn', 'click', null, function onRefreshClick(evt) {
    evt.preventDefault();
    window.location.reload(true);
  });


  bindButton('#cyclePlayBtn', 'click', null, cycleStart);
  bindButton('#cyclePauseBtn', 'click', null, cyclePause);
  bindButton('#cycleNextBtn', 'click', null, cycleNext);
  bindButton('#cyclePrevBtn', 'click', null, cyclePrev);
  bindButton('#cycleToggle', 'click', null, cycleToggle);
  bindButton('#cyclePeriod', 'change', null, cyclePeriodChange);
  if (monitorData.length > 1 && cycle) {
    cycleStart();
  } else {
    cyclePause();
  }

  // Left/Right switch monitors, as they switch events on the event view.
  $j(document).on('keydown', function(e) {
    e = e || window.event;
    if (!e) return;
    // Keys typed into a field, or used to pick from a select, are that
    // control's own and must not drive the page.
    if (e.target && /^(INPUT|SELECT|TEXTAREA)$/.test(e.target.tagName)) return;
    if ($j('.modal').is(':visible')) return;
    if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
    if (monitorData.length < 2) return;
    if (e.key === 'ArrowLeft') {
      cyclePrev();
    } else if (e.key === 'ArrowRight') {
      cycleNext();
    }
  });

  bindButton('#ptzToggle', 'click', null, ptzToggle);
  if (ZM_WEB_VIEWING_TIMEOUT > 0) {
    var inactivityTime = function() {
      var time;
      resetTimer();
      document.onmousemove = resetTimer;
      document.onkeydown = resetTimer;

      function stopPlayback() {
        // Mouse movement under the open modal re-arms the timer, and that second
        // run sees the cycle already paused.
        if (!idleTimeoutTriggered) idleCycleWas = cycle;
        idleTimeoutTriggered = true;
        streamCmdStop();
        cyclePause();
        let ayswModal = $j('#AYSWModal');
        if (!ayswModal.length) {
          $j.getJSON('?request=modal&modal=areyoustillwatching')
              .done(function(data) {
                ayswModal = insertModalHtml('AYSWModal', data.html);
                ayswModal.on('hidden.bs.modal', function() {
                  idleTimeoutTriggered = false;
                  streamCmdPlay(true);
                  if (idleCycleWas) cycleStart();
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
  } // end setup AYSW

  setInterval(() => {
    //Updating Scale. When quickly scrolling the mouse wheel or quickly pressing Zoom In/Out, you should not set Scale very often.
    if (updateScale) {
      console.log('set scale for ', monitorId);
      monitorsSetScale(monitorId);
      updateScale = false;
    }
  }, 300);

  document.addEventListener('click', function(event) {
    handleClick(event);
  });

  //document.getElementById('monitor').classList.remove('hidden-shift');
  changeObjectClass();

  currentMonitor = monitorData.find((o) => {
    return parseInt(o["id"]) === monitorId;
  });
  if (currentMonitor) {
    applyMonitorControllable();
    streamPrepareStart(currentMonitor);

    // Creating a ResizeObserver Instance
    observer = new ResizeObserver((objResizes) => {
      updateScale = true;
    });

    observeStreamElements();

    // Event listener for double click
    //var elStream = document.querySelectorAll('[id ^= "liveStream"], [id ^= "evtStream"]');
    var elStream = document.querySelectorAll('[id = "wrapperMonitor"]');
    Array.prototype.forEach.call(elStream, (el) => {
      el.addEventListener('touchstart', doubleTouch);
      el.addEventListener('dblclick', doubleClickOnStream);
    });
  } else {
    alert("No monitor found for id "+monitorId);
  }

  // Status-aware light toggle: re-query after each click so the button tracks
  // the real state. Delegated, so it also covers a monitor switched to later;
  // the initial query runs from applyMonitorControllable().
  $j(document).on('click', '.lightToggleBtn', function() {
    setTimeout(lightStatusReq, 800);
  });
  $j(document).on('click', '.indicatorLightToggleBtn', function() {
    setTimeout(indicatorLightStatusReq, 800);
  });
} // initPage

function updateZonesButton(hidden) {
  const button = document.getElementById('toggleZonesButton');
  if (!button) return;
  button.setAttribute('title', hidden ? showZonesString : hideZonesString);
  button.classList.toggle('btn-normal', !hidden);
  button.classList.toggle('btn-secondary', hidden);
  const icon = button.querySelector('.material-icons');
  if (icon) icon.textContent = hidden ? 'layers' : 'layers_clear';
}

function setZonesVisible(visible) {
  const monitor = document.getElementById('monitor');
  if (!monitor) return;
  monitor.classList.toggle('hide-zones', !visible);
  updateZonesButton(!visible);
}

function toggleZones() {
  const monitor = document.getElementById('monitor');
  if (!monitor) return;
  const hidden = monitor.classList.toggle('hide-zones');
  setCookie('zmWatchShowZones', hidden ? '0' : '1');
  updateZonesButton(hidden);
}

function updateFullscreenButton() {
  const btn = document.getElementById('fullscreenBtn');
  if (!btn || !btn.firstElementChild) return;
  if (document.fullscreenElement) {
    btn.firstElementChild.innerHTML = 'fullscreen_exit';
    btn.setAttribute('title', translate["Exit Fullscreen"]);
  } else {
    btn.firstElementChild.innerHTML = 'fullscreen';
    btn.setAttribute('title', translate["Fullscreen"]);
  }
}

function watchFullscreen() {
  const btn = document.getElementById('fullscreenBtn');
  if (btn.firstElementChild.innerHTML == 'fullscreen') {
    const content = document.getElementById('content');
    openFullscreen(content);
    btn.firstElementChild.innerHTML = 'fullscreen_exit';
    btn.setAttribute('title', translate["Exit Fullscreen"]);
  } else {
    closeFullscreen();
    btn.firstElementChild.innerHTML = 'fullscreen';
    btn.setAttribute('title', translate["Fullscreen"]);
  }
}

document.addEventListener('fullscreenchange', updateFullscreenButton);

function watchAllEvents() {
  window.location.replace(currentMonitor.urlForAllEvents);
}

function toggleAnalyseFrames() {
  if (!monitorStream) return;
  // Read current state from MonitorStream (server may have changed it)
  analyse_frames = !monitorStream.analyse_frames;
  monitorStream.show_analyse_frames(analyse_frames);
}

var cycleIntervalId;
var secondsToCycle = 0;

function nextCycleView() {
  const stream = (monitorStream) ? monitorStream.getAVStream() : null;
  const playerErrorLimitReached = monitorStream && monitorStream.selectedPlayer && monitorStream.getCountStreamErrors(monitorStream.player) >= monitorStream.limitCountErrors;
  // A WebSite monitor has no video to wait for, so count down on it too.
  if ((currentMonitor.monitorType == 'WebSite') || (stream && stream.readyState >= 2)) secondsToCycle --;
  if (secondsToCycle<=0 || (monitorStream && monitorStream.fatalError) || playerErrorLimitReached) {
    cycleNext();
  }
  $j('#secondsToCycle').text(secondsToCycle);
}

function cyclePause() {
  clearInterval(cycleIntervalId);
  cycle = false;
  $j('#cyclePauseBtn').hide();
  $j('#cyclePlayBtn').show();
}

function cycleStart() {
  // Drop any interval already running before taking a new id. Several callers
  // can reach this without a cyclePause() in between - the play button, the
  // are-you-still-watching modal closing, and startPage() on every restore -
  // and the old id is unrecoverable once overwritten, so the orphan ticks on
  // and cyclePause() can only ever stop the last one. refs #5135
  clearInterval(cycleIntervalId);
  if (secondsToCycle == 0) secondsToCycle = $j('#cyclePeriod').val();
  cycleIntervalId = setInterval(nextCycleView, 1000);
  cycle = true;
  $j('#cyclePauseBtn').show();
  $j('#cyclePlayBtn').hide();
}

function cycleStop() {
  secondsToCycle = 0;
  $j('#secondsToCycle').text('');
  cyclePause();
}

// FIXME this runs within the interval handler and can take >50ms which will cause chrome to complain.
function cycleNext() {
  clearInterval(cycleIntervalId);
  secondsToCycle = 0; // the next monitor gets a full period
  const oldId = monitorData[monIdx].id;
  monIdx = (++monIdx) % monitorData.length;
  if (!monitorData[monIdx]) {
    console.log('No monitorData for ' + monIdx, monitorData.length);
  }
  const newId = monitorData[monIdx].id;

  // +++ Start next monitor
  streamReStart(oldId, newId);
  if (cycle) cycleStart();
}

function cyclePrev() {
  clearInterval(cycleIntervalId);
  secondsToCycle = 0; // the next monitor gets a full period
  const oldId = monitorData[monIdx].id;
  monIdx = (monIdx <= 0) ? monitorData.length - 1 : monIdx-1;
  if (!monitorData[monIdx]) {
    console.log('No monitorData for ' + monIdx);
  }
  const newId = monitorData[monIdx].id;

  // +++ Start previous monitor
  streamReStart(oldId, newId);
  if (cycle) cycleStart();
}

function cyclePeriodChange() {
  const cyclePeriodSelect = $j('#cyclePeriod');
  setCookie('zmCyclePeriod', cyclePeriodSelect.val());
}

function cycleToggle(e) {
  const button = $j('#cycleToggle');
  if (sidebarView.is(":visible")) {
    sidebarView.hide();
    setCookie('zmCycleShow', false);
  } else {
    sidebarView.show();
    setCookie('zmCycleShow', true);
  }
  button.toggleClass('btn-secondary');
  button.toggleClass('btn-primary');
  changeObjectClass();
  monitorsSetScale(monitorId);
}

function ptzToggle(e) {
  const button = $j('#ptzToggle');
  if (sidebarControls.is(":visible")) {
    sidebarControls.hide();
    ptzVisible = false;
  } else {
    sidebarControls.show();
    ptzVisible = true;
  }
  setCookie('ptzShow', ptzVisible);
  button.toggleClass('btn-secondary');
  button.toggleClass('btn-primary');
  changeObjectClass();
  monitorsSetScale(monitorId);
}

function changeRate(e) {
  const newvalue = $j(e).val();
  if (1) {
    monitorStream.streamCommand({command: CMD_MAXFPS, maxfps: newvalue});
  } else {
    streamImage = $j('#liveStream'+monitorData[monIdx].id);
    const oldsrc = streamImage.attr('src');
    streamImage.attr('src', ''); // stop streaming
    console.log(newvalue);
    if (newvalue == '0') {
      // Unlimited
      streamImage.attr('src', oldsrc.replace(/maxfps=\d+/i, 'maxfps=0.00100'));
    } else {
      streamImage.attr('src', oldsrc.replace(/maxfps=\d+/i, 'maxfps='+newvalue));
    }
  }
  watchRate = newvalue;
  setCookie('zmWatchRate', newvalue);
}

function getObjdetectModal(eid) {
  $j.getJSON(thisUrl + '?request=modal&modal=objdetect&eid=' + eid)
      .done(function(data) {
        insertModalHtml('objdetectModal', data.html);
        $j('#objdetectModal').modal('show');
      })
      .fail(function(jqxhr) {
        console.log("Fail get objdetect details");
        logAjaxFail(jqxhr);
      });
}

function changeObjectClass() {
  if (sidebarView.is(":visible") && sidebarControls.is(":visible")) { //LEFT + RIGHT
    sidebarView.removeClass(classSidebarL).addClass(classSidebarL);
    sidebarControls.removeClass(classSidebarR).addClass(classSidebarR);
    wrapperMonitor.removeClass(classMonitorW_SB_LR).removeClass(classMonitorW_SB_L).removeClass(classMonitorW_SB_R).removeClass(classMonitorWO_SB).addClass(classMonitorW_SB_LR);
  } else if (sidebarView.is(":visible") && !sidebarControls.is(":visible")) { //LEFT
    sidebarView.removeClass(classSidebarL).addClass(classSidebarL);
    sidebarControls.removeClass(classSidebarR);
    wrapperMonitor.removeClass(classMonitorW_SB_LR).removeClass(classMonitorW_SB_L).removeClass(classMonitorW_SB_R).removeClass(classMonitorWO_SB).addClass(classMonitorW_SB_L);
  } else if (!sidebarView.is(":visible") && sidebarControls.is(":visible")) { //RIGHT
    sidebarView.removeClass(classSidebarL);
    sidebarControls.removeClass(classSidebarR).addClass(classSidebarR);
    wrapperMonitor.removeClass(classMonitorW_SB_LR).removeClass(classMonitorW_SB_L).removeClass(classMonitorW_SB_R).removeClass(classMonitorWO_SB).addClass(classMonitorW_SB_R);
  } else if (!sidebarView.is(":visible") && !sidebarControls.is(":visible")) { //NOT
    sidebarView.removeClass(classSidebarL);
    sidebarControls.removeClass(classSidebarR);
    wrapperMonitor.removeClass(classMonitorW_SB_LR).removeClass(classMonitorW_SB_L).removeClass(classMonitorW_SB_R).removeClass(classMonitorWO_SB).addClass(classMonitorWO_SB);
  }
}

function panZoomIn(el) {
  zmPanZoom.zoomIn(el);
}

function panZoomOut(el) {
  zmPanZoom.zoomOut(el);
}

function panZoomEventPanzoomzoom(event) {
  //Temporarily not in use
  /*
  const obj = event.target;
  const parent = obj.parentNode;
  const objDim = obj.getBoundingClientRect();
  const parentDim = parent.getBoundingClientRect();
  const top = objDim.top - parentDim.top;
  const h = objDim.height + top;
  console.log("object", obj);
  console.log("parentDim:", parentDim);
  console.log("objDim:", objDim);
  console.log("H:", h);
  if (h>30) {
    parent.style.height = h+'px';
    console.log('panzoomzoom', event.detail) // => { x: 0, y: 0, scale: 1 }
  }
  */
}

function panZoomEventPanzoomchange(event) {

}

function monitorChangeStreamChannel() {
  const streamChannel = $j('#streamChannel').val();
  monitorStream.currentChannelStream = streamChannel;
  setCookie('zmStreamChannel', streamChannel);
  if ((monitorStream.activePlayer) && (-1 !== monitorStream.activePlayer.indexOf('go2rtc') || -1 !== monitorStream.activePlayer.indexOf('rtsp2web'))) {
    streamCmdStop();
    setTimeout(function() {
      monitorStream.isActive = true;
      monitorStream.start(streamChannel);
      onPlay();
      monitorsSetScale(monitorId);
    }, 300);
  }
}

function changePlayer() {
  const player = $j('#player').val();
  setCookie('zmWatchPlayer', player);
  if (monitorStream.audioMotion && monitorStream.audioMotion.destroy) monitorStream.audioMotion.destroy();

  monitorStream.destroyVolumeSlider();
  streamCmdStop(); // takes care of button state and calls stream.kill()
  monitorStream.setPlayer(player);
  setChannelStream();
  setTimeout(function() {
    streamCmdPlay(true);
    manageStreamQualityVisibility();
    monitorsSetScale(monitorId);
  }, 300);
  /*return;

  setTimeout(function() {
    monitorStream.start();
    onPlay();
  }, 300);*/
}

function controlWhatDisplay(oldId, newId) {
  const selectorWhatDisplay = document.getElementById('whatDisplay');
  const defaultWhatDisplay = (monitorStream) ? monitorStream.whatDisplay : 'OnlyVideo';
  const imageFeed = document.getElementById('imageFeed'+monitorId);
  let noAudioMotion = false;
  let noVideo = false;
  if (!selectorWhatDisplay || (-1 !== selectorWhatDisplay.value.toLowerCase().indexOf('default'))) { // Default monitor settings
    if (defaultWhatDisplay && (-1 === defaultWhatDisplay.toLowerCase().indexOf('audio'))) noAudioMotion = true;
    if (defaultWhatDisplay && (-1 === defaultWhatDisplay.toLowerCase().indexOf('video'))) noVideo = true;
  } else {
    if (-1 === selectorWhatDisplay.value.toLowerCase().indexOf('audio')) noAudioMotion = true;
    if (-1 === selectorWhatDisplay.value.toLowerCase().indexOf('video')) noVideo = true;
  }
  if (noAudioMotion) {
    destroyAudioMotion(oldId);
    if (monitorStream && monitorStream.updateStreamInfoStatusTrack) monitorStream.updateStreamInfoStatusTrack('');
  } else {
    if (monitorStream.activePlayer.indexOf("zms") === -1) {
      connectAudioMotion(newId);
    } else {
      monitorStream.updateStreamInfoStatusTrack("");
    }
  }
  if (imageFeed) imageFeed.setAttribute("data-not-display-video", noVideo);
}

function changeWhatDisplay() {
  setCookie('zmWhatDisplay', $j('#whatDisplay').val());
  controlWhatDisplay(monitorId, monitorId);
}

// Kick everything off
$j( window ).on("load", initPage);

var prevStateStarted = null;
var prevStateCycle = null;
document.addEventListener('visibilitychange', () => {
  if (document.visibilityState === "hidden") {
    clearTimeout(TimerHideShow);
    TimerHideShow = setTimeout(function() {
      //Stop monitor when closing or hiding page
      stopPage();
    }, 15*1000);
  } else {
    //Start monitor when show page
    startPage();
  }
});

document.addEventListener('freeze', () => {
  console.log('FREEZE');
  stopPage();
});

document.addEventListener('resume', () => {
  console.log('RESUME');
  setTimeout(() => {
    if (!document.hidden) {
      startPage();
    }
  }, 100);
});

window.addEventListener('pagehide', () => {
  console.log('PAGEHIDE');
  stopPage();
});

window.addEventListener('pageshow', () => {
  console.log('PAGESHOW');
  setTimeout(() => {
    if (!document.hidden) {
      startPage();
    }
  }, 100);
});

var pageStopped = false;
function stopPage() {
  // Avoid calling stopPage() twice, as stopPage() can be called asynchronously from different places.
  // For example, if 'freeze' is triggered earlier than 15 seconds after visibilityState === "hidden"
  TimerHideShow = clearTimeout(TimerHideShow);
  // A second call would see the stream already stopped and the cycle already
  // paused, and overwrite the state startPage() needs to restore.
  if (pageStopped) return;
  pageStopped = true;
  prevStateCycle = cycle;
  if (prevStateCycle) cycleStop();
  if (monitorStream) {
    if (monitorStream.started) {
      if ((monitorStream.zmsState == 'paused') || (monitorStream.element.video && monitorStream.element.video.paused) || monitorStream.element.paused) {
        prevStateStarted = 'paused';
      } else {
        prevStateStarted = 'played';
        //Stop only if playing (not paused).
        // We might want to continue status updates so that alarm sounds etc still happen
        monitorStream.isActive = false;
        monitorStream.stop();
      }
    } else {
      prevStateStarted = 'stopped';
    }
  }
}

function startPage() {
  // Always clear it because the return to visibility might happen before timeout
  TimerHideShow = clearTimeout(TimerHideShow);
  pageStopped = false;
  // The stream src still carries the auth hash from before we were hidden. If
  // we were away long enough for it to expire, get a fresh one before starting
  // anything, otherwise zms 403s the reconnect (auth-helpers.js).
  whenAuthFresh(function() {
    if (monitorStream && prevStateStarted == 'played' && !idleTimeoutTriggered) {
      prevStateStarted = null;
      onPlay(); //Set the correct state of the player buttons.
      monitorStream.isActive = true;
      monitorStream.start(monitorStream.currentChannelStream);
      monitorsSetScale(monitorId);
    //} else if (prevStateStarted != 'paused') {
    } else if (monitorStream && monitorStream.element && ((monitorStream.zmsState == 'paused') || (monitorStream.element.video && monitorStream.element.video.paused) || monitorStream.element.paused)) {
      prevStateStarted = null;
    }
    // Clear it the way prevStateStarted is cleared above: startPage() runs on
    // visibilitychange, resume and pageshow, and a restore fires more than one
    // of those. refs #5135
    if (prevStateCycle) {
      prevStateCycle = null;
      cycleStart();
    }
  });
}

function setButtonStateWatch(element_id, btnClass) {
  //Temporary function so as not to break anything else, because analysis of the setButtonState function in skin.js is required,
  //and also review the logic of the buttons and more (if (this.onplay) this.onplay() in MonitorStream.js)  var element = document.getElementById(element_id);
  var element = document.getElementById(element_id);
  if ( element ) {
    element.className = btnClass;
    if (btnClass == 'unavail') {
      element.disabled = true;
    } else {
      element.disabled = false;
    }
  } else {
    console.log('Element was null or not found in setButtonState. id:'+element_id);
  }
}
