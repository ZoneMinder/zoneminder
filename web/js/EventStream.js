"use strict";

/**
 * EventStream - Manages a persistent zms MJPEG connection for event playback.
 *
 * Mirrors the MonitorStream.js constructor-function pattern. Frames arrive via
 * a hidden <img> receiving a multipart MJPEG stream from zms and are drawn to
 * a caller-supplied <canvas> on each img.onload.
 *
 * Commands (seek, pause, play, rate changes) are sent to zms over its existing
 * command-socket protocol via AJAX, exactly like MonitorStream and event.js.
 *
 * @param {Object} config
 * @param {number} config.monitorId
 * @param {number} config.monitorWidth   - Native monitor width
 * @param {number} config.monitorHeight  - Native monitor height
 * @param {string} config.url            - URL to index.php (for command AJAX)
 * @param {string} config.url_to_zms     - PathToZMS base URL
 * @param {HTMLCanvasElement} config.canvas
 * @param {number} [config.scale=100]    - Scale percentage
 */
function EventStream(config) {
  this.monitorId = config.monitorId;
  this.monitorWidth = config.monitorWidth;
  this.monitorHeight = config.monitorHeight;
  this.url = config.url;
  this.url_to_zms = config.url_to_zms;
  this.canvas = config.canvas;
  this.scale = config.scale ? parseInt(config.scale) : 100;

  this.connKey = null;
  this.img = null;
  this.started = false;
  this.paused = false;
  this.stopped = false;
  this.currentEventId = null;
  this.rate = 100;
  this.status = null;
  this.streamCmdTimer = null;
  this.ajaxQueue = null;
  this.rafId = null;
  this.bitmapPending = false;

  // Recovery state
  this.consecutiveErrors = 0;
  this.maxRecoveryAttempts = 5;
  this.recoveryDelay = 1000; // ms, doubles on each retry
  this.recoveryTimer = null;
  this.lastOptions = null; // saved for restart after recovery

  // Callbacks — set by the consumer
  this.onStatus = null;
  this.onError = null;

  // How often to poll zms for status (ms). Use the global if available,
  // otherwise fall back to a sensible default.
  this.statusInterval = (typeof statusRefreshTimeout !== 'undefined')
    ? statusRefreshTimeout
    : (typeof streamTimeout !== 'undefined') ? streamTimeout : 2000;

  // Command parameters template — matches MonitorStream / event.js protocol
  this.streamCmdParms = {
    view: 'request',
    request: 'stream',
    connkey: null
  };

  // -------------------------------------------------------------------------
  // connKey generation (identical to MonitorStream)
  // -------------------------------------------------------------------------

  this.genConnKey = function() {
    return (Math.floor((Math.random() * 999999) + 1))
        .toLocaleString('en-US', {minimumIntegerDigits: 6, useGrouping: false});
  };

  // -------------------------------------------------------------------------
  // start(eventId, options) — Begin streaming an event
  // -------------------------------------------------------------------------

  /**
   * @param {number|string} eventId
   * @param {Object}  [options]
   * @param {number}  [options.time]    - Epoch seconds to start at
   * @param {number}  [options.frame=1] - Frame ID to start at
   * @param {number}  [options.rate=100] - Playback rate (100 = 1x)
   * @param {string}  [options.replay='none']
   * @param {number}  [options.maxfps]  - Max FPS for the stream
   */
  this.start = function(eventId, options) {
    options = options || {};

    // An explicit start supersedes any pending recovery.
    if (this.recoveryTimer) {
      clearTimeout(this.recoveryTimer);
      this.recoveryTimer = null;
    }

    // Tear down any existing connection first. Re-using a live <img> would
    // abort its MJPEG stream behind zms's back and orphan the zms process.
    if (this.started || this.img) this.teardown(this.started);

    this.currentEventId = eventId;
    this.rate = (options.rate !== undefined) ? options.rate : 100;
    this.paused = false;
    this.stopped = false;
    this.lastOptions = Object.assign({}, options);

    // Fresh connkey for this stream
    this.connKey = this.genConnKey();
    this.streamCmdParms.connkey = this.connKey;

    // Build zms URL
    // UrlToZMS already carries '?monitor=N' for a monitor-specific stream,
    // so a second '?' here produced zms?monitor=24?source=event, which reads
    // as one giant monitor value and makes every stream log unreadable.
    var src = this.url_to_zms +
      (this.url_to_zms.indexOf('?') == -1 ? '?' : '&') +
      'source=event' +
      '&mode=jpeg' +
      '&event=' + eventId +
      '&monitor=' + this.monitorId +
      '&scale=' + this.scale +
      '&rate=' + this.rate +
      '&maxfps=' + (options.maxfps || 5) +
      '&replay=' + (options.replay || 'none') +
      '&connkey=' + this.connKey;

    if (options.frame) {
      src += '&frame=' + options.frame;
    }
    if (options.time) {
      src += '&time=' + options.time;
    }

    // Auth
    if (typeof zmAuth !== 'undefined') {
      src = zmAuth.appendTo(src);
    }

    // Use a DOM <img> element for MJPEG reception. Browsers natively
    // update a DOM <img> with each frame from a multipart/x-mixed-replace
    // response, but a detached Image() object does not reliably trigger
    // onload per frame.  We position it off-screen and draw from it to
    // the canvas on a requestAnimationFrame loop.
    if (!this.img) {
      this.img = document.createElement('img');
      this.img.style.cssText = 'position:absolute;left:-9999px;top:-9999px;' +
        'width:1px;height:1px;visibility:hidden;';
      document.body.appendChild(this.img);
    }

    var self = this;

    this.img.onerror = function() {
      console.warn('EventStream: MJPEG stream error for event ' +
        self.currentEventId + ' (monitor ' + self.monitorId + ')');
      self.streamCmdTimer = clearInterval(self.streamCmdTimer);
      if (self.rafId) {
        cancelAnimationFrame(self.rafId);
        self.rafId = null;
      }
      // Attempt recovery — zms likely died
      self.recover();
    };

    // Start the rAF draw loop — draws whenever the browser has
    // decoded a new MJPEG frame into the img element.
    this.startDrawLoop();

    // Setting src starts the MJPEG connection
    this.img.src = src;
    this.started = true;

    /* Poll for status from here, not from img.onload.
     *
     * onload is not a dependable per-restart signal for a
     * multipart/x-mixed-replace img: a restarted stream could paint its first
     * frame without ever getting a poller of its own, while the poller from
     * the connection before it kept running.  Starting the timer next to the
     * src that created the connkey ties the two together.
     *
     * The first query waits a full interval: zms creates its command socket
     * after the request reaches it, and asking before it exists returns
     * no_socket for a stream that is merely still starting.
     */
    this.streamCmdTimer = setInterval(
        this.streamCmdQuery.bind(this), this.statusInterval
    );
  };

  // -------------------------------------------------------------------------
  // teardown(quit) — Drop the connection, timers and draw loop.
  // Pass quit=false when zms is already gone, so we don't ask a dead process
  // to exit. Detaching the img handlers before clearing src keeps our own
  // teardown from firing onerror and looking like a stream failure.
  // -------------------------------------------------------------------------

  this.teardown = function(quit) {
    if (quit && this.started) this.streamCommand(CMD_QUIT);
    this.streamCmdTimer = clearInterval(this.streamCmdTimer);

    if (this.rafId) {
      cancelAnimationFrame(this.rafId);
      this.rafId = null;
    }

    if (this.img) {
      this.img.onload = null;
      this.img.onerror = null;
      this.img.src = '';
      if (this.img.parentNode) {
        this.img.parentNode.removeChild(this.img);
      }
      this.img = null;
    }
    this.bitmapPending = false;

    this.started = false;
    this.connKey = null;
    this.streamCmdParms.connkey = null;
  };

  // -------------------------------------------------------------------------
  // stop() — Stop the current stream
  // -------------------------------------------------------------------------

  this.stop = function() {
    if (this.recoveryTimer) {
      clearTimeout(this.recoveryTimer);
      this.recoveryTimer = null;
    }

    if (!this.started) return;

    this.teardown(true);
    this.paused = false;
    this.stopped = false;
    this.consecutiveErrors = 0;
    this.recoveryDelay = 1000;
  };

  // -------------------------------------------------------------------------
  // recover() — Attempt to restart after zms death
  // -------------------------------------------------------------------------

  this.recover = function() {
    // A recovery is already scheduled. Without this, every error arriving
    // while we wait to retry (the status poll keeps firing, and each reply
    // is another Error) would queue another restart and inflate the attempt
    // count until we give up on a stream that was never retried once.
    if (this.recoveryTimer) return;

    this.consecutiveErrors++;

    var self = this;
    var eventId = this.currentEventId;
    var opts = Object.assign({}, this.lastOptions || {});
    opts.rate = this.rate;

    // Drop the dead connection before deciding whether to retry, so that
    // giving up leaves nothing running. zms is already gone, so no CMD_QUIT.
    this.teardown(false);
    this.stopped = false;

    if (this.consecutiveErrors > this.maxRecoveryAttempts) {
      console.error('EventStream: max recovery attempts reached for monitor ' +
        this.monitorId + ', giving up');
      if (this.onError) this.onError('Stream recovery failed');
      return;
    }

    console.warn('EventStream: recovery attempt ' + this.consecutiveErrors +
      '/' + this.maxRecoveryAttempts + ' for monitor ' + this.monitorId);

    // Delay before restarting — exponential backoff
    this.recoveryTimer = setTimeout(function() {
      self.recoveryTimer = null;
      // teardown() cleared started, so a consumer polling for a live stream
      // may have restarted us while we waited. Restarting again here would
      // abort that healthy stream and orphan its zms, which fails the img
      // and lands us straight back in recover().
      if (self.started) return;
      self.start(eventId, opts);
    }, this.recoveryDelay);

    this.recoveryDelay = Math.min(this.recoveryDelay * 2, 10000);
  };

  // -------------------------------------------------------------------------
  // seek(offset) — Seek within the current event (seconds from start)
  // -------------------------------------------------------------------------

  this.seek = function(offset) {
    if (!this.started) return;
    this.streamCommand({command: CMD_SEEK, offset: offset});
  };

  // -------------------------------------------------------------------------
  // seekToTime(epochSecs) — Seek by wall-clock time
  // -------------------------------------------------------------------------

  this.seekToTime = function(epochSecs) {
    if (!this.started || !this.status) return;
    // status.event gives us the current event ID; we need the event's
    // start time to compute an offset.  If the caller hasn't provided
    // event metadata we fall back to duration-based estimation.
    //
    // For montagereview integration the caller will typically have the
    // event start time available in the global `events` object.
    var eventStartSecs = null;
    if (typeof events !== 'undefined' && events[this.currentEventId]) {
      eventStartSecs = events[this.currentEventId].StartTimeSecs;
    }
    if (eventStartSecs) {
      var offset = epochSecs - eventStartSecs;
      if (offset < 0) offset = 0;
      this.seek(offset);
    }
  };

  // -------------------------------------------------------------------------
  // setRate(rate) — Change playback rate (100 = 1x realtime)
  // -------------------------------------------------------------------------

  this.setRate = function(rate) {
    this.rate = rate;
    if (!this.started) return;
    this.streamCommand({command: CMD_VARPLAY, rate: rate});
  };

  // -------------------------------------------------------------------------
  // pause() / play()
  // -------------------------------------------------------------------------

  this.pause = function() {
    if (!this.started) return;
    this.paused = true;
    this.streamCommand(CMD_PAUSE);
  };

  this.play = function() {
    if (!this.started) return;
    this.paused = false;
    this.streamCommand(CMD_PLAY);
  };

  // -------------------------------------------------------------------------
  // setScale(scale) — Change the stream scale
  // -------------------------------------------------------------------------

  this.setScale = function(scale) {
    this.scale = scale;
    if (!this.started) return;
    this.streamCommand({command: CMD_SCALE, scale: scale});
  };

  // -------------------------------------------------------------------------
  // switchEvent(eventId, options) — Switch to a different event
  // -------------------------------------------------------------------------

  this.switchEvent = function(eventId, options) {
    if (this.recoveryTimer) {
      clearTimeout(this.recoveryTimer);
      this.recoveryTimer = null;
    }

    // Reset recovery state for fresh event
    this.consecutiveErrors = 0;
    this.recoveryDelay = 1000;

    // start() tears the old stream down (sending CMD_QUIT) and brings the new
    // event up in one step. Doing the teardown here instead and starting from
    // a timer would leave started=false in between, and a consumer polling for
    // a live stream would start its own before the timer fired.
    this.start(eventId, options);
  };

  // -------------------------------------------------------------------------
  // streamCommand(command) — Send a command to zms via AJAX
  // -------------------------------------------------------------------------

  this.streamCommand = function(command) {
    if (!this.started) {
      return;
    }
    var params = Object.assign({}, this.streamCmdParms);
    if (typeof command === 'object') {
      for (var key in command) {
        if (command.hasOwnProperty(key)) params[key] = command[key];
      }
    } else {
      params.command = command;
    }
    this.streamCmdReq(params);
  };

  // -------------------------------------------------------------------------
  // streamCmdReq(params) — Low-level AJAX to the command socket
  // -------------------------------------------------------------------------

  this.streamCmdReq = function(params) {
    var self = this;
    // The connkey this exchange is about. Replies are queued and can land
    // after a restart has replaced it; see getStreamCmdResponse().
    var connKey = params.connkey;
    this.ajaxQueue = jQuery.ajaxQueue({
      url: zmAuth.appendTo(this.url),
      xhrFields: {withCredentials: true},
      data: params,
      dataType: 'json'
    })
        .done(function(respObj) {
          self.getStreamCmdResponse(respObj, connKey);
        })
        .fail(function(jqXHR, textStatus) {
          if (textStatus === 'abort') return;
          if (connKey !== self.connKey) return;
          console.warn('EventStream: AJAX failed for monitor ' +
            self.monitorId + ': ' + textStatus);
          // AJAX failure likely means zms has died (socket gone)
          self.recover();
        });
  };

  // -------------------------------------------------------------------------
  // streamCmdQuery() — Periodic CMD_QUERY for status updates
  // -------------------------------------------------------------------------

  this.streamCmdQuery = function() {
    if (this.started) {
      var params = Object.assign({}, this.streamCmdParms);
      params.command = CMD_QUERY;
      this.streamCmdReq(params);
    }
  };

  // -------------------------------------------------------------------------
  // getStreamCmdResponse(respObj) — Handle CMD_QUERY / command responses
  // -------------------------------------------------------------------------

  this.getStreamCmdResponse = function(respObj, connKey) {
    if (!respObj) return;

    /* A reply for a connkey we no longer hold describes a stream that is
     * already gone: it was issued before a restart and queued behind other
     * requests.  Acting on it restarted the healthy stream that replaced it,
     * which produced another stale reply, and so on - the stream never lived
     * long enough to deliver a second frame.
     */
    if (connKey !== undefined && connKey !== this.connKey) return;

    if (respObj.result === 'Error' || respObj.result === 'Err') {
      console.warn('EventStream: command error for monitor ' +
        this.monitorId + ': ' + respObj.message);
      if (!EventStream.errorIsFatal(respObj.reason)) {
        // zms is alive, this one exchange failed. Retry on the next poll.
        return;
      }
      // zms may still be starting, so only act on a no_socket that persists.
      if (respObj.reason == 'no_socket') {
        if (!this.noSocketSince) this.noSocketSince = Date.now();
        if (Date.now() - this.noSocketSince < EventStream.NO_SOCKET_GRACE_MS) return;
      }
      this.noSocketSince = 0;
      this.recover();
      return;
    }

    // Successful response — reset error counter
    this.noSocketSince = 0;
    this.consecutiveErrors = 0;
    this.recoveryDelay = 1000;

    if (!respObj.status) return;

    this.status = respObj.status;

    // Update the credential if the server sent a fresh one
    if (typeof zmAuth !== 'undefined') {
      zmAuth.update(this.status);
    }

    // Track paused and stopped state from server
    if (this.status.paused !== undefined) {
      this.paused = !!this.status.paused;
    }
    if (this.status.stopped !== undefined) {
      this.stopped = !!this.status.stopped;
    }

    // Notify consumer
    if (this.onStatus) {
      this.onStatus(this.status);
    }
  };

  // -------------------------------------------------------------------------
  // startDrawLoop() — rAF loop that copies the MJPEG img to the canvas
  // -------------------------------------------------------------------------

  this.startDrawLoop = function() {
    var self = this;
    function loop() {
      if (!self.started) return;
      self.drawFrame();
      self.rafId = requestAnimationFrame(loop);
    }
    this.rafId = requestAnimationFrame(loop);
  };

  // -------------------------------------------------------------------------
  // drawFrame() — Draw the current MJPEG frame to the canvas
  // -------------------------------------------------------------------------

  this.drawFrame = function() {
    if (!this.canvas || !this.img) return;
    // Only draw if the img has decoded at least one frame
    if (!this.img.naturalWidth) return;

    // Gecko gives canvas drawImage() the frame the img held when it was first
    // decoded and never refreshes it, so copying a multipart/x-mixed-replace
    // img straight to the canvas repaints that one frame forever while zms
    // goes on streaming: montage review froze on its first frame in Firefox
    // while playing normally in Chrome.  createImageBitmap() reads the frame
    // the element is showing now.  It is async, so skip a tick while one is
    // outstanding instead of queueing requests up behind the stream rate.
    if (this.bitmapPending) return;
    var self = this;
    this.bitmapPending = true;
    createImageBitmap(this.img).then(function(bitmap) {
      self.bitmapPending = false;
      if (!self.canvas) {
        bitmap.close();
        return;
      }
      var ctx = self.canvas.getContext('2d');
      ctx.drawImage(bitmap, 0, 0, self.canvas.width, self.canvas.height);
      bitmap.close();
      if (self.onFrameDrawn) self.onFrameDrawn(self.canvas);
    }).catch(function() {
      // A frame that arrives mid-teardown, or one that is only partly
      // received, is not worth reporting: the next tick draws the next frame.
      self.bitmapPending = false;
    });
  };
}

