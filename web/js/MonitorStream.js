"use strict";
const streaming = [];
const NO_SOCKET_GRACE_MS = 3000;

/* Does this ajax/stream.php failure mean the zms behind our connkey is gone?
 *
 * Only then is it right to tear the stream down and start a new one, because
 * doing so replaces the connkey and leaves any still-running zms unaddressable.
 * A slow reply or a socket problem local to php says nothing about zms, and
 * restarting on those is what left processes behind.
 *
 * An absent reason is treated as fatal so that a php that predates the reason
 * field keeps the older behaviour.
 */
function streamErrorIsFatal(reason) {
  if (!reason) return true;
  return reason == 'no_socket';
}

/* The Scale select can hold fit_to_width or a maximum size such as 640px.
 * Turn either into a size in pixels, like the watch view does.
 */
function monitorStreamIsNamedScale(scale) {
  return (scale == 'fit_to_width') || /^\d+px$/.test(scale);
}

function monitorStreamNamedScaleSize(scale, baseWidth, baseHeight, fit) {
  let width;
  if (scale == 'fit_to_width') {
    width = fit.width;
  } else if (baseWidth / baseHeight > 1) {
    width = Math.min(parseInt(scale), fit.width);
  } else {
    width = Math.min(parseInt(scale), fit.height) * baseWidth / baseHeight;
  }
  return {
    width: Math.round(width),
    height: Math.round(width * baseHeight / baseWidth)
  };
}

// The browser sends the ZoneMinder login only to the host it was set for, so a
// go2rtc behind the login check refuses a page opened under another host name,
// and live view falls back without saying why. Say so, once per page.
let go2rtcHostWarned = false;
function warnGo2rtcHostMismatch() {
  if (go2rtcHostWarned || !ZM_GO2RTC_PATH) return;
  let host;
  try {
    host = go2rtcApiUrl(ZM_GO2RTC_PATH).hostname;
  } catch {
    return;
  }
  const pageHost = window.location.hostname;
  if (host === pageHost) return;
  go2rtcHostWarned = true;
  zmWarning(`go2rtc live view failed: ZM_GO2RTC_PATH is on ${host} but this page is on ${pageHost}. ` +
      'If go2rtc is behind the ZoneMinder login, the browser does not send that login to another host, ' +
      `so live view falls back to another player. Open ZoneMinder on ${host}, or set ZM_GO2RTC_PATH to the host users open.`);
}

// Live view gave up on go2rtc without its websocket ever opening. The browser doesn't
// tell scripts why it was refused, so name the usual reasons, once per page. Not when
// go2rtc answered and only the stream failed.
let go2rtcUnreachableWarned = false;
function warnGo2rtcUnreachable(monitorStream) {
  if (go2rtcUnreachableWarned || !ZM_GO2RTC_PATH) return;
  if (!monitorStream.Go2RTCEnabled || monitorStream.go2rtcConnected) return;
  if (monitorStream.player.indexOf('go2rtc') !== 0) return;
  let origin;
  try {
    origin = go2rtcApiUrl(ZM_GO2RTC_PATH).origin;
  } catch {
    return;
  }
  go2rtcUnreachableWarned = true;
  zmWarning(`go2rtc live view failed: could not connect to ${origin} (ZM_GO2RTC_PATH). ` +
      'Check that go2rtc is running and that this browser can reach it. Reached directly, go2rtc refuses browsers if it asks ' +
      'for a password (they are not sent the one in ZM_GO2RTC_PATH), and by default pages from another address or port. ' +
      'Behind the web server, check the login and the proxy setup. See "go2rtc behind the web server" in the installation guide.');
}

