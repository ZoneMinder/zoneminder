'use strict';

// "Detect automatically" on the monitor form (issue #14). It is not saved itself:
// a monitor without a size takes it from the camera, so while it is ticked the size
// fields are empty and can't be edited. They show the last size the camera sent.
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
      readOnly: false, disabled: false, placeholder: '', dataset: {}};
    elements.push(el);
    elements[name] = el;
  });
  if (box) {
    const el = Object.assign({name: 'autoResolution', nodeName: 'INPUT', value: '1', type: 'checkbox'}, box);
    elements.push(el);
    elements[el.name] = el;
  }
  return {elements: elements};
}
const ticked = {checked: true};
const unticked = {checked: false};
const width = (f) => f.elements['newMonitor[Width]'];
const height = (f) => f.elements['newMonitor[Height]'];
// The camera was last seen at 1920x1080
function seen(f) {
  width(f).dataset.last = '1920';
  height(f).dataset.last = '1080';
  return f;
}

function context(f) {
  const alerts = [];
  const ram = {innerHTML: ''};
  const ctx = vm.createContext({
    monitorNames: {},
    rtspStreamNames: {},
    ZM_FfmpegOptions: {badEntries: () => []},
    alert: (m) => alerts.push(m),
    confirm: () => true,
    resolutionPlaceholder: 'Auto',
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

[['an unticked box', unticked], ['a form without the box', undefined]].forEach(([name, box]) => {
  test(name + ' needs a size', () => {
    const r = validate(form(box));
    assert.strictEqual(r.result, false);
    assert(r.alerts.includes('BadWidth'));
    assert(r.alerts.includes('BadHeight'));
  });
});

test('ticking the box empties the size fields and locks them', () => {
  const f = form(ticked, {'newMonitor[Width]': '640', 'newMonitor[Height]': '480'});
  update(f);
  assert.deepStrictEqual([width(f).value, height(f).value], ['', '']);
  assert.deepStrictEqual([width(f).readOnly, height(f).readOnly], [true, true]);
  assert.strictEqual(f.elements['dimensions_select'].disabled, true);
  assert.strictEqual(width(f).placeholder, 'Auto');
});

test('the last size the camera sent is shown', () => {
  const f = seen(form(ticked));
  update(f);
  assert.deepStrictEqual([width(f).placeholder, height(f).placeholder], ['1920', '1080']);
  assert.deepStrictEqual([width(f).value, height(f).value], ['', '']);
});

test('unticking the box unlocks them, starting from that size', () => {
  const f = seen(form(ticked));
  update(f);
  f.elements['autoResolution'].checked = false;
  update(f);
  assert.deepStrictEqual([width(f).readOnly, height(f).readOnly], [false, false]);
  assert.strictEqual(f.elements['dimensions_select'].disabled, false);
  assert.strictEqual(f.elements['dimensions_select'].value, '1920x1080');
  assert.strictEqual(width(f).placeholder, '');
  assert.deepStrictEqual([width(f).value, height(f).value], ['1920', '1080']);
});

test('or from the one that was typed', () => {
  const f = seen(form(unticked, {'newMonitor[Width]': '640', 'newMonitor[Height]': '480'}));
  update(f);
  assert.deepStrictEqual([width(f).value, height(f).value], ['640', '480']);
  for (const checked of [true, false]) {
    f.elements['autoResolution'].checked = checked;
    update(f);
  }
  assert.deepStrictEqual([width(f).value, height(f).value], ['640', '480']);
});

test('a camera that was never seen leaves them empty', () => {
  const f = form(unticked);
  width(f).dataset.last = height(f).dataset.last = '0';
  update(f);
  assert.deepStrictEqual([width(f).value, height(f).value], ['', '']);
});

test('a form without the box is left alone', () => {
  const f = form(undefined, {'newMonitor[Width]': '640', 'newMonitor[Height]': '480'});
  update(f);
  assert.strictEqual(width(f).readOnly, false);
  assert.strictEqual(width(f).value, '640');
  assert.strictEqual(f.elements['dimensions_select'].disabled, false);
});

test('the memory estimate waits for a size', () => {
  assert.strictEqual(update(form(ticked)), 'RamAfterDetection');
});

test('uses the last one the camera sent', () => {
  // (3 + 5) images of 1920x1080 at 4 bytes a pixel
  assert(update(seen(form(ticked))).startsWith('Min: 66355200B'));
});

test('and the typed one when there is one', () => {
  const size = {'newMonitor[Width]': '640', 'newMonitor[Height]': '480'};
  assert(update(seen(form(unticked, size))).startsWith('Min: 9830400B'));
});

console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
