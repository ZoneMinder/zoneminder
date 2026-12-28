'use strict';

// getFrame() calls findFrameByTime() for every monitor on every playback
// tick, and findFrameByTime() started with Object.keys(FramesById), copying
// every FrameId of the event on each call. The key list is now kept until
// loadFrames() stores another frame. These tests check the list is built
// once for repeated lookups and that frames loaded later are still found.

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

// Object with keys() counting the calls made on a FramesById array.
function spyObject() {
  const counts = {frames: 0};
  const spy = new Proxy(Object, {
    get(target, prop) {
      if (prop !== 'keys') return target[prop];
      return function(o) {
        if (Array.isArray(o)) counts.frames++;
        return Object.keys(o);
      };
    },
  });
  return {spy, counts};
}

function frames(eventId, firstId, firstSecs, count) {
  const list = [];
  for (let i = 0; i < count; i++) {
    list.push({Frame: {EventId: eventId, FrameId: firstId + i,
      TimeStampSecs: String(firstSecs + i), Score: '0'}});
  }
  return {frames: list};
}

// Event 7 is still recording, so every loadFrames() call fetches its frames
// again and adds them to the same FramesById.
async function loadEvent(sb, reply) {
  sb.$j.ajax = (url, opts) => opts.success(reply);
  run(sb, `if (!events[7]) events[7] = {Id: 7, MonitorId: 1, EndDateTime: null};
    Servers[0] = {urlToApi: function() { return "/api"; }};`);
  await run(sb, 'loadFrames({7: events[7]})');
}

test('repeated lookups build the FrameId list once', async () => {
  const {spy, counts} = spyObject();
  const sb = load(spy);
  await loadEvent(sb, frames(7, 1, 1000, 600));
  counts.frames = 0;
  for (let i = 0; i < 50; i++) {
    const f = run(sb, 'findFrameByTime(events[7].FramesById, ' + (1000 + i * 10 + 0.5) + ')');
    assert.ok(f, 'frame not found at step ' + i);
    assert.strictEqual(f.FrameId, 1 + i * 10);
  }
  assert.ok(counts.frames <= 1,
      '50 lookups copied the FrameId list ' + counts.frames + ' times');
});

test('frames loaded after a lookup are found', async () => {
  const sb = load();
  await loadEvent(sb, frames(7, 1, 1000, 10));
  assert.strictEqual(run(sb, 'findFrameByTime(events[7].FramesById, 1005.5)').FrameId, 6);
  await loadEvent(sb, frames(7, 1, 1000, 20));
  const f = run(sb, 'findFrameByTime(events[7].FramesById, 1012.5)');
  assert.ok(f, 'a frame loaded later was not found');
  assert.strictEqual(f.FrameId, 13);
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