/* Does this ajax/stream.php failure mean the zms behind our connkey is gone?
 *
 * Only then is restarting right: a restart replaces the connkey and leaves any
 * still-running zms unaddressable. A slow reply or a php-local socket problem
 * says nothing about zms.  An absent reason means a php that predates the
 * field, so keep the older always-restart behaviour.
 *
 * Same rule as streamErrorIsFatal() in MonitorStream.js, kept here because the
 * views that use EventStream do not load MonitorStream.js.
 */
EventStream.errorIsFatal = function(reason) {
  if (!reason) return true;
  return reason == 'no_socket';
};

EventStream.NO_SOCKET_GRACE_MS = 3000;
/* ---------------------------------------------------------------------------
 * Event-view player selection (classic skin event.php, codec=auto).
 *
 * PHP cannot know whether this browser can natively decode the recording's
 * codec (HEVC/AV1), so for codec=auto event.php renders only a JPEG placeholder
 * and leaves the choice to us: play the MP4 file directly in a <video> when the
 * browser can decode it (fast, no server-side transcode), otherwise fall back
 * to the zms MJPEG re-stream (the <img id="evtStream"> that the rest of event.js
 * already drives). The explicit MP4 / MP4HLS / MJPEG codec picks are rendered
 * server-side and never reach here.
 * ------------------------------------------------------------------------- */

