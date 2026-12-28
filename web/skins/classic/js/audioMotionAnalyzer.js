/*
* Support https://audiomotion.dev/#/
* IgorA100 2026
*/

"use strict";
window.SUPPORTED_AUDIO_MOTION_ANALYZER_VERSION = '4.5.4';

var AudioMotionAnalyzer = null;

function checkAudioMotionEnabled() {
  return (typeof AUDIO_MOTION_ENABLED !== 'undefined' && AUDIO_MOTION_ENABLED === 'true');
}

if (checkAudioMotionEnabled() && typeof AUDIO_MOTION_MODULE_URL === 'string' && AUDIO_MOTION_MODULE_URL) {
  import(new URL(AUDIO_MOTION_MODULE_URL, document.baseURI).href).then((module) => {
    // The ES module in the upstream src/ directory exports the class both by
    // name and as its default. The UMD bundle from dist/ has no ES exports at
    // all and assigns window.AudioMotionAnalyzer instead, so accept all three.
    AudioMotionAnalyzer = module.AudioMotionAnalyzer || module.default || window.AudioMotionAnalyzer;
    if (!AudioMotionAnalyzer) {
      throw new Error('audioMotion-analyzer.js exports no AudioMotionAnalyzer class');
    }
    window.CURRENT_AUDIO_MOTION_ANALYZER_VERSION = AudioMotionAnalyzer.version;
  }).catch((error) => {
    console.error('Failed to load audioMotion-analyzer module:', error);
    window.CURRENT_AUDIO_MOTION_ANALYZER_VERSION = "LoadFailed";
  });
} else {
  window.CURRENT_AUDIO_MOTION_ANALYZER_VERSION = "NotInstalled";
}
//import {AudioMotionAnalyzer} from '../assets/audioMotion-analyzer/src/audioMotion-analyzer.js';

export class _AudioMotionAnalyzer extends HTMLElement {
  constructor() {
    super();
    this.audioMotion = null; // AudioMotionAnalyzer object
    this.initCompleted = false;
    if (currentView == 'watch' || currentView == 'event') {
      this.maxFPS = 30;
      this.loRes = false;
    } else {
      this.maxFPS = 5; // We'll limit the processing speed, as this affects the client's CPU load.
      this.loRes = true;
    }
    this.mid = stringToNumber(this.id);
    this.gainNode = null; // This is required for controlling the signal level, as we're using a separate stream. This is because when using WebRTC, we can't get the audio stream from <video>.
    [this.infoIsAudio, this.infoIsVideo] = [1, 2].map(() => document.createElement('i'));
    this.infoIsAudio.setAttribute('id', "ama_is-audio" + this.mid);
    this.infoIsAudio.setAttribute('class', 'material-icons md-18');
    this.infoIsAudio.innerText = 'music_off';
    this.infoIsVideo.setAttribute('id', "ama_is-video" + this.mid);
    this.infoIsVideo.setAttribute('class', 'material-icons md-18');
    this.infoIsVideo.innerText = 'videocam_off';
    this.handlerEventListener = {};
    this.currentPlayer = null; // The current player during initialization
    this.currentMediaStream = null; // The current MediaStream during initialization
    this.playbackSessionId = null;
    this.mediaStreamSource = null;
    window.audioMotionCtx ??= new AudioContext();

    this.hide();
  }

  connectedCallback() {
    //console.log('connectedCallback');
  }

  disconnectedCallback() {
    //console.log('disconnectedCallback');
  }

  hide = function() {
    this.classList.add('hidden');
  };

  show = function() {
    this.classList.remove('hidden');
  };

  changeIconIsAudio = function(mode) {
    const info = this.getInfoBlock();
    if (info) {
      let isAudio = info.querySelector("#ama_is-audio" + this.mid);
      if (!isAudio) {
        info.appendChild(this.infoIsAudio);
        isAudio = info.querySelector("#ama_is-audio" + this.mid);
      }
      if (isAudio) isAudio.innerHTML = (mode == 'off') ? 'music_off' : 'music_note';
    }
  };

  changeIconIsVideo = function(mode) {
    const info = this.getInfoBlock();
    if (info) {
      let isVideo = info.querySelector("#ama_is-video" + this.mid);
      if (!isVideo) {
        info.appendChild(this.infoIsVideo);
        isVideo = info.querySelector("#ama_is-video" + this.mid);
      }
      if (isVideo) isVideo.innerHTML = (mode == 'off') ? 'videocam_off' : 'videocam';
    }
  };

