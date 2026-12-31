'use strict';

// Auto in the monitor form's resolution list (issue #14). It is not saved itself:
// a monitor without a size takes it from the camera, so while it is chosen the size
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
};

// choice: what the resolution list shows; undefined for a type whose list has no Auto
function form(choice, overrides) {
  const elements = [];
  const all = Object.assign({}, values, overrides || {});
  Object.keys(all).forEach((name) => {
    const el = {name: name, id: name, nodeName: 'INPUT', value: all[name],
      readOnly: false, disabled: false, placeholder: '', dataset: {}};
    elements.push(el);
    elements[name] = el;
  });
  const options = (choice === undefined ? [] : ['auto']).concat(['', '640x480', '1920x1080']);
  const select = {name: 'dimensions_select', nodeName: 'SELECT', value: choice === undefined ? '' : choice,
    options: options.map((value) => ({value: value}))};
  elements.push(select);
  elements[select.name] = select;
  return {elements: elements};
}
const auto = 'auto';
const custom = '';
const choose = (f, value) => f.elements['dimensions_select'].value = value;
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

test('Auto needs no size', () => {
  const r = validate(form(auto));
  assert.strictEqual(r.alerts, '');
  assert.strictEqual(r.result, true);
});

[['Custom', custom], ['a list without Auto', undefined]].forEach(([name, choice]) => {
  test(name + ' needs a size', () => {
    const r = validate(form(choice));
    assert.strictEqual(r.result, false);
    assert(r.alerts.includes('BadWidth'));
    assert(r.alerts.includes('BadHeight'));
  });
});

test('choosing Auto empties the size fields and locks them', () => {
  const f = form(auto, {'newMonitor[Width]': '640', 'newMonitor[Height]': '480'});
  update(f);
  assert.deepStrictEqual([width(f).value, height(f).value], ['', '']);
  assert.deepStrictEqual([width(f).readOnly, height(f).readOnly], [true, true]);
  assert.strictEqual(width(f).placeholder, 'Auto');
});

test('the last size the camera sent is shown', () => {
  const f = seen(form(auto));
  update(f);
  assert.deepStrictEqual([width(f).placeholder, height(f).placeholder], ['1920', '1080']);
  assert.deepStrictEqual([width(f).value, height(f).value], ['', '']);
});

test('choosing Custom unlocks them, starting from that size', () => {
  const f = seen(form(auto));
  update(f);
  choose(f, custom);
  update(f);
  assert.deepStrictEqual([width(f).readOnly, height(f).readOnly], [false, false]);
  assert.strictEqual(width(f).placeholder, '');
  assert.deepStrictEqual([width(f).value, height(f).value], ['1920', '1080']);
});

test('or from the one that was typed', () => {
  const f = seen(form(custom, {'newMonitor[Width]': '640', 'newMonitor[Height]': '480'}));
  update(f);
  assert.deepStrictEqual([width(f).value, height(f).value], ['640', '480']);
  for (const choice of [auto, custom]) {
    choose(f, choice);
    update(f);
  }
  assert.deepStrictEqual([width(f).value, height(f).value], ['640', '480']);
});

test('a camera that was never seen leaves them empty', () => {
  const f = form(custom);
  width(f).dataset.last = height(f).dataset.last = '0';
  update(f);
  assert.deepStrictEqual([width(f).value, height(f).value], ['', '']);
});

test('a list without Auto is left alone', () => {
  const f = form(undefined, {'newMonitor[Width]': '640', 'newMonitor[Height]': '480'});
  update(f);
  assert.strictEqual(width(f).readOnly, false);
  assert.strictEqual(width(f).value, '640');
});

test('the memory estimate waits for a size', () => {
  assert.strictEqual(update(form(auto)), 'RamAfterDetection');
});

test('uses the last one the camera sent', () => {
  // (3 + 5) images of 1920x1080 at 4 bytes a pixel
  assert(update(seen(form(auto))).startsWith('Min: 66355200B'));
});

test('and the typed one when there is one', () => {
  const size = {'newMonitor[Width]': '640', 'newMonitor[Height]': '480'};
  assert(update(seen(form(custom, size))).startsWith('Min: 9830400B'));
});

console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
