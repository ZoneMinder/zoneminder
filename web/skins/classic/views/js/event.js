"use strict";
var eventStats = $j('#eventStats');
var eventVideo = $j('#eventVideo');
var wrapperEventVideo = $j('#wrapperEventVideo');
var videoFeed = $j('#videoFeed');
var eventStatsTable = $j('#eventStatsTable');
var eventStatsDetails = $j('#eventStatsDetails');
var backBtn = $j('#backBtn');
var archiveBtn = $j('#archiveBtn');
var unarchiveBtn = $j('#unarchiveBtn');
var editBtn = $j('#editBtn');
var exportBtn = $j('#exportBtn');
var downloadBtn = $j('#downloadBtn');
var statsBtn = $j('#statsBtn');
var deleteBtn = $j('#deleteBtn');
var prevEventId = 0;
var nextEventId = 0;
var prevEventStartTime = 0;
var nextEventStartTime = 0;
var PrevEventDefVideoPath = "";
var NextEventDefVideoPath = "";
var currEventId = null;
var CurEventDefVideoPath = null;
var vid = null;
// Seconds per frame for video.js frame stepping, from the event as it is now. Without a usable frame count (an event still recording has none) assume 25 fps.
function frameSeconds() {
  const spf = parseFloat(eventData.Length) / parseFloat(eventData.Frames);
  return (isFinite(spf) && spf > 0) ? Math.round(spf*1000000)/1000000 : 1/25;
}
var intervalRewind;
var gapCountdownTimer = null; // countdown to the next event after a gap
var revSpeed = .5;
var cueFrames = null; //make cueFrames available even if we don't send another ajax query
var cueSeries = null; //parsed levels for the cue graph, rebuilt whenever it is rendered
var streamCmdInterval = null;
var streamStatus = null;
var lastEventId = 0;
// The next/prev events we tell zms about; see event-zms-hints.js. Set in initPage.
let zmsHints = null;
var zmsBroke = false; //Use alternate navigation if zms has crashed
var wasHidden = false;
var availableTags = [];
var selectedTags = [];
var addingTagIds = {}; // tags with an addtag request in flight, so a second Enter or click can't add one twice
var realEventWidth = 0;
// The monitor the page's elements (stream, zoom buttons, zones, PanZoom) were
// built for. On the zms path eventData can move on to another monitor's event
// without a page load (refs #4186); see domMonitorId().
let pageMonitorId = null;
// Whether the zones were showing when hidden for another monitor's event, or
// null while they are not hidden for that reason.
let zonesShownBeforeHiding = null;
var realEventHeight = 0;
var prevStateStarted = null;

var PrevCoordinatFrame = {x: null, y: null};
var coordinateMouse = {
  start_x: null, start_y: null,
  shiftMouse_x: null, shiftMouse_y: null,
  shiftMouseForTrigger_x: null, shiftMouseForTrigger_y: null
};
var leftBtnStatus = {Down: false, UpAfterDown: false};
var updateScale = false; //Scale needs to be updated
var currentScale = 100; // Temporarily, because need to put things in order with the "scale" variable = "select" block

$j(document).on("keydown", "", function(e) {
  e = e || window.event;
  // The image viewer (GLightbox) handles its own keys while it is open.
  if (isLightboxOpen()) return;
  if (!$j(".tag-input").is(":focus")) {
    // Keys typed into a field, or used to pick from a select, are that
    // control's own and must not drive the player or the page.
    const typing = !!(e.target && /^(INPUT|SELECT|TEXTAREA)$/.test(e.target.tagName));
    if ( $j(".modal").is(":visible") ) {
      if (e.key === "Enter") {
        // Enter in the notes textarea is a new line, not Save.
        if (e.target && e.target.tagName === 'TEXTAREA') return;
        if ( $j("#deleteConfirm").is(":visible") ) {
          $j("#delConfirmBtn").click();
        } else if ( $j("#eventDetailModal").is(":visible") ) {
          $j("#eventDetailSaveBtn").click();
        }
      } else if (e.key === "Escape") {
        // Modals emitted with data-keyboard="false", such as the event edit
        // modal, refuse keyboard dismissal. Escape here must not override
        // that and throw away what was typed.
        const modal = (e.target && e.target.closest && e.target.closest('.modal')) ||
          (document.querySelector && document.querySelector('.modal.show'));
        if (modal && modal.getAttribute('data-keyboard') === 'false') return;
        $j(".modal").modal('hide');
      } else {
        console.log('Modal is visible: key not implemented: ', e.key, '  keyCode: ', e.keyCode);
      }
    } else if (!typing) {
      if (e.key === "ArrowLeft" && !e.altKey) {
        prevEvent();
      } else if (e.key === "ArrowRight" && !e.altKey) {
        nextEvent();
      } else if (e.key === "Delete") {
        if ( $j("#deleteBtn").is(":disabled") == false ) {
          $j("#deleteBtn").click();
        }
      } else if (e.keyCode === 32) {
        // space bar for Play/Pause
        if ( $j("#playBtn").is(":visible") ) {
          playClicked();
        } else {
          pauseClicked();
        }
      } else if (e.key === "ArrowDown") {
        if (e.ctrlKey) {
          addTag(availableTags[0]);
        } else {
          $j("#tagInput").focus();
          showDropdown();
        }
      } else if (e.ctrlKey && (e.shift || e.shiftKey)) {
        //Panning (moving the enlarged frame)
      } else if (e.shift || e.shiftKey) {
        //Panning
      } else {
        console.log('Modal is not visible: key not implemented: ', e.key, '  keyCode: ', e.keyCode);
      }
    }
  }
});

function streamReq(data) {
  if (zmAuth.hash) data.auth = zmAuth.hash;
  data.connkey = connKey;
  data.view = 'request';
  data.request = 'stream';

  $j.getJSON(zmAuth.appendTo(monitorUrl), data)
      .done(getCmdResponse)
      .fail(logAjaxFail);
}

// hh:mm:ss for a number of milliseconds. The hours do not wrap at 24, as a
// gap between two events can be longer than a day.
function formatCountdown(ms) {
  const total = Math.floor(Math.max(ms, 0) / 1000);
  const pad = (n) => (n < 10 ? '0' : '') + n;
  return pad(Math.floor(total / 3600)) + ':' + pad(Math.floor(total % 3600 / 60)) + ':' + pad(total % 60);
}

function cancelGapCountdown() {
  if (gapCountdownTimer !== null) {
    clearInterval(gapCountdownTimer);
    gapCountdownTimer = null;
  }
  $j('.vjsMessage').remove();
}

// Function called when video.js hits the end of the video
function vjsReplay() {
  switch ( replayMode.value ) {
    case 'none':
      break;
    case 'single':
      vid.play();
      break;
    case 'all':
      if ( nextEventId == 0 ) {
        const overLaid = $j('#videoobj');
        overLaid.append('<p class="vjsMessage" style="height: '+overLaid.height()+'px; line-height: '+overLaid.height()+'px;">No more events</p>');
      } else {
        if (!eventData.EndDateTime) {
          // No EndTime but have a next event, just go to it.
          streamNext(true);
          return;
        }
        const endTime = Date.parse(String(eventData.EndDateTime).replace(' ', 'T'));
        if (isNaN(endTime)) {
          console.error('Got no date from ', eventData);
          streamNext(true);
          return;
        } else {
          const nextStartTime = nextEventStartTime;
          if ( nextStartTime <= endTime ) {
            streamNext(true);
            return;
          }
          vid.pause();
          const overLaid = $j("#videoobj");
          overLaid.append('<p class="vjsMessage" style="height: '+overLaid.height()+'px; line-height: '+overLaid.height()+'px;"></p>');
          const gapEnd = Date.now() + (nextStartTime - endTime);
          const messageP = $j('.vjsMessage');
          clearInterval(gapCountdownTimer);
          gapCountdownTimer = setInterval(function() {
            const remainder = gapEnd - Date.now();
            if ( remainder <= 0 ) {
              clearInterval(gapCountdownTimer);
              gapCountdownTimer = null;
              streamNext(true);
              return;
            }
            messageP.html(formatCountdown(remainder) + ' to next event.');
          }, 1000);
        } // end if valid date object
      } // end if have nextEventId
      break;
    case 'gapless':
      streamNext(true);
      break;
  }
} // end function vjsReplay

function initialAlarmCues(eventId) {
  //get frames data for alarmCues and inserts into html
  $j.getJSON(thisUrl + '?view=request&request=status&entity=frames&id=' + eventId)
      .done(setAlarmCues)
      .fail(logAjaxFail);
}

function setAlarmCues(data) {
  if (!data) {
    zmError('No data in setAlarmCues for event ' + eventData.Id);
  } else if (!data.frames) {
    zmError('No data.frames in setAlarmCues for event ' + eventData.Id);
  } else {
    cueFrames = data.frames;
    const alarmSpans = renderAlarmCues(vid ? $j("#videoobj") : $j("#evtStream"));//use videojs width or zms width
    $j('#alarmCues').html(alarmSpans);
  }
}

function renderAlarmCues(containerEl) {
  // Length and Delta are decimal columns, sent as text: compare them as numbers.
  const event_length = (!cueFrames.length || (parseFloat(eventData.Length) > parseFloat(cueFrames[cueFrames.length - 1].Delta))) ? eventData.Length : cueFrames[cueFrames.length - 1].Delta;
  const width = containerEl.width();

  const label_count = 10;
  const label_seconds = parseFloat(event_length / label_count);
  const date = new Date(String(eventData.StartDateTime).replace(' ', 'T'));
  const labels = [];
  for (let i = 0; i < label_count; i += 1) {
    labels.push({t: i * label_seconds, text: date.toLocaleTimeString()});
    date.setTime(date.getTime() + label_seconds * 1000);
  }

  if (!(cueFrames && cueFrames.length)) {
    console.log('No cue frames for event');
    cueSeries = null;
    return renderLevelGraph({
      samples: [], bands: [], labels: labels,
      width: width, height: cueGraphHeight(),
      eventLength: parseFloat(event_length), motionMax: 0,
      hasAudio: false, hasScores: false,
    });
  }

  // Held for the hover readout in progressBarNav, so moving the mouse does not
  // re-parse every frame row.
  cueSeries = levelGraphSeries(cueFrames, parseFloat(event_length));

  return renderLevelGraph({
    samples: cueSeries.samples,
    bands: levelGraphBands(cueSeries.samples, parseFloat(event_length)),
    labels: labels,
    width: width,
    height: cueGraphHeight(),
    eventLength: parseFloat(event_length),
    motionMax: cueSeries.motionMax,
    hasAudio: cueSeries.hasAudio,
    hasScores: cueSeries.hasScores,
  });
}

// The stylesheet owns the height so a skin can change it; this reads back what
// it chose rather than duplicating the number in JS.
function cueGraphHeight() {
  const el = document.getElementById('alarmCues');
  const styled = el ? parseFloat(window.getComputedStyle(el).height) : 0;
  return (styled > 0) ? styled : 48;
}

function changeCodec() {
  location.replace(thisUrl + '?view=event&eid=' + eventData.Id + filterQuery + sortQuery+'&codec='+$j('#codec').val());
}

function deltaScale() {
  return parseInt(currentScale/100*$j('#streamQuality').val()); // "-" - Decrease quality, "+" - Increase image quality in %
}

// The monitor id in the page's element ids and PanZoom, which stay those of the
// event the page was loaded for. The first call is before zms can have moved on.
function domMonitorId() {
  if (pageMonitorId === null) pageMonitorId = eventData.MonitorId;
  return pageMonitorId;
}