function MonitorStream(monitorData) {
  this.id = monitorData.id;
  this.name = monitorData.name;
  this.started = false; // Stream is running.
  this.starting = false; // Stream startup is in progress.
  this.zmsState = null;
  this.muted = (currentView == 'watch') ? (getCookie('zmWatchMuted') !== 'false') : true;
  this.connKey = monitorData.connKey;
  this.genConnKey = function() {
    return (Math.floor((Math.random() * 999999) + 1)).toLocaleString('en-US', {minimumIntegerDigits: 6, useGrouping: false});
  };
  this.url = monitorData.url;
  this.url_to_zms = monitorData.url_to_zms;
  this.width = monitorData.width;
  this.height = monitorData.height;
  this.RTSP2WebEnabled = monitorData.RTSP2WebEnabled;
  this.RTSP2WebType = null;
  this.StreamChannel = monitorData.StreamChannel;
  // ZoneMinder's RTSP restream only exists when its RTSP server runs, which needs
  // ZM_MIN_RTSP_PORT; without it zmc registers no ZoneMinderPrimary stream.
  this.RTSPServer = monitorData.RTSPServer &&
    (typeof ZM_MIN_RTSP_PORT !== 'undefined') && !!ZM_MIN_RTSP_PORT;
  this.Go2RTCEnabled = monitorData.Go2RTCEnabled;
  this.Go2RTCMSEBufferCleared = true;
  this.currentChannelStream = null;
  this.MSEBufferCleared = true;
  this.webrtc = null;
  this.hls = null;
  this.mse = null;
  this.wsMSE = null;
  this.janus = null;
  this.streamStartTime = 0; // Initial point of flow start time. Used for flow lag time analysis.
  this.waitingStart;
  this.handlerEventListener = {};
  this.mseListenerSourceopenBind = null;
  this.streamListenerBind = null;
  this.mseSourceBufferListenerUpdateendBind = null;
  this.mseStreamingStarted = false;
  this.mseQueue = [];
  this.mseSourceBuffer = null;
  this.janusEnabled = monitorData.janusEnabled;
  this.janusPin = monitorData.janus_pin;
  this.mediaStream = null;
  this.audioTrack = null;
  this.videoTrack = null;
  this.server_id = monitorData.server_id;
  this.scale = monitorData.scale ? parseInt(monitorData.scale) : 100;
  this.status = {capturefps: 0, analysisfps: 0}; // json object with alarmstatus, fps etc
  this.whatDisplay = monitorData.whatDisplay;
  this.lastAlarmState = STATE_IDLE;
  this.statusCmdTimer = null; // timer for requests using ajax to get monitor status
  this.statusCmdParms = {
    view: 'request',
    request: 'status',
    connkey: this.connKey
  };
  this.streamCmdTimer = null; // timer for requests to zms for status
  this.streamCmdParms = {
    view: 'request',
    request: 'stream',
    connkey: this.connKey
  };
  this.limitCountErrors = 2;
  this.fatalError = false; // Fatal playback error for monitor. None of the players were able to play the stream.
  this.playerPriority = {
    1: { // This setting should always be priority #1.
      name: 'default',
      countErrors: 0,
      durationErrors: 0
    },
    2: {
      name: 'go2rtc_webrtc',
      countErrors: 0,
      durationErrors: 0
    },
    3: {
      name: 'go2rtc_mse',
      countErrors: 0,
      durationErrors: 0
    },
    100: {
      name: 'go2rtc_hls', // Doesn't work for live viewing. But it's required for error counting. Let's set the priority after ZMS, i.e., in theory, with Mode=Auto, it will never be selected.
      countErrors: 0,
      durationErrors: 0
    },
    5: {
      name: 'rtsp2web_webrtc',
      countErrors: 0,
      durationErrors: 0
    },
    6: {
      name: 'rtsp2web_mse',
      countErrors: 0,
      durationErrors: 0
    },
    7: {
      name: 'rtsp2web_hls',
      countErrors: 0,
      durationErrors: 0
    },
    8: {
      name: 'janus',
      countErrors: 0,
      durationErrors: 0
    },
    9: {
      name: 'zms',
      countErrors: 0,
      durationErrors: 0
    },
  };

  this.playbackSessionId = null;
  this.isActive = true; //The monitor is active, which is relevant when quickly switching between monitors on the Watch page
  this.ajaxQueue = null;
  this.type = monitorData.type;
  this.capturing = monitorData.capturing;
  this.refresh = monitorData.refresh;

  this.buttons = {}; // index by name
  this.setButton = function(name, element) {
    this.buttons[name] = element;
    if (name === 'analyseBtn') this.updateAnalyseBtn();
  };
  this.gridstack = null;
  this.setGridStack = function(gs) {
    this.gridstack = gs;
  };

  this.bottomElement = null;
  this.setBottomElement = function(e) {
    if (!e) {
      console.error("Empty bottomElement");
    }
    this.bottomElement = e;
  };

  this.MAX_AUTH_REFRESH_ATTEMPTS = 3;
  this.authRefreshAttempts = 0;
  this.authRefreshTimer = null;

  this.img_onerror = function() {
    if (!this.isActive) return;
    console.log('Image stream has been stopped! stopping streamCmd');
    this.streamErrorRegistration();
    this.streamCmdTimer = clearInterval(this.streamCmdTimer);
    this.writeTextInfoBlock("Error", {showImg: false});

    // zms returns 403 on a stale auth hash (default TTL 2h). For a live multipart
    // (mode=jpeg) <img> the browser reconnects on its own using the same baked-in
    // src (same connkey, same expired hash), outside JS control. Once the hash
    // expires every native reconnect 403s, storming zms with failures (typically
    // after the capture daemon drops the stream). Capture the broken URL, then
    // blank src *synchronously* so the browser's native retry loop stops dead;
    // nothing reconnects until we have fetched a fresh hash below.
    const stream = this.getElement();
    const brokenSrc = (stream && stream.src) ? stream.src : this.url_to_zms;
    if (stream) stream.src = '';

    if (this.authRefreshAttempts >= this.MAX_AUTH_REFRESH_ATTEMPTS) {
      this.writeTextInfoBlock("Error", {showImg: false});
      return;
    }
    this.authRefreshAttempts++;
    const backoffMs = 2000 * Math.pow(2, this.authRefreshAttempts - 1); // 2s, 4s, 8s
    console.log("Stream error; refreshing auth and reconnecting in "+backoffMs+
      "ms (attempt "+this.authRefreshAttempts+"/"+this.MAX_AUTH_REFRESH_ATTEMPTS+")");
    this.writeTextInfoBlock("Reconnecting...");

    const self = this;
    if (this.authRefreshTimer) clearTimeout(this.authRefreshTimer);
    this.authRefreshTimer = setTimeout(function() {
      $j.getJSON(zmAuth.appendTo(thisUrl + '?view=request&request=status&entity=navBar'))
          .done(function(data) {
            zmAuth.update(data);
            const el = self.getElement();
            if (!el) return;
            // Use a fresh connkey: the zms process tied to the old connkey has
            // exited, so reusing it would race a dead socket.
            self.connKey = self.streamCmdParms.connkey = self.statusCmdParms.connkey = self.genConnKey();
            el.src = zmAuth.applyTo(brokenSrc, self.connKey);
          })
          .fail(function(jqxhr) {
            // A dead session returns 401; redirect to login instead of retrying
            // a stream that can never authenticate.
            if (typeof authFailureAction === 'function' && authFailureAction(jqxhr.status) == 'login'
                && typeof goToLogin === 'function') {
              goToLogin();
              return;
            }
            self.writeTextInfoBlock("Error", {showImg: false});
          });
    }, backoffMs);
  };
  this.img_onload = function() {
    this.authRefreshAttempts = 0;
    if (this.authRefreshTimer) {
      clearTimeout(this.authRefreshTimer);
      this.authRefreshTimer = null;
    }
    if (!this.started) return;
    if (!this.streamCmdTimer) {
      console.log('Image stream has loaded! starting streamCmd for monitor ID='+this.id+' connKey='+this.connKey+' in '+statusRefreshTimeout + 'ms');
      this.streamCmdQuery(); // This is to get an instant status update
      this.streamCmdTimer = setInterval(this.streamCmdQuery.bind(this), statusRefreshTimeout);
      this.writeTextInfoBlock("");
    }
  };

  this.player = monitorData.DefaultPlayer;
  this.defaultPlayer = (this.player) ? this.player : this.playerPriority[1]['name'];
  this.activePlayer = ''; // Variants: go2rtc, janus, rtsp2web_hls, rtsp2web_mse, rtsp2web_webrtc, zms. Relevant for this.player = ''/Auto
  this.stoppedPlayer = ''; // What stop() shut down, so a zms it left running can be resumed rather than replaced.
  this.selectedPlayer = ''; // Selected player in the browser
  this.setPlayer = function(p) {
    if (-1 != p.indexOf('go2rtc')) {

    } else if (-1 != p.indexOf('rtsp2web')) {
      this.setRTSP2WebType(p);
    } else if (-1 != p.indexOf('janus')) {

    }

    //this.selectedPlayer = p;
    this.selectedPlayer = $j('#player').val(); // Selected player in the browser
    // Let's clear out the errors
    for (const key in this.playerPriority) {
      this.playerPriority[key]['countErrors'] = 0;
    }
    this.fatalError = false;

    return this.player = p;
  };

  this.setRTSP2WebType = function(player) {
    if (-1 != player.indexOf('_hls')) {
      this.RTSP2WebType = 'HLS';
    } else if (-1 != player.indexOf('_mse')) {
      this.RTSP2WebType = 'MSE';
    } else if (-1 != player.indexOf('_webrtc')) {
      this.RTSP2WebType = 'WebRTC';
    }
  };

  this.manageAvailablePlayersOptions = function(action, opt) {
    if (action == 'disable') {
      opt.setAttribute('disabled', '');
      opt.setAttribute('title', playerDisabledInMonitorSettings);
    } else if (action == 'enable') {
      opt.removeAttribute('disabled');
      opt.removeAttribute('title');
    }
  };

  this.manageAvailablePlayers = function(candidate = '') {
    const selectPlayers = document.querySelector('[id="player"][name="codec"]');
    const opts = selectPlayers.options;

    for (var opt, j = 0; opt = opts[j]; j++) {
      if (-1 !== opt.value.indexOf('go2rtc')) {
        if (this.Go2RTCEnabled) {
          this.manageAvailablePlayersOptions('enable', opt);
        } else {
          this.manageAvailablePlayersOptions('disable', opt);
        }
      } else if (-1 !== opt.value.indexOf('rtsp2web')) {
        if (this.RTSP2WebEnabled) {
          this.manageAvailablePlayersOptions('enable', opt);
        } else {
          this.manageAvailablePlayersOptions('disable', opt);
        }
      } else if (-1 !== opt.value.indexOf('janus')) {
        if (this.janusEnabled) {
          this.manageAvailablePlayersOptions('enable', opt);
        } else {
          this.manageAvailablePlayersOptions('disable', opt);
        }
      }
    }
    let selectedPlayerOption = opts[selectPlayers.selectedIndex];
    if (selectedPlayerOption) {
      if (selectedPlayerOption.value == '') {
        // Perhaps "Auto" is left from the previous monitor, we will change it according to the cookies.
        if (candidate !== "" && candidate !== undefined && candidate !== null) {
          selectPlayers.value = candidate;
          selectedPlayerOption = selectPlayers.options[selectPlayers.selectedIndex];
        }
      }
      if (selectedPlayerOption && selectedPlayerOption.disabled) {
        // Selected player is not available for the current monitor
        selectPlayers.value = ''; // Auto
      }
    }
    this.setPlayer(selectPlayers.value);
  };

  this.element = null;
  this.getElement = function() {
    if (this.element) return this.element;
    this.element = document.getElementById('liveStream'+this.id);
    if (!this.element) {
      console.error("No element for #liveStream"+this.id);
    }
    return this.element;
  };
  // Lets a page that watches the stream element for resizes (watch) follow a replaced one
  this.observeElement = function() {
    if (typeof observeStreamElements === 'function') observeStreamElements();
  };
  this.getFrame = function() {
    if (this.frame) return this.frame;
    this.frame = document.getElementById('imageFeed'+this.id);
    if (!this.frame) {
      console.error("No frame div for #imageFeed"+this.id);
    }
    return this.frame;
  };

  /* if the img element didn't have a src, this would fill it in, causing it to show. */
  this.show = function() {
    const stream = this.getElement();
    if (!stream.src) {
      stream.src = zmAuth.appendTo(this.url_to_zms+"&mode=single&scale="+this.scale+"&connkey="+this.connKey);
    }
  };

  /* scale should be '0' for auto, or an integer value
   * width should be auto, 100%, integer +px
   * height should be auto, 100%, integer +px
   * param.resizeImg be boolean (added only for using GridStack & PanZoom on Montage page)
   * param.scaleImg scaling 1=100% (added only for using PanZoom on Montage & Watch page)
   * param.streamQuality in %, numeric value from -50 to +50)
   * */
  this.setScale = function(newscale, width, height, param = {}) {
    const newscaleSelect = newscale;

    const stream = this.getElement();
    if (!stream) {
      console.log('No stream in setScale');
      return;
    }
    //console.trace("setScale", stream, newscale, width, height, param);
    if (height == '0px') {
      console.log("Don't want to set 0px height. Reverting to auto");
      height = 'auto';
    }

    // A new monitor has no size until its camera has been seen. Leave the picture to
    // CSS until then; setSize() scales it once the size is known.
    if (!this.hasSize()) return;

    // Scale the frame
    const monitor_frame = $j('#monitor'+this.id);
    if (!monitor_frame) {
      console.log('Error finding frame');
      return;
    }

    if (monitorStreamIsNamedScale(newscale)) {
      const fit = scaleToFit(this.width, this.height, $j(stream), $j(this.bottomElement), $j('#wrapperMonitor'));
      if (fit) {
        const size = monitorStreamNamedScaleSize(newscale, this.width, this.height, fit);
        width = size.width+'px';
        height = size.height+'px';
      }
    }

    if (((newscale == '0') || (newscale == 0) || (newscale=='auto')) && (width=='auto' || !width)) {
      if (!this.bottomElement) {
        if (param.scaleImg) {
          newscale = Math.floor(100*monitor_frame.width() / this.width * param.scaleImg);
        } else {
          newscale = Math.floor(100*monitor_frame.width() / this.width);
        }
        // We don't want to change the existing css, cuz it might be 59% or 123px or auto;
        width = monitor_frame.css('width');
        height = Math.round(parseInt(this.height) * newscale / 100)+'px';
      } else {
        const newSize = scaleToFit(this.width, this.height, $j(stream), $j(this.bottomElement), $j('#wrapperMonitor'));
        width = newSize.width+'px';
        height = newSize.height+'px';
        if (param.scaleImg) {
          newscale = parseInt(newSize.autoScale * param.scaleImg);
        } else {
          newscale = parseInt(newSize.autoScale);
        }
        if (newscale < 25) newscale = 25; // Arbitrary.  4k shown on 1080p screen looks terrible
      }
    } else if (parseInt(width) || parseInt(height)) {
      if (width) {
        if (width.search('px') != -1) {
          newscale = parseInt(100*parseInt(width)/this.width);
        } else { // %
          // Set it, then get the calculated width
          if (param.resizeImg) {
            monitor_frame.css('width', width);
          }
          newscale = parseInt(100*parseInt(monitor_frame.width())/this.width);
        }
      } else if (height) {
        newscale = parseInt(100*parseInt(height)/this.height);
        width = parseInt(this.width * newscale / 100)+'px';
      }
    } else {
      // a numeric scale, must take actual monitor dimensions and calculate
      width = Math.round(parseInt(this.width) * newscale / 100)+'px';
      height = Math.round(parseInt(this.height) * newscale / 100)+'px';
    }
    if (width && (width != '0px') && (stream.style.width.search('%') == -1)) {
      if (param.resizeImg) {
        monitor_frame.css('width', parseInt(width));
      }
    }
    if (param.resizeImg) {
      if (stream.style.width) stream.style.width = '100%';
      if (height && (height != '0px')) stream.style.height = height;
    } else { //This code will not be needed when using GridStack & PanZoom on Montage page. Only required when trying to use "scaleControl"
      if (newscaleSelect != 0) {
        stream.style.width = 'auto';
        $j(stream).closest('.monitorStream')[0].style.overflow = 'auto';
      } else {
        //const monitor_stream = $j(stream).closest('.monitorStream');
        //const realWidth = monitor_stream.attr('data-width');
        //const realHeight = monitor_stream.attr('data-height');
        //const ratio = realWidth / realHeight;
        //const imgWidth = $j(stream)[0].offsetWidth + 4; // including border
        stream.style.width = '100%';
        const monitorStream = $j(stream).closest('.monitorStream');
        if (monitorStream.length) {
          monitorStream[0].style.overflow = 'hidden';
        } else {
          console.log('monitorstream not found. Should not happen.');
        }
      }
    }
    let streamQuality = 0;
    if (param.streamQuality) {
      streamQuality = param.streamQuality;
      newscale += parseInt(newscale/100*streamQuality);
    }
    this.scale = newscale;
    this.setStreamScale(newscale, streamQuality);
  }; // setScale

  this.setStreamScale = function(newscale, streamQuality=0) {
    const stream = this.getElement();
    if (!stream) {
      console.log("No stream in setStreamScale");
      return;
    }
    const stream_frame = $j('#monitor'+this.id);
    if (!this.hasSize() && !(newscale > 0)) newscale = 100;
    if (monitorStreamIsNamedScale(newscale)) {
      const fit = scaleToFit(this.width, this.height, $j(stream), $j(this.bottomElement), $j('#wrapperMonitor'));
      if (fit) {
        const size = monitorStreamNamedScaleSize(newscale, this.width, this.height, fit);
        newscale = Math.round(size.width / this.width * 100);
      } else {
        newscale = 100;
      }
    }
    if (!newscale) {
      newscale = parseInt(100*parseInt(stream_frame.width())/this.width);
    }
    if (newscale > 100) newscale = 100; // we never request a larger image, as it just wastes bandwidth
    if (newscale < 25 && streamQuality > -1) newscale = 25; // Arbitrary, lower values look bad
    if (newscale <= 0) newscale = 100;
    this.scale = newscale;
    if (stream.nodeName == 'IMG' && this.started) {
      if (this.connKey) {
        /* Can just tell it to scale, in fact will happen automatically on next query */
      } else {
        const oldSrc = stream.src;
        if (!oldSrc) {
          console.log('No src on img?!', stream);
          return;
        }
        let newSrc = oldSrc.replace(/scale=\d+/i, 'scale='+newscale);
        newSrc = zmAuth.applyTo(newSrc);
        if (newSrc != oldSrc) {
          this.streamCmdTimer = clearTimeout(this.streamCmdTimer);
          // We know that only the first zms will get the command because the
          // second can't open the commandQueue until the first exits
          // This is necessary because safari will never close the first image
          if (-1 != stream.src.search('connkey') && -1 != stream.src.search('mode=single')) {
            this.streamCommand(CMD_QUIT);
          }
          // The URL carries the auth credential, so it is not logged
          console.log('Changing scale to ' + newscale + ', refresh timeout: ' + statusRefreshTimeout);
          stream.src = '';
          stream.src = newSrc;
          this.streamCmdTimer = setInterval(this.streamCmdQuery.bind(this), statusRefreshTimeout);
        }
      }
    }
  }; // setStreamScale

  /*
  * If you specify info='' when calling, only the "status" will be updated, while "info" will not be changed.
  */
  this.updateStreamInfo = function(info='', status='') {
    const modeEl = document.querySelector('#monitor' + this.id + ' .stream-info-mode');
    const statusEl = document.querySelector('#monitor' + this.id + ' .stream-info-status');
    if (modeEl && info) modeEl.innerText = info;
    if (statusEl) statusEl.innerText = status;
  };

  this.updateStreamInfoStatusTrack = function(info='') {
    const statusTrack = document.querySelector('#monitor' + this.id + ' .stream-info-status-track');
    if (statusTrack) statusTrack.innerText = info;
  };

  /*
  * streamChannel options:
  *   'default' or 'Primary' - Main stream (uses monitor ID, which is ZM restream if RTSPServer enabled)
  *   'Secondary' or 'CameraDirectSecondary' - Secondary camera stream
  *   'Restream' or 'ZoneMinderPrimary' - ZoneMinder RTSP restream
  *   'CameraDirectPrimary' - Direct camera primary stream
  * Legacy numeric values (0, 1, 2) are mapped to new names for backward compatibility
  */
  this.getStreamSuffix = function(channel) {
    // Map legacy numeric values and string names to go2rtc stream suffixes
    const channelMap = {
      'default': '', // Just monitor ID
      'Primary': '', // Just monitor ID (primary based on RTSPServer setting)
      'Secondary': '_CameraDirectSecondary',
      'CameraDirectSecondary': '_CameraDirectSecondary',
      'Restream': '_ZoneMinderPrimary',
      'ZoneMinderPrimary': '_ZoneMinderPrimary',
      'CameraDirectPrimary': '_CameraDirectPrimary',
      '0': '', // Legacy: Primary
      '1': '_CameraDirectSecondary', // Legacy: Secondary
      '2': '_ZoneMinderPrimary' // Legacy: Restream
    };
    const suffix = channelMap[channel] !== undefined ? channelMap[channel] : '';
    // _ZoneMinderPrimary stream is only registered when RTSPServer is enabled.
    // Fall back to _CameraDirectPrimary if RTSPServer is not enabled.
    if (suffix === '_ZoneMinderPrimary' && !this.RTSPServer) {
      console.log('RTSPServer not enabled, falling back from _ZoneMinderPrimary to _CameraDirectPrimary');
      return '_CameraDirectPrimary';
    }
    return suffix;
  };

  // RTSP2Web only registers channel 0 (primary) and 1 (secondary).
  // Restream channels are not available in RTSP2Web and fall back to 0.
  this.getNumericChannel = function(channel) {
    const channelMap = {
      'default': 0,
      'Primary': 0,
      'Secondary': 1,
      'CameraDirectSecondary': 1,
      'Restream': 0,
      'ZoneMinderPrimary': 0,
      'CameraDirectPrimary': 0,
      '0': 0,
      '1': 1,
      '2': 0
    };
    return channelMap[channel] !== undefined ? channelMap[channel] : 0;
  };

  this.handlerEventListenerStream = function(stream = null) {
    const playbackSessionId = this.playbackSessionId;
    if (!stream) stream = this.getAVStream();
    if (!stream) {
      console.debug(`Stream for monitor ID=${this.id} not found. Assigning listeners is not possible.`);
      return;
    }

    let streamStartedPlaying = false;
    let checkFrameTimer = null;
    let waitingTimer = null;
    let initialDecodedFrames = null;
    let initialPlaybackTime = null;

    const clearPlaybackTimers = () => {
      clearTimeout(startTimer);
      clearInterval(checkFrameTimer);
      clearTimeout(waitingTimer);
      checkFrameTimer = null;
    };

    const hasDecodedFrames = () => {
      if (stream.tagName !== 'VIDEO') return true;
      const playbackQuality = stream.getVideoPlaybackQuality ? stream.getVideoPlaybackQuality() : null;
      const decodedFrames = playbackQuality ? playbackQuality.totalVideoFrames : (stream.webkitDecodedFrameCount || 0);
      if (initialDecodedFrames === null) {
        initialDecodedFrames = decodedFrames;
        initialPlaybackTime = stream.currentTime;
        return false;
      }
      return (decodedFrames > initialDecodedFrames) || (stream.currentTime > initialPlaybackTime + 0.05);
    };

    // Fallback timeout: if no decoded frames advance within 8 seconds after
    // starting, treat the stream as stalled, record an error, and restart.
    const startTimer = setTimeout(() => {
      if (!this.started || !streamSessionActive(this, playbackSessionId) || streamStartedPlaying) return;
      if (hasDecodedFrames()) {
        completeStreamStart();
        return;
      }
      clearPlaybackTimers();
      this.streamErrorRegistration();
      this.restart(this.currentChannelStream);
    }, 8000);

    const completeStreamStart = () => {
      if (!streamSessionActive(this, playbackSessionId) || streamStartedPlaying) return;
      streamStartedPlaying = true;
      clearPlaybackTimers();

      this.writeTextInfoBlock("");
      this.createVolumeSlider();

      this.handlerEventListener['zm:tracksReceived'] = manageEventListener.addEventListener(this.getElement(), 'zm:tracksReceived',
          (e) => {
            if (!streamSessionActive(this, playbackSessionId)) return;
            if (e.detail.monitorId !== this.id) return;

            if (this.started) {
              if (e.detail.status == 'success') {
                if (!this.videoTrack ) {
                  this.updateStreamInfo('', 'Video track missing');
                  this.writeTextInfoBlock("Video track missing", {showImg: false});
                }

                // We'll determine whether we need a video track or just an audio track.
                // When playing H.265, the video may not be decoded, but the audio track will play.
                const selectorWhatDisplay = document.getElementById('whatDisplay');
                const defaultWhatDisplay = this.whatDisplay;
                let videoTrackRequired = true;

                if (!selectorWhatDisplay || (-1 !== selectorWhatDisplay.value.toLowerCase().indexOf('default'))) { // Default monitor settings
                  if (defaultWhatDisplay && (-1 === defaultWhatDisplay.toLowerCase().indexOf('video'))) videoTrackRequired = false;
                } else {
                  if (-1 === selectorWhatDisplay.value.toLowerCase().indexOf('video')) videoTrackRequired = false;
                }

                if (!this.videoTrack && videoTrackRequired && (!this.selectedPlayer || this.selectedPlayer === "go2rtc")) {
                  // Switch to a different player only when mode=Auto
                  this.streamErrorRegistration();
                  this.restart(this.currentChannelStream);
                }
                if (this.audioTrack) connectAudioMotion(this.id);
              } else {
                console.warn(`Error receiving audio/video tracks for monitor ID=${this.id}. [${e.detail.reason}]`, this.activePlayer, e);
                this.streamErrorRegistration();
                this.restart(this.currentChannelStream);
              }
            } else {
              console.warn(`RACE for monitor ID=${this.id}, we received audio video tracks, but the stream has already stopped.`, this.activePlayer, e);
            }
          },
          {replaceId: this.handlerEventListener['zm:tracksReceived']}
      );
      getTracksFromStream(this);
    };

    this.handlerEventListener['playStream'] = manageEventListener.addEventListener(stream, 'playing',
        (e) => {
          if (!streamSessionActive(this, playbackSessionId)) return;
          clearTimeout(waitingTimer);
          if (streamStartedPlaying) {
            this.writeTextInfoBlock("");
            this.createVolumeSlider();
            return;
          }
          if (hasDecodedFrames()) {
            completeStreamStart();
          } else if (!checkFrameTimer) {
            checkFrameTimer = setInterval(() => {
              if (!streamSessionActive(this, playbackSessionId) || streamStartedPlaying) {
                clearPlaybackTimers();
                return;
              }
              if (hasDecodedFrames()) {
                completeStreamStart();
              }
            }, 150);
          }
        },
        {replaceId: this.handlerEventListener['playStream']}
    );

    // Delay showing the Loading overlay by 1.5s on 'waiting' so brief MSE
    // currentTime buffer adjustments do not cause the overlay to flicker.
    this.handlerEventListener['waitingStream'] = manageEventListener.addEventListener(stream, 'waiting', (e) => {
      if (!streamSessionActive(this, playbackSessionId) || !streamStartedPlaying) return;
      clearTimeout(waitingTimer);
      waitingTimer = setTimeout(() => {
        if (!streamSessionActive(this, playbackSessionId)) return;
        if (stream.readyState < stream.HAVE_FUTURE_DATA && !stream.paused) {
          this.writeTextInfoBlock("Loading...");
        }
      }, 1500);
    });

    this.handlerEventListener['pauseStream'] = manageEventListener.addEventListener(stream, 'pause',
        (e) => {
          if (!streamSessionActive(this, playbackSessionId)) return;
          clearPlaybackTimers();
          this.writeTextInfoBlock("Paused", {showImg: false});
          // Forget the id too, or createVolumeSlider() on the next play thinks it is still registered.
          if (manageEventListener.removeEventListener(this.handlerEventListener['volumechange']) == this.handlerEventListener['volumechange']) this.handlerEventListener['volumechange'] = null;
          if (typeof pauseAudioMotion === 'function') {
            pauseAudioMotion(this.id);
          }
        }
    );

    this.handlerEventListener['errorStream'] = manageEventListener.addEventListener(stream, 'error',
        (e) => {
          clearTimeout(this.mseWaitingErrorReset);
          if (!streamSessionActive(this, playbackSessionId)) return;
          clearPlaybackTimers();
          const mediaErrorMsg = e?.target?.error?.message || e?.srcElement?.error?.message || 'Unknown media error';
          console.warn(`Stream playback error for monitor ID=${this.id}.`, `ERROR: ${mediaErrorMsg}`, e);
          this.writeTextInfoBlock("Error");
          this.streamErrorRegistration();
          this.restart(this.currentChannelStream);
        }
    );
  };

  this.start = function(streamChannel = 'default') {
    if (!this.isActive) return;

    if (this.started || this.starting) {
      console.debug(
          `Start() ignored for monitor ID=${this.id}`,
          {
            started: this.started,
            starting: this.starting,
            activePlayer: this.activePlayer || 'undefined',
          }
      );
      return;
    }
    this.starting = true;

    this.writeTextInfoBlock("Loading...");
    this.removeText();
    if (streamChannel === null || streamChannel === '' || currentView == 'montage') streamChannel = 'default';
    // Normalize channel name for internal tracking
    if (streamChannel == 'default') {
      streamChannel = this.StreamChannel ? this.StreamChannel : 'Restream';
    }
    this.streamListenerBind = streamListener.bind(null, this);

    //console.log('start go2rtcenabled:', this.Go2RTCEnabled, 'this.player:', this.player, 'muted', this.muted);

    //$j('#volumeControls'+this.id).hide();
    $j('#volumeControls'+this.id).addClass('disabled');
    $j('#delay'+this.id).addClass('hidden');

    this.selectPlayer(streamChannel);
  }; // this.start

  this.setSrcInfoBlock = function() {
    const imgInfoBlock = document.getElementById('img-stream-info-block' + this.id);
    if (!imgInfoBlock) return null;

    let src = zmAuth.applyTo(this.url_to_zms.replace(/mode=jpeg/i, 'mode=single'));
    if (-1 == src.search('scale=')) {
      src += '&scale='+this.scale;
    }
    if (-1 == src.search('mode=')) {
      src += '&mode=single';
    }
    refreshStreamSrc(imgInfoBlock, src);
    return imgInfoBlock;
  };

  this.writeTextInfoBlock = function(text, params = {}) {
    const infoBlock = document.getElementById('stream-info-block' + this.id) || this.createInfoBlock();
    if (infoBlock) {
      if (params.color) infoBlock.style.color = params.color;
      const normalizedText = (text == null) ? '' : text;
      infoBlock.textContent = normalizedText;
      if (normalizedText === "") {
        infoBlock.style.zIndex = 0;
        this.hideImgForInfoBlock();
      } else {
        setTextSizeOnInfoBlock(infoBlock);
        infoBlock.style.zIndex = 10001;
        if (params.showImg === false) {
          this.hideImgForInfoBlock();
        } else {
          this.createImgForInfoBlock();
          this.showImgForInfoBlock();
        }
      }
    }
  };

  this.hideImgForInfoBlock = function() {
    const imgInfoBlock = document.getElementById('img-stream-info-block' + this.id);
    if (imgInfoBlock) imgInfoBlock.classList.add('hidden-shift');
  };

  this.showImgForInfoBlock = function() {
    const imgInfoBlock = document.getElementById('img-stream-info-block' + this.id);
    if (imgInfoBlock) imgInfoBlock.classList.remove('hidden-shift');
  };

  this.createImgForInfoBlock = function() {
    let currentImg = document.getElementById('img-stream-info-block' + this.id);
    if (!currentImg) {
      const imgInfoBlock = document.createElement('img');
      imgInfoBlock.classList.add('img-stream-info-block');
      imgInfoBlock.id = 'img-stream-info-block' + this.id;
      imgInfoBlock.style.position = 'absolute';
      imgInfoBlock.style.top = 0;
      imgInfoBlock.style.left = 0;
      imgInfoBlock.style.width = '100%';
      imgInfoBlock.style.height = '100%';
      imgInfoBlock.style.zIndex = 10000;
      imgInfoBlock.style.pointerEvents = 'none';
      this.getElement().parentNode.appendChild(imgInfoBlock);
      currentImg = imgInfoBlock;
    }
    this.setSrcInfoBlock();
    return currentImg;
  };

  this.createInfoBlock = function() {
    let currentInfoBlock = document.getElementById('stream-info-block' + this.id);
    if (!currentInfoBlock) {
      const infoBlock = document.createElement('div');
      infoBlock.classList.add('stream-info-block');
      infoBlock.id = 'stream-info-block' + this.id;
      infoBlock.style.position = 'absolute';
      infoBlock.style.width = '100%';
      infoBlock.style.height = 'auto';
      infoBlock.style.top = '50%';
      infoBlock.style.left = '50%';
      infoBlock.style.transform = 'translate(-50%, -50%)';
      infoBlock.style.pointerEvents = 'none';
      let node = null;
      const _imageFeed = document.getElementById('imageFeed'+this.id);
      if (_imageFeed) {
        node = (_imageFeed.getAttribute('data-not-display-video') === 'true') ? document.getElementById("audioVisualization" + this.id) : _imageFeed;
      }
      if (node) node.appendChild(infoBlock);
      currentInfoBlock = infoBlock;
    }
    return currentInfoBlock;
  };

  this.showText = function(text) {
    const blockId = "infoText-"+this.id;
    let block = document.getElementById(blockId);
    if (!block) {
      block = document.createElement('span');
      block.id = blockId;
      block.classList.add("info-text");
      this.getElement().parentElement.prepend(block);
    }
    if (text !== "" && block.textContent !== text) {
      if (block.textContent !== "") {
        // The text already existed, we need to add a new one.
        block.appendChild(document.createElement('br'));
        block.appendChild(document.createTextNode(text));
      } else {
        block.textContent = text;
      }
    }
  };

  this.removeText = function() {
    const blockId = "infoText-"+this.id;
    const block = document.getElementById(blockId);
    if (block) {
      block.textContent = '';
    }
  };

  this.stop = function(options = {showImg: true}) {
    // Preserve the previous starting state before clearing it.
    // This allows us to distinguish between stopping an already running
    // stream and cancelling a stream that was still starting.
    const wasStarting = this.starting;
    this.starting = false;

    manageEventListener.removeEventListener(this.handlerEventListener['zm:tracksReceived']);
    manageEventListener.removeEventListener(this.handlerEventListener['killStream']);
    manageEventListener.removeEventListener(this.handlerEventListener['playStream']);
    if (manageEventListener.removeEventListener(this.handlerEventListener['volumechange']) == this.handlerEventListener['volumechange']) this.handlerEventListener['volumechange'] = null;
    manageEventListener.removeEventListener(this.handlerEventListener['pauseStream']);
    manageEventListener.removeEventListener(this.handlerEventListener['errorStream']);
    manageEventListener.removeEventListener(this.handlerEventListener['waitingStream']);

    if (-1 !== this.activePlayer.indexOf('zms')) options.showImg = false;

    /* Stop should stop the stream (killing zms) but NOT set src=''; This leaves the last jpeg up on screen instead of a broken image */
    const stream = this.getElement();
    if (!stream) {
      console.warn(`! ${dateTimeToISOLocal(new Date())} Stream for ID=${this.id} it is impossible to stop because it is not found.`);
      return;
    } else if (!this.started && !wasStarting) {
      console.warn(
          `Stop() ignored for monitor ID=${this.id}: stream is already stopped.`,
          {
            started: this.started,
            starting: wasStarting,
            activePlayer: this.activePlayer || 'undefined',
          }
      );
      return;
    }
    //this.started = false;

    if (this.audioMotion && this.audioMotion.stop) this.audioMotion.stop();
    this.writeTextInfoBlock("Stopped", {showImg: options.showImg});

    console.debug(`! ${dateTimeToISOLocal(new Date())} Stream for ID=${this.id} STOPPING`);
    this.statusCmdTimer = clearInterval(this.statusCmdTimer);
    this.streamCmdTimer = clearInterval(this.streamCmdTimer);
    // A pending reconnect would otherwise start a new zms on the stopped stream.
    this.authRefreshTimer = clearTimeout(this.authRefreshTimer);

    if (-1 !== this.activePlayer.indexOf('zms')) {
      // Icon: My current thought is to just tell zms to stop. Don't go to single.
      if ((this.started || wasStarting) && !options.skipStreamCommand) this.streamCommand(CMD_STOP);
    } else if (-1 !== this.activePlayer.indexOf('go2rtc')) {
      if (!(stream.wsState === WebSocket.CLOSED && stream.pcState === WebSocket.CLOSED)) {
        try {
          stream.ondisconnect();
        } catch (e) {
          console.warn(e);
        }
      }
      if (this.webrtc && ('close' in this.webrtc)) {
        this.webrtc.close();
      } else {
        console.log('close not in ', this.webrtc);
      }
      this.webrtc = null;
      this.streamStartTime = 0;
    } else if (-1 !== this.activePlayer.indexOf('rtsp2web')) {
      if (this.webrtc) {
        if (this.webrtc.close) this.webrtc.close();
        this.webrtc = null;
      }
      if (this.hls) hlsDestroy(this);

      if (-1 !== this.activePlayer.indexOf('mse')) {
        this.stopMse().finally(() => {
          console.debug(`RTSP2Web type MSE fully stopped for ID=${this.id}`);
          stream.removeAttribute('src');
          //stream.load?.();
        });
      }
    } else if (-1 !== this.activePlayer.indexOf('janus')) {
      if (this.janus) {
        if (streaming[this.id]) {
          //streaming[this.id].detach(); // This will result in an error! This requires a more detailed study of Janus, or perhaps it has been fixed in a version higher than 1.1.2.
        }
        this.janus.destroy && this.janus.destroy();
        this.janus = null;
      }
    } else {
      console.log("Unknown activePlayer", this.activePlayer);
    }

    // Release browser resources to avoid memory leaks (especially in Firefox)
    const isZms = -1 !== this.activePlayer.indexOf('zms');
    const isMse = (-1 !== this.activePlayer.indexOf('rtsp2web') && -1 !== this.activePlayer.indexOf('mse'));

    // Stop MediaStream tracks before detaching the stream
    if (stream.srcObject) {
      stream.srcObject.getTracks().forEach((track) => {
        console.debug(`Stopping ${track.kind} track (${track.readyState}):`, track.id, track);
        track.stop();
        console.debug(`Stopped ${track.kind} track (${track.readyState}):`, track.id);
      });
      stream.srcObject = null;
    }
    this.mediaStream = this.audioTrack = this.videoTrack = null;
    this.audioPossible = false;
    // The montage toolbar control follows what is still playing
    if (typeof updateMontageGlobalVolumeControls === 'function') updateMontageGlobalVolumeControls();

    // ZMS MJPEG uses <img>, which doesn't implement pause() or load()
    stream.pause?.();
    if (!isZms && !isMse) stream.removeAttribute('src');
    if (!isMse) stream.load?.();

    // Remembered before it is cleared: stop() leaves a zms running, and
    // select_zms() needs to know that in order to resume it. refs #4706
    this.stoppedPlayer = this.activePlayer;
    this.activePlayer = '';
    this.started = false;
  };

  this.stopMse = function() {
    this.MSEBufferCleared = false;
    this.streamStartTime = 0;
    return new Promise((resolve, reject) => {
      if (this.mseSourceBuffer && this.mseSourceBuffer.updating) {
        this.mseSourceBuffer.abort();
      }

      if (this.mseSourceBuffer) {
        this.mseSourceBuffer.removeEventListener('updateend', this.mseSourceBufferListenerUpdateendBind); // affects memory release
        this.mseSourceBuffer.addEventListener('updateend', onBufferRemoved, this);
        try {
          /*
          Very, very rarely, on the MONTAGE PAGE THERE MAY BE AN ERROR OF THE TYPE: TypeError: Failed to execute 'remove' on 'SourceBuffer': The start provided (0) is outside the range (0, 0).
          Possibly due to high CPU load, the browser does not have time to process or the "src" attribute was removed from the object.
          */
          if (this.mse.sourceBuffers.length > 0) {
            this.mseSourceBuffer.remove(0, Infinity);
          } else {
            // Nothing to remove means no updateend will fire, so waiting for it hangs stopMse()
            resolve();
          }
        } catch (e) {
          console.warn(`${dateTimeToISOLocal(new Date())} An error occurred while cleaning Source Buffer for ID=${this.id}`, e);
          reject(e);
        }
      }

      if (this.mse) {
        this.mse.removeEventListener('sourceopen', this.mseListenerSourceopenBind); // This really makes a big difference in freeing up memory.
      }

      if (!this.mseSourceBuffer) {
        resolve();
      }

      function onBufferRemoved(event) {
        this.removeEventListener('updateend', onBufferRemoved);
        resolve();
      }
    })
        .then(() => {
          if (this.mseSourceBuffer) {
            this.mse.removeSourceBuffer(this.mseSourceBuffer);
            this.mse.endOfStream();
          }
          this.closeWebSocket();
          this.mse = null;
          this.mseStreamingStarted = false;
          this.mseSourceBuffer = null;
          this.MSEBufferCleared = true;
        })
        .catch((error) => {
          //IMPORTANT!!! If this error occurs, captureStream will not always work for the next RTSP2Web RTC stream. This requires investigation!!!
          console.warn(`${dateTimeToISOLocal(new Date())} An error occurred while stopMse() for ID=${this.id}`, error);
          this.closeWebSocket();
          this.mse = null;
          this.mseStreamingStarted = false;
          this.mseSourceBuffer = null;
          this.MSEBufferCleared = true;
        });
  };

  this.kill = function() {
    console.log("kill");
    /* kill should actually remove the zms process.  Resulting in a broken image on screen. */
    //if (janus && streaming[this.id]) { // This will result in an error!
    //  streaming[this.id].detach();
    //}
    const stream = this.getElement();
    if (!stream) {
      console.log("No element found for monitor "+this.id);
      return;
    }
    // Only an img has onerror/onload as inherited accessors that are safe to null.
    // <video-stream> (go2rtc) defines onerror as a method on VideoRTC.prototype, so
    // assigning null here would create an own property shadowing it, and the next
    // websocket error would throw "this.onerror is not a function" from
    // VideoRTC.onconnect().  The element survives the kill because replaceDOMElement()
    // reuses a node whose tag already matches.
    if (stream.nodeName === 'IMG') {
      stream.onerror = null;
      stream.onload = null;
    }

    // this.stop tells zms to stop streaming, but the process remains. We need to turn the stream into an image.
    const quit = (this.started || this.starting) && (-1 !== this.activePlayer.indexOf('zms')) && this.connKey;
    if (quit) {
      // Make zms exit, sometimes zms doesn't receive SIGPIPE, so try to send QUIT
      this.streamCommand(CMD_QUIT);
    }
    // Kill and stop share a lot of the same code... so just call stop.
    // Don't clear started/connKey before this: stop() bails out early when
    // !started, which would leave statusCmdTimer and streamCmdTimer running and
    // activePlayer set. Tell it to skip CMD_STOP instead, because zms is already
    // on its way out and the command would just error against a dead socket.
    this.stop({skipStreamCommand: quit});
    if (quit) {
      this.streamCmdParms.connkey = this.statusCmdParms.connkey = this.connKey = null;
    }
  };

  this.restart = function(channelStream = "default", delay = 200) {
    this.stop();
    // Restart is the error path. Whatever went wrong may well be the zms that
    // stop() just left running, and the img is likely broken, which no
    // CMD_PLAY repairs - so rebuild the stream rather than resuming it. refs #4706
    this.stoppedPlayer = '';
    const countErrors = this.getCountStreamErrors(this.player);
    if (countErrors < this.limitCountErrors) {
      const playbackSessionId = this.playbackSessionId;
      setTimeout(function(self) {// During the downtime, the monitor may have already started to work.
        if (!streamSessionActive(self, playbackSessionId)) return;
        if (!self.started && !self.starting) self.start(channelStream);
      }, delay, this);
    } else {
      if (this.selectedPlayer) {
        warnGo2rtcUnreachable(this);
        if (typeof updatePlayerControls === 'function') {
          // Let's set the correct state for the player control buttons (for example, on the Watch page)
          updatePlayerControls("stop");
        }

        if (-1 !== this.player.indexOf('zms')) {
          this.writeTextInfoBlock("Error", {showImg: false});
        } else {
          this.writeTextInfoBlock("Error");
        }
        this.updateStreamInfo('', 'Error');
        //this.resetCountStreamErrors(this.player);
        const msg = `Out of ${this.limitCountErrors} consecutive attempts to start a stream for monitor ID=${this.id} using player "${this.player}", none were successful. The stream has been stopped.`;
        console.warn(msg);
        this.showText(msg);
      } else {
        this.selectNextPlayer();
      }
    }
  };

  this.pause = function() {
    if ((this.activePlayer) && (-1 !== this.activePlayer.indexOf('go2rtc') || -1 !== this.activePlayer.indexOf('rtsp2web'))) {
      /* HLS does not have "src", WebRTC and MSE have "src" */
      this.element.pause();
      this.statusCmdTimer = clearInterval(this.statusCmdTimer);
    } else if ((-1 !== this.activePlayer.indexOf('zms')) && this.connKey) {
      this.streamCommand(CMD_PAUSE);
    } else { // janus
      if ('pause' in this.element) {
        this.element.pause();
      } else {
        console.log('The "Pause" method cannot be called on the element', this.element);
      }
      this.statusCmdTimer = clearInterval(this.statusCmdTimer);
    }
  };

  this.play = function() {
    console.log('play');
    if ((this.activePlayer) && (-1 !== this.activePlayer.indexOf('go2rtc'))) {
      this.element.play(); // go2rtc player will handle mute
      clearInterval(this.statusCmdTimer);
      this.statusCmdTimer = setInterval(this.statusCmdQuery.bind(this), statusRefreshTimeout);
    } else if ((this.activePlayer) && (-1 !== this.activePlayer.indexOf('rtsp2web'))) {
      /* HLS does not have "src", WebRTC and MSE have "src" */
      this.element.play().catch((er) => {
        if (er.name === 'NotAllowedError' && !this.element.muted) {
          this.element.muted = true;
          this.element.play();
        } else {
          console.warn(er);
        }
      });
      clearInterval(this.statusCmdTimer);
      this.statusCmdTimer = setInterval(this.statusCmdQuery.bind(this), statusRefreshTimeout);
    } else if ((-1 !== this.activePlayer.indexOf('zms')) && this.connKey) {
      this.streamCommand(CMD_PLAY);
    } else { // janus
      if ('play' in this.element) {
        this.element.play();
      } else {
        console.log('The "Play" method cannot be called on the element', this.element);
      }
      clearInterval(this.statusCmdTimer);
      this.statusCmdTimer = setInterval(this.statusCmdQuery.bind(this), statusRefreshTimeout);
    }
    if (this.audioMotion && this.audioMotion.init) this.audioMotion.init();
  };

  this.eventHandler = function(event) {
    console.log(event);
  };

  this.onclick = function(evt) {
    console.log('onclick');
  };

  this.onmove = function(evt) {
    console.log('onmove');
  };

  this.setup_onclick = function(func) {
    if (func) {
      this.onclick = func;
    }
    if (this.onclick) {
      const el = this.getFrame();
      if (!el) return;
      el.addEventListener('click', this.onclick, false);
    }
  };

  this.setup_onmove = function(func) {
    if (func) {
      this.onmove = func;
    }
    if (this.onmove) {
      const el = this.getFrame();
      if (!el) return;
      el.addEventListener('mousemove', this.onmove, false);
    }
  };

  this.disable_onclick = function() {
    const el = this.getElement();
    if (!el) return;
    el.removeEventListener('click', this.onclick);
  };

  this.onpause = function() {
    console.log('onpause doing nothing');
  };
  this.setup_onpause = function(func) {
    this.onpause = func;
  };
  this.onplay = null;
  this.setup_onplay = function(func) {
    this.onplay = func;
  };
  this.onresize = null; // Called with the new width and height

  this.hasSize = function() {
    return parseInt(this.width) > 0 && parseInt(this.height) > 0;
  };

  /* The size of the monitor's picture, after rotation. It comes with each status, as
   * the camera may be seen for the first time, or change size, while the page is open.
   */
  this.setSize = function(width, height) {
    width = parseInt(width);
    height = parseInt(height);
    if (!(width > 0 && height > 0)) return;
    if (width == this.width && height == this.height) return;
    console.log(`Monitor ID=${this.id} is now ${width}x${height}, was ${this.width}x${this.height}`);
    this.width = width;
    this.height = height;
    if (this.onresize) {
      this.onresize(width, height);
    } else {
      this.setStreamScale();
    }
  };

  this.getVolumeControls = function() {
    return getVolumeControls(this.id);
  };

  this.getVolumeSlider = function() {
    return getVolumeSlider(this.id);
  };

  this.getIconMute = function() {
    return getIconMute(this.id);
  };

  this.getAVStream = function() {
    /*
    Go2RTC uses <video-stream id='liveStreamXX'><video></video></video-stream>,
    RTSP2Web uses <video id='liveStreamXX'></video>
    This.getElement() may need to be changed, but the implications of such a change need to be analyzed
    */
    return (document.querySelector('#liveStream'+this.id + ' video') || document.getElementById('liveStream'+this.id));
  };

  this.listenerVolumechange = function(el) {
    // System audio level change
    const audioStream = el.target;
    const volumeSlider = this.getVolumeSlider();

    if (volumeSlider) {
      volumeSlider.setAttribute('data-muted', audioStream.muted);
      volumeSlider.setAttribute('data-volume', parseInt(audioStream.volume * 100));
      if (volumeSlider.allowSetValue) {
        volumeSlider.noUiSlider.set(audioStream.volume * 100);
        if (audioStream.muted === true || audioStream.volume === 0) {
          this.changeStateIconMute('off');
          volumeSlider.classList.add('noUi-mute');
        } else {
          this.changeStateIconMute('on');
          volumeSlider.classList.remove('noUi-mute');
        }
      }
      this.muted = audioStream.muted;
    } else {
      console.warn(`volumeSlider for monitor with ID=${this.id} not found`);
    }
    if (currentView != 'montage') {
      setCookie('zmWatchMuted', (audioStream.muted) ? 'true' : 'false');
      setCookie('zmWatchVolume', parseInt(audioStream.volume * 100));
    }
  };

  this.createVolumeSlider = function() {
    const volumeSlider = this.getVolumeSlider();
    const audioStream = this.getAVStream();
    if (!volumeSlider || !audioStream) return;

    if (!this.handlerEventListener['volumechange']) {
      this.handlerEventListener['volumechange'] = manageEventListener.addEventListener(audioStream, 'volumechange',
          (event) => {
            this.listenerVolumechange(event);
          }
      );
    }
    if (volumeSlider.noUiSlider) return;

    createVolumeSlider(volumeSlider, audioStream);

    //if (volumeSlider.getAttribute("data-muted") !== "true") {
    //  this.controlMute('off');
    //} else {
    //  this.controlMute('on');
    //}
  };

  this.destroyVolumeSlider = function() {
    //$j('#volumeControls'+this.id).hide();
    $j('#volumeControls'+this.id).addClass('disabled');
    const volumeSlider = this.getVolumeSlider();
    destroyVolumeSlider(volumeSlider);
    //const iconMute = this.getIconMute();
    //if (iconMute) iconMute.innerText = "";
  };

  /*
  * volume: on || off
  */
  this.changeStateIconMute = function(volume) {
    return changeStateIconMute(this.id, volume);
  };

  /*
  * volume: on || off
  */
  this.changeVolumeSlider = function(volume) {
    return changeVolumeSlider(this.id, volume);
  };

  /*
  * mode: switch, on, off
  */
  this.controlMute = function(mode = 'switch') {
    const audioStream = this.getAVStream();
    controlMute(this.id, mode);
    if (audioStream) {
      if (mode=='switch') {
        if (audioStream.muted) {
          this.muted = false;
        } else {
          this.muted = true;
        }
      } else if (mode=='on') {
        this.muted = true;
      } else if (mode=='off') {
        this.muted = false;
      }
    }
  };

  /*
  * mode = 'disable' || 'enable'
  */
  this.volumeControlsHandler = function(mode) {
    const volumeControls = this.getVolumeControls();
    const volumeSlider = this.getVolumeSlider();
    if (mode == 'disable') {
      if (volumeControls) volumeControls.classList.add('disabled');
      if (volumeSlider && volumeSlider.noUiSlider) {
        volumeSlider.noUiSlider.disable();
      }
    } else if (mode == 'enable') {
      if (volumeControls) volumeControls.classList.remove('disabled');
      if (volumeSlider && volumeSlider.noUiSlider) {
        volumeSlider.noUiSlider.enable();
      }
    }
  };

  this.setStateClass = function(jobj, stateClass) {
    if (!jobj) {
      console.log("No obj in setStateClass");
      return;
    }
    if (!jobj.hasClass(stateClass)) {
      if (stateClass != 'alarm') jobj.removeClass('alarm');
      if (stateClass != 'alert') jobj.removeClass('alert');
      if (stateClass != 'idle') jobj.removeClass('idle');

      jobj.addClass(stateClass);
    }
  };

  this.setAlarmState = function(alarmState) {
    let stateClass = '';
    if (alarmState == STATE_ALARM) {
      stateClass = 'alarm';
    } else if (alarmState == STATE_ALERT) {
      stateClass = 'alert';
    }

    const stateValue = $j('#stateValue'+this.id);
    if (stateValue.length) {
      if (stateValue.text() != stateStrings[alarmState]) {
        stateValue.text(stateStrings[alarmState]);
        this.setStateClass(stateValue, stateClass);
      }
    }
    const monitorFrame = $j('#monitor'+this.id);
    if (monitorFrame.length) this.setStateClass(monitorFrame, stateClass);

    const isAlarmed = ( alarmState == STATE_ALARM || alarmState == STATE_ALERT );
    const wasAlarmed = ( this.lastAlarmState == STATE_ALARM || this.lastAlarmState == STATE_ALERT );

    const newAlarm = ( isAlarmed && !wasAlarmed );
    const oldAlarm = ( !isAlarmed && wasAlarmed );

    if (newAlarm) {
      if (parseInt(ZM_WEB_SOUND_ON_ALARM) == 1) {
        console.log('Attempting to play alarm sound');
        if (ZM_DIR_SOUNDS != '' && ZM_WEB_ALARM_SOUND != '') {
          const sound = new Audio(ZM_DIR_SOUNDS+'/'+ZM_WEB_ALARM_SOUND);
          sound.play();
        } else {
          console.log("You must specify ZM_DIR_SOUNDS and ZM_WEB_ALARM_SOUND as well");
        }
      }
      if (ZM_WEB_POPUP_ON_ALARM) {
        window.focus();
      }
      if (this.onalarm) {
        this.onalarm();
      }
    }
    if (oldAlarm) { // done with an event do a refresh
      if (this.onalarm) {
        this.onalarm();
      }
    }
    this.lastAlarmState = alarmState;
  }; // end function setAlarmState( currentAlarmState )

  this.onalarm = null;
  this.setup_onalarm = function(func) {
    this.onalarm = func;
  };

  this.onFailure = function(jqxhr, textStatus, error) {
    // Assuming temporary problem, retry in a bit.

    if (error == 'abort') {
      console.log('have abort, will trust someone else to start us back up');
    } else if (error == 'Unauthorized') {
      window.location.reload();
    } else {
      logAjaxFail(jqxhr, textStatus, error);
    }
  };

  this.getStreamCmdResponse = function(respObj, connKey) {
    const stream = this.getElement();
    if (!stream) return;

    /* A reply for a connkey we no longer hold describes a zms we have already
     * replaced. Requests share one queue and a no_socket reply takes over a
     * second, so a poll for a dead zms is often still queued when the first
     * reply reloads the stream. Acting on its reply reloaded it a second time,
     * abandoning the zms the first reload had just started.
     */
    if (connKey !== undefined && connKey !== this.connKey) {
      console.log('Ignoring reply for replaced connkey '+connKey+' on monitor ID='+this.id);
      return;
    }

    //watchdogOk('stream');
    //this.streamCmdTimer = clearTimeout(this.streamCmdTimer);

    if (respObj.result == 'Ok') {
      this.noSocketSince = 0;
      if (respObj.status) {
        const streamStatus = this.status = respObj.status;
        this.setSize(streamStatus.width, streamStatus.height);

        if (this.type != 'WebSite') {
          const viewingFPSValue = $j('#viewingFPSValue'+this.id);
          const captureFPSValue = $j('#captureFPSValue'+this.id);
          const analysisFPSValue = $j('#analysisFPSValue'+this.id);

          this.status.fps = this.status.fps.toLocaleString(undefined, {minimumFractionDigits: 1, maximumFractionDigits: 2});
          if (viewingFPSValue.length && (viewingFPSValue.text != this.status.fps)) {
            viewingFPSValue.text(this.status.fps);
          }
          this.status.analysisfps = this.status.analysisfps.toLocaleString(undefined, {minimumFractionDigits: 1, maximumFractionDigits: 1});
          if (analysisFPSValue.length && (analysisFPSValue.text != this.status.analysisfps)) {
            analysisFPSValue.text(this.status.analysisfps);
          }
          this.status.capturefps = this.status.capturefps.toLocaleString(undefined, {minimumFractionDigits: 1, maximumFractionDigits: 1});
          if (captureFPSValue.length && (captureFPSValue.text != this.status.capturefps)) {
            captureFPSValue.text(this.status.capturefps);
          }

          const levelValue = $j('#levelValue'+this.id);
          if (levelValue.length) {
            levelValue.text(this.status.level);
            let newClass = 'ok';
            if (this.status.level > 95) {
              newClass = 'alarm';
            } else if (this.status.level > 80) {
              newClass = 'alert';
            }
            levelValue.removeClass();
            levelValue.addClass(newClass);
          }

          if (this.status.score) {
          }

          const delayString = secsToTime(this.status.delay);

          if (this.status.stopped == true) {
            $j('#modeValue'+this.id).text('Stopped');
            $j('#rate'+this.id).addClass('hidden');
            $j('#delay'+this.id).addClass('hidden');
            $j('#level'+this.id).addClass('hidden');
          } else if (this.status.paused == true) {
            $j('#modeValue'+this.id).text('Paused');
            $j('#rate'+this.id).addClass('hidden');
            $j('#delayValue'+this.id).text(delayString);
            $j('#delay'+this.id).removeClass('hidden');
            $j('#level'+this.id).removeClass('hidden');
            this.onpause();
          } else if (this.status.delayed == true) {
            $j('#modeValue'+this.id).text('Replay');
            $j('#rateValue'+this.id).text(this.status.rate);
            $j('#rate'+this.id).removeClass('hidden');
            $j('#delayValue'+this.id).text(delayString);
            $j('#delay'+this.id).removeClass('hidden');
            $j('#level'+this.id).removeClass('hidden');
            if (this.status.rate == 1) {
              if (this.onplay) this.onplay();
            } else if (this.status.rate > 0) {
              if (this.status.rate < 1) {
                streamCmdSlowFwd(false);
              } else {
                streamCmdFastFwd(false);
              }
            } else {
              if (this.status.rate > -1) {
                streamCmdSlowRev(false);
              } else {
                streamCmdFastRev(false);
              }
            } // rate
          } else {
            $j('#modeValue'+this.id).text('Live');
            $j('#rate'+this.id).addClass('hidden');
            $j('#delay'+this.id).addClass('hidden');
            $j('#level'+this.id).addClass('hidden');
            if (this.onplay) this.onplay();
          } // end if paused or delayed

          if ((this.status.scale !== undefined) && !monitorStreamIsNamedScale(this.scale) && (this.status.scale != this.scale)) {
            if (this.status.scale != 0) {
              console.log("Stream not scaled, re-applying want:", this.scale, "current:", this.status.scale);
              this.streamCommand({command: CMD_SCALE, scale: this.scale});
            }
          }

          $j('#zoomValue'+this.id).text(this.status.zoom);
          if (this.status.zoom == '1.0') {
            $j('#zoom'+this.id).addClass('hidden');
          } else {
            $j('#zoom'+this.id).removeClass('hidden');
          }
          if ('zoomOutBtn' in this.buttons) {
            if (this.status.zoom == '1.0') {
              setButtonState('zoomOutBtn', 'unavail');
            } else {
              setButtonState('zoomOutBtn', 'inactive');
            }
          }
        } // end if compact montage

        this.setAlarmState(this.status.state);

        if (canEdit.Monitors) {
          if ('enableAlarmButton' in this.buttons) {
            if (streamStatus.analysing == ANALYSING_NONE) {
              // Not doing analysis, so enable/disable button should be grey

              if (!this.buttons.enableAlarmButton.hasClass('disabled')) {
                this.buttons.enableAlarmButton.addClass('disabled');
                this.buttons.enableAlarmButton.prop('title', translate["DisableAlarms"]);
              }
            } else {
              this.buttons.enableAlarmButton.removeClass('disabled');
              this.buttons.enableAlarmButton.prop('title', translate["EnableAlarms"]);
            } // end if doing analysis
            this.buttons.enableAlarmButton.prop('disabled', false);
          } // end if have enableAlarmButton

          if ('forceAlarmButton' in this.buttons) {
            if (streamStatus.state == STATE_ALARM || streamStatus.state == STATE_ALERT) {
              // Ic0n: My thought here is that the non-disabled state should be for killing an alarm
              // and the disabled state should be to force an alarm
              if (this.buttons.forceAlarmButton.hasClass('disabled')) {
                this.buttons.forceAlarmButton.removeClass('disabled');
                this.buttons.forceAlarmButton.prop('title', translate["CancelForcedAlarm"]);
              }
            } else {
              if (!this.buttons.forceAlarmButton.hasClass('disabled')) {
                // Looks disabled
                this.buttons.forceAlarmButton.addClass('disabled');
                this.buttons.forceAlarmButton.prop('title', translate["ForceAlarm"]);
              }
            }
            this.buttons.forceAlarmButton.prop('disabled', false);
          }
        } // end if canEdit.Monitors

        // Update analyse_frames and button to reflect what zms is actually sending
        if (streamStatus.analysisimage !== undefined) {
          this.analyse_frames = !!streamStatus.analysisimage;
        }
        this.updateAnalyseBtn();

        // Don't reload the stream because it causes annoying flickering. Wait until the stream breaks.
        zmAuth.update(this.status);
      } // end if has state

      if (this.started && !this.streamCmdTimer) {
        // When using mode=paused, we don't get the onload event.  This is just an extra check to make sure that streamCmdQuery is running
        console.log('starting streamCmd for monitor ID='+this.id+' connKey='+this.connKey+' in '+statusRefreshTimeout + 'ms');
        this.streamCmdTimer = setInterval(this.streamCmdQuery.bind(this), statusRefreshTimeout);
      }
    } else {
      if (!this.started) return;
      console.error(respObj.message);

      // Only a zms that is actually gone justifies tearing the stream down;
      // see streamErrorIsFatal().
      if (!streamErrorIsFatal(respObj.reason)) {
        console.log('Not reloading stream for '+respObj.reason+' error, will retry on the next poll');
        return;
      }

      // zms may still be starting, so only act on a no_socket that persists.
      if (respObj.reason == 'no_socket') {
        if (!this.noSocketSince) this.noSocketSince = Date.now();
        if (Date.now() - this.noSocketSince < NO_SOCKET_GRACE_MS) {
          console.log('No zms socket yet, will retry on the next poll');
          return;
        }
      }
      this.noSocketSince = 0;

      // Try to reload the image stream.
      let src = stream.src;
      console.log('Reloading stream for monitor ' + this.id);
      /* Make the old zms exit before we stop being able to address it.  Once
       * the connkey is replaced nothing can reach the old process, so if it
       * missed SIGPIPE it would linger and keep streaming forever.
       */
      this.quitConnKey(this.connKey);
      this.streamCmdParms.connkey = this.statusCmdParms.connkey = this.connKey = this.genConnKey();
      src = zmAuth.applyTo(src, this.connKey);
      refreshStreamSrc(stream, src);
    } // end if Ok or not
  }; // this.getStreamCmdResponse

  /* getStatusCmd is used when not streaming, since there is no persistent zms */
  this.getStatusCmdResponse=function(respObj, respText) {
    //watchdogOk('status');
    if (respObj.result == 'Ok') {
      const captureFPSValue = $j('#captureFPSValue'+this.id);
      const analysisFPSValue = $j('#analysisFPSValue'+this.id);
      const viewingFPSValue = $j('#viewingFPSValue'+this.id);
      const monitor = respObj.monitor;

      if (monitor.Orientation == 'ROTATE_90' || monitor.Orientation == 'ROTATE_270') {
        this.setSize(monitor.Height, monitor.Width);
      } else {
        this.setSize(monitor.Width, monitor.Height);
      }

      if (monitor.FrameRate) {
        const fpses = monitor.FrameRate.split(',');
        fpses.forEach(function(fps) {
          const name_values = fps.split(':');
          const name = name_values[0].trim();
          const value = name_values[1].trim().toLocaleString(undefined, {minimumFractionDigits: 1, maximumFractionDigits: 2});

          if (name == 'analysis') {
            this.status.analysisfps = value;
            if (analysisFPSValue.length && (analysisFPSValue.text() != value)) {
              analysisFPSValue.text(value);
            }
          } else if (name == 'capture') {
            if (captureFPSValue.length && (captureFPSValue.text() != value)) {
              captureFPSValue.text(value);
            }
          } else {
            console.log("Unknown fps name " + name);
          }
        });
      } else {
        if (analysisFPSValue.length && (analysisFPSValue.text() != monitor.AnalysisFPS)) {
          analysisFPSValue.text(monitor.AnalysisFPS);
        }

        if (captureFPSValue.length && (captureFPSValue.text() != monitor.CaptureFPS)) {
          captureFPSValue.text(monitor.CaptureFPS);
        }
        if (viewingFPSValue.length && viewingFPSValue.text() == '') {
          $j('#viewingFPS'+this.id).hide();
        }
      }

      if (canEdit.Monitors) {
        if ('enableAlarmButton' in this.buttons) {
          if (monitor.Analysing == 'None') {
            // Not doing analysis, so enable/disable button should be grey

            if (!this.buttons.enableAlarmButton.hasClass('disabled')) {
              this.buttons.enableAlarmButton.addClass('disabled');
              this.buttons.enableAlarmButton.prop('title', translate["DisableAlarms"]);
            }
          } else {
            this.buttons.enableAlarmButton.removeClass('disabled');
            this.buttons.enableAlarmButton.prop('title', translate["EnableAlarms"]);
          } // end if doing analysis
          this.buttons.enableAlarmButton.prop('disabled', false);
        } // end if have enableAlarmButton

        if ('forceAlarmButton' in this.buttons) {
          if (monitor.Status == STATE_ALARM || monitor.Status == STATE_ALERT) {
            // Ic0n: My thought here is that the non-disabled state should be for killing an alarm
            // and the disabled state should be to force an alarm
            if (this.buttons.forceAlarmButton.hasClass('disabled')) {
              this.buttons.forceAlarmButton.removeClass('disabled');
              this.buttons.forceAlarmButton.prop('title', translate["CancelForcedAlarm"]);
            }
          } else {
            if (!this.buttons.forceAlarmButton.hasClass('disabled')) {
              // Looks disabled
              this.buttons.forceAlarmButton.addClass('disabled');
              this.buttons.forceAlarmButton.prop('title', translate["ForceAlarm"]);
            }
          }
          this.buttons.forceAlarmButton.prop('disabled', false);
        }
      } // end if canEdit.Monitors

      this.setAlarmState(monitor.Status);

      // Don't reload the stream because it causes annoying flickering. Wait until the stream breaks.
      zmAuth.update(respObj);
    } else {
      checkStreamForErrors('getStatusCmdResponse', respObj);
    }
  }; // this.getStatusCmdResponse

  this.statusCmdQuery = function() {
    $j.getJSON(zmAuth.appendTo(this.url + '?view=request&request=status&entity=monitor&element[]=Status&element[]=CaptureFPS&element[]=AnalysisFPS&element[]=Analysing&element[]=Recording&element[]=Width&element[]=Height&element[]=Orientation&id='+this.id))
        .done(this.getStatusCmdResponse.bind(this))
        .fail(logAjaxFail);

    if (this.Go2RTCEnabled && ((!this.player) || (-1 !== this.player.indexOf('go2rtc')))) {
      if (!this.element || !this.element.isConnected) {
        // Stream element has been detached; stop polling to avoid intervals running on stale objects.
        this.statusCmdTimer = clearInterval(this.statusCmdTimer);
        return;
      }
      if (!this.element.currentMode) return;
      if (-1 !== this.element.currentMode.toLowerCase().indexOf('mse')) {
        $j('#delay'+this.id).removeClass('hidden');
        this.manageMSESocket(this.element.video, this.element.ws, this.element.ms);
      }
    } else if (this.RTSP2WebEnabled && ((!this.player) || (-1 !== this.player.indexOf('rtsp2web')))) {
      if (-1 !== this.activePlayer.indexOf('mse')) {
        this.manageMSESocket(document.getElementById("liveStream" + this.id), this.wsMSE, this.mse);
      } else if (-1 !== this.player.indexOf('webrtc')) {
        if ((!this.webrtc || (this.webrtc && this.webrtc.connectionState != "connected")) && this.started) {
          if (this.webrtc && (this.webrtc.connectionState == "new" || this.webrtc.connectionState == "connecting")) {
            console.log(`Waiting WebRTC connection for camera ID=${this.id} State="${this.webrtc.connectionState}"`);
          } else {
            console.warn(`UNSCHEDULED CLOSE WebRTC for camera ID=${this.id}`, this.webrtc, this.started);
            this.streamErrorRegistration();
            this.restart(this.currentChannelStream);
          }
        }
      }
    } // end if Go2RTC or RTSP2Web
  };

  this.manageMSESocket = function(videoEl, socket, mediaSource) {
    // We correct the lag from real time. Relevant for long viewing and network problems.
    //const videoEl = document.getElementById("liveStream" + this.id);
    if (socket && videoEl && videoEl.buffered != undefined && videoEl.buffered.length > 0) {
      const videoElCurrentTime = videoEl.currentTime; // Current time of playback
      const currentTime = (Date.now() / 1000);
      const deltaRealTime = (currentTime - this.streamStartTime).toFixed(2); // How much real time has passed since playback started
      const bufferEndTime = videoEl.buffered.end(videoEl.buffered.length - 1);
      let delayCurrent = (deltaRealTime - videoElCurrentTime).toFixed(2); // Delay of playback moment from real time
      if (delayCurrent < 0) {
        //Possibly with high client CPU load. Cannot be negative.
        this.streamStartTime = currentTime - bufferEndTime;
        delayCurrent = 0;
      }
      if (this.streamStartTime === 0) {
        console.log(`Since streamStartTime is not defined, MSE delay adjustment for monitor with ID=${this.id} will not be used!`, this.started, delayCurrent);
        return;
      }

      $j('#delayValue'+this.id).text((delayCurrent != 0) ? delayCurrent: '-');

      // The first 10 seconds are allocated for the start, at this point the delay can be more than 2-3 seconds. It is necessary to avoid STOP/START looping
      if (!videoEl.paused && deltaRealTime > 10) {
        // Ability to scroll through the last buffered frames when paused.
        if (bufferEndTime - videoElCurrentTime > 2.0) {
          // Correcting a flow lag of more than X seconds from the end of the buffer
          // When the client's CPU load is 99-100%, there may be problems with constant time adjustment, but this is better than a constantly increasing lag of tens of seconds.
          //console.debug(`${dateTimeToISOLocal(new Date())} Adjusting currentTime for a video object ID=${this.id}:${(bufferEndTime - videoElCurrentTime).toFixed(2)}sec.`);
          videoEl.currentTime = bufferEndTime - 0.1;
        }
        if (deltaRealTime - bufferEndTime > 1.5) {
          // Correcting the buffer end lag by more than X seconds from real time
          console.log(`${dateTimeToISOLocal(new Date())} Adjusting currentTime for a video object ID=${this.id} Buffer end lag from real time='${(deltaRealTime - bufferEndTime).toFixed(2)}sec. RESTART is started.`);

          this.restart(this.currentChannelStream);
        }
      }
    } else if (!socket && this.started) {
      //if (mediaSource.readyState == 'open' || mediaSource.readyState == 'closed') {
      if (mediaSource) {
        // Go2RTC has a problem with Auto mode, as Go2RTC tries to start each one (MSE and RTC) one at a time. At this point, the socket is destroyed, which can sometimes lead to multiple restarts. Probably...
        if (mediaSource.readyState == 'open') {
          console.warn(`UNSCHEDULED CLOSE SOCKET for camera ID=${this.id} RESTART is started.`);
          this.streamErrorRegistration();
          this.restart(this.currentChannelStream);
        } else {
          console.log(`MediaSource for camera ID=${this.id} is in state "${mediaSource.readyState.toUpperCase()}"`);
        }
      }
    }
  };

  this.statusQuery = function() {
    this.streamCommand(CMD_QUERY);
  };

  this.streamCmdQuery = function(resent) {
    if (this.type != 'WebSite' && this.started) {
      // Websites don't have streaming
      // Can't use streamCommand because it aborts

      this.streamCmdParms.command = CMD_QUERY;
      this.streamCmdReq(this.streamCmdParms);
    }
  };

  /* Tell the zms behind a specific connkey to exit.
   *
   * Deliberately not routed through streamCommand()/streamCmdReq():
   *   - those send to this.connKey at request time, and the caller here is
   *     about to replace it, so the QUIT has to name its target explicitly;
   *   - their response is fed back into getStreamCmdResponse(), and this is
   *     called from that function's error path.  A QUIT that also failed would
   *     re-enter the error path, quit again, and loop.
   * The outcome is ignored on purpose: this is best effort, and there is
   * nothing useful to do if the process is already gone.
   */
  this.quitConnKey = function(connkey) {
    if (!connkey) return;
    const params = Object.assign({}, this.streamCmdParms, {command: CMD_QUIT, connkey: connkey});
    jQuery.ajaxQueue({
      url: zmAuth.appendTo(this.url),
      xhrFields: {withCredentials: true},
      data: params,
      dataType: 'json'
    });
  };

  this.streamCommand = function(command) {
    if (!this.started) {
      console.log('Not sending command, stream not started', command);
      return;
    }
    const params = Object.assign({}, this.streamCmdParms);
    if (typeof(command) == 'object') {
      for (const key in command) params[key] = command[key];
    } else {
      params.command = command;
    }
    this.streamCmdReq(params);
    if (params.command == CMD_PAUSE) {
      this.zmsState = 'paused';
    } else if (params.command == CMD_PLAY) {
      this.zmsState = 'played';
    } else if (params.command == CMD_STOP || params.command == CMD_QUIT) {
      this.zmsState = 'stopped';
    }
  };

  this.alarmCommand = function(command) {
    if (this.ajaxQueue) {
      console.log('Aborting in progress ajax for alarm', this.ajaxQueue);
      // Doing this for responsiveness, but we could be aborting something important. Need smarter logic
      this.ajaxQueue.abort();
    }
    const alarmCmdParms = Object.assign({}, this.streamCmdParms);
    alarmCmdParms.request = 'alarm';
    alarmCmdParms.command = command;
    alarmCmdParms.id = this.id;

    this.ajaxQueue = jQuery.ajaxQueue({
      url: zmAuth.appendTo(this.url),
      xhrFields: {withCredentials: true},
      data: alarmCmdParms,
      dataType: 'json'
    })
        .done((respObj) => this.getStreamCmdResponse(respObj, alarmCmdParms.connkey))
        .fail(this.onFailure.bind(this));
  };

  if (this.type != 'WebSite') {
    $j.ajaxSetup({timeout: AJAX_TIMEOUT});

    this.streamCmdReq = function(streamCmdParms) {
      if (-1 !== this.activePlayer.indexOf('zms')) {
        if (streamCmdParms.command == CMD_PAUSE) {
          this.writeTextInfoBlock("Paused", {showImg: false});
        } else if (streamCmdParms.command == CMD_PLAY) {
          this.writeTextInfoBlock("");
        }
      }
      if (!(streamCmdParms.command == CMD_STOP && ((-1 !== this.activePlayer.indexOf('go2rtc')) || (-1 !== this.activePlayer.indexOf('rtsp2web'))))) {
        //Otherwise, there will be errors in the console "Socket ... does not exist" when quickly switching stop->start and we also do not need to replace SRC in getStreamCmdResponse
        // Snapshot: ajaxQueue defers $.ajax (and therefore data serialization)
        // until earlier queued requests finish. Callers that pass this.streamCmdParms
        // directly would otherwise have their command clobbered by the
        // streamCmdQuery timer setting command=CMD_QUERY before the request fires.
        const params = Object.assign({}, streamCmdParms);
        this.ajaxQueue = jQuery.ajaxQueue({
          url: zmAuth.appendTo(this.url),
          xhrFields: {withCredentials: true},
          data: params,
          dataType: 'json'
        })
            // The reply can land after a reload has replaced the connkey; see
            // getStreamCmdResponse().
            .done((respObj) => this.getStreamCmdResponse(respObj, params.connkey))
            .fail(this.onFailure.bind(this));
      };
    };
  }
  this.analyse_frames = false;
  this.updateAnalyseBtn = function() {
    const btn = this.buttons.analyseBtn;
    if (!btn) return;
    const isZms = (this.activePlayer && this.activePlayer.indexOf('zms') !== -1);
    const canAnalyse = isZms && (this.status.analysing !== ANALYSING_NONE);
    btn.prop('disabled', !canAnalyse);
    btn.toggleClass('unavail', !canAnalyse);
    const isActive = canAnalyse && this.analyse_frames;
    btn.toggleClass('active', isActive);
    btn.toggleClass('inactive', canAnalyse && !this.analyse_frames);
    if (typeof translate !== 'undefined') {
      btn.prop('title', translate[isActive ? 'Showing Analysis' : 'Show Analysis']);
    }
  };

  this.show_analyse_frames = function(toggle) {
    this.analyse_frames = toggle;
    const streamImage = this.getElement();
    if (streamImage && streamImage.nodeName == 'IMG') {
      this.streamCmdParms.command = this.analyse_frames ? CMD_ANALYZE_ON : CMD_ANALYZE_OFF;
      this.streamCmdReq(this.streamCmdParms);
    } else if (this.activePlayer) {
      this.analyse_frames = false;
      console.log("Not streaming from zms, can't show analysis frames");
    }
    this.updateAnalyseBtn();
  };

  this.setMaxFPS = function(maxfps) {
    if (1) {
      // Only zms understands the command; the other players would just get no_socket back.
      if (-1 === this.activePlayer.indexOf('zms')) return;
      this.streamCommand({command: CMD_MAXFPS, maxfps: maxfps});
    } else {
      var streamImage = this.getElement();
      const oldsrc = streamImage.attr('src');
      streamImage.attr('src', ''); // stop streaming
      if (maxfps == '0') {
        // Unlimited
        streamImage.attr('src', oldsrc.replace(/maxfps=\d+/i, 'maxfps=0.00100'));
      } else {
        streamImage.attr('src', oldsrc.replace(/maxfps=\d+/i, 'maxfps='+newvalue));
      }
    }
  }; // end setMaxFPS

  this.closeWebSocket = function() {
    if (!this.wsMSE ||
      (this.wsMSE && (this.wsMSE.readyState === WebSocket.CLOSING || this.wsMSE.readyState === WebSocket.CLOSED))) {
      console.log(`${dateTimeToISOLocal(new Date())} WebSocket for a video object ID=${this.id} is already in the process of closing or has already been closed.`);
    } else {
      //Socket may still be in the "CONNECTING" state. It would be better to wait for the connection and only then close it, but we will not complicate the code, since this happens rarely and does not globally affect the overall work.
      console.log(`${dateTimeToISOLocal(new Date())} WebSocket for a video object ID=${this.id} is being closed.`);
      this.wsMSE.close(1000, "We close the connection");
    }
    this.mseQueue = []; // ABSOLUTELY NEEDED
  }; // end closeWebSocket

  this.clearWebSocket = function() {
    if (this.wsMSE) {
      this.wsMSE.onopen = () => {};
      this.wsMSE.onmessage = () => {};
      this.wsMSE.onclose = () => {};
      this.wsMSE.onerror = () => {};
      this.wsMSE = null;
      delete this.wsMSE;
    }
  };
  this.mseCodecs = '';

  this.onpcvideo = function(video2) {
    if (this.pc) {
      // Video+Audio > Video, H265 > H264, Video > Audio, WebRTC > MSE
      let rtcPriority = 0;
      let msePriority = 0;

      /** @type {MediaStream} */
      const stream = video2.srcObject;
      if (stream.getVideoTracks().length > 0) rtcPriority += 0x220;
      if (stream.getAudioTracks().length > 0) rtcPriority += 0x102;

      if (this.mseCodecs.indexOf('hvc1.') >= 0) msePriority += 0x230;
      if (this.mseCodecs.indexOf('avc1.') >= 0) msePriority += 0x210;
      if (this.mseCodecs.indexOf('mp4a.') >= 0) msePriority += 0x101;

      if (rtcPriority >= msePriority) {
        this.element.srcObject = stream;
        this.play();

        this.pcState = WebSocket.OPEN;

        this.wsState = WebSocket.CLOSED;
        if (this.ws) {
          this.ws.close();
          this.ws = null;
        }
      } else {
        this.pcState = WebSocket.CLOSED;
        if (this.pc) {
          this.pc.close();
          this.pc = null;
        }
      }
    }

    video2.srcObject = null;
  };

  this.select_go2rtc = function(streamChannel) {
    if (ZM_GO2RTC_PATH) {
      const url = go2rtcApiUrl(ZM_GO2RTC_PATH);

      const stream = this.element = replaceDOMElement(this.getElement(), 'video-stream');
      this.observeElement();
      stream.srcObject = null;
      stream.background = true; // We do not use the document hiding/showing analysis from "video-rtc.js", because we have our own analysis
      //stream.muted = this.muted;
      const Go2RTCModUrl = url;
      const webrtcUrl = Go2RTCModUrl;
      this.currentChannelStream = streamChannel;
      const streamSuffix = this.getStreamSuffix(streamChannel);
      // When the native stream produced no decodable video, request go2rtc's
      // server-side H.264 transcode of the primary stream instead.
      const streamName = this.go2rtcTranscodeTried ? (this.id + '_h264') : (this.id + streamSuffix);
      console.log('go2rtc stream:', streamName);
      webrtcUrl.protocol = (url.protocol=='https:') ? 'wss:' : 'ws';
      webrtcUrl.pathname += "/ws";
      webrtcUrl.search = 'src=' + streamName;
      // Browsers reject a WebSocket URL that carries credentials -- the WebSocket
      // constructor throws "URL contains embedded credentials" and never connects --
      // so drop any userinfo that ZM_GO2RTC_PATH carried through go2rtcApiUrl(). The
      // credentials are for zmc; the browser is authorised by the web server instead.
      webrtcUrl.username = '';
      webrtcUrl.password = '';
      if (!this.isActive) {
        this.kill();
        return;
      }
      stream.src = webrtcUrl.href;

      this.webrtc = stream; // track separately do to api differences between video tag and video-stream
      if (this.go2rtcTranscodeTried) {
        // Force MSE for the transcode: go2rtc's on-the-fly H.264 does not carry the
        // periodic parameter sets WebRTC needs, so over WebRTC the browser receives
        // packets but assembles no frames.  MSE (fragmented MP4) decodes it fine.
        stream.mode = 'mse';
      } else if (-1 != this.player.indexOf('_')) {
        stream.mode = this.player.substring(this.player.indexOf('_')+1);
      }
      const video_el = this.getAVStream();
      if (video_el) {
        video_el.muted = this.muted;
      } else {
        console.warn(`go2rtc DOM element of video stream for monitor with ID=${this.id} not found`);
        return;
      }
      this.handlerEventListenerStream(video_el);

      clearInterval(this.statusCmdTimer); // Fix for issues in Chromium when quickly hiding/showing a page. Doesn't clear statusCmdTimer when minimizing a page https://stackoverflow.com/questions/9501813/clearinterval-not-working
      this.statusCmdTimer = setInterval(this.statusCmdQuery.bind(this), statusRefreshTimeout);
      this.started = true;
      this.handlerEventListener['killStream'] = this.streamListenerBind();

      if (typeof observerMontage !== 'undefined') observerMontage.observe(stream);
      this.activePlayer = 'go2rtc';
      this.updateAnalyseBtn();
    } else {
      alert("ZM_GO2RTC_PATH is empty. Go to Options->System and set ZM_GO2RTC_PATH accordingly.");
    }
  };

  this.select_rtsp2web = function(streamChannel) {
    if (ZM_RTSP2WEB_PATH) {
      this.playbackSessionId = generateUUID();
      const stream = this.element = replaceDOMElement(this.getElement(), 'video');
      this.observeElement();
      stream.srcObject = null;
      stream.setAttribute("autoplay", "");
      stream.setAttribute("muted", this.muted);
      stream.setAttribute("playsinline", "");
      const url = rtsp2webUrl(ZM_RTSP2WEB_PATH, '/');
      const useSSL = (url.protocol == 'https:');

      const video_el = this.getAVStream();
      if (video_el) {
        video_el.muted = this.muted;
      } else {
        console.warn(`rtsp2web DOM element of video stream for monitor with ID=${this.id} not found`);
        return;
      }
      this.handlerEventListenerStream(video_el);
      //.urlParts.length > 1 ? urlParts[1] : urlParts[0]; // drop the username and password for viewing
      this.currentChannelStream = streamChannel;
      const numericChannel = this.getNumericChannel(streamChannel);
      if (!this.isActive) {
        this.kill();
        return;
      }
      this.setRTSP2WebType(this.player);

      if (-1 !== this.player.indexOf('hls')) {
        const hlsUrl = rtsp2webUrl(ZM_RTSP2WEB_PATH,
            "/stream/" + this.id + "/channel/" + numericChannel + "/hls/live/index.m3u8");
        /*
        if (useSSL) {
          hlsUrl = "https://" + rtsp2webModUrl + "/stream/" + this.id + "/channel/0/hls/live/index.m3u8";
        } else {
          hlsUrl = "http://" + rtsp2webModUrl + "/stream/" + this.id + "/channel/0/hls/live/index.m3u8";
        }
        */
        if (typeof Hls === 'undefined') {
          console.warn("The HLS library is not loaded");
          this.streamErrorRegistration(true);
          this.restart(this.currentChannelStream);
          return;
        }
        if (Hls.isSupported()) {
          // Save the playback session ID so asynchronous HLS callbacks
          // can ignore events from obsolete playback sessions.
          const playbackSessionId = this.playbackSessionId;
          this.hls = new Hls({
            maxBufferLength: 10,
            maxMaxBufferLength: 30,
          });

          /* For debug ALL events HLS
          const self = this;
          Object.keys(Hls.Events).forEach(function(eventName) {
            self.hls.on(Hls.Events[eventName], function(event, data) {
              console.debug('HLS Event = ', eventName);
              console.debug('HLS Event data = ', data);
            });
          });
          */

          this.hls.on(Hls.Events.MEDIA_ATTACHING, function(event, data) {
            if (!streamSessionActive(this, playbackSessionId)) return;
            console.debug(`HLS Event = MEDIA_ATTACHING for monitor ID=${this.id}`);
          }, this);
          this.hls.on(Hls.Events.BUFFER_CODECS, function(event, data) {
            // Triggers if there is an audio track.
            if (!streamSessionActive(this, playbackSessionId)) {
              //hlsDestroy(this);
              return;
            }
            console.log(`For monitor with ID=${this.id}, the "${data.audio.codec}" audio codec is used.`);
            if (data.audio.codec.indexOf('mp4a.40.') > -1) {
              // AAC: mp4a.40.2 - HLS can't play it, so the "Loading" status will always be displayed.
              // PCM, G.711A, G.711Mu, G.726, G.723 - no audio track
              this.updateStreamInfo('', `Error. AAC codec "${data.audio.codec}" is not supported.`); //HLS
              this.streamErrorRegistration();
              hlsDestroy(this);
              this.restart(this.currentChannelStream);
            }
          }, this);
          this.hls.on(Hls.Events.MEDIA_ATTACHED, function(event, data) {
            if (!streamSessionActive(this, playbackSessionId)) return;
            console.log(`Video and hls.js are now bound together for monitor ID=${this.id}`);
          }, this);
          this.hls.on(Hls.Events.ERROR, function(event, data) {
            if (!streamSessionActive(this, playbackSessionId)) {
              //hlsDestroy(this);
              return;
            }
            console.warn("HLS Event = ERROR", "\n", "event:", event, "\n", "errorType:", data.type, "\n", "errorDetails:", data.details, "\n", "errorFatal:", data.fatal);
            if (!data || !data.fatal) return;
            this.updateStreamInfo('', 'Error'); //HLS
            this.streamErrorRegistration();
            hlsDestroy(this);
            this.restart(this.currentChannelStream);
          }, this);
          this.hls.loadSource(hlsUrl.href);
          this.hls.attachMedia(stream);
        } else if (stream.canPlayType('application/vnd.apple.mpegurl')) {
          stream.src = hlsUrl.href;
        }

        video_el.onplaying = (event) => {
          this.updateStreamInfo('', '');
          this.resetCountStreamErrors(this.activePlayer);
        };
        this.activePlayer = 'rtsp2web_hls';
      } else if (-1 !== this.player.indexOf('mse')) {
        const mseUrl = rtsp2webUrl(ZM_RTSP2WEB_PATH,
            "/stream/" + this.id + "/channel/" + numericChannel + "/mse");
        mseUrl.protocol = useSSL ? 'wss' : 'ws';
        mseUrl.search = "uuid=" + this.id + "&channel=" + numericChannel + "";
        startMsePlay(this, stream, mseUrl.href);
        this.activePlayer = 'rtsp2web_mse';
      } else if (!this.player || (-1 !== this.player.indexOf('webrtc'))) {
        const webrtcUrl = rtsp2webUrl(ZM_RTSP2WEB_PATH,
            "/stream/" + this.id + "/channel/" + numericChannel + "/webrtc");
        startRTSP2WebPlay(stream, webrtcUrl.href, this);
        this.activePlayer = 'rtsp2web_webrtc';
      }
      this.updateAnalyseBtn();
      clearInterval(this.statusCmdTimer); // Fix for issues in Chromium when quickly hiding/showing a page. Doesn't clear statusCmdTimer when minimizing a page https://stackoverflow.com/questions/9501813/clearinterval-not-working
      this.statusCmdTimer = setInterval(this.statusCmdQuery.bind(this), statusRefreshTimeout);
      this.started = true;
      this.handlerEventListener['killStream'] = this.streamListenerBind();
      this.updateStreamInfo((typeof players !== "undefined" && players) ? players[this.activePlayer] : 'RTSP2Web ' + this.RTSP2WebType, 'loading');
    } else {
      console.log("ZM_RTSP2WEB_PATH is empty. Go to Options->System and set ZM_RTSP2WEB_PATH accordingly.");
    }
  };

  this.select_janus = function(streamChannel) {
    this.playbackSessionId = generateUUID();
    let server;
    const stream = this.element = replaceDOMElement(this.getElement(), 'video');
    this.observeElement();
    stream.srcObject = null;
    stream.setAttribute("autoplay", "");
    stream.setAttribute("muted", this.muted);
    const video_el = this.getAVStream();
    if (video_el) {
      video_el.muted = this.muted;
    } else {
      console.warn(`janus DOM element of video stream for monitor with ID=${this.id} not found`);
      return;
    }
    this.handlerEventListenerStream(video_el);
    if (ZM_JANUS_PATH) {
      server = ZM_JANUS_PATH;
    } else if (this.server_id && Servers[this.server_id]) {
      server = Servers[this.server_id].urlToJanus();
    } else if (window.location.protocol=='https:') {
      // Assume reverse proxy setup for now
      server = "https://" + window.location.hostname + "/janus";
    } else {
      server = "http://" + window.location.hostname + "/janus";
    }
    if (!this.isActive) {
      this.kill();
      return;
    }

    if (this.janus == null) {
      const self = this;
      Janus.init({
        debug: "all",
        callback: function() {
          if (self.starting) {
            self.janus = new Janus({server: server});
            self.continueRunningJanus();
          }
        }
      });
    } else {
      this.continueRunningJanus();
    }
  };

  this.continueRunningJanus = function() {
    attachVideo(this);
    this.statusCmdTimer = setInterval(this.statusCmdQuery.bind(this), statusRefreshTimeout);
    this.started = true;
    this.handlerEventListener['killStream'] = this.streamListenerBind();
    this.activePlayer = 'janus';
    this.updateAnalyseBtn();
    this.updateStreamInfo('Janus', 'loading');
  };

  this.select_zms = function() {
    // zms stream
    this.playbackSessionId = generateUUID();
    const playbackSessionId = this.playbackSessionId;
    const stream = this.element = replaceDOMElement(this.getElement(), 'img');
    this.observeElement();
    stream.srcObject = null;
    if (!stream) return;

    this.destroyVolumeSlider();
    if (!streamSessionActive(this, playbackSessionId)) return;

    this.streamCmdTimer = clearInterval(this.streamCmdTimer);
    // Step 1 make sure we are streaming instead of a static image
    if (stream.getAttribute('loading') == 'lazy') {
      stream.setAttribute('loading', 'eager');
    }
    const onError = this.img_onerror.bind(this);
    const onLoad = this.img_onload.bind(this);

    stream.onerror = (e) => {
      if (!streamSessionActive(this, playbackSessionId)) return;
      onError(e);
    };
    stream.onload = (e) => {
      if (!streamSessionActive(this, playbackSessionId)) return;
      this.resetCountStreamErrors(this.activePlayer);
      // We're adding a new property, readyState , which isn't initially present in the <img> tag. We won't initialize it elsewhere for now.
      // readyState for <img> will be either undefined or 3
      stream.readyState = 3;
      onLoad(e);
    };

    // Check if the auth hash in the current img src is still valid.
    // On long-running pages the hash from page load may have expired.
    // zmAuth.hash is '' when authentication is off or under the plain/none relay
    // forms. There is no hash to compare then, and equally nothing that can go
    // stale, so the src is as current as it will ever be - treating that as
    // "not current" sent every install with auth off down the rebuild path and
    // gave up the resume below for no reason. refs #4706
    const srcAuthCurrent = stream.src &&
        (!zmAuth.hash || authHashFromRelay(stream.src) === zmAuth.hash);

    if (!this.isActive) {
      this.kill();
      return;
    }

    // stop() clears activePlayer, which is what made this branch unreachable
    // after one: a stream stopped for a hidden tab could only ever be replaced,
    // never resumed, so every hide/show cycle abandoned a live zms. The process
    // stop() left running is still addressable while we hold its connkey, so
    // ask it to play again instead of building a second one. refs #4706
    const resumableZms = (this.activePlayer == 'zms') ||
        ((this.stoppedPlayer == 'zms') && this.connKey);

    if (srcAuthCurrent && resumableZms) {
      // Auth is current and zms was already the active player — just resume.
      // started has to be set before the command rather than at the end of this
      // function with the other players: streamCommand() drops anything sent
      // while !started, so resuming after a stop - which clears it - silently
      // sent nothing and left the stream frozen on its keepalive frame.
      // Resuming after a pause worked only because pause() leaves it set. refs #4706
      this.started = true;
      this.streamCmdTimer = setInterval(this.streamCmdQuery.bind(this), statusRefreshTimeout);
      this.streamCommand(CMD_PLAY);
      // img_onload does this on the rebuild path, but resuming leaves src
      // untouched so no load event fires. Without it the "Loading..." block and
      // the still image behind it stay over the picture, and a stream that has
      // in fact resumed looks frozen. refs #4706
      this.writeTextInfoBlock("");
    } else if (srcAuthCurrent && (-1 != stream.src.indexOf('mode=paused'))) {
      // Initial page load has zms with mode=paused, auth is still valid.
      // started has to be set first here for the same reason as the resume
      // branch above: streamCommand() drops anything sent while !started, and
      // the tail of this function does not set it until after this runs, so the
      // CMD_PLAY went nowhere and the stream stayed paused. With auth on this
      // needed a still-valid hash to reach; with auth off, where there is no
      // hash to go stale, it is reached on every initial load. refs #4706
      this.started = true;
      this.streamCmdTimer = setInterval(this.streamCmdQuery.bind(this), statusRefreshTimeout);
      this.streamCommand(CMD_PLAY);
    } else {
      let src = zmAuth.applyTo(this.url_to_zms.replace(/mode=single/i, 'mode=jpeg'));
      if (-1 == src.search('connkey')) {
        /* Quit the previous zms before the connkey that addresses it is
         * replaced, exactly as the reload path in getStreamCmdResponse() does.
         * Nothing can reach that process afterwards, so one that missed its
         * SIGPIPE would sit in its stopped state forever. refs #4706
         */
        if (this.connKey) this.quitConnKey(this.connKey);
        this.streamCmdParms.connkey = this.statusCmdParms.connkey = this.connKey = this.genConnKey(); // The "connkey" needs to be replaced, because on the Watch page, when switching the player to ZMS, then to any other player, and then returning to ZMS, playback will not occur, because the socket="previous connkey" will be closed.
        src += '&connkey='+this.connKey;
      }
      if (-1 == src.search('scale=')) {
        src += '&scale='+this.scale;
      }
      if (-1 == src.search('mode=')) {
        src += '&mode=jpeg';
      }
      // Preserve maxfps from the PHP-rendered src if present
      if (-1 == src.search('maxfps=')) {
        const match = stream.src.match(/maxfps=([^&]+)/);
        if (match) {
          src += '&maxfps='+match[1];
        }
      }
      if (this.analyse_frames && -1 == src.search('analysis=')) {
        src += '&analysis=true';
      }
      if (stream.src != src) {
        //console.log("Setting src.src", stream.src, src);
        if (!streamSessionActive(this, playbackSessionId)) return;
        stream.src = '';
        stream.src = src;
        // This isn't a duplicate of the code above. It's intentional. However, upon closer testing, the similar line above may prove unnecessary.
        if (!streamSessionActive(this, playbackSessionId)) return;
      }
    } // end if paused or not
    if (!streamSessionActive(this, playbackSessionId)) return;
    if (!this.isActive) {
      this.kill();
      return;
    }

    this.started = true;
    this.handlerEventListener['killStream'] = this.streamListenerBind();
    this.activePlayer = 'zms';
    this.updateAnalyseBtn();
    this.stoppedPlayer = '';
    this.updateStreamInfo('ZMS MJPEG');
    hideAudioMotion(this.id);
  };

  this.selectPlayer = function(streamChannel, currentPlayer = null) {
    if (!currentPlayer) currentPlayer = this.player;
    if (!currentPlayer) currentPlayer = this.player = this.defaultPlayer;

    const countErrors = this.getCountStreamErrors(currentPlayer);
    if (countErrors > 0) console.debug(`${countErrors} playback errors found for player "${currentPlayer}"`);

    if ((currentPlayer && countErrors === 0) || (this.selectedPlayer && this.selectedPlayer === currentPlayer)) { // selectedPlayer pins only when it matches the active selection
      if (this.Go2RTCEnabled && (-1 !== currentPlayer.indexOf('go2rtc'))) {
        this.select_go2rtc(streamChannel);
      } else if (this.janusEnabled && (-1 !== currentPlayer.indexOf('janus')) && (streamChannel.toLowerCase().indexOf("primary") > -1 || currentView == 'montage' || currentView == 'zone') && this.selectedPlayer !== 'go2rtc') { // To avoid confusion, since Janus can only work with the first channel & selectedPlayer !== "Go2RTC Auto"
        this.select_janus(streamChannel);
      } else if (this.RTSP2WebEnabled && (-1 !== currentPlayer.indexOf('rtsp2web')) && this.selectedPlayer !== 'go2rtc') {
        this.select_rtsp2web(streamChannel);
      } else if (-1 !== currentPlayer.indexOf('zms')) {
        this.select_zms();
      } else if (-1 !== currentPlayer.indexOf('default')) {
        this.selectNextPlayer(currentPlayer);
      } else {
        this.selectNextPlayer(currentPlayer);
      }
    } else {
      this.selectNextPlayer(currentPlayer);
    }
  };

  this.selectNextPlayer = function(currentPlayer = null) {
    if (!this.isActive) {
      this.kill();
      return;
    }

    if (this.defaultPlayer == this.player) {
      // This means we need to start the bypass from the beginning, since we started playback from the default player, which may be in the middle of the list.
      currentPlayer = this.playerPriority[1]['name'];
    } else if (!currentPlayer) {
      currentPlayer = this.defaultPlayer;
    }

    const switchTo = (name) => {
      if (name.indexOf('go2rtc') !== 0) warnGo2rtcUnreachable(this);
      this.player = name;
      this.restart(this.currentChannelStream);
    };

    let foundNextPlayer = false;
    for (const key in this.playerPriority) {
      if (-1 !== currentPlayer.indexOf(this.playerPriority[key]['name'])) {
        // The current player was found in the "this.playerPriority" object.
        const keys = Object.keys(this.playerPriority).map(Number).sort((a, b) => a - b);
        let idx = keys.indexOf(parseInt(key, 10));
        while (idx !== -1 && idx + 1 < keys.length) {
          const nextKey = keys[++idx];
          const nextName = this.playerPriority[nextKey]['name'];
          // Skip an unconfigured go2rtc here rather than letting select_go2rtc() alert:
          // this is the Auto path, so nobody chose go2rtc. A monitor or browser that
          // did choose it reaches select_go2rtc() directly and still gets the alert.
          if (nextName.indexOf('go2rtc') !== -1 && (!this.Go2RTCEnabled || !ZM_GO2RTC_PATH)) continue;
          if (nextName.indexOf('rtsp2web') !== -1 && !this.RTSP2WebEnabled) continue;
          if (nextName.indexOf('janus') !== -1 && !this.janusEnabled) continue;
          if (this.selectedPlayer === 'go2rtc' && nextName.indexOf('go2rtc') === -1 && nextName.indexOf('zms') === -1 ) continue;
          if (parseInt(this.playerPriority[nextKey]['countErrors'], 10) === 0) {
            switchTo(nextName);
            foundNextPlayer = true;
            return;
          }
        }

        // We're already on the last player, but ZMS could theoretically still have errors. This is necessary to avoid loops.
        if (this.player === 'zms' || currentPlayer.indexOf('zms') !== -1) {
          console.error("All players failed. Stop restart loop", currentPlayer);
          this.fatalError = true;
          this.starting = false; // Otherwise start() is ignored and Play can never retry.
          return;
        }

        switchTo('zms');
        foundNextPlayer = true;
        return;
      }
    }
    if (!foundNextPlayer) {
      switchTo('zms');
    }
  };

  this.streamErrorRegistration = function(fatal = false) {
    const currentPlayer = this.player;
    if (currentPlayer.indexOf('go2rtc') === 0) warnGo2rtcHostMismatch();
    // Go2RTC Auto is plain 'go2rtc' until a mode reports itself, and no name
    // below is contained in it. Count the error against every go2rtc mode, or
    // a failure before the mode is known never reaches the limit.
    if (currentPlayer === 'go2rtc') {
      for (const key in this.playerPriority) {
        if (this.playerPriority[key]['name'].indexOf('go2rtc') === 0) {
          this.playerPriority[key]['countErrors'] = parseInt(this.playerPriority[key]['countErrors'], 10) + (fatal ? this.limitCountErrors : 1);
        }
      }
      return;
    }
    for (const key in this.playerPriority) {
      if (-1 !== currentPlayer.indexOf(this.playerPriority[key]['name'])) {
        this.playerPriority[key]['countErrors'] = parseInt(this.playerPriority[key]['countErrors'], 10) + (fatal ? this.limitCountErrors : 1);
        break;
      }
    }
  };

  this.getCountStreamErrors = function(player) {
    if (!player) return 0;
    let countErrors = 0;
    if (player === 'go2rtc') {
      for (const key in this.playerPriority) {
        if (this.playerPriority[key]['name'].indexOf('go2rtc') === 0) {
          countErrors = Math.max(countErrors, parseInt(this.playerPriority[key]['countErrors'], 10));
        }
      }
      return countErrors;
    }
    for (const key in this.playerPriority) {
      if (-1 !== player.indexOf(this.playerPriority[key]['name'])) {
        countErrors = parseInt(this.playerPriority[key]['countErrors'], 10);
        break;
      }
    }
    return countErrors;
  };

  this.resetCountStreamErrors = function(player) {
    if (!player) return;
    // activePlayer is plain 'go2rtc' for every go2rtc mode, and no name below is contained in it.
    if (player === 'go2rtc') {
      for (const key in this.playerPriority) {
        if (this.playerPriority[key]['name'].indexOf('go2rtc') === 0) this.playerPriority[key]['countErrors'] = 0;
      }
      return;
    }
    for (const key in this.playerPriority) {
      if (-1 !== player.indexOf(this.playerPriority[key]['name'])) {
        this.playerPriority[key]['countErrors'] = 0;
        break;
      }
    }
  };
} // end class MonitorStream

