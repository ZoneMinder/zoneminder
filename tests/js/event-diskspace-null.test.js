'use strict';

// An event that is still recording has a NULL DiskSpace until it is finalised,
// and the event view's details table rendered that as "null on <storage>".
// getStat() has to leave the cell empty instead, without changing a real size.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/views/js/event.js'), 'utf8');
const skin = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');
// The shipped escapeHTML() and human_filesize(), not copies of them
const escapeSrc = skin.match(/^function escapeHTML\(text\) \{[\s\S]*?^\}/m)[0];
const sizeSrc = skin.match(/^function human_filesize\(size, precision = 2\) \{[\s\S]*?^\}/m)[0];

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
    eventDataStrings: {DiskSpace: 'Disk Space'},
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
  vm.runInContext(sizeSrc, sandbox, {filename: 'skin.js'});
  vm.runInContext(src, sandbox, {filename: 'event.js'});
  assert.strictEqual(typeof globals.getStat, 'function', 'event.js should define getStat()');
  return {getStat: globals.getStat, cells};
}

console.log('event details DiskSpace for an unfinished event');
test('a NULL DiskSpace is empty text, not "null on <storage>"', () => {
  const {getStat, cells} = loadEventJs({Id: '7', DiskSpace: null, Storage: 'Default'});
  getStat();
  assert.strictEqual(cells['Disk Space'], '');
});
test('an undefined DiskSpace is empty text too', () => {
  const {getStat, cells} = loadEventJs({Id: '7', Storage: 'Default'});
  getStat();
  assert.strictEqual(cells['Disk Space'], '');
});
test('a formatted size is shown with its storage', () => {
  const {getStat, cells} = loadEventJs({Id: '7', DiskSpace: '1.2 MB', Storage: 'Default'});
  getStat();
  assert.strictEqual(cells['Disk Space'], '1.2 MB on Default');
});
test('a byte count from the status request is formatted', () => {
  const {getStat, cells} = loadEventJs({Id: '7', DiskSpace: '2048', Storage: 'Default'});
  getStat();
  assert.strictEqual(cells['Disk Space'], '2kB on Default');
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