function changeScale() {
  // `eventData.Width` & `eventData.Height` may be set incorrectly in the monitor settings (in terms of both resolution and aspect ratio), while `realEventWidth` might not yet be defined because the video has not finished loading.
  const eventDataWidth = (realEventWidth !=0) ? realEventWidth : eventData.Width;
  const eventDataHeight = (realEventHeight !=0) ? realEventHeight : eventData.Height;
  const scaleSel = $j('#scale').val();
  const stream = document.getElementById('videoFeedStream' + domMonitorId());
  let newWidth;
  let newHeight;
  const eventViewer = $j(vid ? '#videoobj' : '#evtStream');
  const alarmCue = $j('#alarmCues');
  const bottomEl = $j('#replayStatus');
  const landscape = eventDataWidth / eventDataHeight > 1 ? true : false; //Image orientation.

  setCookie('zmEventScale'+eventData.MonitorId, scaleSel);

  /*!!! eventData.Width & eventData.Height may differ from the actual size of the broadcast frame due to the "Capture Resolution (pixels)" setting on the source page of the monitor settings !!!*/
  /*!!! Because of this, the Scale is not correct. For example, when recording in 4k, Capture Resolution = FHD, the image with a width of 600px looks terrible! */

  let newSize;
  let streamOverflow = 'hidden';
  if (scaleSel == '100') {
    //Actual, 100% of original size
    newWidth = eventDataWidth;
    newHeight = eventDataHeight;
    currentScale = 100;
    streamOverflow = 'auto hidden';
  } else if (scaleSel == '0') {
    //Auto, Width is calculated based on the occupied height so that the image and control buttons occupy the visible part of the screen.
    newSize = scaleToFit(eventDataWidth, eventDataHeight, eventViewer, bottomEl, $j('#wrapperEventVideo'));
    newWidth = newSize.width;
    newHeight = newSize.height;
    currentScale = newSize.autoScale ? newSize.autoScale : 100;
  } else if (scaleSel == 'fit_to_width') {
    //Fit to screen width
    newSize = scaleToFit(eventDataWidth, eventDataHeight, eventViewer, false, $j('#wrapperEventVideo'));
    newWidth = newSize.width;
    newHeight = newSize.height;
    currentScale = newSize.autoScale ? newSize.autoScale : 100;
  } else if (scaleSel.indexOf("px") > -1) {
    newSize = scaleToFit(eventDataWidth, eventDataHeight, eventViewer, false, $j('#wrapperEventVideo')); // Only for calculating the maximum width!
    let w = 0;
    let h = 0;
    if (landscape) {
      w = Math.min(stringToNumber(scaleSel), newSize.width);
      h = w / (eventDataWidth / eventDataHeight);
    } else {
      h = Math.min(stringToNumber(scaleSel), newSize.height);
      w = h * (eventDataWidth / eventDataHeight);
    }
    newWidth = parseInt(w);
    newHeight = parseInt(h);
    currentScale = parseInt(w / eventDataWidth * 100);
  }

  // videoFeedStream is absent when the player is sized before the page DOM is
  // built (gapless playback sizes on DOMContentLoaded), so guard the element
  // rather than dereferencing a null style.
  if (stream) stream.style.overflow = streamOverflow;

  console.log(`Real dimensions: ${eventDataWidth} X ${eventDataHeight}, Scale: ${currentScale}, deltaScale: ${deltaScale()}, New dimensions: ${newWidth} X ${newHeight}`);

  eventViewer.width(newWidth);
  eventViewer.height(newHeight);
  if (vid) {
    // event.php opens the next page at this size, so in gapless playback, where each event is
    // a page load, the video doesn't resize once the page has loaded.
    setCookie('zmEventVideoSize'+eventData.MonitorId, newWidth + 'x' + newHeight);
  }
  if (!vid) { // zms needs extra sizing
    streamScale(currentScale);
    drawProgressBar();
  }
  if (cueFrames) {
    //just re-render alarmCues.  skip ajax call
    alarmCue.html(renderAlarmCues(eventViewer));
  }

  setButtonSizeOnStream();
  // After a resize, check if we still have room to display the event stats table
  onStatsResize(newWidth);

  //updateScale = true;

  /* OLD version
  scale = parseFloat($j('#scale').val());
  setCookie('zmEventScale'+eventData.MonitorId, scale);

  let newWidth;
  let newHeight;
  const eventViewer = $j(vid ? '#videoobj' : '#evtStream');

  const alarmCue = $j('#alarmCues');
  const bottomEl = $j('#replayStatus');

  if (!scale) {
    const newSize = scaleToFit(eventData.Width, eventData.Height, eventViewer, bottomEl, $j('#wrapperEventVideo'));
    newWidth = newSize.width;
    newHeight = newSize.height;
    scale = newSize.autoScale;
  } else {
    $j(window).off('resize', endOfResize); //remove resize handler when Scale to Fit is not active
    newWidth = eventData.Width * scale / SCALE_BASE;
    newHeight = eventData.Height * scale / SCALE_BASE;
  }
  eventViewer.width(newWidth);
  eventViewer.height(newHeight);
  if (!vid) { // zms needs extra sizing
    streamScale(scale);
    drawProgressBar();
  }
  if (cueFrames) {
    //just re-render alarmCues.  skip ajax call
    alarmCue.html(renderAlarmCues(videoFeed));
  }

  // After a resize, check if we still have room to display the event stats table
  onStatsResize(newWidth);
  */
} // end function changeScale

function changeStreamQuality() {
  const streamQuality = $j('#streamQuality').val();
  setCookie('zmStreamQuality', streamQuality);
  streamScale(currentScale);
}

function changeReplayMode() {
  const replayMode = $j('#replayMode').val();
  setCookie('replayMode', replayMode);
  // FIXME don't need to refresh, can just tell zms
  refreshWindow();
}

// rate is in % so 100 would be 1x. The rate the page opened with is the cookie's
// or the request's. A native player cannot start in reverse or stopped, so for
// those the select says what is actually playing rather than the saved rate.
function applyInitialRate() {
  if (rate > 0) {
    vid.playbackRate(rate/100);
  } else {
    $j('select[name="rate"]').val(100);
    setCookie('zmEventRate', 100);
  }
}

function changeRate() {
  const rate = parseInt($j('select[name="rate"]').val());

  if (!rate) {
    pauseClicked();
  } else if (rate < 0) {
    if (vid) { //There is no reverse play with mp4.  Set the speed to 0 and manually set the time back.
      cancelGapCountdown();
      // The rate the user picked is the reverse speed. This used to look it up
      // as rates[rates.indexOf(-rate)-1]/100, which steps one entry further
      // down the shared rate list and so ran every reverse rate a notch too
      // slow: -1/2x played at 1/4x and -16x at 10x. -1/4x was worse than slow,
      // because one step below 25 in that list is 0, so it did not move at all.
      revSpeed = -rate/100;
      clearInterval(intervalRewind);
      intervalRewind = setInterval(function() {
        if (vid.currentTime() <= 0) {
          // As the pause button does: the ticks left playbackRate at 0, so Play would not move
          stopFastRev();
          vid.pause();
        } else {
          vid.playbackRate(0);
          vid.currentTime(vid.currentTime() - (revSpeed/2)); //Half of reverse speed because our interval is 500ms.
        }
      }, 500); //500ms is a compromise between smooth reverse and realistic performance
    } else {
      streamReq({command: CMD_VARPLAY, rate: rate});
    } // end if vid
  } else { // Forward rate
    if ( vid ) {
      // Leaving reverse has to stop the rewind interval. It was left running,
      // so picking a forward rate after a reverse one kept dragging
      // currentTime backwards and resetting playbackRate to 0 on every tick
      // while the player was supposedly running forwards. stopFastRev() is not
      // usable here: it rewrites the rate select to 1x, undoing the choice
      // being applied.
      stopRewind();
      vid.playbackRate(rate/100);
    } else {
      streamReq({command: CMD_VARPLAY, rate: rate});
    }
  }
  setCookie('zmEventRate', rate);
} // end function changeRate

function getCmdResponse(respObj, respText) {
  if ( checkStreamForErrors('getCmdResponse', respObj) ) {
    console.log('Got an error from getCmdResponse');
    console.log(respObj);
    console.log(respText);
    zmsBroke = true;
    return;
  }

  zmsBroke = false;

  streamStatus = respObj.status;
  if (!streamStatus) {
    console.log('No status in respObj');
    console.log(respObj);
    return;
  } else if (streamStatus.duration && ( streamStatus.duration != parseFloat(eventData.Length) )) {
    eventData.Length = streamStatus.duration;
  }
  if (streamStatus.progress > parseFloat(eventData.Length)) {
    console.log("Limiting progress to " + streamStatus.progress + ' >= ' + parseFloat(eventData.Length) );
    //streamStatus.progress = parseFloat(eventData.Length);
  } //Limit progress to reality

  const eventId = streamStatus.event;
  if (lastEventId) {
    if (eventId != lastEventId) {
      //Doesn't run on first load, prevents a double hit on event and nearEvents ajax
      eventQuery(eventId);
      initialAlarmCues(eventId); //zms uses this instead of a page reload, must call ajax+render
      lastEventId = eventId;
    }
  } else {
    lastEventId = eventId; //Only fires on first load.
  }

  // zms is answering for eventId, so its hints can be sent now. When it has
  // moved to a new event, ask for that event's neighbours straight away rather
  // than after eventQuery returns: zms waits at the end of the event for them.
  if (zmsHints.needsLookup(parseInt(eventId), streamStatus.rate < 0, Date.now(), streamStatus.paused == true)) {
    nearEventsQuery(eventId);
  }
  sendZmsHints(eventId);

  if (streamStatus.paused == true) {
    streamPause();
  } else {
    $j('select[name="rate"]').val(streamStatus.rate*100);
    setCookie('zmEventRate', streamStatus.rate*100);
    streamPlay();
  }
  $j('#progressValue').html(secsToTime(parseInt(streamStatus.progress)));
  var clockTime = new Date(String(eventData.StartDateTime).replace(' ', 'T'));
  clockTime.setTime(clockTime.getTime() + (streamStatus.progress * 1000));
  $j('#currentTimeValue').html(clockTime.toLocaleTimeString());
  //$j('#zoomValue').html(streamStatus.zoom);
  const pz = zmPanZoom.panZoom[domMonitorId()];
  if (pz) $j('#zoomValue').html(pz.getScale().toFixed(1));
  //if (streamStatus.zoom == '1.0') {
  //  setButtonState('zoomOutBtn', 'unavail');
  //} else {
  //  setButtonState('zoomOutBtn', 'inactive');
  //}

  if (currentScale && (streamStatus.scale !== undefined) && (streamStatus.scale != zmsScale(currentScale))) {
    console.log("Stream not scaled, re-applying, current: ", zmsScale(currentScale), " stream: ", streamStatus.scale);
    streamScale(currentScale);
  }
  const fps = document.getElementById('fpsValue');
  if (fps) {
    fps.innerHTML = streamStatus.fps;
  }

  if (!vid) {
    updateProgressBar();
  }

  zmAuth.update(streamStatus);
} // end function getCmdResponse( respObj, respText )

function pauseClicked() {
  if (vid) {
    if (intervalRewind) {
      stopFastRev();
    }
    vid.pause();
  } else {
    streamReq({command: CMD_PAUSE});
    streamPause();
  }
}

function streamPause() {
  if (!isLightboxOpen()) prevStateStarted = 'paused';
  $j('#modeValue').html('Paused');

  $j('#pauseBtn').hide();
  $j('#playBtn').show();
  setButtonState('pauseBtn', 'active');
  setButtonState('playBtn', 'inactive');
  setButtonState('fastFwdBtn', 'unavail');
  setButtonState('slowFwdBtn', 'inactive');
  setButtonState('slowRevBtn', 'inactive');
  setButtonState('fastRevBtn', 'unavail');
  const audioMotion = document.querySelector('audio-motion#audioVisualization' + domMonitorId());
  if (audioMotion && audioMotion.pause) audioMotion.pause();
}