/* +++ Janus */
async function attachVideo(monitorStream) {
  const id = parseInt(monitorStream.id);
  const pin = monitorStream.janusPin;
  const janus = monitorStream.janus;
  if (!janus || !('isConnected' in janus)) {
    console.log(`The Janus object for the camera with ID=${id} does not exist.`);
    return;
  }
  await waitUntil(() => (janus && ('isConnected' in janus)) ? janus.isConnected() : true );
  if (!janus || !('isConnected' in janus)) { // Janus may crash while waiting for a connection due to network problems.
    console.log(`The Janus object for the camera with ID=${id} does not exist.`);
    return;
  }

  janus.attach({
    plugin: "janus.plugin.streaming",
    opaqueId: "streamingtest-"+Janus.randomString(12),
    success: function(pluginHandle) {
      streaming[id] = pluginHandle;
      const body = {"request": "watch", "id": id, "pin": pin};
      streaming[id].send({"message": body});
    },
    error: function(error) {
      Janus.error("  -- Error attaching plugin... ", error);
    },
    onmessage: function(msg, jsep) {
      Janus.debug(" ::: Got a message :::");
      Janus.debug(msg);
      var result = msg["result"];
      if (result !== null && result !== undefined) {
        if (result["status"] !== undefined && result["status"] !== null) {
          var status = result["status"];
          Janus.debug(status);
        }
      } else if (msg["error"] !== undefined && msg["error"] !== null) {
        return;
      }
      if (jsep !== undefined && jsep !== null) {
        Janus.debug("Handling SDP as well...");
        Janus.debug(jsep);
        if (navigator.userAgent.toLowerCase().indexOf('firefox') > -1) {
          if (jsep["sdp"].includes("420029")) {
            jsep["sdp"] = jsep["sdp"].replace("420029", "42e01f");
          } else if (jsep["sdp"].includes("4d002a")) {
            jsep["sdp"] = jsep["sdp"].replace("4d002a", "4de02a");
          }
        }
        // Offer from the plugin, let's answer
        streaming[id].createAnswer({
          jsep: jsep,
          // We want recvonly audio/video and, if negotiated, datachannels
          media: {audioSend: false, videoSend: false, data: true},
          success: function(jsep) {
            Janus.debug("Got SDP!");
            Janus.debug(jsep);
            var body = {"request": "start"};
            streaming[id].send({"message": body, "jsep": jsep});
          },
          error: function(error) {
            Janus.error("WebRTC error:", error);
          }
        });
      }
    }, //onmessage function
    onremotestream: function(ourstream) {
      if (monitorStream.started) {
        Janus.debug(" ::: Got a remote stream :::");
        Janus.debug(ourstream);
        if (ourstream.active) {
          Janus.attachMediaStream(document.getElementById("liveStream" + id), ourstream);
        } else {
          Janus.debug("Janus stream is not active. Restart.");
          monitorStream.streamErrorRegistration();
          monitorStream.restart(monitorStream.currentChannelStream);
        }
        monitorStream.updateStreamInfo('', ''); //JANUS
        monitorStream.resetCountStreamErrors(monitorStream.activePlayer);
        //getTracksFromStream(monitorStream); //JANUS
      }
    },
    onremotetrack: function(track, mid, on) {
      Janus.debug(" ::: Got a remote track :::");
      Janus.debug(track);
      if (track.kind ==="audio") {
        const stream = new MediaStream();
        stream.addTrack(track.clone());
        if (document.getElementById("liveAudio" + id) == null) {
          const audioElement = document.createElement('audio');
          audioElement.setAttribute("id", "liveAudio" + id);
          audioElement.controls = true;
          document.getElementById("imageFeed" + id).append(audioElement);
        }
        Janus.attachMediaStream(document.getElementById("liveAudio" + id), stream);
      } else {
        const stream = new MediaStream();
        stream.addTrack(track.clone());
        Janus.attachMediaStream(document.getElementById("liveStream" + id), stream);
      }
    }
  }); // janus.attach
} //function attachVideo
/* --- Janus */