  init = async function() {
    //console.trace("<<<<<RUN_INIT>>>", this.mid, "--", this.id, this.audioMotion);
    const streamPlayer = this.getActivePlayer();
    const monitorStream = getMonitorStream(this.mid);
    const mediaStream = monitorStream.mediaStream;
    const audioTrack = monitorStream.audioTrack;
    if (!audioTrack) {
      console.log(`AudioMotion will not be started for monitor ID=${this.mid} because no audioTrack is available.`);
      return;
    }
    this.playbackSessionId = monitorStream.playbackSessionId;

    if (this.currentPlayer !== null && streamPlayer === this.currentPlayer && this.currentMediaStream !== null && mediaStream.id === this.currentMediaStream.id) {
      if (this.audioMotion && this.gainNode && mediaStream && mediaStream.active && audioTrack && !this.audioMotion.isOn) {
        this.audioMotion.start();
        return;
      } else {
        console.log(`AudioMotion reinitialization for the same player "${streamPlayer}" is not allowed for monitor ID=${this.mid}`);
        return;
      }
    }
    if (this.initCompleted && !this.audioMotion) {
      console.log(`AudioMotion reinitialization is not allowed for monitor ID=${this.mid}, because the previous initialization is not yet complete.`);
      return;
    }

    this.initCompleted = true;

    if (this.audioMotion) {
      this.destroy();
    }
    this.currentPlayer = streamPlayer;
    this.currentMediaStream = monitorStream.mediaStream;
    this.changeIconIsVideo('off');
    this.changeIconIsAudio('off');
    this.createMotionAnalyzer();
  }; // END init = function()

  stop = function(force = true) {
    if (this.audioMotion) {
      this.audioMotion.stop();
      this.disconnectMediaStreamSource();
      this.initCompleted = false;
      this.currentPlayer = this.currentMediaStream = null;
      this.changeIconIsAudio('off');
      this.changeIconIsVideo('off');
      manageEventListener.removeEventListener(this.handlerEventListener['volumechange']);
    }
  }; // END stop = function() {

  pause = function() {
    if (this.audioMotion && this.audioMotion.isOn) {
      this.audioMotion.stop();
    }
  };

  start = function() {
    if (this.audioMotion && this.audioMotion.isOn) return;
    const monitorStream = getMonitorStream(this.mid);
    const mediaStream = monitorStream.mediaStream;
    const audioTrack = monitorStream.audioTrack;
    if (this.audioMotion && this.gainNode && mediaStream && mediaStream.active && audioTrack) {
      this.audioMotion.start();
    } else {
      this.init();
    }
  };

  createMotionAnalyzer = function() {
    const mid = this.mid;
    const monitorStream = getMonitorStream(mid);
    if (!monitorStream) {
      console.warn(`Audio visualization. Stream for monitor ID=${mid} not found.`);
      this.initCompleted = false;
      return;
    }
    if (monitorStream.started === false) {
      console.warn(`Audio visualization. Stream for monitor ID=${mid} not started.`);
      this.initCompleted = false;
      return;
    }
    const audioVisualization = document.getElementById(`audioVisualization${mid}`);
    if (!audioVisualization) {
      console.warn(`Audio visualization object for monitor ID=${mid} not found.`);
      this.initCompleted = false;
      return;
    }
    const canvas = audioVisualization.querySelector('canvas');
    if (!canvas) {
      console.warn(`Audio visualization canvas for monitor ID=${mid} not found.`);
      this.initCompleted = false;
      return;
    }
    canvas.classList.remove('hidden-shift');

    this.audioMotion = new AudioMotionAnalyzer(
        audioVisualization,
        {
          // We will pass our own AudioContext and not trust the audioMotion-analyzer plugin,
          // since it only needs to be created once during initialization.
          // Otherwise, there may be sound issues, for example, in Chromium
          audioCtx: window.audioMotionCtx,
          //source: audioEl, // main audio source is the HTML <audio> element .webrtc - не работает пока.
          //width: 100%,
          canvas: canvas,
          height: 80,
          mode: 2, // This has little impact on performance. The lower the number, the larger the number of bars.
          maxFPS: this.maxFPS,
          loRes: this.loRes, //https://github.com/hvianna/audioMotion-analyzer?tab=readme-ov-file#lores-boolean
          fftSize: 4096, // It has almost no impact on performance. The lower this number, the worse the frequency analysis; at 32, almost all the bars are identical... Optimally, 1024 or more
          alphaBars: true,
          noteLabels: false, // It's not really necessary.
          showScaleX: false, // Removes frequency signatures.
          showScaleY: false,
          overlay: true, // Makes the background transparent.
          bgAlpha: .9, // Background transparency only works with overlay: true.
          ansiBands: true,
          barSpace: .5,
          //channelLayout: 'single',
          channelLayout: 'dual-combined',
          colorMode: 'gradient',
          frequencyScale: 'log',
          gradient: 'classic',
          //ledBars: true,
          //connectSpeakers: false, // Defaults to TRUE
          lumiBars: false,
          maxFreq: 5000,
          minFreq: 125,
          //maxDecibels: -15, // Def = -25
          //minDecibels: -75, // Def = -85
          mirror: 0,
          radial: false,
          //reflexFit: true,
          //reflexRatio: .1,
          //reflexAlpha: .25,
          //reflexBright: 1,
          //linearAmplitude: true,
          linearAmplitude: false,
          //linearBoost: 4, // 4 is the optimal mid-range value, approximately the same as with "linearAmplitude" disabled. Only works when linearAmplitude: true
          showBgColor: true,
          showPeaks: true,
          trueLeds: true
        }
    );
    monitorStream.audioMotion = this;

    this.audioMotion.registerGradient( 'myGradient', {
      bgColor: '#34495e', // background color (optional) - defaults to '#111'
      dir: 'w', // add this property to create a horizontal gradient (optional)
      colorStops: [ // list your gradient colors in this array (at least one color is required)
        'hsl( 0, 100%, 50% )', // colors can be defined in any valid CSS format
        {color: 'yellow', pos: .6}, // in an object, use `pos` to adjust the offset (0 to 1) of a colorStop
        {color: '#0f0', level: .5} // use `level` to set the max bar amplitude (0 to 1) to use this color
      ]
    });
    this.audioMotion.setOptions({gradient: "myGradient"});

    if (monitorStream.audioTrack) {
      this.connectToMediaStreamSource();
      // Waiting for canvas to be drawn or stream error
      waitUntil(() => this.waitReadiness()); // TODO We have an observer on the Montage page and that should be enough, I guess... But there is no observer on the "canvas" on the Watch & Event page.
    }

    this.controlMediaStream();
  }; // END createMotionAnalyzer = function()

