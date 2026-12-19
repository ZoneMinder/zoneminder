'use strict';

// Regression tests for getAVStream() in skin.js and getMediaStreamSource() /
// getStreamSource() in audioMotionAnalyzer.js across live and recorded playback.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const skinSrc = fs.readFileSync(
    process.argv[2] ||
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');

const audioMotionRawSrc = fs.readFileSync(
    process.argv[3] ||
    path.join(__dirname, '../../web/skins/classic/js/audioMotionAnalyzer.js'), 'utf8');

// Strip ES module `export` keyword so the class can be evaluated inside Node vm
const audioMotionSrc = audioMotionRawSrc.replace(/\bexport\s+class\b/g, 'class');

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

function loadEnv({elementsById = {}, queryMap = {}} = {}) {
  class FakeHTMLElement {
    constructor() {
      this.id = '';
      this.classList = makeClassList();
    }
  }

  const document = {
    baseURI: 'http://localhost/',
    getElementById: (id) => (Object.prototype.hasOwnProperty.call(elementsById, id) ? elementsById[id] : null),
    querySelector: (selector) => (Object.prototype.hasOwnProperty.call(queryMap, selector) ? queryMap[selector] : null),
    querySelectorAll: () => [],
    addEventListener() {},
    createElement: () => ({
      classList: makeClassList(),
      setAttribute() {},
      innerText: '',
    }),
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
    HTMLElement: FakeHTMLElement,
    AudioContext: function FakeAudioContext() {},
    AUDIO_MOTION_ENABLED: 'false',
    customElements: {define() {}},
    currentView: 'workspace',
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
  vm.runInContext(skinSrc, sandbox, {filename: 'skin.js'});
  vm.runInContext(audioMotionSrc, sandbox, {filename: 'audioMotionAnalyzer.js'});
  return {sandbox};
}

test('getAVStream returns live stream element when live stream is running', () => {
  const liveVideo = {id: 'liveVideo5', tagName: 'VIDEO'};
  const liveContainer = {id: 'liveStream5'};
  const evtVideo = {id: 'evtStream5', tagName: 'VIDEO'};
  const recordedContainer = {
    id: 'videoFeedStream5',
    contains: (node) => node === evtVideo,
    querySelector: (sel) => (sel === 'video, img' ? evtVideo : null),
  };

  const {sandbox} = loadEnv({
    elementsById: {
      liveStream5: liveContainer,
      evtStream5: evtVideo,
      videoFeedStream5: recordedContainer,
    },
    queryMap: {
      '#liveStream5 video': liveVideo,
      '#videoFeedStream5 video': evtVideo,
    },
  });
  sandbox.monitors = [{id: 5, started: true, starting: false, element: liveContainer}];

  const resolved = vm.runInContext('getAVStream(5);', sandbox);
  assert.strictEqual(resolved, liveVideo, 'expected #liveStream5 video when live stream is running');
});

test('getAVStream switches to #evtStream<mid> when live stream is stopped and recorded media is active', () => {
  const liveVideo = {id: 'liveVideo5', tagName: 'VIDEO'};
  const liveContainer = {id: 'liveStream5'};
  const evtVideo = {id: 'evtStream5', tagName: 'VIDEO'};
  const recordedContainer = {
    id: 'videoFeedStream5',
    contains: (node) => node === evtVideo,
    querySelector: (sel) => (sel === 'video, img' ? evtVideo : null),
  };

  const {sandbox} = loadEnv({
    elementsById: {
      liveStream5: liveContainer,
      evtStream5: evtVideo,
      videoFeedStream5: recordedContainer,
    },
    queryMap: {
      '#liveStream5 video': liveVideo,
      '#videoFeedStream5 video': evtVideo,
    },
  });
  sandbox.monitors = [{id: 5, started: false, starting: false, element: liveContainer}];

  const resolved = vm.runInContext('getAVStream(5);', sandbox);
  assert.strictEqual(resolved, evtVideo, 'expected #evtStream5 when live stream is stopped and recorded video exists');
});

test('getAVStream falls back to #videoFeedStream<mid> video on standalone event page without #evtStream<mid>', () => {
  const eventVideo = {id: 'videoobj', tagName: 'VIDEO'};
  const recordedContainer = {
    id: 'videoFeedStream9',
    contains: (node) => node === eventVideo,
    querySelector: (sel) => (sel === 'video, img' ? eventVideo : null),
  };

  const {sandbox} = loadEnv({
    elementsById: {
      videoFeedStream9: recordedContainer,
    },
    queryMap: {
      '#videoFeedStream9 video': eventVideo,
    },
  });
  sandbox.monitors = undefined;
  sandbox.monitorStream = undefined;

  const resolved = vm.runInContext('getAVStream(9);', sandbox);
  assert.strictEqual(resolved, eventVideo, 'expected #videoFeedStream9 video on standalone event page');
});

test('AudioMotionAnalyzer getMediaStreamSource and getStreamSource track active live vs recorded stream', () => {
  const liveVideo = {id: 'liveVideo18', tagName: 'VIDEO'};
  const liveContainer = {id: 'liveStream18'};
  const evtVideo = {id: 'evtStream18', tagName: 'VIDEO'};
  const recordedContainer = {
    id: 'videoFeedStream18',
    contains: (node) => node === evtVideo,
    querySelector: (sel) => (sel === 'video, img' ? evtVideo : null),
  };

  const {sandbox} = loadEnv({
    elementsById: {
      liveStream18: liveContainer,
      evtStream18: evtVideo,
      videoFeedStream18: recordedContainer,
    },
    queryMap: {
      '#liveStream18 video': liveVideo,
      '#videoFeedStream18 video': evtVideo,
    },
  });

  const liveMon = {id: 18, started: true, starting: false, element: liveContainer};
  sandbox.monitors = [liveMon];

  const analyzer = vm.runInContext('const a = new _AudioMotionAnalyzer(); a.id = "audioVisualization18"; a.mid = 18; a;', sandbox);

  assert.strictEqual(analyzer.getMediaStreamSource(), liveVideo,
      'expected live video element when live stream is active');
  assert.strictEqual(analyzer.getStreamSource(), liveContainer,
      'expected #liveStream18 container when live stream is active');

  liveMon.started = false;
  assert.strictEqual(analyzer.getMediaStreamSource(), evtVideo,
      'expected #evtStream18 when live stream stops and recorded playback is active');
  assert.strictEqual(analyzer.getStreamSource(), recordedContainer,
      'expected #videoFeedStream18 container when recorded playback is active');
});

console.log('');
console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