function playClicked( ) {
  const rate_select = $j('select[name="rate"]');

  if (!rate_select.val()) {
    rate_select.val(100);
  }
  if (vid) {
    if (vid.paused()) {
      vid.play();
    } else {
      vjsPlay(); //handles fast forward and rewind
    }
  } else {
    if (zmsBroke) {
      restartZmsStream();
    } else {
      streamReq({command: CMD_PLAY});
    }
    streamPlay();
  }
}

function vjsPlay() { //catches if we change mode programatically
  if (intervalRewind) {
    stopFastRev();
  }
  $j('select[name="rate"]').val(vid.playbackRate()*100);
  setCookie('zmEventRate', vid.playbackRate()*100);
  streamPlay();
}

function streamPlay() {
  if (vid) cancelGapCountdown();
  if (!isLightboxOpen()) prevStateStarted = 'played';
  $j('#pauseBtn').show();
  $j('#playBtn').hide();
  setButtonState('pauseBtn', 'inactive');
  setButtonState('playBtn', 'active');
  setButtonState('fastFwdBtn', 'inactive');
  setButtonState('slowFwdBtn', 'unavail');
  setButtonState('slowRevBtn', 'unavail');
  setButtonState('fastRevBtn', 'inactive');
}

// The next rate to step to, as a percentage, or null when there is none.
//
// list is the shared rate list from skins/classic/includes/config.php, running
// -1600 to 1600 with 0 in the middle. Stepping used to index it directly:
//
//   rates[rates.indexOf(current) + 1]
//
// which walks off the end at the top rate and hands playbackRate
// undefined/100, i.e. NaN. Firefox refuses that outright with "Value being
// assigned is not a finite floating-point value", so one click too many at 16x
// threw instead of doing nothing.
//
// indexOf also answers -1 for a rate that is not in the list, and -1 + 1 is 0,
// so stepping forward from an unlisted rate jumped to rates[0] -- full
// reverse. Snap to the nearest listed rate instead.
//
// Returning null rather than a clamped rate lets the caller tell "nowhere left
// to go" from "step here", so it can disable the button and leave the player
// alone rather than reassigning the rate it already has.
function stepRate(list, current, direction) {
  if (!Array.isArray(list) || !list.length) return null;
  // A player that has not started yet can answer with something unusable.
  // Doing nothing is better than guessing, since the button can be clicked
  // again once it has.
  if (typeof current !== 'number' || !isFinite(current)) return null;

  let index = list.indexOf(current);
  if (index < 0) {
    index = 0;
    for (let i = 1; i < list.length; i++) {
      if (Math.abs(list[i] - current) < Math.abs(list[index] - current)) index = i;
    }
  }

  const next = index + direction;
  return (next < 0 || next >= list.length) ? null : list[next];
}

function streamFastFwd(action) {
  setButtonState('pauseBtn', 'inactive');
  setButtonState('playBtn', 'inactive');
  setButtonState('fastFwdBtn', 'active');
  setButtonState('slowFwdBtn', 'unavail');
  setButtonState('slowRevBtn', 'unavail');
  setButtonState('fastRevBtn', 'inactive');
  if (vid) {
    if (intervalRewind) stopFastRev();
    const next = stepRate(rates, vid.playbackRate()*100, 1);
    if (next === null) {
      // Already at the fastest rate. streamPlay() re-enables this button
      // whatever rate we are at, so we do get clicked here.
      setButtonState('fastFwdBtn', 'unavail');
      return;
    }
    vid.playbackRate(next/100);
    if (stepRate(rates, next, 1) === null) {
      setButtonState('fastFwdBtn', 'unavail');
    }
    // next, rather than reading the rate back: videojs deferred the set until
    // the tech was ready, so the getter can still answer with the old rate.
    $j('select[name="rate"]').val(next);
    setCookie('zmEventRate', next);
  } else {
    streamReq({command: CMD_FASTFWD});
  }
}

function streamSlowFwd(action) {
  if (vid) {
    vid.currentTime(vid.currentTime() + frameSeconds());
  } else {
    streamReq({command: CMD_SLOWFWD});
  }
}

function streamSlowRev(action) {
  if (vid) {
    cancelGapCountdown();
    vid.currentTime(vid.currentTime() - frameSeconds());
  } else {
    streamReq({command: CMD_SLOWREV});
  }
}

// Stop the rewind interval and forget that we were rewinding, without
// touching the player or the rate widgets. Separate from stopFastRev because
// changeRate needs the teardown but is about to set a rate of its own.
function stopRewind() {
  clearInterval(intervalRewind);
  intervalRewind = null;
  revSpeed = .5;
}

function stopFastRev() {
  stopRewind();
  vid.playbackRate(1);
  // 100, not a read back of playbackRate: videojs can defer the set until the
  // tech is ready, so the getter may still answer with the rate we just left.
  $j('select[name="rate"]').val(100);
  setCookie('zmEventRate', 100);
}

/* Called when rewind button is clicked
 * should cycle through the reverse rates including pause
 */
function streamFastRev(action) {
  setButtonState('pauseBtn', 'inactive');
  setButtonState('playBtn', 'inactive');
  setButtonState('fastFwdBtn', 'inactive');
  setButtonState('slowFwdBtn', 'unavail');
  setButtonState('slowRevBtn', 'unavail');
  setButtonState('fastRevBtn', 'active');
  if (vid) { //There is no reverse play with mp4.  Set the speed to 0 and manually set the time back.
    cancelGapCountdown();
    // Same walk off the end as streamFastFwd, at the other end of the list:
    // rates[0 - 1] is undefined, which made revSpeed NaN and then fed
    // currentTime a NaN on every tick of the rewind interval.
    const next = stepRate(rates, revSpeed * -100, -1);
    if (next === null) {
      setButtonState('fastRevBtn', 'unavail');
      return;
    }
    revSpeed = -next/100;
    if (stepRate(rates, next, -1) === null) {
      setButtonState('fastRevBtn', 'unavail');
    }
    clearInterval(intervalRewind);
    $j('select[name="rate"]').val(next);
    setCookie('zmEventRate', next);
    intervalRewind = setInterval(function() {
      if (vid.currentTime() <= 0) {
        // As the pause button does: the ticks left playbackRate at 0, so Play would not move
        stopFastRev();
        vid.pause();
      } else {
        vid.playbackRate(0);
        vid.currentTime(vid.currentTime() - (revSpeed/2)); //Half of reverse speed because our interval is 500ms.
      }
    }, 500); //500ms is a compromise between smooth reverse and realistic performance
  } else {
    streamReq({command: CMD_FASTREV});
  }
}

// Load another event. Each event is a page load of its own, so skip skin.js's page-leave
// roll-up: between events, as in gapless playback, it only shows as a wipe of the page.
function goToEvent(eventId) {
  skipPageLeaveAnimation = true;
  location.replace(thisUrl + '?view=event&eid=' + eventId + filterQuery + sortQuery);
}

function streamPrev(action) {
  if (action) {
    cancelGapCountdown();
    if (prevEventId != 0) {
      if (vid==null) streamReq({command: CMD_QUIT});
      goToEvent(prevEventId);
      return;
    }

    /* Ideally I'd like to get back to this style
    if ( vid && PrevEventDefVideoPath.indexOf("view_video") > 0 ) {
      CurEventDefVideoPath = PrevEventDefVideoPath;
      eventQuery(prevEventId);
    } else if (zmsBroke || (vid && PrevEventDefVideoPath.indexOf("view_video") < 0) || $j("#vjsMessage").length || PrevEventDefVideoPath.indexOf("view_video") > 0) {//zms broke, leaving videojs, last event, moving to videojs
      location.replace(thisUrl + '?view=event&eid=' + prevEventId + filterQuery + sortQuery);
    } else {
      streamReq({command: CMD_PREV});
      streamPlay();
    }
    */
  }
}

function streamNext(action) {
  if (!action) {
    return;
  }

  cancelGapCountdown();
  if (nextEventId == 0) { //handles deleting last event.
    pauseClicked();
    const hideContainer = $j('#eventVideo');
    const hideStream = $j(vid ? "#videoobj" : "#evtStream").height() + (vid ? 0 :$j("#progressBar").height());
    hideContainer.prepend('<p class="vjsMessage" style="height: ' + hideStream + 'px; line-height: ' + hideStream + 'px;">No more events</p>');
    if (vid == null) zmsBroke = true;
    return;
  }
  // We used to try to dynamically update all the bits in the page, which is really complex
  // How about we just reload the page?
  // Ic0n 2024-09-20: because it is annoying and now that we have fullscreen mode, we need to just update instead of reloading
  if (1) {
    if (vid==null) streamReq({command: CMD_QUIT});
    goToEvent(nextEventId);
    return;
  }
  if (vid && ( NextEventDefVideoPath.indexOf('view_video') > 0 )) {
    // on and staying with videojs
    CurEventDefVideoPath = NextEventDefVideoPath;
    eventQuery(nextEventId);
  } else if (
    zmsBroke ||
    (vid && NextEventDefVideoPath.indexOf("view_video") < 0) ||
    NextEventDefVideoPath.indexOf("view_video") > 0
  ) {//reload zms, leaving vjs, moving to vjs
    // Need to be able to replace video.js with zms or vice versa as required instead of reloading
    location.replace(thisUrl + '?view=event&eid=' + nextEventId + filterQuery + sortQuery);
  } else {
    streamReq({command: CMD_NEXT});
    streamPlay();
  }
} // end function streamNext(action)

// The event is gone: show the next one, or the previous one when it was the last.
function eventDeleted() {
  if (nextEventId == 0 && prevEventId != 0) {
    streamPrev(true);
    return;
  }
  streamNext(true);
}

function tagAndNext(action) {
  addTag(availableTags[0]);
  streamNext(action);
}

function tagAndPrev(action) {
  addTag(availableTags[0]);
  streamPrev(action);
}

/* Not used
function vjsPanZoom(action, x, y) { //Pan and zoom with centering where the click occurs
  var outer = $j('#videoobj');
  var video = outer.children().first();
  var zoom = parseFloat($j('#zoomValue').html());
  var zoomRate = .5;
  var matrix = video.css('transform').split(',');
  var currentPanX = parseFloat(matrix[4]);
  var currentPanY = parseFloat(matrix[5]);
  var xDist = outer.width()/2 - x; //Click distance from center of view
  var yDist = outer.height()/2 - y;
  if (action == 'zoomOut') {
    zoom -= zoomRate;
    if (x && y) {
      x = (xDist + currentPanX)*((zoom-zoomRate)/zoom); // if ctrl-click Pan but use ratio of old zoom to new zoom for coords
      y = (yDist + currentPanY)*((zoom-zoomRate)/zoom);
    } else {
      x = currentPanX*((zoom-zoomRate)/zoom); //Leave zoom centered where it was
      y = currentPanY*((zoom-zoomRate)/zoom);
    }
    if (zoom <= 1) {
      zoom = 1;
      $j('#zoomOutBtn').attr('class', 'unavail').attr('disabled', 'disabled');
    }
    $j('#zoomValue').html(zoom);
  } else if (action == 'zoom') {
    zoom += zoomRate;
    x = (xDist + currentPanX)*(zoom/(zoom-zoomRate)); //Pan but use ratio of new zoom to old zoom for coords.  Center on mouse click.
    y = (yDist + currentPanY)*(zoom/(zoom-zoomRate));
    $j('#zoomOutBtn').attr('class', 'inactive').removeAttr('disabled');
    $j('#zoomValue').html(zoom);
  } else if (action == 'pan') {
    x = xDist + currentPanX;
    y = yDist + currentPanY;
  }
  var limitX = ((zoom*outer.width()) - outer.width())/2; //Calculate outer bounds of video
  var limitY = ((zoom*outer.height()) - outer.height())/2;
  x = Math.min(Math.max((x), -limitX), limitX); //Limit pan to outer bounds of video
  y = Math.min(Math.max((y), -limitY), limitY);
  video.css('transform', 'matrix('+zoom+', 0, 0, '+zoom+', '+x+', '+y+')');
}

function streamZoomIn(x, y) {
  if (vid) {
    vjsPanZoom('zoom', x, y);
  } else {
    streamReq({command: CMD_ZOOMIN, x: x, y: y});
  }
}

function clickZoomOut(event) {
  if (event.ctrlKey) { // allow zoom out by control click.  useful in fullscreen
    streamZoomStop();
  } else {
    streamZoomOut();
  }
}

function streamZoomStop() {
  if (vid) {
    vjsPanZoom('zoomOut');
  } else {
    streamReq({command: CMD_ZOOMSTOP});
  }
}

function streamZoomOut() {
  if (vid) {
    vjsPanZoom('zoomOut');
  } else {
    streamReq({command: CMD_ZOOMOUT});
  }
}
*/