/* +++ What is this ? */
/* https://github.com/ZoneMinder/zoneminder/commit/a26a2e8020ca910043bc4a8c7e61fb623ba8bc4a */
async function get_PeerConnection(media, videoEl) {
  const pc = new RTCPeerConnection({
    bundlePolicy: 'max-bundle',
    iceServers: [{urls: 'stun:stun.l.google.com:19302'}],
    sdpSemantics: 'unified-plan', // important for Chromecast 1
  });

  const localTracks = [];
  /*
  if (/camera|microphone/.test(media)) {
    const tracks = await getMediaTracks('user', {
      video: media.indexOf('camera') >= 0,
      audio: media.indexOf('microphone') >= 0,
    });
    tracks.forEach(track => {
      pc.addTransceiver(track, {direction: 'sendonly'});
      if (track.kind === 'video') localTracks.push(track);
    });
  }
*/

  if (media.indexOf('display') >= 0) {
    const tracks = await getMediaTracks('display', {
      video: true,
      audio: media.indexOf('speaker') >= 0,
    });
    tracks.forEach((track) => {
      pc.addTransceiver(track, {direction: 'sendonly'});
      if (track.kind === 'video') localTracks.push(track);
    });
  }

  if (/video|audio/.test(media)) {
    const tracks = ['video', 'audio']
        .filter((kind) => media.indexOf(kind) >= 0)
        .map((kind) => pc.addTransceiver(kind, {direction: 'recvonly'}).receiver.track);
    console.log('localtracks', tracks);
    localTracks.push(...tracks);
  }

  videoEl.srcObject = new MediaStream(localTracks);

  return pc;
}