// Can this browser natively play the file's codec? Delegates to canPlayCodec()
// (skin.js), which maps the DefaultVideo codec token to a canPlayType() probe.
// Without that helper, prefer the zms fallback rather than risk a dead player.
EventStream.canPlayFile = function(filename) {
  if (typeof canPlayCodec === 'function') return canPlayCodec(filename);
  console.warn('EventStream: canPlayCodec() unavailable; using zms fallback');
  return false;
};

// The MIME type of a recording, from its file extension. canPlayCodec() probes
// the same container, so the <source> type matches what was probed: an HEVC .mkv
// must not be offered as video/mp4 to a browser that plays HEVC only in MP4.
EventStream.videoMimeType = function(filename) {
  var m = /\.(\w+)$/.exec(filename || '');
  if (!m) return '';
  return {mp4: 'video/mp4', mkv: 'video/x-matroska', webm: 'video/webm'}[m[1].toLowerCase()] || '';
};

// Called after the placeholder is removed. event.js points this at changeScale():
// while the placeholder shared the grid cell it set the row height, so Scale=Auto
// sized the player from it.
EventStream.onPlaceholderRemoved = null;

// Remove the placeholder frame once the chosen player has real pixels up.
EventStream.removePlaceholder = function() {
  var ph = document.getElementById('eventPlaceholder');
  if (!ph || !ph.parentNode) return;
  ph.parentNode.removeChild(ph);
  if (typeof EventStream.onPlaceholderRemoved === 'function') EventStream.onPlaceholderRemoved();
};

