'use strict';

// Regression tests for PR #9115: getTracksFromStream() must work without
// relying on hardcoded view names, supporting both MonitorStream-like objects
// (with getElement()) and DOM player wrappers exposing only querySelector().

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    process.argv[2] ||
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');

let passed = 0;
let failed = 0;
function test(name, fn) {
  try {
    const result = fn();
    if (result && typeof result.then === 'function') {
      return result.then(() => {
        console.log('  ok ' + name);
        passed++;
      }).catch((e) => {
        console.error('  FAIL ' + name);
        console.error('    ' + (e.stack || e.message));
        failed++;
      });
    }
    console.log('  ok ' + name);
    passed++;
  } catch (e) {
    console.error('  FAIL ' + name);
    console.error('    ' + (e.stack || e.message));
    failed++;
  }
  return Promise.resolve();
}

function makeElement(id) {
  const classes = new Set();
  return {
    id,
    classList: {
      add: (name) => classes.add(name),
      remove: (name) => classes.delete(name),
      contains: (name) => classes.has(name),
      toggle: (name, force) => {
        const on = (force === undefined) ? !classes.has(name) : !!force;
        if (on) classes.add(name); else classes.delete(name);
        return on;
      },
    },
    noUiSlider: {
      enabled: true,
      enable() {
        this.enabled = true;
      },
      disable() {
        this.enabled = false;
      },
    },
  };
}

function loadSkin() {
  const elements = new Map();
  const document = {
    baseURI: 'http://localhost/',
    getElementById: (id) => elements.get(id) || null,
    querySelector: () => null,
    querySelectorAll: () => [],
    addEventListener() {},
    createElement: () => makeElement(''),
  };
  const $j = function() {
    return {on() {}, ready() {}, click() {}, ajaxSuccess() {}, length: 0};
  };
  $j.ajax = () => ({done() {}, fail() {}, always() {}});
  $j.ajaxSetup = () => {};
  $j.getJSON = () => ({done() {}, fail() {}, always() {}});
  const globals = {
    console: {log() {}, warn() {}, error() {}, debug() {}},
    document,
    $j,
    $: $j,
    currentView: 'unlisted_custom_view',
    setInterval: () => 0,
    clearInterval() {},
    setTimeout: () => 0,
    clearTimeout() {},
    addEventListener() {},
    removeEventListener() {},
    dispatchEvent() {},
    CustomEvent: class {
      constructor(type, options) {
        this.type = type;
        this.detail = options && options.detail;
      }
    },
    URL,
    Date,
    Promise,
    Function,
    isNaN,
    parseInt,
    Math,
    navigator: {},
    location: {href: ''},
    screen: {},
  };
  const sandbox = new Proxy(globals, {
    has: () => true,
    get: (target, prop) => {
      if (prop === Symbol.unscopables) return undefined;
      return target[prop];
    },
  });
  globals.window = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: 'skin.js'});
  return {sandbox, elements};
}

const tests = [];

tests.push(test('MonitorStream-like object in an unlisted view resolves element via getElement()', async () => {
  const {sandbox, elements} = loadSkin();
  elements.set('volumeControls', makeElement('volumeControls'));
  elements.get('volumeControls').classList.add('disabled');
  elements.set('volumeSlider', makeElement('volumeSlider'));

  let getElementCalled = false;
  let dispatchedEvent = null;
  const audioTrack = {kind: 'audio'};
  const videoTrack = {kind: 'video'};
  const stream = {
    active: true,
    getAudioTracks: () => [audioTrack],
    getVideoTracks: () => [videoTrack],
    getTracks: () => [audioTrack, videoTrack],
  };
  const video = {captureStream: async () => stream};

  // Expose ONLY getElement() (no querySelector) to verify the branch does not require querySelector
  const feed = {
    id: 'liveStream12',
    playbackSessionId: 1,
    started: true,
    activePlayer: 'zms',
    getElement: () => {
      getElementCalled = true;
      return video;
    },
    volumeControlsHandler() {},
    dispatchEvent(evt) {
      dispatchedEvent = evt;
    },
  };

  sandbox.monitors = [feed];
  sandbox.currentView = 'workspace_custom_view';
  sandbox.videoFeedStream = feed;

  await vm.runInContext('getTracksFromStream(videoFeedStream)', sandbox);

  assert.strictEqual(getElementCalled, true, 'expected getElement() to be called on MonitorStream-like object');
  assert.strictEqual(feed.audioTrack, audioTrack, 'expected audioTrack to be assigned on feed');
  assert.strictEqual(feed.videoTrack, videoTrack, 'expected videoTrack to be assigned on feed');
  assert.ok(dispatchedEvent && dispatchedEvent.detail.status === 'success', 'expected tracksReceived success event');
}));

