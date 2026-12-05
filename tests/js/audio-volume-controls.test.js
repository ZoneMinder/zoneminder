'use strict';

// Audio volume controls must follow the audio streams that are actually
// playing. Two places got that wrong: the event view never enabled or disabled
// its controls, and the montage toolbar control was enabled before any monitor
// had an audio track. These tests drive the code that runs when tracks arrive,
// with and without audio, and check the controls follow.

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
    return {on() {}, ready() {}, click() {}, length: 0};
  };
  $j.ajax = () => ({done() {}, fail() {}, always() {}});
  $j.ajaxSetup = () => {};
  $j.getJSON = () => ({done() {}, fail() {}, always() {}});
  const globals = {
    console: {log() {}, warn() {}, error() {}, debug() {}},
    document,
    $j,
    $: $j,
    currentView: 'none',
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

function fakeFeed(id, audio, volumeControlsHandler) {
  const stream = {
    active: true,
    getAudioTracks: () => audio,
    getVideoTracks: () => [{kind: 'video'}],
    getTracks: () => [],
  };
  const video = {captureStream: async () => stream};
  const feed = {
    id,
    playbackSessionId: 1,
    started: true,
    activePlayer: 'zms',
    querySelector: (selector) => (selector === 'video' ? video : null),
    getElement: () => video,
    volumeControlsHandler: volumeControlsHandler || (() => {}),
    dispatchEvent() {},
  };
  return feed;
}

async function runTracks(sandbox, view, feed) {
  sandbox.currentView = view;
  sandbox.videoFeedStream = feed;
  await vm.runInContext('getTracksFromStream(videoFeedStream)', sandbox);
}

const tests = [];

tests.push(test('event view enables its volume control only when the event has audio', async () => {
  const {sandbox, elements} = loadSkin();
  elements.set('volumeControls5', makeElement('volumeControls5'));
  elements.get('volumeControls5').classList.add('disabled');
  elements.set('volumeSlider5', makeElement('volumeSlider5'));
  sandbox.eventData = {MonitorId: 5};

  await runTracks(sandbox, 'event', fakeFeed('videoFeedStream5', [{kind: 'audio'}]));
  assert.strictEqual(elements.get('volumeControls5').classList.contains('disabled'), false);
  assert.strictEqual(elements.get('volumeSlider5').noUiSlider.enabled, true);

  elements.get('volumeControls5').classList.add('disabled');
  await runTracks(sandbox, 'event', fakeFeed('videoFeedStream5', []));
  assert.strictEqual(elements.get('volumeControls5').classList.contains('disabled'), true);
  assert.strictEqual(elements.get('volumeSlider5').noUiSlider.enabled, false);
}));

tests.push(test('montage enables the global volume control when a monitor gets audio and disables it when none has audio', async () => {
  const {sandbox, elements} = loadSkin();
  elements.set('volumeControls', makeElement('volumeControls'));
  elements.get('volumeControls').classList.add('disabled');
  elements.set('volumeSlider', makeElement('volumeSlider'));
  elements.set('volumeControls7', makeElement('volumeControls7'));
  elements.get('volumeControls7').classList.add('disabled');

  const feed = fakeFeed('liveStream7', [{kind: 'audio'}]);
  sandbox.monitors = [feed];
  await runTracks(sandbox, 'montage', feed);
  assert.strictEqual(elements.get('volumeControls').classList.contains('disabled'), false,
      'global control stayed disabled while a monitor had audio');
  assert.strictEqual(elements.get('volumeSlider').noUiSlider.enabled, true);

  const silentFeed = fakeFeed('liveStream7', []);
  sandbox.monitors = [silentFeed];
  await runTracks(sandbox, 'montage', silentFeed);
  assert.strictEqual(elements.get('volumeControls').classList.contains('disabled'), true,
      'global control stayed enabled after the last audio track went away');
  assert.strictEqual(elements.get('volumeSlider').noUiSlider.enabled, false);
}));

tests.push(test('montage enables the global volume control when tracks cannot be captured', async () => {
  const {sandbox, elements} = loadSkin();
  elements.set('volumeControls', makeElement('volumeControls'));
  elements.get('volumeControls').classList.add('disabled');
  elements.set('volumeSlider', makeElement('volumeSlider'));

  // Safari: the element has neither captureStream nor its moz form
  const feed = fakeFeed('liveStream7', []);
  const video = {};
  feed.querySelector = () => video;
  feed.getElement = () => video;
  sandbox.monitors = [feed];
  await runTracks(sandbox, 'montage', feed);
  assert.strictEqual(elements.get('volumeControls').classList.contains('disabled'), false,
      'global control stayed disabled although there may be audio');
}));

Promise.all(tests).then(() => {
  console.log('');
  console.log(passed + ' passed, ' + failed + ' failed');
  process.exit(failed ? 1 : 0);
});
