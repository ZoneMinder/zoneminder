'use strict';

// The event view's details table (getStat() in event.js) formatted the Duration
// through a Date, so an event that ran for more than a day showed its time of
// day: 25 hours printed as 01:00:00. The events list already counts hours
// without wrapping.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const srcPath = path.resolve(
    process.argv[2] || path.join(__dirname, '../../web/skins/classic/views/js/event.js'));
const src = fs.readFileSync(srcPath, 'utf8');
const skin = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');
const escapeSrc = skin.match(/^function escapeHTML\(text\) \{[\s\S]*?^\}/m)[0];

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

// getStat() builds a <th> with .text() and a <td> with .html(); record what
// each cell is given, keyed by the row's label.
function loadEventJs(eventData) {
  const cells = {};
  let label = null;
  function element(tag) {
    const el = {
      addClass: () => el,
      text(t) {
        if (tag === 'th') label = t;
        return el;
      },
      html(h) {
        if (tag === 'td') cells[label] = h;
        return el;
      },
      append: () => el,
      empty: () => el,
    };
    return el;
  }
  const $j = function(sel) {
    const m = typeof sel === 'string' && sel.match(/^<(\w+)/);
    return m ? element(m[1]) : makeChainable();
  };
  $j.each = (obj, fn) => Object.keys(obj).forEach((k) => fn(k, obj[k]));

  const globals = {
    $j: $j,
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
    eventData: eventData,
    eventDataStrings: {Length: 'Duration'},
    canView: {Monitors: false},
    translate: {},
    isEmpty: (o) => !o || Object.keys(o).length === 0,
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
  vm.runInContext(escapeSrc, sandbox, {filename: 'skin.js'});
  vm.runInContext(src, sandbox, {filename: 'event.js'});
  assert.strictEqual(typeof globals.getStat, 'function', 'event.js should define getStat()');
  return {getStat: globals.getStat, cells};
}

function duration(length) {
  const {getStat, cells} = loadEventJs({Id: '7', Name: 'E', MonitorId: '1', Length: length});
  getStat();
  return cells['Duration'];
}

console.log('event details table duration');
test('a duration under a day is shown as hours, minutes and seconds', () => {
  assert.strictEqual(duration('3725'), '01:02:05');
  assert.strictEqual(duration('59'), '00:00:59');
  assert.strictEqual(duration('3600'), '01:00:00');
});
test('fractions of a second are dropped', () => {
  assert.strictEqual(duration('12.99'), '00:00:12');
  assert.strictEqual(duration(65.5), '00:01:05');
});
test('a zero duration given as text is 00:00:00', () => {
  assert.strictEqual(duration('0'), '00:00:00');
});
test('a duration over a day keeps counting hours', () => {
  assert.strictEqual(duration('90000'), '25:00:00');
  assert.strictEqual(duration('86400'), '24:00:00');
  assert.strictEqual(duration('360000'), '100:00:00');
});
test('no duration leaves the cell empty', () => {
  assert.ok(!duration(''), 'got ' + duration(''));
  assert.ok(!duration(null), 'got ' + duration(null));
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
