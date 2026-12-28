'use strict';

// The cycle view fills its Scale select from $scales, so it can contain
// 'fit_to_width' and maximum sizes such as '480px'. Those are sizes, not
// percentages: treating the number in '480px' as a scale made a 640x480 monitor
// 3072px wide, and passing 'fit_to_width' to zms sent it a string.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

function loadCycle() {
  const src = fs.readFileSync(
      path.join(__dirname, '../../web/skins/classic/views/js/cycle.js'), 'utf8');
  const globals = {
    $j: () => ({
      val: () => 'auto', prop() {}, css() {}, width() {}, height() {}, ready() {},
    }),
    document: {},
    monitorData: [{id: 1, width: 640, height: 480}],
    monIdx: '0',
    mode: 'single',
    cycleRefreshTimeout: 1000,
    nextMid: '',
    console: {log() {}},
    setInterval: () => 1,
    clearInterval() {},
    setCookie() {},
    SCALE_BASE: 100,
    scaleToFit: () => ({width: 800, height: 600, autoScale: 80}),
    zmAuth: {appendTo: (u) => u},
    window: {location: {replace() {}}},
    MonitorStream: function() {},
  };
  vm.createContext(globals);
  vm.runInContext(src, globals, {filename: 'cycle.js'});
  return globals;
}

function cycleSize(scale, monitor) {
  const g = loadCycle();
  const size = {};
  const streamScales = [];
  const frame = {
    width(v) {
      size.width = v;
      return frame;
    },
    height(v) {
      size.height = v;
      return frame;
    },
  };
  const image = {width() {
    return image;
  }, height() {
    return image;
  }};
  g.monitorData = [monitor || {id: 1, width: 640, height: 480}];
  g.$j = (selector) => {
    if (selector === '#scale') return {val: () => scale};
    if (selector === '#width') return {val: () => 'auto'};
    if (selector === '#height') return {val: () => 'auto'};
    if (selector === '#imageFeed1') return frame;
    if (selector === '#imageFeed1 img') return image;
    if (selector === '#buttons') return {length: 0};
    return {val: () => 'auto', prop() {}, css() {}, width() {}, height() {}};
  };
  g.monitor = {id: 1, setStreamScale(value) {
    streamScales.push(value);
  }};
  g.applyScale();
  return {size, streamScales};
}

console.log('cycle view scale options are sizes, not percentages');

let got = cycleSize('480px');
assert.strictEqual(got.size.width, '480px', 'Max 480px should cap the width at 480');
assert.strictEqual(got.size.height, '360px', 'Max 480px should keep the aspect ratio');
assert.deepStrictEqual(got.streamScales, [75], 'Max 480px should stream at 75%');
console.log('  ok 480px caps the width instead of scaling by 480%');

got = cycleSize('fit_to_width');
assert.strictEqual(got.size.width, '800px', 'Fit to width should use the fitted width');
assert.strictEqual(got.size.height, '600px', 'Fit to width should keep the aspect ratio');
assert.deepStrictEqual(got.streamScales, [80], 'Fit to width should stream at the fitted scale');
console.log('  ok fit_to_width fits the frame and streams a numeric scale');

got = cycleSize('480px', {id: 1, width: 480, height: 640});
assert.strictEqual(got.size.width, '360px', 'portrait Max 480px should cap the height');
assert.strictEqual(got.size.height, '480px', 'portrait Max 480px should keep the aspect ratio');
assert.deepStrictEqual(got.streamScales, [75], 'portrait Max 480px should stream at 75%');
console.log('  ok portrait 480px caps the height');

got = cycleSize('50');
assert.strictEqual(got.size.width, '320px', '50 should still halve the frame');
assert.strictEqual(got.size.height, '240px', '50 should still halve the frame');
assert.deepStrictEqual(got.streamScales, ['50'], 'a numeric scale is still passed through');
console.log('  ok numeric scales still work');

function loadMonitorStream() {
  const src = fs.readFileSync(
      path.join(__dirname, '../../web/js/MonitorStream.js'), 'utf8');
  const globals = {
    $j: Object.assign(() => ({
      length: 0,
      closest: () => [{style: {}}],
      width: () => 800,
      val: () => 'auto',
      prop() {},
      css() {},
      height() {},
    }), {ajaxSetup() {}}),
    $: () => ({}),
    console: {log() {}, warn() {}, error() {}, debug() {}},
    currentView: 'watch',
    getCookie: () => 'true',
    setCookie() {},
    document: {
      getElementById: () => null,
      querySelector: () => null,
      createElement: () => ({}),
    },
    setTimeout: () => 0,
    clearTimeout: () => 0,
    setInterval: () => 0,
    clearInterval: () => 0,
    statusRefreshTimeout: 1000,
    CMD_PLAY: 1,
    CMD_QUIT: 17,
    Object, Array, JSON, Math, parseInt,
    scaleToFit: () => ({width: 800, height: 600, autoScale: 80}),
  };
  const sandbox = new Proxy(globals, {
    has: () => true,
    get: (target, prop) => (prop === Symbol.unscopables ? undefined : target[prop]),
  });
  globals.window = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: 'MonitorStream.js'});
  assert.strictEqual(typeof globals.MonitorStream, 'function',
      'MonitorStream.js did not define MonitorStream');
  return globals;
}

function monitorScale(scale) {
  const g = loadMonitorStream();
  const stream = {nodeName: 'DIV', style: {width: '100%'}};
  const monitor = new g.MonitorStream({
    id: 1, name: 'test', connKey: null, url: '', url_to_zms: '',
    width: 640, height: 480,
  });
  monitor.getElement = () => stream;
  monitor.started = false;
  monitor.setScale(scale, 'auto', 'auto');
  return monitor.scale;
}

console.log('MonitorStream keeps the wanted scale numeric');

assert.strictEqual(monitorScale('480px'), 75,
    'setScale should turn Max 480px into a numeric stream scale');
assert.strictEqual(monitorScale('fit_to_width'), 100,
    'setScale should turn fit_to_width into a numeric stream scale, capped at 100');
console.log('  ok named scale options become numeric stream scales');

console.log('\nall cycle scale option tests passed');