async function getMediaTracks(media, constraints) {
  try {
    const stream = media === 'user' ?
      await navigator.mediaDevices.getUserMedia(constraints) :
      await navigator.mediaDevices.getDisplayMedia(constraints);
    return stream.getTracks();
  } catch (e) {
    console.warn(e);
    return [];
  }
}
/* --- What is this ? */

function startRTSP2WebPlay(videoEl, url, stream) {
  if (typeof RTCPeerConnection !== 'function') {
    const msg = `Your browser does not support 'RTCPeerConnection'. Monitor '${stream.name}' ID=${stream.id} not started.`;
    console.log(msg);
    stream.getElement().before(document.createTextNode(msg));
    stream.RTSP2WebType = null; // Avoid repeated restarts. IgorA100: This is likely no longer required, as RTSP2WebType is used only for displaying the type.
    return;
  }
  const playbackSessionId = stream.playbackSessionId;
  stream.updateStreamInfo('', 'loading');

  if (stream.webrtc) {
    stream.webrtc.close();
    stream.webrtc = null;
  }

  const mediaStream = new MediaStream();
  videoEl.srcObject = mediaStream;
  stream.webrtc = new RTCPeerConnection({
    iceServers: [{urls: ['stun:stun.l.google.com:19302']}],
    sdpSemantics: 'unified-plan'
  });

  /* It doesn't work yet
  stream.webrtc.ondatachannel = function(event) {
    console.log('onDataChannel trigger:', event.channel);
    event.channel.onopen = () => console.log(`Data channel is open`);
    event.channel.onmessage = (event) => console.log('Event data:', event.data);
  };
  */

  stream.webrtc.oniceconnectionstatechange = function(event) {
    console.log('iceServer changed state to: ', '"', event.currentTarget.connectionState, '"');
  };

  stream.webrtc.onnegotiationneeded = async function handleNegotiationNeeded() {
    if (!streamSessionActive(stream, playbackSessionId)) return;

    const offer = await stream.webrtc.createOffer({
      //iceRestart:true,
      offerToReceiveAudio: true,
      offerToReceiveVideo: true
    });
    if (!streamSessionActive(stream, playbackSessionId)) return;
    if (stream.webrtc.sctp && stream.webrtc.sctp.state != 'open') return;

    await stream.webrtc.setLocalDescription(offer);
    //console.log(stream.webrtc.localDescription.sdp);
    if (!streamSessionActive(stream, playbackSessionId)) return;

    $j.ajax({
      url: url,
      method: 'POST',
      data: {data: btoa(stream.webrtc.localDescription.sdp)},
      success: function(response) {
        if (!streamSessionActive(stream, playbackSessionId)) return;
        if ((stream.webrtc && 'sctp' in stream.webrtc && stream.webrtc.sctp) && stream.webrtc.sctp.state != 'stable') {
          try {
            stream.webrtc.setRemoteDescription(new RTCSessionDescription({
              type: 'answer',
              sdp: atob(response)
            }));
          } catch (e) {
            console.warn(e);
          }
        }
      },
      error: function(xhr, status, error) {
        if (!streamSessionActive(stream, playbackSessionId)) return;
        console.warn('RTSP2Web_webrtc Error request localDescription:', error, xhr.responseText);
        stream.updateStreamInfo('', 'Error'); //WEBRTC
        stream.streamErrorRegistration();
        stream.restart(stream.currentChannelStream);
      },
      complete: function() {
        //console.log('Request localDescription completed.');
      }
    });
  };

  stream.webrtc.onsignalingstatechange = async function signalingstatechange() {
    if (!streamSessionActive(stream, playbackSessionId)) return;

    switch (stream.webrtc.signalingState) {
      case 'have-local-offer':
        //console.log("webrtc.onsignalingstatechange (connectionState): ", stream.webrtc.connectionState);
        break;
      case 'stable':
        /*
        * There is no ongoing exchange of offer and answer underway.
        * This may mean that the RTCPeerConnection object is new, in which case both the localDescription and remoteDescription are null;
        * it may also mean that negotiation is complete and a connection has been established.
        */
        break;
      case 'closed':
        /*
         * The RTCPeerConnection has been closed.
         */
        break;
      default:
        console.log(`unhandled signalingState is ${stream.webrtc.signalingState}`);
        break;
    }
  };

  stream.webrtc.ontrack = function ontrack(event) {
    if (!streamSessionActive(stream, playbackSessionId)) return;

    console.log(event.track.kind + ' track is delivered');
    mediaStream.addTrack(event.track);
  };

  const webrtcSendChannel = stream.webrtc.createDataChannel('rtsptowebSendChannel');
  webrtcSendChannel.onopen = (event) => {
    if (!streamSessionActive(stream, playbackSessionId)) return;

    stream.updateStreamInfo('', ''); //WEBRTC
    //getTracksFromStream(stream); //WEBRTC
    console.log(`${webrtcSendChannel.label} for camera ID=${stream.id} has opened`);
    webrtcSendChannel.send('ping');
  };
  webrtcSendChannel.onclose = (_event) => {
    if (!streamSessionActive(stream, playbackSessionId)) return;

    if (stream.started) {
      console.warn(`UNSCHEDULED CLOSE ${webrtcSendChannel.label} for camera ID=${stream.id}. We execute "stream.restart"`);
      stream.streamErrorRegistration();
      stream.restart(stream.currentChannelStream);
    } else {
      console.log(`${webrtcSendChannel.label} for camera ID=${stream.id} has closed`);
    }
  };
  webrtcSendChannel.onmessage = (event) => console.log(event.data);
}

