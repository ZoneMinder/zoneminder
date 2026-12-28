'use strict';

// clicknav() capped a window that crossed the present by moving only maxTime
// back, so the window shrank to half its length: events in the left half
// disappeared, the rest were stretched across the width, and the playhead fell
// outside the new range. The timeline slides both ends back; montage review's
// navigation must do the same, and carry the playhead with them.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    process.argv[2] ||
      path.join(__dirname, '../../web/skins/classic/views/js/montagereview.js'), 'utf8');

function extract(name) {
  const start = src.indexOf('function ' + name + '(');
  assert.ok(start >= 0, name + ' not found');
  let depth = 0;
  for (let i = src.indexOf('{', start); i < src.length; i++) {
    if (src[i] === '{') depth++;
    if (src[i] === '}' && --depth === 0) return src.slice(start, i + 1);
  }
  throw new Error('unterminated ' + name);
}

const NOW = 1000000;

function run(minSecs, maxSecs, currentTimeSecs) {
  const cookies = {};
  const sandbox = {
    Date: {now: () => NOW * 1000},
    secs2inputstr: (s) => 'T' + s,
    secs2dbstr: (s) => 'D' + s,
    setCookie: (name, value) => {
      cookies[name] = value;
    },
    currentDisplayInterval: 1,
    currentTimeSecs: currentTimeSecs,
    currentView: 'montagereview',
    fitMode: 0,
    numMonitors: 0,
    monitorPtr: [],
    monitorZoomScale: [],
    $j: () => [{value: 0}],
    speeds: [1],
    window: {},
  };
  vm.createContext(sandbox);
  vm.runInContext(extract('clicknav') + '\nclicknav(' + minSecs + ',' + maxSecs + ',0);', sandbox);
  const uri = sandbox.window.location;
  const min = Number(/[?&]minTime=T(-?\d+)/.exec(uri)[1]);
  const max = Number(/[?&]maxTime=T(-?\d+)/.exec(uri)[1]);
  const cur = /[?&]current=D(-?\d+)/.exec(uri);
  return {min, max, current: cur ? Number(cur[1]) : null, cookies};
}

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

test('a pan that crosses the present slides back instead of shrinking', () => {
  // A one hour window centred on now, playhead ten minutes in.
  const r = run(NOW - 1800, NOW + 1800, NOW - 1200);
  assert.strictEqual(r.max, NOW, 'maxTime should stop at now');
  assert.strictEqual(r.max - r.min + 1, 3601, 'window should keep its length');
  assert.strictEqual(r.current, NOW - 1200 - 1800, 'playhead should move with the window');
});

test('a zoom out at the live edge keeps its doubled range', () => {
  // click_zoomout doubles the range around the playhead at now.
  const r = run(NOW - 3600, NOW + 3600, NOW);
  assert.strictEqual(r.max, NOW, 'maxTime should stop at now');
  assert.strictEqual(r.max - r.min + 1, 7201, 'window should keep the zoomed length');
  assert.strictEqual(r.current, NOW - 3600, 'playhead should stay in the shifted window');
});

test('a window wholly in the past is left alone', () => {
  const r = run(NOW - 7200, NOW - 3600, NOW - 5400);
  assert.strictEqual(r.min, NOW - 7200);
  assert.strictEqual(r.max, NOW - 3600);
  assert.strictEqual(r.current, NOW - 5400);
});

console.log('');
console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
