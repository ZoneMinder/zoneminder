'use strict';

// renderAlarmCues() picks the longer of the event length and the last frame's
// Delta to scale the cue graph. Both arrive as text ('12.00', '9.90'), and the
// comparison was between the two strings, so '12.00' counted as shorter than
// '9.90' and the graph was scaled to the last frame instead of the event.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const srcPath = path.resolve(
    process.argv[2] || path.join(__dirname, '../../web/skins/classic/views/js/event.js'));
const src = fs.readFileSync(srcPath, 'utf8');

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

function makeChainable() {
  const proxy = new Proxy(function() {}, {
    get: (target, prop) => (prop === 'then' ? undefined : proxy),
    apply: () => proxy,
  });
  return proxy;
}

// Returns the length the cue graph and its series are drawn for.
function graphLength(eventLength, lastDelta) {
  const seen = {};
  const globals = {
    $j: makeChainable(),
    $: makeChainable(),
    console: {log() {}, warn() {}, error() {}, debug() {}},
    document: {
      getElementById: () => null,
      querySelector: () => null,
      querySelectorAll: () => [],
      addEventListener: () => {},
      createElement: () => ({}),
    },
    setTimeout: () => 0, clearTimeout: () => 0, setInterval: () => 0, clearInterval: () => 0,
    getCookie: () => null, setCookie: () => {},
    eventData: {Id: '7', MonitorId: '1', StartDateTime: '2026-01-01 10:00:00', Length: eventLength},
    levelGraphSeries: (frames, length) => {
      seen.series = length;
      return {samples: [], motionMax: 0, hasAudio: false, hasScores: false};
    },
    levelGraphBands: () => [],
    renderLevelGraph: (opts) => {
      seen.graph = opts.eventLength;
      return '';
    },
  };
  const sandbox = new Proxy(globals, {
    has: () => true,
    get: (target, prop) => {
      if (prop === Symbol.unscopables) return undefined;
      if (prop in target) return target[prop];
      return globalThis[prop];
    },
    set: (target, prop, value) => {
      target[prop] = value;
      return true;
    },
  });
  globals.window = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: 'event.js'});
  assert.strictEqual(typeof globals.renderAlarmCues, 'function', 'event.js should define renderAlarmCues()');
  // event.js starts cueFrames at null, so set it after the script has run.
  globals.cueFrames = lastDelta === null ? [] : [{Delta: '1.00'}, {Delta: lastDelta}];
  globals.renderAlarmCues({width: () => 600});
  return seen;
}

console.log('event view alarm cue graph length');
test('an event longer than its last stored frame keeps its own length', () => {
  assert.strictEqual(graphLength('12.00', '9.90').graph, 12);
  assert.strictEqual(graphLength('100.50', '99.80').graph, 100.5);
  assert.strictEqual(graphLength('100.50', '99.80').series, 100.5);
});
test('a frame past the end of the event extends the graph', () => {
  assert.strictEqual(graphLength('9.50', '10.00').graph, 10);
  assert.strictEqual(graphLength('5.00', '5.50').graph, 5.5);
});
test('a length that is already a number is compared the same way', () => {
  assert.strictEqual(graphLength(12, '9.90').graph, 12);
});
test('an event with no frames uses its own length', () => {
  assert.strictEqual(graphLength('12.00', null).graph, 12);
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