function streamListener(stream) {
  return manageEventListener.addEventListener(window, 'beforeunload', function() {
    console.log('streamListener');
    stream.kill();
  }, {capture: false});
}

function mseListenerSourceopen(context, videoEl, url) {
  const playbackSessionId = context.playbackSessionId;
  context.wsMSE = new WebSocket(url);
  context.wsMSE.binaryType = 'arraybuffer';

  context.wsMSE.onopen = function(event) {
    if (!streamSessionActive(context, playbackSessionId)) return;
    console.log(`Connect to WebSocket MSE for a video object ID=${context.id}`);
  };
  context.wsMSE.onclose = (event) => {
    if (!streamSessionActive(context, playbackSessionId)) return;
    context.clearWebSocket();
    console.log(`${dateTimeToISOLocal(new Date())} WebSocket MSE CLOSED for a video object ID=${context.id}.`);
  };
  context.wsMSE.onerror = function(event) {
    if (!streamSessionActive(context, playbackSessionId)) return;
    // Firefox will display error 1006 when closing the socket. There's likely a problem with RTSP2Web.
    console.warn(`${dateTimeToISOLocal(new Date())} WebSocket MSE ERROR for a video object ID=${context.id} [stream status: ${(context.started) ? "started" : "stopped"}]:`, event);
    if (context.started) {
      context.streamErrorRegistration();
      context.restart(context.currentChannelStream);
    }
  };
  context.wsMSE.onmessage = function(event) {
    if (!streamSessionActive(context, playbackSessionId)) return;
    if (!context.mse || (context.mse && context.mse.readyState !== "open")) return;
    const data = new Uint8Array(event.data);
    if (data[0] === 9) {
      let mimeCodec;
      const decodedArr = data.slice(1);
      if (window.TextDecoder) {
        mimeCodec = new TextDecoder('utf-8').decode(decodedArr);
      } else {
        console.log("Browser too old. Doesn't support TextDecoder");
      }

      if (MediaSource.isTypeSupported('video/mp4; codecs="' + mimeCodec + '"')) {
        console.log(`WebSocket MSE for a video object ID=${context.id} codec used: ${mimeCodec}`);
      } else {
        const msg = `WebSocket MSE for a video object ID=${context.id} codec '${mimeCodec}' not supported. Monitor '${context.name}' ID=${context.id} not starting.`;
        console.warn(msg);
        context.showText(msg);
        context.RTSP2WebType = null; // Avoid repeated restarts. IgorA100: This is likely no longer required, as RTSP2WebType is used only for displaying the type.
        context.streamErrorRegistration(true);
        if (context.selectedPlayer) {
          context.stop();
        } else {
          // Restart for select next player only for "Auto" mode
          context.restart(context.currentChannelStream);
        }
        return;
      }

      context.mseSourceBuffer = context.mse.addSourceBuffer('video/mp4; codecs="' + mimeCodec + '"');
      context.mseSourceBuffer.mode = 'segments';
      context.mseSourceBufferListenerUpdateendBind = pushMsePacket.bind(null, videoEl, context);
      context.mseSourceBuffer.addEventListener('updateend', context.mseSourceBufferListenerUpdateendBind);
    } else {
      readMsePacket(event.data, videoEl, context);
    }
  };
}

