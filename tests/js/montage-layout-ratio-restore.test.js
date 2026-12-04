'use strict';

// A custom layout saves every monitor's ratio, but selectLayout() restored the
// ratio <select> after the tiles had been sized from the previous values.
// GridStack's load fires no resize when the saved geometry matches the current
// one, so the tile kept the old height until something forced a recalculation.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(process.argv[2] ||
    path.join(__dirname, '../../web/skins/classic/views/js/montage.js'), 'utf8');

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

function makeSelect(values, initialValue) {
  const select = {
    options: values.map((value) => ({value})),
    selectedIndex: values.indexOf(initialValue),
  };
  select.options.forEach((option) => {
    Object.defineProperty(option, 'selected', {
      get() {
        return select.options[select.selectedIndex] === option;
      },
      set(selected) {
        if (selected) {
          select.selectedIndex = select.options.indexOf(option);
        } else if (select.options[select.selectedIndex] === option) {
          select.selectedIndex = -1;
        }
      },
    });
  });
  Object.defineProperty(select, 'value', {
    get() {
      return select.selectedIndex >= 0 ? select.options[select.selectedIndex].value : '';
    },
    set(value) {
      select.selectedIndex = select.options.findIndex((option) => option.value === value);
    },
  });
  return select;
}

function makeChainable() {
  return new Proxy(function() {}, {
    get: (target, prop) => (prop === 'then' ? undefined : makeChainable()),
    apply: () => makeChainable(),
  });
}

function loadMontage() {
  const ratio = makeSelect(['auto', '4:3', '16:9'], '4:3');
  const state = {calls: [], cookies: {}};
  const noop = makeChainable();
  const monitorWrapper = {
    attr() {
      return this;
    },
    removeAttr() {
      return this;
    },
  };

  const jq = (target) => {
    if (typeof target === 'string') {
      if (target === '#zmMontageLayout') {
        return {val: () => '12', trigger() {
          return this;
        }};
      }
      if (target === '#monitor1') {
        return {closest: () => monitorWrapper};
      }
      if (target === '[id ^= "liveStream"]') {
        return {each(fn) {
          fn.call({id: 'liveStream1'});
        }};
      }
      return noop;
    }
    return noop;
  };

  const sandbox = {
    console: {log() {}, warn() {}, error() {}, debug() {}},
    $j: jq,
    ResizeObserver: class {
      observe() {}
    },
    document: {
      visibilityState: 'visible',
      getElementById: (id) => {
        if (id === 'btnDeleteLayout') return {removeAttribute() {}, setAttribute() {}};
        if (id === 'liveStream1') return {id, offsetHeight: 100};
        if (id === 'm1') return {id};
        if (id === 'ratio1') return ratio;
        return null;
      },
      querySelectorAll: () => [],
      addEventListener() {},
    },
    GridStack: {
      init: () => ({compact() {}, on() {}, load() {
        return this;
      }, destroy() {}}),
    },
    ZM_PRESET_LAYOUT_NAMES: ['Auto', '1 Wide'],
    stringToNumber: (s) => parseInt(String(s).replace(/\D/g, '')),
    setCookie: (name, value) => {
      state.cookies[name] = String(value);
    },
    getCookie: (name) => state.cookies[name],
    setTimeout: () => 1,
    clearTimeout() {},
    clearInterval() {},
    setInterval: () => 1,
    innerWidth: 1000,
    innerHeight: 800,
    user: {Id: 5},
    layouts: {
      12: {
        Name: 'Ratios',
        UserId: 5,
        Positions: {
          gridStack: [{x: 0, y: 0, w: 12, h: 4}],
          monitorRatio: {1: '16:9'},
        },
      },
    },
  };
  sandbox.window = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox);
  vm.runInContext('monitors.push({id: 1, width: 1920, height: 1080});', sandbox);
  sandbox.checkRatioForAllMonitors = () => {};
  sandbox.monitorsSetScale = () => {};
  sandbox.initGridStack = () => {
    sandbox.objGridStack = {resizeToContent() {}, column() {}};
  };
  sandbox.setRatioForMonitor = (stream, id) => {
    state.calls.push({
      id,
      ratio: sandbox.getSelected(sandbox.document.getElementById('ratio' + id)),
    });
  };
  return {sandbox, state, ratio};
}

test('restoring a custom layout recalculates the saved per-monitor ratio', () => {
  const {sandbox, state, ratio} = loadMontage();
  sandbox.selectLayout(12);
  assert.strictEqual(ratio.value, '16:9', 'the select was not restored');
  assert.ok(sandbox.changedMonitors.includes(1),
      'no recalculation was requested after restoring the ratio');

  sandbox.processChangedMonitors();
  const last = state.calls[state.calls.length - 1];
  assert.deepStrictEqual(last, {id: 1, ratio: '16:9'},
      'the tile was resized from the old ratio');
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