  destroy = function() {
    if (this.audioMotion) {
      this.stop();
      this.audioMotion.destroy();
      this.audioMotion = null;
      const canvas = document.querySelector(`#audioVisualization${this.mid} canvas`);
      if (canvas) canvas.classList.add('hidden-shift');
    }
  }; // END destroy = function()

  getInfoBlock = function() {
    let info = document.querySelector('[id ^= "monitorStatus'+this.mid+'"] .stream-info-status-track'); // Watch&Montage page
    if (!info) info = document.querySelector('[id ^= "wrapperEventVideo"] .stream-info-status-track'); // Event page
    return info;
  };

  controlMediaStream = function() {
    const monitorStream = getMonitorStream(this.mid);
    if (!monitorStream.mediaStream) return;

    if (monitorStream.videoTrack) {
      this.changeIconIsVideo('on');
    } else {
      this.changeIconIsVideo('off');
    }
    if (monitorStream.audioTrack) {
      this.changeIconIsAudio('on');
      this.show();
    } else {
      this.changeIconIsAudio('off');
      this.hide();
    }
  };

  connectToMediaStreamSource = async function() {
    if (!this.audioMotion) return;
    const audioEl = this.getMediaStreamSource();
    if (!audioEl) {
      console.log(`MediaStreamSource for monitor with ID=${this.mid} not found`);
      return;
    }

    const audioCtx = this.audioMotion.audioCtx;
    if (audioCtx.state !== 'running') {
      console.warn(`AudioContext for monitor ID=${this.mid} is in "${audioCtx.state}" state, resuming...`);
      try {
        await audioCtx.resume();
      } catch (err) {
        console.warn(`Failed to resume AudioContext for monitor ID=${this.mid}:`, err);
        return;
      }
      if (audioCtx.state !== 'running') {
        console.warn(`AudioContext for monitor ID=${this.mid} is still not running (state=${audioCtx.state}).`);
        return;
      }
    }

    const monitorStream = getMonitorStream(this.mid);
    const mediaStream = monitorStream.mediaStream;

    this.disconnectMediaStreamSource();
    if (this.gainNode) {
      this.gainNode.disconnect();
      this.gainNode = null;
    }

    if (!streamSessionActive(monitorStream, this.playbackSessionId)) {
      console.debug(`RACE [${this.playbackSessionId}] AudioMotion.connectToMediaStreamSource() for monitor ID=${this.mid} aborted`);
      return;
    }

    this.gainNode = audioCtx.createGain();

    this.handlerEventListener['volumechange'] = manageEventListener.addEventListener(audioEl, 'volumechange', this.listenerVolumechange.bind(null, this));

    if (audioEl.muted) {
      this.gainNode.gain.value = 0;
    } else {
      this.gainNode.gain.value = audioEl.volume;
    }

    this.mediaStreamSource = audioCtx.createMediaStreamSource(mediaStream);
    this.mediaStreamSource.connect(this.gainNode);
    this.audioMotion.connectInput(this.gainNode);
    //this.audioMotion.connectOutput(); // This will result in duplicate sound output.
  };