function startMsePlay(context, videoEl, url) {
  const playbackSessionId = context.playbackSessionId;
  console.log(`startMsePlay for monitor with ID=${context.id}`);
  var startPermitted = true;
  if (!context.MSEBufferCleared) {
    startPermitted = false;
  }
  if (context.wsMSE && context.wsMSE.readyState === WebSocket.OPEN) {
    startPermitted = false;
    context.closeWebSocket();
  } else if (context.wsMSE && context.wsMSE.readyState === WebSocket.CONNECTING) {
    startPermitted = false;
  }

  if (startPermitted) {
    clearTimeout(context.waitingStart);
  } else {
    context.waitingStart = setTimeout(function(_context) {
      if (!streamSessionActive(_context, playbackSessionId)) return;
      if (_context.started) startMsePlay(_context, videoEl, url);
    }, 100, context);
    return;
  }

  context.mse = new MediaSource();
  videoEl.onplay = (event) => {
    if (!streamSessionActive(context, playbackSessionId)) return;
    context.mseWaitingErrorReset = setTimeout(function(self) {
      // If the video is in H.265, the browser may start playing (even if it doesn't support H.265) and an error may immediately appear.
      // You need to wait a bit before resetting the error. This will allow for more accurate error counting.
      if (!streamSessionActive(context, playbackSessionId)) return;
      self.updateStreamInfo('', ''); //MSE
      self.resetCountStreamErrors(context.activePlayer);
    }, 500, context);
    //getTracksFromStream(context); //MSE
    context.streamStartTime = (Date.now() / 1000).toFixed(2);
    if (videoEl.buffered.length > 0 && videoEl.currentTime < videoEl.buffered.end(videoEl.buffered.length - 1) - 0.1) {
      //For example, after a pause you press Play, you need to adjust the time.
      console.debug(`${dateTimeToISOLocal(new Date())} WebSocket MSE adjusting currentTime for a video object ID=${context.id} Lag='${(videoEl.buffered.end(videoEl.buffered.length - 1) - videoEl.currentTime).toFixed(2)}sec.`);
      videoEl.currentTime = videoEl.buffered.end(videoEl.buffered.length - 1) - 0.1;
    }
  };
  videoEl.addEventListener('listener_pause', () => {
    /* Temporarily not in use */
  });
  context.mseListenerSourceopenBind = mseListenerSourceopen.bind(null, context, videoEl, url);
  context.mse.addEventListener('sourceopen', context.mseListenerSourceopenBind);

  // Older browsers may not have srcObject
  if ('srcObject' in videoEl) {
    try {
      //fileInfo (type) required by safari, but not by chrome..
      videoEl.srcObject = context.mse;
    } catch (err) {
      if (err.name != "TypeError") {
        throw err;
      }
      // Even if they do, they may only support MediaStream
      videoEl.src = window.URL.createObjectURL(context.mse);
    }
  } else {
    videoEl.src = window.URL.createObjectURL(context.mse);
  }
  $j('#delay'+context.id).removeClass('hidden');

  // This is necessary if the browser doesn't allow automatic playback with sound.
  const self = context;
  videoEl.play().then(() => {
    console.debug("RTSP2Web type MSE started playing the video stream successfully.");
  })
      .catch((er) => {
        if (!streamSessionActive(self, playbackSessionId)) return;
        if (er.name === 'NotAllowedError' && !videoEl.muted) {
          videoEl.muted = true;
          videoEl.play().then(() => {
            console.debug(self.activePlayer + " video player started playing after muting");
          })
              .catch((retryError) => {
                console.warn(retryError);
              });
        } else {
          console.warn(er);
        }
      });
}

