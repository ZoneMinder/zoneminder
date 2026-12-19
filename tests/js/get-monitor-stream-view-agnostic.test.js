'use strict';

// Regression tests for PR #9117 & #9151: getMonitorStream() and
// updateMontageGlobalVolumeControls() must resolve stream instances by runtime
// environment (monitors array / per-monitor #videoFeedStream<mid> ->
// monitorStream -> DOM fallback) rather than hardcoded view names.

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
    fn();
    console.log('  ok ' + name);
    passed++;
  } catch (e) {
    console.error('  FAIL ' + name);
    console.error('    ' + (e.stack || e.message));
    failed++;
  }
}

function makeClassList(initialClasses = []) {
  const set = new Set(initialClasses);
  return {
    add: (...cls) => cls.forEach((c) => set.add(c)),
    remove: (...cls) => cls.forEach((c) => set.delete(c)),
    contains: (c) => set.has(c),
  };
}

function loadSkin(domFallbackEl = null, elementsById = {}) {
  let queriedDomSelector = null;
  const document = {
    baseURI: 'http://localhost/',
    getElementById: (id) => (Object.prototype.hasOwnProperty.call(elementsById, id) ? elementsById[id] : null),
    querySelector: (selector) => {
      queriedDomSelector = selector;
      return domFallbackEl;
    },
    querySelectorAll: () => [],
    addEventListener() {},
    createElement: () => ({classList: makeClassList()}),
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
    currentView: 'unrecognized_view',
    setInterval: () => 0,
    clearInterval() {},
    setTimeout: () => 0,
    clearTimeout() {},
    addEventListener() {},
    removeEventListener() {},
    dispatchEvent() {},
    Array,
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
  return {sandbox, getQueriedDomSelector: () => queriedDomSelector};
}

test('resolves matching monitor from monitors array in an unrecognized view with numeric and string IDs', () => {
  const {sandbox} = loadSkin();
  const mon1 = {id: 7, name: 'Cam 7'};
  const mon2 = {id: '18', name: 'Cam 18'};
  sandbox.monitors = [mon1, mon2];
  sandbox.currentView = 'custom_workspace_view';

  assert.strictEqual(sandbox.getMonitorStream(7), mon1, 'numeric ID lookup failed');
  assert.strictEqual(sandbox.getMonitorStream('7'), mon1, 'string lookup against numeric ID failed');
  assert.strictEqual(sandbox.getMonitorStream(18), mon2, 'numeric lookup against string ID failed');
  assert.strictEqual(sandbox.getMonitorStream('18'), mon2, 'string ID lookup failed');
});

test('returns null when monitors array is present but ID does not match', () => {
  const {sandbox} = loadSkin({id: 'videoFeedStream99'});
  sandbox.monitors = [{id: 1}, {id: 2}];
  sandbox.monitorStream = {id: 99};
  sandbox.currentView = 'custom_workspace_view';

  assert.strictEqual(sandbox.getMonitorStream(99), null,
      'expected null when monitors array is active and ID is absent');
});

test('falls back to single monitorStream instance when monitors array is absent', () => {
  const {sandbox} = loadSkin();
  const singleStream = {id: 42, activePlayer: 'go2rtc'};
  sandbox.monitors = undefined;
  sandbox.monitorStream = singleStream;
  sandbox.currentView = 'custom_single_watch_view';

  assert.strictEqual(sandbox.getMonitorStream(42), singleStream);
});

test('falls back to DOM videoFeedStream element when neither monitors nor monitorStream is defined', () => {
  const fakeDomPlayer = {id: 'videoFeedStream10'};
  const {sandbox, getQueriedDomSelector} = loadSkin(fakeDomPlayer);
  sandbox.monitors = undefined;
  sandbox.monitorStream = undefined;
  sandbox.currentView = 'custom_event_playback_view';

  const resolved = sandbox.getMonitorStream(10);
  assert.strictEqual(resolved, fakeDomPlayer);
  assert.strictEqual(getQueriedDomSelector(), '[id ^= "videoFeedStream"]');
});

test('prefers #videoFeedStream<mid> with active media over stopped MonitorStream, and restores live stream', () => {
  let hasMedia = true;
  const recordedEl = {
    id: 'videoFeedStream5',
    querySelector: (sel) => (hasMedia && sel === 'video, img' ? {tagName: 'VIDEO'} : null),
  };
  const {sandbox} = loadSkin(null, {videoFeedStream5: recordedEl});
  const liveMon = {id: 5, started: false, starting: false};
  sandbox.monitors = [liveMon];
  sandbox.currentView = 'custom_workspace_view';

  assert.strictEqual(sandbox.getMonitorStream(5), recordedEl,
      'expected #videoFeedStream5 when live stream is stopped and media is loaded');

  liveMon.started = true;
  assert.strictEqual(sandbox.getMonitorStream(5), liveMon,
      'expected MonitorStream once live stream is running');

  liveMon.started = false;
  hasMedia = false;
  assert.strictEqual(sandbox.getMonitorStream(5), liveMon,
      'expected MonitorStream when #videoFeedStream5 has no active media');
});

test('updateMontageGlobalVolumeControls enables global volume control from #videoFeedStream<mid> fallback', () => {
  let sliderDisabled = true;
  const globalControls = {classList: makeClassList(['disabled'])};
  const globalSlider = {
    classList: makeClassList(),
    noUiSlider: {
      enable: () => {
        sliderDisabled = false;
      },
      disable: () => {
        sliderDisabled = true;
      },
    },
  };
  const recordedEl = {
    id: 'videoFeedStream12',
    audioPossible: true,
    querySelector: (sel) => (sel === 'video, img' ? {tagName: 'VIDEO'} : null),
  };
  const {sandbox} = loadSkin(null, {
    volumeControls: globalControls,
    volumeSlider: globalSlider,
    videoFeedStream12: recordedEl,
  });
  const liveMon = {id: 12, started: false, starting: false, audioPossible: false};
  sandbox.monitors = [liveMon];

  vm.runInContext('updateMontageGlobalVolumeControls();', sandbox);
  assert.strictEqual(globalControls.classList.contains('disabled'), false,
      'expected global #volumeControls to be enabled when #videoFeedStream12 has audioPossible');
  assert.strictEqual(sliderDisabled, false, 'expected global volumeSlider to be enabled');

  recordedEl.audioPossible = false;
  vm.runInContext('updateMontageGlobalVolumeControls();', sandbox);
  assert.strictEqual(globalControls.classList.contains('disabled'), true,
      'expected global #volumeControls to be disabled when neither live nor recorded stream has audio');
  assert.strictEqual(sliderDisabled, true, 'expected global volumeSlider to be disabled');
});

console.log('');
console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
