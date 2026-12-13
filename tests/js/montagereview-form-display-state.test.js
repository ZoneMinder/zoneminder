'use strict';

// Montage Review keeps Fit, scale, per-monitor zoom, the playhead and the
// adaptive display interval in script state only. The header form submits
// through native form.submit() when switching Live/History and when a monitor
// filter changes, so those values have to be written back into the form or the
// reload drops them.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const viewSrc = fs.readFileSync(process.env.VIEW_JS ||
    path.join(__dirname, '../../web/skins/classic/views/js/montagereview.js'), 'utf8');
const skinSrc = fs.readFileSync(process.env.SKIN_JS ||
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');

const start = skinSrc.indexOf('function submitThisForm');
const end = skinSrc.indexOf('\n}\n', start);
assert.ok(start >= 0 && end > start, 'submitThisForm not found');
const submitSrc = skinSrc.slice(start, end + 2);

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

function makeForm() {
  const form = {
    id: 'montagereview_form',
    elements: {fit: {value: '1'}, live: {value: '0'}},
    submitted: null,
    appendChild(el) {
      this.elements[el.name] = el;
    },
    submit() {
      this.submitted = {};
      for (const name of Object.keys(this.elements)) {
        this.submitted[name] = this.elements[name].value;
      }
    },
  };
  return form;
}

function load() {
  const form = makeForm();
  const proxy = new Proxy(function() {}, {
    get: (t, p) => (p === 'then' ? undefined : (p === 'length' ? 0 : proxy)),
    apply: () => proxy,
  });
  const sandbox = {
    console: {log() {}, warn() {}, error() {}, debug() {}},
    document: {
      getElementById: (id) => (id === 'montagereview_form' ? form : {style: {}, addEventListener() {}}),
      createElement: () => ({style: {}}),
      body: {},
      querySelector: () => null,
    },
    $j: Object.assign(function() {
      return proxy;
    }, {ajax: () => proxy}),
    HTMLCanvasElement: function() {}, Image: function() {},
    Math, Date, Object, Promise, parseInt, parseFloat, Array, Number, isNaN,
    setInterval: () => 1, clearInterval() {}, setTimeout: () => 1,
    setCookie() {}, secs2dbstr: String, secs2inputstr: String,
    zmAuth: {applyTo: (u) => u, appendTo: (u) => u},
    addOrUpdateRandParam: (u) => u,
    navbar_type: 'left', filter_settings_position: 'inline',
    currentView: 'montagereview',
  };
  sandbox.window = sandbox;
  sandbox.window.addEventListener = () => {};
  vm.createContext(sandbox);
  vm.runInContext(`
    var currentScale=0.5, liveMode=0, fitMode=0, currentSpeed=1, speedIndex=5, lastSpeedIndex=0;
    var currentDisplayInterval=250, timerInterval, timerObj, freeTimeLastIntervals=[];
    var imageLoadTimesEvaluated=0, imageLoadTimesNeeded=15, timeLabelsFractOfRow=0.9;
    const events = {}; const events_for_monitor = {};
    var maxScore=0, monitorName=[], monitorLoading=[], monitorServerId=[], monitorImageObject=[], monitorImageURL=[],
      monitorLoadingStageURL=[], monitorLoadStartTimems=[], monitorLoadEndTimems=[], monitorColour=[],
      monitorWidth=[], monitorHeight=[], monitorIndex=[], monitorNormalizeScale=[], monitorZoomScale=[],
      monitorCanvasObj=[], monitorCanvasCtx=[], monitorPtr=[];
    var numMonitors=2, minTimeSecs=1000, maxTimeSecs=2000, rangeTimeSecs=1001, currentTimeSecs=1500;
    monitorPtr[0] = 1; monitorPtr[1] = 2;
    monitorZoomScale[1] = 2.5; monitorZoomScale[2] = 1.0;
    var speeds=[0, 0.1, 0.25, 0.5, 0.75, 1.0, 1.5, 2, 3, 5, 10, 20, 50];
    var cWidth=1000, cHeight=100, rowHeight=10, canvas, ctx=null, underSlider;
    var monitorData=[], Servers={}, serverId=0, Storage=[], thisUrl='';
  `, sandbox);
  vm.runInContext(viewSrc, sandbox);
  vm.runInContext(submitSrc, sandbox);
  return {sandbox, form};
}

function assertDisplayState(submitted) {
  assert.strictEqual(submitted.fit, '0', 'fit mode was not carried');
  assert.strictEqual(String(submitted.scale), '0.5', 'scale was not carried');
  assert.strictEqual(String(submitted.displayinterval), '250', 'display interval was not carried');
  assert.strictEqual(String(submitted.current), '1500', 'playhead was not carried');
  assert.strictEqual(String(submitted.z1), '2.50', 'monitor zoom was not carried');
  assert.strictEqual(submitted.z2, undefined, 'an unzoomed monitor was written');
}

test('switching Live/History carries zoom, playhead and display interval', () => {
  const {sandbox, form} = load();
  sandbox.setLive(1);
  assert.strictEqual(String(form.submitted.live), '1');
  assertDisplayState(form.submitted);
});

test('a monitor filter change carries the display state across its reload', () => {
  const {sandbox, form} = load();
  const element = {tagName: 'SELECT', form};
  sandbox.submitThisForm.call(element, element);
  assert.strictEqual(String(form.submitted.live), '0');
  assertDisplayState(form.submitted);
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