  disconnectMediaStreamSource = function() {
    if (this.audioMotion) {
      this.audioMotion.disconnectOutput();
      this.audioMotion.disconnectInput();
      if (this.mediaStreamSource) {
        this.mediaStreamSource.disconnect();
        this.mediaStreamSource = null;
      }
    }
  };

  monitorGridRedrawTrigger = function() {
    if (currentView == 'montage' && !changedMonitors.includes(this.mid)) {
      changedMonitors.push(this.mid);
    } else if (currentView == 'watch') {
      updateScale = true;
    } else if (currentView == 'event') {
      changeScale();
    }
  };

  waitReadiness = function() {
    let ready = false;
    const streamNode = this.getMediaStreamSource();
    if (streamNode) {
      const currentMode = streamNode.getAttribute('current-mode'); // This go2RTC indicates either "error" or MSE, RTC, etc.
      const h = (this.querySelector('canvas')) ? this.querySelector('canvas').getBoundingClientRect().height : 0;
      if ((currentMode && -1 !== currentMode.toLowerCase().indexOf('error')) || (this.audioMotion && h > 0)) {
        setTimeout(function(self) {
          self.monitorGridRedrawTrigger();
        }, 100, this);
        ready = true;
      }
    }
    return ready;
  };

  listenerVolumechange = function(_this, event) { // Adjust the visualization level according to the stream's volume level
    const audioCtx = _this.audioMotion.audioCtx;
    if (audioCtx && audioCtx.state !== 'running') {
      audioCtx.resume();
      _this.connectToMediaStreamSource();
    }

    if (event.target.muted === true) {
      _this.gainNode.gain.value = 0;
    } else {
      _this.gainNode.gain.value = event.target.volume;
    }
  };

  /**
   * Resolves the underlying HTML media element (<video>, <img>, or <video-stream>)
   * that provides audio/volume state (muted, volume, volumechange events) for this monitor.
   *
   * Algorithm:
   * 1. Delegates to the shared getAVStream(mid) helper when available so that hybrid views
   *    containing both a stopped #liveStream<mid> and an active #evtStream<mid> resolve
   *    the active media node instead of reading muted/volume state from the idle live element.
   * 2. Falls back to direct DOM lookups (#liveStream<mid> video -> #liveStream<mid> ->
   *    #videoFeedStream<mid> video) when skin.js helpers are not loaded.
   *
   * @return {HTMLElement|null}
   */
  getMediaStreamSource = function() {
    return (typeof getAVStream === 'function')
      ? getAVStream(this.mid)
      : (document.querySelector(`#liveStream${this.mid} video`) || document.getElementById('liveStream' + this.mid) || document.querySelector(`#videoFeedStream${this.mid} video`));
  };

  /**
   * Resolves the outer stream wrapper element (#liveStream<mid> or #videoFeedStream<mid>)
   * used to inspect player attributes (such as `current-mode`) for this monitor.
   *
   * Algorithm:
   * 1. Queries getMonitorStream(mid) to obtain the active stream context (either a
   *    MonitorStream instance or a #videoFeedStream<mid> DOM container) and unwraps
   *    `.element` when a MonitorStream instance is returned.
   * 2. Falls back to direct DOM lookups (#liveStream<mid> -> #videoFeedStream<mid>)
   *    if getMonitorStream() is unavailable or returns null.
   *
   * @return {HTMLElement|null}
   */
  getStreamSource = function() {
    const stream = (typeof getMonitorStream === 'function') ? getMonitorStream(this.mid) : null;
    return (stream && (stream.element || stream)) ||
      document.getElementById('liveStream' + this.mid) ||
      document.querySelector(`#videoFeedStream${this.mid}`);
  };

  getActivePlayer = function() {
    const monitorStream = getMonitorStream(this.mid);
    let currentPlayer = null;
    if (monitorStream) {
      const activePlayer = monitorStream.activePlayer || null;
      currentPlayer = activePlayer;
      if (activePlayer && activePlayer.toLowerCase().indexOf('go2rtc') > -1) { // There will be no active player on the Event page.
        const currentMode = this.getStreamSource().getAttribute('current-mode');
        if (currentMode) currentPlayer = activePlayer + "_" + currentMode;
      }
    }
    return currentPlayer;
  };
} // END CLASS

if (checkAudioMotionEnabled()) customElements.define('audio-motion', _AudioMotionAnalyzer);
