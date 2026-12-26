'use strict';

// "Detect automatically" on the monitor form (issue #14). While it is ticked the
// size comes from the camera: the size fields can't be edited, and may be empty
// because the camera has not been seen yet.
//
// validateForm lives in a php file, so it is cut out by name and the
// translate() echoes are replaced by the key they would print.
//
// Run: node tests/js/monitor-auto-resolution.test.js

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const views = path.join(__dirname, '../../web/skins/classic/views/js');
const phpSrc = fs.readFileSync(path.join(views, 'monitor.js.php'), 'utf8');
const jsSrc = fs.readFileSync(path.join(views, 'monitor.js'), 'utf8');

function cut(src, from, to) {
  const start = src.indexOf(from);
  const end = src.indexOf(to, start);
  assert(start >= 0 && end > start, from + ' not found');
  return src.substring(start, end);
}
const validateForm = cut(phpSrc, 'function validateForm(form) {', 'function updateMethods(element) {')
    .replace(/<\?php echo translate\('([^']*)'\) \?>/g, '$1');
const formFunctions = cut(jsSrc, 'function autoResolution(form) {', 'function updateMarker() {');

let failed = 0;
let passed = 0;
function test(name, fn) {
  try {
    fn();
    console.log('  ok ' + name);
    passed++;
  } catch (e) {
    console.error('  FAIL ' + name + '\n    ' + e.message);
    failed++;
  }
}

const values = {
  'newMonitor[Name]': 'Door',
  'newMonitor[Type]': 'Ffmpeg',
  'newMonitor[Path]': 'rtsp://camera/stream',
  'newMonitor[VideoWriter]': '0',
  'newMonitor[EncoderParameters]': '',
  'newMonitor[AnalysisFPSLimit]': '',
  'newMonitor[MaxFPS]': '',
  'newMonitor[AlarmMaxFPS]': '',
  'newMonitor[Colours]': '4',
  'newMonitor[Width]': '',
  'newMonitor[Height]': '',
  'newMonitor[ImageBufferCount]': '3',
  'newMonitor[WarmupCount]': '0',
  'newMonitor[PreEventCount]': '5',
  'newMonitor[PostEventCount]': '5',
  'newMonitor[StreamReplayBuffer]': '0',
  'newMonitor[MaxImageBufferCount]': '0',
  'newMonitor[AlarmFrameCount]': '1',
  'newMonitor[SectionLength]': '600',
  'newMonitor[AnalysisUpdateDelay]': '0',
  'newMonitor[FPSReportInterval]': '100',
  'newMonitor[MotionFrameSkip]': '0',
  'newMonitor[WebColour]': '#ff0000',
  'newMonitor[RTSPStreamName]': '',
  'dimensions_select': '',
};

// box: undefined for a form that doesn't have it, else {type, checked}
function form(box, overrides) {
  const elements = [];
  const all = Object.assign({}, values, overrides || {});
  Object.keys(all).forEach((name) => {
    const el = {name: name, id: name, nodeName: 'INPUT', value: all[name],
      readOnly: false, disabled: false, placeholder: ''};
    elements.push(el);
    elements[name] = el;
  });
  if (box) {
    const el = Object.assign({name: 'newMonitor[AutoResolution]', nodeName: 'INPUT', value: '1'}, box);
    elements.push(el);
    elements[el.name] = el;
  }
  return {elements: elements};
}
const ticked = {type: 'checkbox', checked: true};
const unticked = {type: 'checkbox', checked: false};
const hidden = {type: 'hidden', checked: false};

function context(f) {
  const alerts = [];
  const ram = {innerHTML: ''};
  const ctx = vm.createContext({
    monitorNames: {},
    rtspStreamNames: {},
    ZM_FfmpegOptions: {badEntries: () => []},
    alert: (m) => alerts.push(m),
    confirm: () => true,
    resolutionNotDetected: 'ResolutionNotDetected',
    ramAfterDetection: 'RamAfterDetection',
    human_filesize: (size) => size + 'B',
    document: {
      getElementById: (id) => id == 'contentForm' ? f : id == 'estimated_ram_use' ? ram : f.elements[id],
      querySelectorAll: (q) => [f.elements[q.match(/name="([^"]*)"/)[1]]],
    },
  });
  vm.runInContext(validateForm + formFunctions, ctx);
  return {ctx, alerts, ram};
}
function validate(f) {
  const c = context(f);
  return {result: vm.runInContext('validateForm', c.ctx)(f), alerts: c.alerts.join('\n')};
}
function update(f) {
  const c = context(f);
  vm.runInContext('updateAutoResolution', c.ctx)();
  return c.ram.innerHTML;
}

test('a ticked box needs no size', () => {
  const r = validate(form(ticked));
  assert.strictEqual(r.alerts, '');
  assert.strictEqual(r.result, true);
});

[['an unticked box', unticked], ['a form without the box', undefined],
  ['a type that only carries the value along', hidden]].forEach(([name, box]) => {
  test(name + ' needs a size', () => {
    const r = validate(form(box));
    assert.strictEqual(r.result, false);
    assert(r.alerts.includes('BadWidth'));
    assert(r.alerts.includes('BadHeight'));
  });
});

test('ticking the box locks the size fields', () => {
  const f = form(ticked);
  update(f);
  assert.strictEqual(f.elements['newMonitor[Width]'].readOnly, true);
  assert.strictEqual(f.elements['newMonitor[Height]'].readOnly, true);
  assert.strictEqual(f.elements['dimensions_select'].disabled, true);
  assert.strictEqual(f.elements['newMonitor[Width]'].placeholder, 'ResolutionNotDetected');
});

test('unticking it unlocks them', () => {
  const f = form(ticked);
  update(f);
  f.elements['newMonitor[AutoResolution]'].checked = false;
  update(f);
  assert.strictEqual(f.elements['newMonitor[Width]'].readOnly, false);
  assert.strictEqual(f.elements['newMonitor[Height]'].readOnly, false);
  assert.strictEqual(f.elements['dimensions_select'].disabled, false);
  assert.strictEqual(f.elements['newMonitor[Width]'].placeholder, '');
});

test('a form without the box is left alone', () => {
  const f = form(undefined, {'newMonitor[Width]': '640', 'newMonitor[Height]': '480'});
  update(f);
  assert.strictEqual(f.elements['newMonitor[Width]'].readOnly, false);
  assert.strictEqual(f.elements['dimensions_select'].disabled, false);
});

test('the memory estimate waits for a size', () => {
  assert.strictEqual(update(form(ticked)), 'RamAfterDetection');
});

test('and is worked out once there is one', () => {
  const size = {'newMonitor[Width]': '640', 'newMonitor[Height]': '480'};
  // (3 + 5) images of 640x480 at 4 bytes a pixel
  assert(update(form(ticked, size)).startsWith('Min: 9830400B'));
});

console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