// The scale zms is asked for: the stream quality applied, and never over 100%.
function zmsScale(scale) {
  scale += deltaScale();
  return (scale>100) ? 100 : scale;
}

function streamScale(scale) {
  if (document.getElementById('evtStream')) {
    streamReq({command: CMD_SCALE, scale: zmsScale(scale)});
  }
}

/*
function streamPan(x, y) {
  if (vid) {
    vjsPanZoom('pan', x, y);
  } else {
    streamReq({command: CMD_PAN, x: x, y: y});
  }
}
*/

// Restart the zms stream by resetting the <img> src. The browser makes a
// new CGI request to zms (same connkey), spawning a fresh process. When the
// new zms delivers its first MJPEG frame, img.onload fires as a reliable
// signal that the command socket is ready. Optional onReady callback is
// invoked at that point to send queued commands (e.g. CMD_SEEK).
function restartZmsStream(onReady) {
  const img = document.getElementById('evtStream');
  if (!img) {
    console.warn('restartZmsStream: no evtStream element found');
    return;
  }
  const url = new URL(img.src);
  url.searchParams.set('scale', currentScale);
  // Restart on the event zms was playing, not the one the page opened on: it
  // moves on by itself, and can be on another monitor's event by now.
  if (lastEventId && url.searchParams.get('event') != String(lastEventId)) {
    url.searchParams.set('event', lastEventId);
    url.searchParams.delete('frame');
  }
  img.src = '';
  img.onload = function() {
    img.onload = null;
    zmsBroke = false;
    if (!vid) {
      // streamQuery cleared the interval while zms was broke; re-arm it so the
      // progress bar and status readouts resume.
      clearInterval(streamCmdInterval);
      streamCmdInterval = setInterval(streamQuery, streamTimeout);
    }
    // The new zms has none of the next/prev hints; resend them with its first
    // status reply.
    zmsHints.reset();
    if (onReady) onReady();
  };
  img.src = url.href;
}

function streamSeek(offset) {
  if (vid) {
    cancelGapCountdown();
    vid.currentTime(offset);
  } else {
    if (zmsBroke) {
      restartZmsStream(function() {
        streamSeek(offset);
      });
    } else {
      streamReq({command: CMD_SEEK, offset: offset});
    }
  }
}

function streamQuery() {
  if (zmsBroke !== true) {
    streamReq({command: CMD_QUERY});
  } else {
    clearInterval(streamCmdInterval);
  }
}

function getEventResponse(respObj, respText) {
  if ( checkStreamForErrors('getEventResponse', respObj) ) {
    console.log('getEventResponse: errors');
    return;
  }

  const previousEvent = eventData;
  eventData = respObj.event;
  const eventChanged = previousEvent && previousEvent.Id != eventData.Id;
  getStat();
  currEventId = eventData.Id;
  $j('#eventTitle').html('Event '+currEventId); // FIXME should translate Event

  // Refresh the status of the archive and delete buttons
  setArchiveButtons();
  if (eventChanged) {
    setDownloadLink();
    refreshSelectedTags();
  }

  history.replaceState(null, null, '?view=event&eid=' + eventData.Id + filterQuery + sortQuery); //if popup removed, check if this allows forward
  if ( vid && CurEventDefVideoPath ) {
    vid.src({type: 'video/mp4', src: CurEventDefVideoPath}); //Currently mp4 is all we use
    initialAlarmCues(eventData.Id);//ajax and render, new event
    addVideoTimingTrack(vid, LabelFormat, eventData.MonitorName, eventData.Length, eventData.StartDateTime);
    CurEventDefVideoPath = null;
    $j('#modeValue').html('Replay');
    $j('select[name="rate"]').val('100');
    //vjsPanZoom('zoomOut');
  } else {
    zmsEventChanged(previousEvent);
  }
} // end function getEventResponse

// The archive, unarchive and delete buttons follow the event being shown. An
// archived event cannot be deleted.
function setArchiveButtons() {
  archiveBtn.prop('disabled', !(!eventData.Archived && canEdit.Events));
  unarchiveBtn.prop('disabled', !(eventData.Archived && canEdit.Events));
  deleteBtn.prop('disabled', !(!eventData.Archived && canEdit.Events));
  deleteBtn.prop('title', eventData.Archived ? "You cannot delete an archived event." : "");
}

// event.php renders the Download link for the page's event; point it at the
// event now shown. An empty DownloadUrl means no video, so hide it as event.php does.
function setDownloadLink() {
  const url = eventData.DownloadUrl;
  downloadBtn.attr('href', url || '');
  if (url) downloadBtn.show(); else downloadBtn.hide();
}

// zms moved on to eventData by itself, possibly to another monitor's event.
function zmsEventChanged(previousEvent) {
  if (!previousEvent || previousEvent.Width != eventData.Width || previousEvent.Height != eventData.Height) {
    // Size the image and zms's scale for this event's frames, not the last's.
    changeScale();
  } else {
    drawProgressBar();
  }
  // The zones drawn are the page's monitor's; don't lay them over another camera.
  const zones = $j('#zones' + domMonitorId());
  const button = document.getElementById('toggleZonesButton');
  if (eventData.MonitorId != domMonitorId()) {
    if (zonesShownBeforeHiding === null) zonesShownBeforeHiding = zones.is(':visible');
    zones.hide();
    if (button) button.disabled = true;
  } else if (zonesShownBeforeHiding !== null) {
    if (button) button.disabled = false;
    if (zonesShownBeforeHiding) zones.show();
    zonesShownBeforeHiding = null;
  }
}

function eventQuery(eventId) {
  var data = {};
  data.id = eventId;
  if (zmAuth.hash) data.auth = zmAuth.hash;

  $j.getJSON(thisUrl + '?view=request&request=status&entity=event', data)
      .done(getEventResponse)
      .fail(logAjaxFail);
}

function getNearEventsResponse(respObj, respText) {
  if (checkStreamForErrors('getNearEventsResponse', respObj)) {
    return;
  }
  // On the zms path the event can change under us. A response for an event zms
  // has already left would set the wrong Prev/Next and hints, so drop it; the
  // query for the event playing now is already on its way.
  const srcEventId = parseInt(respObj.nearevents.EventId);
  if (vid == null && lastEventId && srcEventId != parseInt(lastEventId)) {
    return;
  }
  prevEventId = parseInt(respObj.nearevents.PrevEventId);
  nextEventId = parseInt(respObj.nearevents.NextEventId);
  prevEventStartTime = Date.parse(String(respObj.nearevents.PrevEventStartTime).replace(' ', 'T'));
  nextEventStartTime = Date.parse(String(respObj.nearevents.NextEventStartTime).replace(' ', 'T'));
  PrevEventDefVideoPath = respObj.nearevents.PrevEventDefVideoPath;
  NextEventDefVideoPath = respObj.nearevents.NextEventDefVideoPath;

  $j('#prevBtn').prop('disabled', prevEventId == 0 ? true : false).attr('class', prevEventId == 0 ? 'unavail' : 'inactive');
  $j('#nextBtn').prop('disabled', nextEventId == 0 ? true : false).attr('class', nextEventId == 0 ? 'unavail' : 'inactive');

  // When zms is playing (not video.js), tell it which events are next/prev in
  // this filter and sort, so its gapless advance follows them across monitors
  // (refs #4186). Before zms has answered a status query they wait for its
  // first reply; see getCmdResponse.
  if (vid == null) {
    zmsHints.set(srcEventId, nextEventId, prevEventId, Date.now());
    if (lastEventId) sendZmsHints(lastEventId);
  }
}

// Send zms the hints for eventId, the event it reports playing, if they have
// not reached it yet.
function sendZmsHints(eventId) {
  for (const hint of zmsHints.take(parseInt(eventId))) {
    const data = {
      command: CMD_SET_EVENT,
      dir: hint.dir,
      eventid: hint.eventid,
      srcid: hint.srcid,
      connkey: connKey,
      view: 'request',
      request: 'stream',
    };
    if (zmAuth.hash) data.auth = zmAuth.hash;
    // Not getCmdResponse: a hint that fails to reach zms is sent again on the
    // next status reply, and must not mark zms broken, which stops the polling.
    // A refusal (bad id, no permission) won't change on retry, so it is final.
    $j.getJSON(zmAuth.appendTo(monitorUrl), data)
        .done(function(respObj) {
          const refused = respObj && respObj.result == 'Error' && respObj.reason == 'invalid';
          const delivered = respObj && (respObj.result != 'Error' || refused);
          if (!delivered || refused) console.log('SET_EVENT not applied', respObj);
          zmsHints.response(hint.batch, delivered);
        })
        .fail(function() {
          zmsHints.response(hint.batch, false);
        });
  }
}

function nearEventsQuery(eventId) {
  const lookup = zmsHints.lookingUp(parseInt(eventId), Date.now());
  $j.getJSON(thisUrl + '?view=request&request=status&entity=nearevents&id='+eventId+filterQuery+sortQuery)
      .done(function(respObj, respText) {
        // A lookup given up on can answer after its retry; its neighbours are
        // older, and would replace the retry's.
        if (zmsHints.isLatestLookup(lookup)) getNearEventsResponse(respObj, respText);
      })
      .fail(logAjaxFail)
      .always(function() {
        zmsHints.lookupDone(lookup);
      });
}

function getFrameResponse(respObj, respText) {
  if (checkStreamForErrors('getFrameResponse', respObj)) {
    return;
  }

  var frame = respObj.frameimage;

  if (!eventData) {
    console.error('No event '+frame.EventId+' found');
    return;
  }

  if (!eventData['frames']) {
    eventData['frames'] = {};
  }

  eventData['frames'][frame.FrameId] = frame;
}

function frameQuery(eventId, frameId, loadImage) {
  var data = {};
  if (zmAuth.hash) data.auth = zmAuth.hash;
  data.loopback = loadImage;
  data.eid = eventId;
  data.fid = frameId;

  $j.getJSON(thisUrl + '?view=request&request=status&entity=frameimage', data)
      .done(getFrameResponse)
      .fail(logAjaxFail);
}

function prevEvent() {
  if (prevEventId) {
    eventQuery(prevEventId);
    streamPrev(true);
  }
}

function nextEvent() {
  if (nextEventId) {
    eventQuery(nextEventId);
    streamNext(true);
  }
}

function showEventFrames() {
  window.location.assign('?view=frames&eid='+eventData.Id);
}

function videoEvent() {
  window.location.assign('?view=video&eid='+eventData.Id);
}

function eventLive() {
  window.location.assign("?view=watch&mid="+eventData.MonitorId);
}

function eventEdit() {
  window.location.assign("?view=monitor&mid="+eventData.MonitorId);
}

function viewAllEvents() {
  window.location.assign("?view=events&page=1&filter%5BQuery%5D%5Bterms%5D%5B0%5D%5Battr%5D=Monitor&filter%5BQuery%5D%5Bterms%5D%5B0%5D%5Bop%5D=%3D&filter%5BQuery%5D%5Bterms%5D%5B0%5D%5Bval%5D="+eventData.MonitorId+"&filter%5BQuery%5D%5Bsort_asc%5D=1&filter%5BQuery%5D%5Bsort_field%5D=StartDateTime&filter%5BQuery%5D%5Bskip_locked%5D=&filter%5BQuery%5D%5Blimit%5D=0");
}