tests.push(test('DOM wrapper exposing only querySelector resolves <video> without relying on currentView == event', async () => {
  const {sandbox, elements} = loadSkin();
  elements.set('volumeControls', makeElement('volumeControls'));
  elements.get('volumeControls').classList.add('disabled');
  elements.set('volumeSlider', makeElement('volumeSlider'));

  let queriedSelector = null;
  let dispatchedEvent = null;
  const audioTrack = {kind: 'audio'};
  const videoTrack = {kind: 'video'};
  const stream = {
    active: true,
    getAudioTracks: () => [audioTrack],
    getVideoTracks: () => [videoTrack],
    getTracks: () => [audioTrack, videoTrack],
  };
  const video = {captureStream: async () => stream};

  // DOM wrapper (e.g., #videoFeedStream) has querySelector() but NO getElement()
  const domWrapper = {
    id: 'videoFeedStream42',
    querySelector: (selector) => {
      queriedSelector = selector;
      return selector === 'video' ? video : null;
    },
    dispatchEvent(evt) {
      dispatchedEvent = evt;
    },
  };

  sandbox.monitors = undefined;
  sandbox.monitorStream = undefined;
  sandbox.currentView = 'unlisted_playback_view';
  sandbox.videoFeedStream = domWrapper;

  await vm.runInContext('getTracksFromStream(videoFeedStream)', sandbox);

  assert.strictEqual(queriedSelector, 'video', 'expected querySelector("video") fallback on DOM wrapper');
  assert.strictEqual(domWrapper.audioTrack, audioTrack, 'expected audioTrack to be assigned on DOM wrapper');
  assert.strictEqual(domWrapper.videoTrack, videoTrack, 'expected videoTrack to be assigned on DOM wrapper');
  assert.ok(dispatchedEvent && dispatchedEvent.detail.status === 'success', 'expected tracksReceived success event');
}));

tests.push(test('MonitorStream-like object in an unlisted view invokes volumeControlsHandler("enable") when an audio track arrives', async () => {
  const {sandbox, elements} = loadSkin();
  elements.set('volumeControls', makeElement('volumeControls'));
  elements.get('volumeControls').classList.add('disabled');
  elements.set('volumeSlider', makeElement('volumeSlider'));

  const volumeActions = [];
  const audioTrack = {kind: 'audio'};
  const videoTrack = {kind: 'video'};
  const stream = {
    active: true,
    getAudioTracks: () => [audioTrack],
    getVideoTracks: () => [videoTrack],
    getTracks: () => [audioTrack, videoTrack],
  };
  const video = {captureStream: async () => stream};

  const feed = {
    id: 'liveStream19',
    playbackSessionId: 1,
    started: true,
    activePlayer: 'zms',
    getElement: () => video,
    volumeControlsHandler(action) {
      volumeActions.push(action);
    },
    dispatchEvent() {},
  };

  sandbox.monitors = [feed];
  sandbox.currentView = 'workspace_custom_view';
  sandbox.videoFeedStream = feed;

  await vm.runInContext('getTracksFromStream(videoFeedStream)', sandbox);

  assert.strictEqual(feed.audioPossible, true, 'expected audioPossible to be true when audio track arrives');
  assert.deepStrictEqual(volumeActions, ['enable'], 'expected volumeControlsHandler("enable") to be called');
  assert.strictEqual(elements.get('volumeControls').classList.contains('disabled'), false, 'expected disabled class to be removed from #volumeControls');
}));
Promise.all(tests).then(() => {
  console.log('');
  console.log(passed + ' passed, ' + failed + ' failed');
  process.exit(failed ? 1 : 0);
});