// How often, and for how long, the zms <img> is checked for a decoded frame.
// Called once when a zms <img> built by buildZmsImg() shows its first frame
// (load, or decoded pixels). event.js uses it to resume status polling that a
// command sent before zms was listening had stopped.
EventStream.onZmsReady = null;

EventStream.PLACEHOLDER_POLL_MS = 200;
EventStream.PLACEHOLDER_POLL_MAX_MS = 30000;

// Build the native video.js player into #zoompan, mirroring the server-rendered
// force-native markup in event.php. Returns the videojs player, or null on
// failure (the caller then falls back to zms). onUnplayable, if given, runs once
// when a finished event fails to play: canPlayType() can answer "maybe" for a
// codec the browser then cannot decode.
EventStream.buildMp4Player = function(playerData, eventData, onUnplayable) {
  var zoompan = document.getElementById('zoompan');
  if (!zoompan) {
    console.error('EventStream.buildMp4Player: #zoompan not found');
    return null;
  }
  if (typeof videojs === 'undefined') {
    console.error('EventStream.buildMp4Player: videojs is not loaded');
    return null;
  }

  var video = document.createElement('video');
  video.id = 'videoobj';
  video.className = 'video-js';
  video.setAttribute('controls', '');
  video.setAttribute('autoplay', '');
  video.setAttribute('preload', 'auto');
  if (playerData.width) video.setAttribute('width', playerData.width);
  if (playerData.height) video.setAttribute('height', playerData.height);

  // The codec probe that routed us here tested the recorded file (mp4Src), so the
  // mp4 source is the one we know plays. Offer HLS first only for a live event,
  // where the mp4 is still being written and the growing manifest is what lets
  // playback follow the recording edge; a finished event just plays the mp4. This
  // keeps the chosen source consistent with what was probed.
  if (playerData.hasHls && playerData.hlsSrc && playerData.isLive) {
    var hls = document.createElement('source');
    hls.src = playerData.hlsSrc;
    hls.type = 'application/x-mpegURL';
    video.appendChild(hls);
  }
  var mp4 = document.createElement('source');
  mp4.src = playerData.mp4Src;
  mp4.type = EventStream.videoMimeType(eventData && eventData.DefaultVideo) || 'video/mp4';
  video.appendChild(mp4);

  // Captions track carrying the monitor label (matches event.php).
  var track = document.createElement('track');
  track.id = 'monitorCaption';
  track.kind = 'captions';
  track.label = 'English';
  track.srclang = 'en';
  track.src = 'data:text/vtt;charset=utf-8,WEBVTT%0A%0A00:00:00.000 --> 00:00:01.000%0AZoneMinder';
  track.setAttribute('default', '');
  video.appendChild(track);

  zoompan.appendChild(video);

  // Same options as the force-native inline init in event.php.
  var playbackRates = (typeof rates !== 'undefined' && rates.length)
    ? rates.filter(function(r) {
      return r >= 0;
    }).map(function(r) {
      return r / 100;
    })
    : [0.5, 1, 2, 4];

  var player = videojs('videoobj', {
    controls: true,
    autoplay: true,
    preload: 'auto',
    playbackRates: playbackRates,
    // liveui would hide the already-recorded portion behind a live-edge control.
    liveui: false,
    liveTracker: {trackingThreshold: 0}
  });
  player.zoomrotate({zoom: 1, rotate: 0});

  // Live HLS: retry on errors while the manifest is still growing.
  if (playerData.hasHls && playerData.isLive) {
    var liveRetryCount = 0;
    var maxLiveRetries = 30;
    player.on('error', function() {
      var error = player.error();
      if (error && liveRetryCount < maxLiveRetries) {
        liveRetryCount++;
        var delay = liveRetryCount <= 3 ? 3000 : 5000;
        player.error(null);
        setTimeout(function() {
          player.src(player.currentSources());
        }, delay);
      }
    });
    player.on('playing', function() {
      liveRetryCount = 0;
    });
  } else if (typeof onUnplayable === 'function') {
    // A finished event: the file will not change, so a retry would fail again.
    var gaveUp = false;
    player.on('error', function() {
      if (gaveUp) return;
      gaveUp = true;
      console.warn('EventStream: native playback failed, falling back to zms', player.error && player.error());
      try {
        player.dispose();
      } catch (e) {
        console.error('EventStream: disposing the failed player', e);
      }
      onUnplayable();
    });
  }

  player.one('loadeddata', EventStream.removePlaceholder);
  player.one('playing', EventStream.removePlaceholder);

  return player;
};