// Called on each event load because each event can be a different width
function drawProgressBar() {
  var barWidth = $j('#evtStream').width();
  if (barWidth) {
    $j('#progressBar').css('width', barWidth);
  } else {
    console.log("No bar width: " + barWidth);
  }
}

// Shows current stream progress.
function updateProgressBar() {
  if (!eventData) return;
  if (vid) {
    var currentTime = vid.currentTime();
    // For live HLS, the video duration grows as new fragments arrive.
    // Keep eventData.Length in sync so the progress bar scales correctly.
    var videoDuration = vid.duration();
    if (videoDuration && isFinite(videoDuration) && videoDuration > parseFloat(eventData.Length)) {
      eventData.Length = videoDuration;
    }
    var progressDate = new Date(String(eventData.StartDateTime).replace(' ', 'T'));
    progressDate.setTime(progressDate.getTime() + (currentTime * 1000));
  } else {
    if (!streamStatus) return;
    var currentTime = streamStatus.progress;
    var progressDate = new Date(String(eventData.StartDateTime).replace(' ', 'T'));
    progressDate.setTime(progressDate.getTime() + (streamStatus.progress*1000));
  }
  const progressBox = $j("#progressBox");
  const eventLength = parseFloat(eventData.Length);
  let curWidth = (eventLength > 0) ? (currentTime / eventLength) * 100 : 0;
  if (curWidth > 100) curWidth = 100;

  progressBox.css('width', curWidth + '%');
  progressBox.attr('title', progressDate.toLocaleTimeString());
  $j('#currentTimeValue').html(progressDate.toLocaleTimeString());
} // end function updateProgressBar()

// Scrubbing the progress bar. zms is only sent a seek every scrubInterval ms
// while dragging so a fast mouse does not flood the command socket; the final
// position on release is always sent.
const scrubInterval = 100;
let scrubbing = false;
let scrubLastSent = 0;

// Seconds into the event for a pointer at pageX, clamped to the bar.
function scrubSeekTime(pageX, barLeft, barWidth, length) {
  if (!(barWidth > 0)) return 0;
  const x = Math.min(Math.max(pageX - barLeft, 0), barWidth);
  return (x / barWidth) * length;
}

// Whether a seek should be sent now. force is set on press and release.
function scrubShouldSend(now, lastSent, force) {
  return force || (now - lastSent >= scrubInterval);
}

function scrubTo(pageX, force) {
  const bar = $j('#progressBar');
  const seekTime = scrubSeekTime(pageX, bar.offset().left, bar.width(), parseFloat(eventData.Length));
  const now = Date.now();
  if (!scrubShouldSend(now, scrubLastSent, force)) return;
  scrubLastSent = now;
  streamSeek(seekTime);
}

// Handles seeking and scrubbing on the progress bar.
function progressBarNav() {
  console.log('progress');
  const progressBar = $j('#progressBar');
  // Pressing on the bar seeks, and dragging scrubs: the position follows the
  // pointer until it is released, even if it leaves the bar. See #4851.
  progressBar.on('pointerdown', function(e) {
    if (e.button) return; // primary button or touch only
    e.preventDefault();
    scrubbing = true;
    scrubLastSent = 0;
    scrubTo(e.pageX, true);
  });
  $j(document).on('pointermove', function(e) {
    if (scrubbing) scrubTo(e.pageX, false);
  });
  $j(document).on('pointerup pointercancel', function(e) {
    if (!scrubbing) return;
    scrubTo(e.pageX, true);
    scrubbing = false;
  });
  progressBar.mouseover(function(e) {
    let x = e.pageX - $j(this).offset().left;
    if (x<0) x=0;
    const seekTime = (x / $j('#progressBar').width()) * parseFloat(eventData.Length);

    const date = new Date(String(eventData.StartDateTime).replace(' ', 'T'));
    date.setTime(date.getTime() + (seekTime*1000));
    console.log("mouseovered at ", x, seekTime, date.toLocaleTimeString(), "from pageX", e.pageX, "offsetleft", $j(this).offset().left );

    const indicator = document.getElementById('indicator');
    indicator.style.display = 'block';
    indicator.style.left = x + 'px';
    indicator.innerHTML = indicatorText(date, seekTime);
    indicator.setAttribute('title', seekTime);
  });
  progressBar.mouseout(function(e) {
    const indicator = document.getElementById('indicator');
    indicator.style.display = 'none';
  });
  progressBar.mousemove(function(e) {
    const bar = $j(this);

    let x = e.pageX - bar.offset().left;
    if (x<0) x=0;
    if (x > bar.width()) x = bar.width();

    const seekTime = (x / bar.width()) * parseFloat(eventData.Length);

    const indicator = document.getElementById('indicator');

    const date = new Date(String(eventData.StartDateTime).replace(' ', 'T'));
    date.setTime(date.getTime() + (seekTime*1000));

    indicator.innerHTML = indicatorText(date, seekTime);
    indicator.style.left = x+'px';
    indicator.setAttribute('title', seekTime);
  });
} // end function progressBarNav

// The seek indicator already tracks the mouse across the whole progress bar,
// which the level graph sits inside, so the levels are appended to it rather
// than given a second tooltip that would fight it for the same pixels.
function indicatorText(date, seekTime) {
  const time = date.toLocaleTimeString();
  const levels = levelGraphReadout(cueSeries, seekTime);
  return levels ? (time + ' &mdash; ' + levels) : time;
}

function handleClick(event) {
  if (panZoomEnabled) {
    managePanZoomButton(event);
  } else {
    // +++ Old ZoomPan algorithm.
    /*
    if (vid && (event.target.id != 'videoobj')) {
      return; // ignore clicks on control bar
    }
    // target should be the img tag
    if (!(event.ctrlKey && (event.shift || event.shiftKey))) {
      const target = $j(event.target);

      const width = target.width();
      const height = target.height();

      const scaleX = parseFloat(eventData.Width / width);
      const scaleY = parseFloat(eventData.Height / height);
      const pos = target.offset();
      const x = parseInt((event.pageX - pos.left) * scaleX);
      const y = parseInt((event.pageY - pos.top) * scaleY);

      if (event.shift || event.shiftKey) { // handle both jquery and mootools
        streamPan(x, y);
        updatePrevCoordinatFrame(x, y); //Fixing current coordinates after scaling or shifting
      } else if (event.ctrlKey) { // allow zoom out by control click.  useful in fullscreen
        streamZoomOut();
      } else {
        streamZoomIn(x, y);
        updatePrevCoordinatFrame(x, y); //Fixing current coordinates after scaling or shifting
      }
    }
    */// --- Old ZoomPan algorithm.
  }
}

/*
function shiftImgFrame() { //We calculate the coordinates of the image displacement and shift the image
  let newPosX = parseInt(PrevCoordinatFrame.x - coordinateMouse.shiftMouse_x);
  let newPosY = parseInt(PrevCoordinatFrame.y - coordinateMouse.shiftMouse_y);

  if (newPosX < 0) newPosX = 0;
  if (newPosX > eventData.Width) newPosX = eventData.Width;
  if (newPosY < 0) newPosY = 0;
  if (newPosY > eventData.Height) newPosY = eventData.Height;

  streamPan(newPosX, newPosY);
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

  const scaleX = parseFloat(eventData.Width / target.width());
  const scaleY = parseFloat(eventData.Height / target.height());
  const pos = target.offset();

  return {x: parseInt((event.pageX - pos.left) * scaleX), y: parseInt((event.pageY - pos.top) * scaleY)}; //The point of the mouse click relative to the dimensions of the real frame.
}
*/

function handleMove(event) {
/*
  if (panZoomEnabled) {
    return;
  }
  // +++ Old ZoomPan algorithm.
  if (event.ctrlKey && (event.shift || event.shiftKey)) {
    document.ondragstart = function() {
      return false;
    }; //Allow drag and drop
  } else {
    document.ondragstart = function() {}; //Prevent drag and drop
    return false;
  }

  if (leftBtnStatus.Down) { //The left button was previously pressed and is now being held. Processing movement with a pressed button.
    var {x, y} = getCoordinateMouse(event);
    const k = Math.log(2.72) / Math.log(parseFloat($j('#zoomValue').html())) - 0.3; //Necessary for correctly shifting the image in accordance with the scaling proportions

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
*/
}

// A delete that was refused (archived since the page loaded, no permission, the
// files could not be removed) is answered with HTTP 200 and result=Error, so
// done() runs for it too. Says whether the event is gone.
function deleteAnswered(data) {
  if (data && data.result == 'Ok') return true;
  const message = (data && data.message) ? data.message : 'The event was not deleted';
  console.error('delete refused', message);
  alert(message);
  return false;
}

// Manage the DELETE CONFIRMATION modal button
function manageDelConfirmModalBtns() {
  document.getElementById("delConfirmBtn").addEventListener("click", function onDelConfirmClick(evt) {
    if (!canEdit.Events) {
      enoperm();
      return;
    }

    // Stop playing, this is mostly for video.js
    pauseClicked();
    if (!vid) {
      // zms is supposed to get SIGPIPE but might not if running under FPM
      streamReq({command: CMD_QUIT});
    }

    evt.preventDefault();
    $j.getJSON(thisUrl + '?request=event&action=delete&id='+eventData.Id)
        .done(function(data) {
          $j('#deleteConfirm').modal('hide');
          if (!deleteAnswered(data)) {
            // The stream was stopped before asking; bring it back.
            if (!vid) restartZmsStream();
            return;
          }
          eventDeleted();
        })
        .fail(logAjaxFail);
  });

  // Manage the CANCEL modal button
  document.getElementById("delCancelBtn").addEventListener("click", function onDelCancelClick(evt) {
    $j('#deleteConfirm').modal('hide');
  });
}

function getEvtStatsCookie() {
  const cookie = 'zmEventStats';
  let stats = getCookie(cookie);

  if (!stats) {
    stats = 'on';
    setCookie(cookie, stats);
  }
  return stats;
}

