'use strict';

// A monitor on Auto has no size until its camera has been seen, and gets another
// when the camera's resolution changes. Dividing by a size of 0 asked zms for
// scale=NaN, and a page that was open had to be reloaded to use the new size.
// refs #14

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const read = (file) => fs.readFileSync(path.join(__dirname, '../../', file), 'utf8');
const skin = read('web/skins/classic/js/skin.js');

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

function extractFunction(source, name) {
  const match = source.match(new RegExp('^function ' + name + '\\([^)]*\\) \\{[\\s\\S]*?^\\}', 'm'));
  assert.ok(match, name + '() not found');
  return match[0];
}

// An element of a 500 pixel wide page that keeps the css it is given.
function makeQuery(css) {
  return {
    length: 0,
    width: () => 500,
    css: (name, value) => {
      if (value === undefined) return css[name] || '500px';
      css[name] = value;
    },
    closest: () => ({length: 0}),
    text: () => '',
    addClass() {},
    removeClass() {},
    show() {},
    hide() {},
    val: () => undefined,
  };
}

function load() {
  const css = {};
  const globals = {
    $j: Object.assign(() => makeQuery(css), {ajaxSetup() {}}),
    console: {log() {}, warn() {}, error() {}, debug() {}},
    currentView: 'montage',
    getCookie: () => null,
    setCookie: () => {},
    document: {getElementById: () => null, querySelector: () => null},
    setTimeout: () => 0,
    clearTimeout: () => 0,
    setInterval: () => 0,
    clearInterval: () => 0,
    statusRefreshTimeout: 1000,
    zmAuth: {hash: '', applyTo: (url) => url, update() {}},
    canEdit: {Monitors: false},
    canView: {},
    secsToTime: String,
    Object, Array, JSON, Math, Number, parseInt, parseFloat, isNaN, String,
  };
  const sandbox = new Proxy(globals, {
    has: () => true,
    get: (target, prop) => (prop === Symbol.unscopables ? undefined : target[prop]),
  });
  globals.window = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(read('web/js/MonitorStream.js'), sandbox, {filename: 'MonitorStream.js'});
  return {globals, css};
}

function makeMonitor(width, height) {
  const {globals, css} = load();
  const monitor = new globals.MonitorStream({
    id: 1, name: 'test', connKey: null, url: '', url_to_zms: '', width: width, height: height,
  });
  const element = {nodeName: 'IMG', src: 'nph-zms?monitor=1&scale=100', style: {width: '', height: ''}};
  monitor.getElement = () => element;
  monitor.started = true;
  monitor.connKey = null;
  monitor.setAlarmState = () => {};
  monitor.setStateClass = () => {};
  monitor.sent = [];
  monitor.streamCmdReq = (params) => monitor.sent.push(params);
  return {monitor, element, css, globals};
}

function zmsStatus(monitor, status) {
  monitor.getStreamCmdResponse({result: 'Ok', status: Object.assign({
    state: 0, fps: 5, capturefps: 5, analysisfps: 5, level: 0, rate: 1, delay: 0, zoom: 1, scale: 100,
    delayed: 0, paused: 0, enabled: 1, forced: 0, score: 0, analysing: 1, analysisimage: 0, stopped: 0,
  }, status)});
}

console.log('MonitorStream with a size that is not known yet, or changes');

for (const [width, height] of [[0, 0], [NaN, NaN], [undefined, undefined], [640, 0]]) {
  test(`a ${width}x${height} monitor asks zms for a usable scale`, () => {
    const {monitor, element, css} = makeMonitor(width, height);
    for (const scale of [undefined, 0, '0', 'auto', 'fit_to_width']) {
      monitor.setStreamScale(scale);
      assert.strictEqual(monitor.scale, 100, `setStreamScale(${scale}) gave ${monitor.scale}`);
      monitor.setScale(scale, 'auto', 'auto', {resizeImg: true});
    }
    assert.strictEqual(element.src, 'nph-zms?monitor=1&scale=100');
    assert.ok(!/NaN|Infinity/.test(JSON.stringify([element.style, css])),
        JSON.stringify([element.style, css]));
  });
}

test('a monitor with a size is scaled as before', () => {
  const {monitor, element} = makeMonitor(1000, 500);
  monitor.setStreamScale();
  assert.strictEqual(monitor.scale, 50);
  assert.strictEqual(element.src, 'nph-zms?monitor=1&scale=50');
});

test('the size is picked up from zms once the camera is seen', () => {
  const {monitor, element} = makeMonitor(0, 0);
  zmsStatus(monitor, {width: 2000, height: 1000});
  assert.deepStrictEqual([monitor.width, monitor.height], [2000, 1000]);
  assert.strictEqual(element.src, 'nph-zms?monitor=1&scale=25');
  assert.strictEqual(monitor.sent.length, 1);
  assert.strictEqual(monitor.sent[0].scale, 25, 'the running zms is told as well');
});

test('the page is told of a change, once', () => {
  const {monitor} = makeMonitor(640, 480);
  const seen = [];
  monitor.onresize = (width, height) => seen.push([width, height]);
  zmsStatus(monitor, {width: 640, height: 480});
  zmsStatus(monitor, {width: 480, height: 640});
  zmsStatus(monitor, {width: 480, height: 640});
  assert.deepStrictEqual(seen, [[480, 640]]);
});

test('a reply without a size, or with 0, keeps the one there is', () => {
  const {monitor} = makeMonitor(640, 480);
  monitor.onresize = () => assert.fail('nothing has changed');
  zmsStatus(monitor, {});
  zmsStatus(monitor, {width: 0, height: 0});
  assert.deepStrictEqual([monitor.width, monitor.height], [640, 480]);
});

test('the status used by the other players carries it too, before rotation', () => {
  for (const [orientation, want] of [['ROTATE_0', [1280, 720]], ['ROTATE_90', [720, 1280]],
    ['ROTATE_180', [1280, 720]], ['ROTATE_270', [720, 1280]]]) {
    const {monitor} = makeMonitor(0, 0);
    monitor.getStatusCmdResponse({result: 'Ok',
      monitor: {Width: '1280', Height: '720', Orientation: orientation}});
    assert.deepStrictEqual([monitor.width, monitor.height], want, orientation);
  }
  const query = read('web/js/MonitorStream.js').match(/request=status&entity=monitor[^']*/)[0];
  for (const element of ['Width', 'Height', 'Orientation']) {
    assert.ok(query.includes('element[]=' + element), element + ' is not asked for');
  }
});

test('monitorsSetScale() leaves a monitor without a size to css', () => {
  const calls = [];
  const sandbox = {
    console: {log() {}},
    $j: () => ({val: () => '100'}),
    document: {getElementById: () => ({clientWidth: 500, style: {}})},
    window: {innerWidth: 1000, innerHeight: 1000},
    panZoomEnabled: false,
    setButtonSizeOnStream() {},
    setTextSizeOnInfoBlocks() {},
    monitors: [[1, 0, 0], [2, 640, 480]].map(([id, width, height]) => ({
      id, width, height,
      getElement: () => ({style: {}, querySelector: () => null, tagName: 'IMG'}),
      setScale: (...args) => calls.push([id, args[1], args[2]]),
    })),
  };
  vm.createContext(sandbox);
  vm.runInContext(extractFunction(skin, 'stringToNumber'), sandbox);
  vm.runInContext(extractFunction(skin, 'monitorsSetScale'), sandbox);
  sandbox.monitorsSetScale();
  assert.deepStrictEqual(calls, [[2, '640px', '480px']]);
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