// The zms URL with its rate= set to rate (100 is 1x), or added when it has none.
// Only that parameter is touched; the others, the auth hash among them, keep
// their encoding.
EventStream.withZmsRate = function(src, rate) {
  var value = 'rate=' + parseInt(rate, 10);
  if (/([?&])rate=[^&#]*/.test(src)) {
    return src.replace(/([?&])rate=[^&#]*/, '$1' + value);
  }
  var hash = src.indexOf('#');
  var base = hash < 0 ? src : src.substring(0, hash);
  var tail = hash < 0 ? '' : src.substring(hash);
  return base + (base.indexOf('?') < 0 ? '?' : '&') + value + tail;
};

// Build the legacy zms <img id="evtStream"> into #zoompan, reproducing what
// getImageStreamHTML() emits server-side so every #evtStream reference in
// event.js keeps working. Stage 1 keeps this <img> path; a later stage migrates
// it onto the EventStream canvas client.
EventStream.buildZmsImg = function(playerData, eventData) {
  var zoompan = document.getElementById('zoompan');
  if (!zoompan) {
    console.error('EventStream.buildZmsImg: #zoompan not found');
    return;
  }
  var img = document.createElement('img');
  img.id = 'evtStream';
  if (eventData && eventData.Name) img.alt = eventData.Name;
  if (playerData.width) img.style.width = playerData.width + 'px';
  if (playerData.height) img.style.height = playerData.height + 'px';
  // A multipart/x-mixed-replace stream can paint frames without firing load, so
  // also watch for decoded pixels, for a bounded time. If no frame ever comes the
  // placeholder stays, which is better than an empty box. Readiness is tracked on
  // its own: after a native-player fallback the placeholder can already be gone,
  // and the page still needs to hear that zms is up.
  var ready = false;
  var pollStart = Date.now();
  var poll = null;
  var onReady = function() {
    if (ready) return;
    ready = true;
    clearInterval(poll);
    EventStream.removePlaceholder();
    if (typeof EventStream.onZmsReady === 'function') EventStream.onZmsReady();
  };
  img.addEventListener('load', onReady, {once: true});
  poll = setInterval(function() {
    if (img.naturalWidth > 0) {
      onReady();
    } else if (Date.now() - pollStart > EventStream.PLACEHOLDER_POLL_MAX_MS) {
      clearInterval(poll);
    }
  }, EventStream.PLACEHOLDER_POLL_MS);
  // Set src last so the load handler is attached before the stream connects.
  img.src = playerData.zmsImgSrc;
  zoompan.appendChild(img);
};

// Decide and build the player. Returns {mode:'video', vid:<player>} when the
// native player was built, else {mode:'zms', vid:null} after building the zms img.
// onUnplayable runs if the native player later fails on a finished event; the
// caller switches to zms (see EventStream.buildZmsImg).
EventStream.chooseEventPlayer = function(playerData, eventData, onUnplayable) {
  if (playerData && playerData.codec === 'auto'
      && eventData && eventData.DefaultVideo
      && EventStream.canPlayFile(eventData.DefaultVideo)) {
    var vid = EventStream.buildMp4Player(playerData, eventData, onUnplayable);
    if (vid) return {mode: 'video', vid: vid};
    // videojs init failed; fall through to the zms img rather than a dead player.
  }
  EventStream.buildZmsImg(playerData, eventData);
  return {mode: 'zms', vid: null};
};

if (typeof module !== 'undefined' && module.exports) {
  module.exports = {EventStream};
}