function getStat() {
  eventStatsTable.empty().append('<tbody>');
  if (isEmpty(eventData)) return;

  $j.each(eventDataStrings, function(key) {
    if (key == 'MonitorId') return true; // Not show ID string
    var th = $j('<th class="label">').addClass('text-right').text(eventDataStrings[key]);
    var tdString;

    //switch ( ( eventData[key] && eventData[key].length ) ? key : 'n/a') {
    switch (key) {
      case 'Name':
        tdString = escapeHTML(eventData[key]) + ' (Id:' + eventData['Id'] + ')';
        break;
      case 'Frames':
        tdString = '<a href="?view=frames&amp;eid=' + eventData.Id + '">' + (eventData[key] ?? 0) + '</a>';
        tdString += ' Alarm:' + '<a href="?view=frames&amp;eid=' + eventData.Id + '">' + (eventData['AlarmFrames'] ?? 0) + '</a>';
        break;
      //case 'AlarmFrames':
      //  tdString = '<a href="?view=frames&amp;eid=' + eventData.Id + '">' + eventData[key] + '</a>';
      //  break;
      case 'Location':
        tdString = (parseFloat(eventData.Latitude) || parseFloat(eventData.Longitude)) ? eventData.Latitude + ', ' + eventData.Longitude : '';
        break;
      //case 'MonitorId':
      //  if (canView["Monitors"]) {
      //    tdString = '<a href="?view=monitor&amp;mid='+eventData.MonitorId+'">'+eventData.MonitorId+'</a>';
      //  } else {
      //    tdString = eventData[key];
      //  }
      //  break;
      case 'MonitorName':
        if (canView["Monitors"]) {
          tdString = '('+ eventData.MonitorId +') '+ escapeHTML(eventData.MonitorName)+ '&nbsp';
          tdString += '<div style="display:inline-block">';
          tdString += '<button id="eventLiveBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="'+translate["Live"]+'" ><i class="fa fa-television"></i></button>';
          tdString += '<button id="eventEditBtn" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="'+translate["Edit"]+'" ><i class="fa fa-edit"></i></button>';
          tdString += '<button id="eventAllEvents" class="btn btn-normal" data-toggle="tooltip" data-placement="top" title="'+translate["All Events"]+'" ><i class="fa fa-film"></i></button>';
          tdString += '</div>';
        } else {
          tdString = escapeHTML(eventData[key]);
        }
        break;
      //case 'MaxScore':
      //  tdString = '<a href="?view=frame&amp;eid=' + eventData.Id + '&amp;fid=0">' + eventData[key] + '</a>';
      //  break;
      case 'Score':
        tdString = 'Total:' + (eventData['TotScore'] ?? 0) + ' '+ '<a href="?view=frame&amp;eid=' + eventData.Id + '&amp;fid=0">' + 'Max:' + (eventData['MaxScore'] ?? 0) + '</a>' + ' Avg:' + (eventData['AvgScore'] ?? 0);
        break;
      case 'n/a':
        tdString = 'n/a';
        break;
      case 'Resolution':
        tdString = eventData.Width + 'x' + eventData.Height;
        break;
      case 'DiskSpace':
        // The page prints a formatted size; the status request answers with bytes.
        // A new event has no size yet, so leave the cell empty rather than "null on <storage>".
        if (eventData[key] == null) {
          tdString = '';
          break;
        }
        tdString = escapeHTML(/^\d+$/.test(String(eventData[key])) ? human_filesize(parseInt(eventData[key])) : eventData[key]) + ' on ' + escapeHTML(eventData['Storage']);
        break;
      case 'Path':
        // The status request does not carry the path of an event zms moved on to.
        if (!eventData.Path) return true;
        tdString = '<a href="?view=files&amp;path='+encodeURIComponent(eventData.Path)+'">'+escapeHTML(eventData.Path)+'</a>';
        break;
      //case 'Archived':
      //case 'Emailed':
      //  tdString = eventData[key] ? yesStr : noStr;
      //  break;
      case 'Info':
        tdString = translate["Archived"] + ':' + (eventData['Archived'] ? yesStr : noStr);
        tdString += ', ' + translate["Emailed"] + ':' + (eventData['Emailed'] ? yesStr : noStr);
        break;
      case 'Length':
        if (eventData[key]) {
          // Not a Date: its time of day wraps at 24 hours, and events can run longer.
          const totalSecs = Math.floor(eventData[key]) || 0;
          tdString = String(Math.floor(totalSecs / 3600)).padStart(2, '0') + ':' +
              String(Math.floor((totalSecs % 3600) / 60)).padStart(2, '0') + ':' +
              String(totalSecs % 60).padStart(2, '0');
        }
        break;
      default:
        // Values from the event (Cause, Notes, dates) are text, not markup
        tdString = escapeHTML(eventData[key]);
    }

    var td = $j('<td>').html(tdString);
    var row = $j('<tr>').append(th, td);

    $j('#eventStatsTable tbody').append(row);
  });
}


// The tags input lives in the eventStats column, so hiding the stats only hides
// eventStatsDetails. The column then spans the full width above the video so the tags stay usable.
function showEventStats(visible) {
  eventStatsDetails.toggle(visible);
  if (visible) {
    eventStats.removeClass('col-sm-12').addClass('col-sm-3');
    wrapperEventVideo.removeClass('col-sm-12').addClass('col-sm-9');
  } else {
    eventStats.removeClass('col-sm-3').addClass('col-sm-12');
    wrapperEventVideo.removeClass('col-sm-9').addClass('col-sm-12');
  }
}

function onStatsResize(vidWidth) {
  if (!vidWidth) return;
  var minWidth = 200; // An arbitrary value in pixels used to hide the stats table
  //var scale = $j('#scale').val();

  //if (parseInt(scale)) {
  //  vidWidth = vidWidth * (scale/100);
  //}

  var width = $j(window).width() - vidWidth;
  //console.log("Width: " + width + " = window.width " + $j(window).width() + "- vidWidth" + vidWidth);

  // Hide the stats table if we have run out of room to show it properly
  if (width < minWidth) {
    statsBtn.prop('disabled', true);
    if (eventStatsDetails.is(':visible')) {
      showEventStats(false);
      wasHidden = true;
    }
  // Show the stats table if we hid it previously and sufficient room becomes available
  } else if (width >= minWidth) {
    statsBtn.prop('disabled', false);
    if (!eventStatsDetails.is(':visible') && wasHidden) {
      showEventStats(true);
      wasHidden = false;
    }
  }
}

// Poll zms for the progress box and time display, and hook up clicks on the stream.
function startZmsPlayback() {
  // Other paths clear this interval without resetting it, so always restart it.
  clearInterval(streamCmdInterval);
  streamCmdInterval = setInterval(streamQuery, streamTimeout); //Timeout is refresh rate for progressBox and time display
  if (canStreamNative) {
    if (!$j('#videoFeed')) {
      console.log('No element with id tag videoFeed found.');
    } else {
      let streamImg = $j('#videoFeed img');
      if (!streamImg) {
        streamImg = $j('#videoFeed object');
      }
      const observedObject = panZoomEnabled ? 'body' : streamImg;
      $j(observedObject).click(function(event) {
        handleClick(event);
      });
      $j(streamImg).mousemove(function(event) {
        handleMove(event);
      });
    }
  }
}

// The zms <img> showed its first frame. A command sent before zms was listening
// (the first query, or changeScale()'s scale) answers no_socket, which sets
// zmsBroke and makes streamQuery() stop polling; zms is up now, so resume it.
function zmsStreamReady() {
  if (vid || !zmsBroke) return;
  zmsBroke = false;
  clearInterval(streamCmdInterval);
  streamCmdInterval = setInterval(streamQuery, streamTimeout);
}

// codec=auto picked the native player, but it could not play this finished event
// (canPlayType() said "maybe"). Play it through zms instead, as the page would
// have if the probe had said no.
function switchToZmsPlayer() {
  // A reverse rate drives the native player from intervalRewind; with vid gone each
  // tick would throw, and zms controls never stop that timer.
  stopRewind();
  // Start zms at 1x. Its URL carries the rate PHP rendered the page with (from
  // the request or the zmEventRate cookie), which the native player may have
  // moved away from since; set the URL, the control and the cookie alike.
  zmPlayerData.zmsImgSrc = EventStream.withZmsRate(zmPlayerData.zmsImgSrc, 100);
  $j('select[name="rate"]').val(100);
  setCookie('zmEventRate', 100);
  // The native player may have read this file's frame size before it failed.
  // zms moves on to other events by itself, and changeScale() prefers this
  // size over eventData's, so a next event of another resolution would be
  // sized as this one. zms is sized from eventData, as when it is chosen at load.
  realEventWidth = 0;
  realEventHeight = 0;
  vid = null;
  EventStream.buildZmsImg(zmPlayerData, eventData);
  $j('#streamQualityControl').show();
  $j('#fps').show();
  // The native player may have paused first (autoplay blocked), which labelled the
  // mode Paused. zms starts in replay, and nothing on its path sets the label back.
  $j('#modeValue').html('Replay');
  startZmsPlayback();
  changeScale();
}