function pushMsePacket(videoEl, context) {
  if (context != undefined && !context.mseSourceBuffer.updating) {
    if (context.mseQueue.length > 0) {
      const packet = context.mseQueue.shift();
      appendMseBuffer(packet, context);
    } else {
      context.mseStreamingStarted = false;
    }
  }
  /* This is not required yet, because we have our own algorithm for stopping the stream.
  if (videoEl.buffered != undefined && videoEl.buffered.length > 0) {
    if (typeof document.hidden !== 'undefined' && document.hidden) {
      // no sound, browser paused video without sound in background
      videoEl.currentTime = videoEl.buffered.end((videoEl.buffered.length - 1)) - 0.5;
    }
  }*/
}

function readMsePacket(packet, videoEl, context) {
  if (!context.started) {
    //Avoid race errors...
    return;
  }
  if (context.mseSourceBuffer) {
    if (!context.mseStreamingStarted) {
      appendMseBuffer(packet, context);
      context.mseStreamingStarted = true;
      return;
    }
  } else {
    // An extremely rare situation, but quite possible. Mistakes should be avoided.
    console.log("Source buffer for MSE missing. Probably the stream was stopped while reading the next packet.");
    return;
  }

  context.mseQueue.push(packet);
  if (!context.mseSourceBuffer.updating) {
    pushMsePacket(videoEl, context);
  }
}

function appendMseBuffer(packet, context) {
  try {
    /*
    You may receive the error "The SourceBuffer is full, and cannot free space to append additional buffers"
    Browsers do not report the maximum allowed buffer length and do not always clear it correctly in time, especially when there are network problems and key frames are lost during a UDP connection. An error may also appear when the client's CPU load is more than 99%
    https://developer.chrome.com/blog/quotaexceedederror
    https://stackoverflow.com/questions/53309874/sourcebuffer-removestart-end-removes-whole-buffered-timerange-how-to-handle
    https://stackoverflow.com/questions/50333767/html5-video-streaming-video-with-blob-urls/50354182#50354182
    */
    context.mseSourceBuffer.appendBuffer(packet);
  } catch (e) {
    // We could get the current length of the buffer and trim it, but that's not entirely straightforward, so let's not overcomplicate the code.
    if (e.name === 'QuotaExceededError') {
      const videoEl = document.getElementById("liveStream" + context.id);
      let secondsInBuffer = 0;
      if (videoEl.buffered != undefined && videoEl.buffered.length > 0) {
        secondsInBuffer = (videoEl.buffered.end(videoEl.buffered.length - 1) - videoEl.buffered.start(videoEl.buffered.length - 1)).toFixed(2);
      }
      console.warn(`${dateTimeToISOLocal(new Date())} Restarting stream due to an error adding data to the buffer '${secondsInBuffer}'sec., and length = ${videoEl.buffered.length} for ID=${context.id}`, e);
    } else {
      console.warn(`${dateTimeToISOLocal(new Date())} Error adding buffer to ID=${context.id}.`, e);
      //throw e;
    }
    // The client's browser needs to rest 1000ms.
    context.streamErrorRegistration();
    context.restart(context.currentChannelStream, 1000);
  }
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = {streamErrorIsFatal};
}
