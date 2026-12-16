'use strict';

// Regression tests for PR #9129: controlMute click handling must delegate via
// handleClickGeneral() and resolve targets through getMonitorStream() rather
// than binding static per-element listeners on hardcoded view names.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    process.argv[2] ||
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');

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

function loadSkin() {
  const elements = new Map();
  const document = {
    baseURI: 'http://localhost/',
    getElementById: (id) => elements.get(id) || null,
    querySelector: () => null,
    querySelectorAll: () => [],
    addEventListener() {},
    createElement: () => ({classList: {add() {}, remove() {}, contains: () => false}}),
    body: {addEventListener() {}},
  };
  const $j = function() {
    return {on() {}, ready() {}, click() {}, ajaxSuccess() {}, length: 0};
  };
  $j.ajax = () => ({done() {}, fail() {}, always() {}});
  $j.ajaxSetup = () => {};
  $j.getJSON = () => ({done() {}, fail() {}, always() {}});

  const globals = {
    console: {log() {}, warn() {}, error() {}, debug() {}},
    document,
    $j,
    $: $j,
    currentView: 'montage',
    monitors: undefined,
    monitorStream: undefined,
    setInterval: () => 0,
    clearInterval() {},
    setTimeout: () => 0,
    clearTimeout() {},
    addEventListener() {},
    removeEventListener() {},
    dispatchEvent() {},
    Array,
    String,
    Number,
    URL,
    Date,
    Promise,
    Function,
    isNaN,
    parseInt,
    Math,
    navigator: {},
    location: {href: ''},
    screen: {},
    navbar_type: 'top',
  };
  const sandbox = new Proxy(globals, {
    has: () => true,
    get: (target, prop) => {
      if (prop === Symbol.unscopables) return undefined;
      return target[prop];
    },
  });
  globals.window = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: 'skin.js'});
  return {sandbox, elements};
}

test('delegates per-monitor controlMute click in an unlisted view', () => {
  const {sandbox} = loadSkin();
  const mon = {
    id: 5,
    mode: null,
    controlMute(m) {
      this.mode = m;
    },
  };
  sandbox.monitors = [mon];
  sandbox.handleClickGeneral({target: {id: 'controlMute5', classList: {contains: () => false}, closest: () => null}});
  assert.strictEqual(mon.mode, 'switch');
});

test('resolves nested click inside controlMute wrapper via closest()', () => {
  const {sandbox} = loadSkin();
  const mon = {
    id: 8,
    mode: null,
    controlMute(m) {
      this.mode = m;
    },
  };
  sandbox.monitors = [mon];
  const wrapper = {id: 'controlMute8'};
  sandbox.handleClickGeneral({target: {id: '', classList: {contains: () => false}, closest: (s) => (s.includes('controlMute') ? wrapper : null)}});
  assert.strictEqual(mon.mode, 'switch');
});

test('global controlMute toggles all monitors and skips ones without controlMute()', () => {
  const {sandbox} = loadSkin();
  const m1 = {
    id: 1,
    mode: null,
    controlMute(m) {
      this.mode = m;
    },
  };
  const m2 = {id: 2};
  sandbox.monitors = [m1, m2];
  sandbox.document.querySelectorAll = (s) => (s.includes('controlMute') ? [{id: 'controlMute'}, {id: 'controlMute1'}, {id: 'controlMute2'}] : []);
  sandbox.handleClickGeneral({target: {id: 'controlMute', textContent: 'volume_off', classList: {contains: () => false}, closest: () => null}});
  assert.strictEqual(m1.mode, 'off');
});

test('falls back to global controlMute() when stream has no controlMute method', () => {
  const {sandbox, elements} = loadSkin();
  const streamEl = {muted: false};
  elements.set('liveStream10', streamEl);
  sandbox.monitors = undefined;
  sandbox.monitorStream = undefined;
  sandbox.currentView = 'unrecognized_view';
  sandbox.handleClickGeneral({target: {id: 'controlMute10', classList: {contains: () => false}, closest: () => null}});
  assert.strictEqual(streamEl.muted, true);
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