function initPage() {
  zmsHints = ZM_EventZmsHints.create();
  const stream = document.getElementById('videoFeedStream' + domMonitorId());
  if (stream) {
    stream.addEventListener('zm:tracksReceived', (e) => {
      if (e.detail.stream.audioTrack) connectAudioMotion(e.detail.monitorId);
    });
  } else {
    console.warn(`No stream found for monitor with ID=${domMonitorId()}. Listener for 'zm:tracksReceived' not added.`);
  }

  getAvailableTags();
  getSelectedTags();

  // Load the event stats
  getStat();
  zmPanZoom.init();

  if (getEvtStatsCookie() != 'on') {
    showEventStats(false);
  } else {
    showEventStats(true);
  }
  // codec=auto rendered no player (event.php) — choose one now based on whether
  // this browser can natively decode the recording's codec. Build it before the
  // #videoobj lookup below so the existing native/zms setup runs unchanged. vid
  // must be assigned synchronously here: it is the dispatch switch for every
  // control (play/seek/rate/...). autoChosePlayer also tells the changeScale()
  // guard below to size an auto-built native player, which the DOMContentLoaded
  // sizer could not (it ran before this built the <video>).
  let autoChosePlayer = false;
  if (typeof eventCodec !== 'undefined' && eventCodec === 'auto'
      && typeof EventStream !== 'undefined'
      && typeof zmPlayerData !== 'undefined' && zmPlayerData
      && !document.getElementById('videoobj') && !document.getElementById('evtStream')) {
    autoChosePlayer = true;
    // With Scale=Auto the placeholder set the cell's height until it went.
    EventStream.onPlaceholderRemoved = changeScale;
    EventStream.onZmsReady = zmsStreamReady;
    const choice = EventStream.chooseEventPlayer(zmPlayerData, eventData, switchToZmsPlayer);
    if (choice.mode === 'video') {
      vid = choice.vid;
      // The native player replaces the zms-form controls event.php rendered for auto.
      $j('#streamQualityControl').hide();
      $j('#fps').hide();
    }
  }

  //FIXME prevent blocking...not sure what is happening or best way to unblock
  const video_element = document.getElementById('videoobj');
  if (video_element) {
    vid = videojs('videoobj');
    vid.ready(function() { // We cannot use vid.on('ready', function(event), because the initial setup is already being performed in event.php.
      const videoElement = this.tech().el();
      // We are waiting for the metadata in order to obtain the actual dimensions of the video frame.
      videoElement.addEventListener('loadedmetadata', function() {
        realEventWidth = videoElement.videoWidth;
        realEventHeight = videoElement.videoHeight;
        // For codec=auto the player is built after DOMContentLoaded, so the
        // changeScale() in initPage ran while realEventWidth/Height were still 0
        // and sized from the (often wrong) monitor eventData dimensions. Now that
        // the real frame size is known, size once more so Scale=Auto is correct
        // (regression #6612). Harmless for the server-rendered player: it just
        // recomputes to the same dimensions.
        changeScale();
      });

      // It is necessary to reset the hardcoded dimensions in `event.php` via `$videoSizeStyle`, because `video.js` modifies the DOM structure, and in `changeScale()` we specify dimensions specifically for `#videoobj`.
      // #videoobj will be assigned to the video tag wrapper, while #videoobj_html5_api will be assigned to the video tag itself.
      videoElement.style.width = '100%';
      videoElement.style.height = 'auto';
    });
    addVideoTimingTrack(vid, LabelFormat, eventData.MonitorName, eventData.Length, eventData.StartDateTime);
    //$j('.vjs-progress-control').append('<div id="alarmCues" class="alarmCues"></div>');//add a place for videojs only on first load
    vid.on('ended', function(event) {
      const progressBox = $j("#progressBox");
      progressBox.css('width', '100%');
      vjsReplay();
      eventData._playing = false;
    });
    vid.on('play', function(event) {
      streamPlay();
      if (!eventData._playing) getTracksFromStream(getMonitorStream(domMonitorId()));
      eventData._playing = true;
    });
    vid.on('playing', function(event) { // Required for HLS with AUTOPLAY in Firefox, as on.play doesn't work in this case.
      if (!eventData._playing) getTracksFromStream(getMonitorStream(domMonitorId()));
      eventData._playing = true;
    });
    vid.on('pause', function(event) {
      streamPause();
      eventData._playing = false;
    });
    vid.on('seeking', function() {
      cancelGapCountdown();
    });
    vid.on('click', function(event) {
      handleClick(event);
    });
    vid.on('mousemove', function(event) { // It is not clear whether it is necessary...
      handleMove(event);
    });
    vid.on('volumechange', function() {
      setCookie('volume', vid.volume());
    });
    const cookie = getCookie('volume');
    if (cookie) vid.volume(cookie);

    vid.on('timeupdate', function() {
      updateProgressBar();
      $j('#progressValue').html(secsToTime(Math.floor(vid.currentTime())));
    });
    vid.on('ratechange', function() {
      // The rewind sets the player rate to 0 on every tick; the rate select and cookie hold the reverse rate
      if (intervalRewind) return;
      rate = vid.playbackRate() * 100;
      $j('select[name="rate"]').val(rate);
      setCookie('zmEventRate', rate);
    });

    applyInitialRate();
  } else {
    startZmsPlayback();
  } // end if videojs or mjpeg stream
  $j('#currentTimeValue').html(new Date(String(eventData.StartDateTime).replace(' ', 'T')).toLocaleTimeString());
  nearEventsQuery(eventData.Id);
  initialAlarmCues(eventData.Id); //call ajax+renderAlarmCues
  document.querySelectorAll('select[name="rate"]').forEach(function(el) {
    el.onchange = window['changeRate'];
  });
  console.log('progress');
  progressBarNav();
  // For a server-rendered video.js player, changeScale() already ran from the
  // 'DOMContentLoaded' listener, so skip it here. The zms path (no vid) still
  // needs it, and so does an auto-built native player: its <video> did not exist
  // when DOMContentLoaded fired, so the sizer there found no player.
  if (!vid || autoChosePlayer) {
    console.log('changescale');
    changeScale();
  }
  // Now that the player has its size, put back the zoom remembered for this
  // monitor.
  restoreEventZoom();
  console.log('changeStreamQality');
  changeStreamQuality();

  // enable or disable buttons based on current selection and user rights
  setArchiveButtons();
  editBtn.prop('disabled', !canEdit.Events);
  exportBtn.prop('disabled', !canView.Events);
  downloadBtn.prop('disabled', !canView.Events);

  // Don't enable the back button if there is no previous zm page to go back to
  backBtn.prop('disabled', !document.referrer.length);

  // Manage the BACK button
  bindButton('#backBtn', 'click', null, function onBackClick(evt) {
    evt.preventDefault();
    window.history.back();
  });

  // Manage the REFRESH Button
  bindButton('#refreshBtn', 'click', null, function onRefreshClick(evt) {
    evt.preventDefault();
    window.location.reload(true);
  });

  // Manage the ARCHIVE button
  bindButton('#archiveBtn', 'click', null, function onArchiveClick(evt) {
    evt.preventDefault();
    $j.getJSON(thisUrl + '?request=events&task=archive&eids[]='+eventData.Id)
        .done( function(data) {
          // ajaxError() answers 200 with result=Error, so done() runs for a refusal too.
          if (data.result == 'Error') {
            alert(Array.isArray(data.message) ? data.message.join("\n") : data.message);
            return;
          }
          //FIXME: update the status of the archive button reather than reload the whole page
          window.location.reload(true);
        })
        .fail(logAjaxFail);
  });

  // Manage the UNARCHIVE button
  bindButton('#unarchiveBtn', 'click', null, function onUnarchiveClick(evt) {
    if (!canEdit.Events) {
      enoperm();
      return;
    }
    evt.preventDefault();
    $j.getJSON(thisUrl + '?request=events&task=unarchive&eids[]='+eventData.Id)
        .done( function(data) {
          // ajaxError() answers 200 with result=Error, so done() runs for a refusal too.
          if (data.result == 'Error') {
            alert(Array.isArray(data.message) ? data.message.join("\n") : data.message);
            return;
          }
          //FIXME: update the status of the unarchive button rather than reload the whole page
          window.location.reload(true);
        })
        .fail(logAjaxFail);
  });

  // Manage the EDIT button
  bindButton('#editBtn', 'click', null, function onEditClick(evt) {
    if (!canEdit.Events) {
      enoperm();
      return;
    }

    evt.preventDefault();
    $j.getJSON(thisUrl + '?request=modal&modal=eventdetail&eids[]='+eventData.Id)
        .done(function(data) {
          insertModalHtml('eventDetailModal', data.html);
          $j('#eventDetailModal').modal('show');
          // Manage the Save button
          $j('#eventDetailSaveBtn').click(function(evt) {
            evt.preventDefault();
            $j('#eventDetailForm').submit();
          });
        })
        .fail(logAjaxFail);
  });

  // Manage the EXPORT button
  bindButton('#exportBtn', 'click', null, function onExportClick(evt) {
    evt.preventDefault();
    window.location.assign('?view=export&eids[]='+eventData.Id);
  });

  // Manage the generateVideo button
  bindButton('#videoBtn', 'click', null, function onVideoClick(evt) {
    evt.preventDefault();
    videoEvent();
  });

  // Manage the generate Live, Edit and All Events buttons. getStat() rebuilds
  // them on every event change, so they are handled by delegation on the table.
  eventStatsTable.on('click', '#eventLiveBtn', function onLiveClick(evt) {
    evt.preventDefault();
    eventLive();
  });

  eventStatsTable.on('click', '#eventEditBtn', function onEditClick(evt) {
    evt.preventDefault();
    eventEdit();
  });

  eventStatsTable.on('click', '#eventAllEvents', function onAllEventsClick(evt) {
    evt.preventDefault();
    viewAllEvents();
  });

  // Manage the Event STATISTICS Button
  bindButton('#statsBtn', 'click', null, function onStatsClick(evt) {
    evt.preventDefault();
    var cookie = 'zmEventStats';

    // Toggle the visiblity of the stats table and write an appropriate cookie
    if (eventStatsDetails.is(':visible')) {
      setCookie(cookie, 'off');
      showEventStats(false);
    } else {
      setCookie(cookie, 'on');
      showEventStats(true);
    }
    setTimeout(function() {// Time required for DOM repainting
      changeScale();
    }, 200);
  });

  // Manage the FRAMES Button
  bindButton('#framesBtn', 'click', null, function onFramesClick(evt) {
    evt.preventDefault();
    window.location.assign('?view=frames&eid='+eventData.Id);
  });

  // Manage the DELETE button
  bindButton('#deleteBtn', 'click', null, function onDeleteClick(evt) {
    if (!canEdit.Events) {
      enoperm();
      return;
    }

    evt.preventDefault();
    if (window.event.shiftKey) {
      $j.getJSON(thisUrl + '?request=event&action=delete&id='+eventData.Id)
          .done(function(data) {
            if (deleteAnswered(data)) eventDeleted();
          })
          .fail(logAjaxFail);
    } else {
      if (!$j('#deleteConfirm').length) {
        // Load the delete confirmation modal into the DOM
        $j.getJSON(thisUrl + '?request=modal&modal=delconfirm')
            .done(function(data) {
              insertModalHtml('deleteConfirm', data.html);
              manageDelConfirmModalBtns();
              $j('#deleteConfirm').modal('show');
            })
            .fail(logAjaxFail);
        return;
      }
      $j('#deleteConfirm').modal('show');
    }
  });
  document.addEventListener('fullscreenchange', fullscreenChangeEvent);

  if (isMobile()) { // Mobile
    // Event listener for adding tags when Space or Comma key is pressed on mobile devices
    // Mobile Firefox is consistent with Desktop Firefox and Desktop Chrome supporting event.key for space and comma.
    // Mobile Chrome always returns Unidentified for event.key for space and comma.
    $j('#tagInput').on('input', function(event) {
      var key = this.value.substr(-1).charCodeAt(0);
      if (key === 32 || key === 44) { // Space or Comma
        const tagInput = $j(this);
        const tagValue = tagInput.val().slice(0, -1).trim();
        addOrCreateTag(tagValue);
        event.preventDefault(); // Prevent the key from being entered in the input field
      }
    });
    // Event listener for adding tags when Enter key is pressed on mobile devices
    // All mobile and desktop browsers don't pick up on Enter as 'input'.
    // Mobile Chrome 'input' doesn't pick up "Next" button as Enter.
    $j('#tagInput').on('keydown', function(event) {
      var key = event.key;
      if (key === "Enter") { // Enter
        const tagInput = $j(this);
        const tagValue = tagInput.val().trim();
        addOrCreateTag(tagValue);
        event.preventDefault(); // Prevent the key from being entered in the input field
      }
    });
  } else { // Desktop
    // Event listener for adding tags when Enter key is pressed or highlighting available tag when up/down arrows are pressed
    $j('#tagInput').on('keydown', function(event) {
      event = event || window.event;
      var $hlight = $j('div.tag-dropdown-item.hlight');
      var $div = $j('div.tag-dropdown-item');
      if (event.key === "ArrowDown") {
        if (event.ctrlKey) {
          addTag(availableTags[0]);
        } else if ($div.is(":visible")) {
          $hlight.removeClass('hlight').next().addClass('hlight');
          if ($hlight.next().length == 0) {
            $div.eq(0).addClass('hlight');
          }
        } else {
          showDropdown();
        }
      } else if (event.key === "ArrowUp") {
        $hlight.removeClass('hlight').prev().addClass('hlight');
        if ($hlight.prev().length == 0) {
          $div.eq(-1).addClass('hlight');
        }
      } else if (event.key === "Enter") {
        var tagValue = $hlight.text();
        if (!tagValue) {
          const tagInput = $j(this);
          tagValue = tagInput.val().trim();
        }
        addOrCreateTag(tagValue, event.key);
      } else if (event.key === " " || event.key === ",") {
        const tagInput = $j(this);
        const tagValue = tagInput.val().trim();
        addOrCreateTag(tagValue, event.key);
        event.preventDefault(); // Prevent the key from being entered in the input field
      } else if (event.key === "Escape") {
        $j("#tagInput").blur();
      } else if (event.key === "ArrowLeft") {
        if (ctrled) {
          var tagValue = $hlight.text();
          if (!tagValue) {
            const tagInput = $j(this);
            tagValue = tagInput.val().trim();
          }
          addOrCreateTag(tagValue, event.key);
          tagAndPrev(true);
        }
      } else if (event.key === "ArrowRight") {
        if (ctrled) {
          var tagValue = $hlight.text();
          if (!tagValue) {
            const tagInput = $j(this);
            tagValue = tagInput.val().trim();
          }
          addOrCreateTag(tagValue, event.key);
          tagAndNext(true);
        }
      }
    });
  }

  // Event listener for typing in the tag input
  $j('#tagInput').on('input', showDropdown);

  // Event listener for clicking in the tag input
  $j('#tagInput').on('focus', showDropdown);

  // Event listener for removing tags
  $j('.tags-container').on('click', '.tag-remove', function() {
    const tagElement = $j(this).closest('.tag');
    const tag = tagElement.data('tag');
    removeTag(tag);
  });

  // Event listener for double click
  //var elStream = document.querySelectorAll('[id ^= "liveStream"], [id ^= "evtStream"]');
  //// When using video.js, the document will have both #videoobj and #wrapperEventVideo, but we only need #videoobj
  //const elStreamVideoJS = document.querySelectorAll("[id = 'videoobj']");
  //const elStream = (elStreamVideoJS.length > 0) ? elStreamVideoJS : document.querySelectorAll("[id = 'wrapperEventVideo']");
  const elStream = document.querySelectorAll("[id = 'wrapperEventVideo']");
  Array.prototype.forEach.call(elStream, (el) => {
    el.addEventListener('touchstart', doubleTouch);
    el.addEventListener('dblclick', doubleClickOnStream);
  });

  const video = document.querySelector('video');
  if (!vid || (vid && video.autoplay && !video.paused)) {
    streamPlay();
  } else {
    streamPause();
  }

  if ( parseInt(ZM_OPT_USE_GEOLOCATION) && parseFloat(eventData.Latitude) && parseFloat(eventData.Longitude)) {
    const mapDiv = document.getElementById('LocationMap');
    if (mapDiv) {
      mapDiv.style.width='450px';
      mapDiv.style.height='450px';
    }
    if ( window.L ) {
      const map = L.map('LocationMap', {
        center: L.latLng(eventData.Latitude, eventData.Longitude),
        zoom: 8,
        onclick: function() {
          alert('click');
        }
      });
      L.tileLayer(ZM_OPT_GEOLOCATION_TILE_PROVIDER, {
        attribution: 'Map data &copy; <a href="https://www.openstreetmap.org/">OpenStreetMap</a> contributors, <a href="https://creativecommons.org/licenses/by-sa/2.0/">CC-BY-SA</a>, Imagery © <a href="https://www.mapbox.com/">Mapbox</a>',
        maxZoom: 18,
        id: 'mapbox/streets-v11',
        tileSize: 512,
        zoomOffset: -1,
        accessToken: ZM_OPT_GEOLOCATION_ACCESS_TOKEN,
      }).addTo(map);
      const marker = L.marker([eventData.Latitude, eventData.Longitude], {draggable: false});
      marker.addTo(map);
      map.invalidateSize();
    } else {
      console.log('Location turned on but leaflet not installed.');
    }
  } // end if ZM_OPT_USE_GEOLOCATION

  $j("#videoFeed").hover(
      //Displaying "Scale" and other buttons at the top of the monitor image
      function() {
        //const id = stringToNumber(this.id); //Montage & Watch page
        const id = domMonitorId(); // Event page
        //$j('#button_zoom' + id).stop(true, true).slideDown('fast');
        const _imageFeed = document.getElementById('videoFeedStream'+id);
        if (!_imageFeed || (_imageFeed && _imageFeed.getAttribute('data-not-display-video') !== 'true')) {
          $j('#button_zoom' + id).removeClass('hidden');
        }
      },
      function() {
        //const id = stringToNumber(this.id); //Montage & Watch page
        const id = domMonitorId(); // Event page
        //$j('#button_zoom' + id).stop(true, true).slideUp('fast');
        $j('#button_zoom' + id).addClass('hidden');
      }
  );

  setInterval(() => {
    //Updating Scale. When quickly scrolling the mouse wheel or quickly pressing Zoom In/Out, you should not set Scale very often.
    if (updateScale) {
      const eventViewer = $j(vid ? '#videoobj' : '#evtStream');
      const panZoomScale = panZoomEnabled ? zmPanZoom.panZoom[domMonitorId()].getScale() : 1;
      const newSize = scaleToFit(eventData.Width, eventData.Height, eventViewer, false, $j('#videoFeed'), panZoomScale);
      scale = newSize.autoScale > 100 ? 100 : newSize.autoScale;
      currentScale = scale;
      streamScale(currentScale);
      updateScale = false;
    }
  }, 500);

  const toggleZonesButton = document.getElementById('toggleZonesButton');
  if (toggleZonesButton) toggleZonesButton.addEventListener('click', toggleZones);

  if (window.lightbox) {
    bindLightboxEvents(window.lightbox);
  } else {
    document.addEventListener('zm:lightboxReady', (event) => {
      bindLightboxEvents(event.detail);
    }, {once: true});
  }
} // end initPage

