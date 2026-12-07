'use strict';

// outputUpdate() runs on every playback tick and tested for an empty events
// map with Object.keys(events).length, copying every event id each time. The
// count is now kept as events are added and cleared. These tests check a tick
// no longer copies the map and that the count follows loads and filter changes.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    process.env.MONTAGEREVIEW_SRC ||
    path.join(__dirname, '../../web/skins/classic/views/js/montagereview.js'), 'utf8');

let passed = 0;
let failed = 0;
const tests = [];
function test(name, fn) {
  tests.push({name, fn});
}

function load(objectSpy = Object) {
  const elements = {};
  const el = (id) => elements[id] || (elements[id] = {
    id, style: {}, addEventListener() {}, innerHTML: '', offsetWidth: 0,
  });
  const proxy = new Proxy(function() {}, {
    get: (t, p) => (p === 'then' ? undefined : (p === 'length' ? 0 : proxy)),
    apply: () => proxy,
  });
  const sandbox = {
    console: {log() {}, warn() {}, error() {}, debug() {}},
    document: {getElementById: el, createElement: () => ({style: {}}), body: {}},
    $j: Object.assign(function() {
      return proxy;
    }, {ajax: () => proxy}),
    HTMLCanvasElement: function() {}, Image: function() {},
    Math, Date, Object: objectSpy, Promise, parseInt, parseFloat, Array, Number, isNaN,
    setInterval: () => 1, clearInterval() {}, setTimeout: () => 1,
    setCookie() {}, secs2dbstr: (s) => String(s), secs2inputstr: (s) => String(s),
    zmAuth: {applyTo: (u) => u, appendTo: (u) => u},
    addOrUpdateRandParam: (u) => u + '?r=1',
    logAjaxFail: () => {},
    navbar_type: 'left',
    elements,
  };
  sandbox.window = sandbox;
  sandbox.window.addEventListener = () => {};
  vm.createContext(sandbox);
  vm.runInContext(`
    var currentScale=1, liveMode=0, fitMode=1, currentSpeed=1, speedIndex=5, lastSpeedIndex=0;
    var currentDisplayInterval=100, timerInterval, timerObj, freeTimeLastIntervals=[];
    var imageLoadTimesEvaluated=0, imageLoadTimesNeeded=15, timeLabelsFractOfRow=0.9;
    const events = {}; const events_for_monitor = {};
    var maxScore=0;
    var monitorName=[], monitorLoading=[], monitorServerId=[], monitorImageObject=[], monitorImageURL=[],
      monitorLoadingStageURL=[], monitorLoadStartTimems=[], monitorLoadEndTimems=[], monitorColour=[],
      monitorWidth=[], monitorHeight=[], monitorIndex=[], monitorNormalizeScale=[], monitorZoomScale=[],
      monitorCanvasObj=[], monitorCanvasCtx=[], monitorPtr=[];
    var numMonitors=0, minTimeSecs=1000, maxTimeSecs=2000, rangeTimeSecs=1001, currentTimeSecs=1000;
    var speeds=[0, 0.1, 0.25, 0.5, 0.75, 1.0, 1.5, 2, 3, 5, 10, 20, 50];
    var cWidth=1000, cHeight=100, rowHeight=10, canvas, ctx=null, underSlider;
    var monitorData=[], Servers={}, serverId=0, Storage=[], thisUrl='', currentView='montagereview';
  `, sandbox);
  vm.runInContext(src, sandbox);
  return sandbox;
}
const run = (sb, code) => vm.runInContext(code, sb);

// Object with keys() counting the calls made on the events map.
function spyObject() {
  const counts = {events: 0};
  let eventsMap = null;
  const spy = new Proxy(Object, {
    get(target, prop) {
      if (prop !== 'keys') return target[prop];
      return function(o) {
        if (o === eventsMap) counts.events++;
        return Object.keys(o);
      };
    },
  });
  return {spy, counts, watch: (m) => {
    eventsMap = m;
  }};
}

function reply(ids) {
  return {events: ids.map((id) => ({Event: {Id: String(id), MonitorId: '1', Frames: '10',
    StartTimeSecs: 1000, EndTimeSecs: 1100, EndDateTime: 'x'}}))};
}

// loadEventData() for one monitor, answered with the given event ids.
function loadEvents(sb, ids) {
  sb.$j.ajax = (opts) => {
    if (opts.success) opts.success(reply(ids));
    return {abort() {}};
  };
  run(sb, `monitorData = [{Id: 1}]; Servers[0] = {urlToApi: () => "/api"};
    if (typeof ajaxRequests === "undefined") var ajaxRequests = [];
    loadFrames = function() { return Promise.resolve(); };`);
  run(sb, 'loadEventData()');
}

test('a playback tick does not copy the events map', () => {
  const {spy, counts, watch} = spyObject();
  const sb = load(spy);
  loadEvents(sb, [5, 6, 7]);
  watch(run(sb, 'events'));
  counts.events = 0;
  for (let i = 0; i < 25; i++) run(sb, 'outputUpdate(currentTimeSecs)');
  assert.strictEqual(counts.events, 0,
      '25 ticks copied the events map ' + counts.events + ' times');
});

test('the count follows loaded events, repeats and a filter change', () => {
  const sb = load();
  loadEvents(sb, [5, 6, 7]);
  loadEvents(sb, [6, 7, 8]);
  assert.strictEqual(Object.keys(run(sb, 'events')).length, 4);
  assert.strictEqual(run(sb, 'eventCount'), 4);
  run(sb, 'loadEventData = function() {}; changeFilters.call({})');
  assert.strictEqual(Object.keys(run(sb, 'events')).length, 0);
  assert.strictEqual(run(sb, 'eventCount'), 0);
});

(async function() {
  for (const {name, fn} of tests) {
    try {
      await fn();
      console.log('  ok ' + name);
      passed++;
    } catch (e) {
      console.error('  FAIL ' + name);
      console.error('    ' + (e.stack || e.message));
      failed++;
    }
  }
  console.log('\n' + passed + ' passed, ' + failed + ' failed');
  process.exit(failed ? 1 : 0);
})();
