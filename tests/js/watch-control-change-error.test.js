'use strict';

// A failing zmu makes ajax/v4l2_settings.php answer {"result":"Error"}. The
// slider must go back to its last applied value and the user must see why,
// not stay on a value that was never applied.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

function extractFunction(src, name) {
  const start = src.search(new RegExp('function\\s+' + name + '\\s*\\('));
  if (start < 0) throw new Error('function ' + name + ' not found');
  const open = src.indexOf('{', start);
  let depth = 0;
  let quote = null;
  for (let i = open; i < src.length; i++) {
    const c = src[i];
    if (quote) {
      if (c === '\\') i++;
      else if (c === quote) quote = null;
      continue;
    }
    if (c === '\'' || c === '"' || c === '`') {
      quote = c;
    } else if (c === '{') {
      depth++;
    } else if (c === '}') {
      depth--;
      if (depth === 0) return src.slice(start, i + 1);
    }
  }
  throw new Error('unterminated function ' + name);
}

const file = process.argv[2] ||
  path.join(__dirname, '../../web/skins/classic/views/js/watch.js');
const src = fs.readFileSync(file, 'utf8');

function load() {
  const state = {alerts: [], done: null};
  const req = {
    done(f) {
      state.done = f;
      return req;
    },
    fail() {
      return req;
    },
  };
  const $j = () => ({length: 0, val() {}, attr() {}});
  $j.getJSON = () => req;
  const sandbox = {
    $j,
    zmAuth: {appendTo: (u) => u},
    monitorUrl: 'index.php',
    monitorId: 1,
    alert: (m) => state.alerts.push(m),
    console,
    logAjaxFail() {},
  };
  vm.createContext(sandbox);
  vm.runInContext(extractFunction(src, 'changeControl'), sandbox);
  return {state, changeControl: sandbox.changeControl};
}

let failed = 0;
function test(name, fn) {
  try {
    fn();
    console.log('  ok ' + name);
  } catch (e) {
    failed++;
    console.error('  FAIL ' + name + '\n    ' + e.message);
  }
}

test('a zmu failure shows the message and restores the slider', () => {
  const {state, changeControl} = load();
  const input = {name: 'brightness', value: '80', defaultValue: '50'};
  changeControl({target: input});
  state.done({result: 'Error', message: 'zmu failed'});
  assert.deepStrictEqual(state.alerts, ['zmu failed']);
  assert.strictEqual(input.value, '50');
});

test('after a success a later failure goes back to the applied value', () => {
  const {state, changeControl} = load();
  const input = {name: 'brightness', value: '70', defaultValue: '50'};
  changeControl({target: input});
  state.done({result: 'Ok', controls: []});
  input.value = '90';
  changeControl({target: input});
  state.done({result: 'Error', message: 'zmu failed'});
  assert.strictEqual(input.value, '70');
});

test('a success shows no message', () => {
  const {state, changeControl} = load();
  const input = {name: 'hue', value: '10', defaultValue: '0'};
  changeControl({target: input});
  state.done({result: 'Ok', controls: []});
  assert.deepStrictEqual(state.alerts, []);
  assert.strictEqual(input.value, '10');
});

process.exit(failed ? 1 : 0);