function bindLightboxEvents(lightbox) {
  lightbox.on('open', () => {
    // Viewer opened.
    if (prevStateStarted == 'played') pauseClicked();
  });

  lightbox.on('close', () => {
    // Viewer closed.
    if (prevStateStarted == 'played') playClicked();
  });
}

function addOrCreateTag(tagValue, buttonPressed = null) {
  const tagNames = availableTags.map((t) => t.Name.toLowerCase());
  const index = tagNames.indexOf(tagValue.toLowerCase());
  if (index > -1) {
    addTag(availableTags[index], buttonPressed);
    $j('.tag-dropdown-content').hide();
  } else if (tagValue.trim().length > 0) {
    createTag(tagValue, buttonPressed);
  }
}

function clickTag() {
  const tagName = $j(this).text();
  const selectedTag = availableTags.find((tag) => tag.Name === tagName);
  addTag(selectedTag);
}

function showDropdown() {
  const dropdownContent = $j('.tag-dropdown-content');
  dropdownContent.empty();
  const input = $j('#tagInput').val().trim();

  var matchingTags = [];
  if (availableTags) {
    matchingTags = availableTags.filter(function(tag) {
      var isMatch = tag.Name.toLowerCase().includes(input.toLowerCase());
      return isMatch && !isDup(tag.Name);
    });
  }

  matchingTags.forEach(function(tag) {
    const dropdownItem = $j('<div>', {class: 'tag-dropdown-item', text: tag.Name});
    dropdownItem.appendTo(dropdownContent); // Append the element to the dropdown content
  });

  if (matchingTags.length > 0) {
    $j('.tag-dropdown-content').off('click');
    $j('.tag-dropdown-content').on('click', '.tag-dropdown-item', clickTag);
    $j('.tag-dropdown-content').show();
  } else {
    $j('.tag-dropdown-content').hide();
  }
}

function isDup(tagName) {
  return $j('.tag-text').filter(function() {
    var elemText = $j(this).text();
    return elemText === tagName;
  }).length != 0;
}

function formatTag(tag) {
  const tagName = tag.Name;
  const tagElement = $j('<div>', {class: 'tag'});
  tagElement.data('tag', tag);
  tagElement.append($j('<span>', {class: 'tag-text', text: tagName}));
  // Removing a tag needs Events edit; don't offer it to users who can't.
  if (canEdit.Events) tagElement.append($j('<span>', {class: 'tag-remove', text: '\u00D7'}));
  $j('#tags').append(tagElement);
}

function addTag(tag, buttonPressed = null) {
  if (canEdit.Events && tag && (tag.Name.trim() !== '') && !isDup(tag.Name) && !addingTagIds[tag.Id]) {
    addingTagIds[tag.Id] = true;
    $j.getJSON(thisUrl + '?request=event&action=addtag&tid=' + tag.Id + '&id=' + eventData.Id)
        .done(function(data) {
          if (data.result != 'Ok') {
            console.error('addtag refused', data.message);
            return;
          }
          formatTag(tag);
          selectedTags.push(tag);

          // Move the added tag to the front(top) of the availableTags array
          const index = availableTags.map((t) => t.Id).indexOf(tag.Id);
          availableTags.splice(0, 0, availableTags.splice(index, 1)[0]);
          if (["Enter", " ", ","].includes(buttonPressed)) $j('#tagInput').focus();
        })
        .fail(logAjaxFail)
        .always(function() {
          delete addingTagIds[tag.Id];
        });
  } else {
    $j('.tag-dropdown-content').hide();
  }
  $j('#tagInput').val('');
  $j('#tagInput').blur();
}

function removeTag(tag) {
  if (!canEdit.Events) return;
  $j.getJSON(thisUrl + '?request=event&action=removetag&tid=' + tag.Id + '&id=' + eventData.Id)
      .done(function(data) {
        if (data.result != 'Ok') {
          console.error('removetag refused', data.message);
          return;
        }
        $j('.tag-text').filter(function() {
          return $j(this).text() === tag.Name;
        }).parent().remove();
        if (data.response > 0) {
          getAvailableTags();
        }
      })
      .fail(logAjaxFail);
}

function createTag(tagName, buttonPressed = null) {
  if (!canEdit.Events) return;
  $j.getJSON(thisUrl + '?request=tags&action=createtag&tname=' + encodeURIComponent(tagName))
      .done(function(data) {
        if (data.result != 'Ok') {
          console.error('createtag refused', data.message);
          alert(data.message);
          return;
        }
        if (data.response.length > 0) {
          var tag = data.response[0];
          if (availableTags) {
            availableTags.splice(0, 0, tag);
          }
          addTag(tag);
        }
        if (["Enter", " ", ","].includes(buttonPressed)) $j('#tagInput').focus();
      })
      .fail(logAjaxFail);
}

function getAvailableTags() {
  $j.getJSON(thisUrl + '?request=tags&action=getavailabletags')
      .done(function(data) {
        // An error reply has no response; keep a list so the tag input still works.
        availableTags = Array.isArray(data.response) ? data.response : [];
      })
      .fail(logAjaxFail);
}

// zms moved on to another event: show its tags, not the last event's.
function refreshSelectedTags() {
  $j('.tags-container .tag').remove();
  selectedTags = [];
  getSelectedTags();
}

function getSelectedTags() {
  const eventId = eventData.Id;
  $j.getJSON(thisUrl + '?request=event&action=getselectedtags&id=' + eventId)
      .done(function(data) {
        if (eventData.Id != eventId) return; // zms moved on again
        selectedTags = data.response;
        if (!selectedTags) {
          console.log(data);
        } else {
          selectedTags.forEach((tag) => formatTag(tag));
        }
      })
      .fail(logAjaxFail);
}

function toggleZones(e) {
  const zones = $j('#zones'+domMonitorId());
  const button = document.getElementById('toggleZonesButton');
  if (zones.length) {
    if (zones.is(":visible")) {
      zones.hide();
      button.setAttribute('title', showZonesString);
      $j('#toggleZonesButton .material-icons').text('layers');
      setCookie('zmEventShowZones'+domMonitorId(), '0');
    } else {
      zones.show();
      button.setAttribute('title', hideZonesString);
      $j('#toggleZonesButton .material-icons').text('layers_clear');
      setCookie('zmEventShowZones'+domMonitorId(), '1');
    }
  } else {
    console.error("Zones svg not found");
  }
}

function fullscreenChangeEvent() {
  const btn = document.getElementById('fullscreenBtn');
  if (document.fullscreenElement) {
    btn.firstElementChild.innerHTML = 'fullscreen_exit';
    btn.setAttribute('title', translate["Exit Fullscreen"]);
  } else {
    btn.firstElementChild.innerHTML = 'fullscreen';
    btn.setAttribute('title', translate["Fullscreen"]);
  }
}

function fullscreenClicked() {
  if (document.fullscreenElement) {
    closeFullscreen();
  } else {
    console.log(content);
    openFullscreen(content);
  }
}

// The PanZoom zoom level is remembered per monitor, like the video scale, so
// reviewing the same detail across a camera's events does not mean zooming in
// again on every event. Only the scale is kept, never the pan position.
// Panning fires panzoomchange too, so only write the cookie when the level changes.
let storedEventZoom = null;
function storeEventZoom(scale) {
  const value = scale.toFixed(1);
  if (value === storedEventZoom) return;
  storedEventZoom = value;
  setCookie('zmEventZoom' + domMonitorId(), value);
}

function restoreEventZoom() {
  if (typeof panZoomEnabled === 'undefined' || !panZoomEnabled) return;
  const stored = parseFloat(getCookie('zmEventZoom' + domMonitorId()));
  if (!(stored > 1)) return;
  const panZoom = zmPanZoom.panZoom && zmPanZoom.panZoom[domMonitorId()];
  if (panZoom) panZoom.zoom(stored, {animate: false});
}

// Keeps the Zoom readout on the PanZoom scale, including for video.js events
// where no zms status arrives to refresh it. Every zoom path (buttons, wheel,
// pinch) ends in a panzoomchange, so this is also where the level is stored.
function panZoomEventPanzoomchange(event) {
  $j('#zoomValue').html(event.detail.scale.toFixed(1));
  storeEventZoom(event.detail.scale);
}

function panZoomIn(el) {
  zmPanZoom.zoomIn(el);
}

function panZoomOut(el) {
  zmPanZoom.zoomOut(el);
}

function changeWhatDisplay() {
  setCookie('zmWhatDisplay', $j('#whatDisplay').val());
  location.reload();
}

// Size the video as soon as the DOM is ready. video.js has just replaced the <video> (on
// DOMContentLoaded, in event.php) and leaves it without a size, and initPage() waits for every
// image and stylesheet to load, so sizing it there let the browser paint a collapsed video with
// the controls drawn up under it first. Both run before the first paint.
document.addEventListener('DOMContentLoaded', function() {
  const player = (typeof videojs !== 'undefined') ? videojs.getPlayer('videoobj') : null;
  if (player) {
    vid = player; // changeScale() tells video.js from zms by vid; initPage() sets the same player
    changeScale();
  }
});

// Kick everything off
$j( window ).on("load", initPage);
