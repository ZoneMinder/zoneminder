'use strict';

// Choosing a manufacturer on the monitor form asks for that manufacturer's
// models and fills the Model list when the reply comes. A reply that arrived
// after the choice had changed still filled the list: with a slow answer for
// the first manufacturer, the second one's list got the first one's models
// added to it, and clearing the manufacturer left a list of models behind
// that belong to no chosen manufacturer. A model picked from it was saved.
//
// Run: node tests/js/monitor-models-stale-reply.test.js

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(process.env.MONITOR_JS ||
    path.join(__dirname, '../../web/skins/classic/views/js/monitor.js'), 'utf8');

let passed = 0;
let failed = 0;
function test(name, fn) {
  try {
    fn();
    console.log('  ok ' + name);
    passed++;
  } catch (e) {
    console.error('  FAIL ' + name);
    console.error('    ' + e.message);
    failed++;
  }
}

function load() {
  const list = {options: [], alerts: []};
  const requests = [];
  const $j = (selector) => {
    const api = {
      length: 1,
      empty: () => {
        if (selector === '[name="newMonitor[ModelId]"]') list.options = [];
        return api;
      },
      append: (html) => {
        if (selector === '[name="newMonitor[ModelId]"]') {
          list.options.push(typeof html === 'string' ? html : html.text);
        }
        return api;
      },
      attr: () => api,
      text: (t) => {
        api.text = t;
        return api;
      },
      prop: () => api,
      show: () => api,
      hide: () => api,
      chosen: () => api,
    };
    // $j('<option></option>') builds the entry; remember its name
    if (selector === '<option></option>') {
      const entry = {text: null};
      entry.attr = () => entry;
      entry.text = (t) => {
        entry.text = t;
        return entry;
      };
      return entry;
    }
    return api;
  };
  $j.each = (items, fn) => items.forEach((item, i) => fn(i, item));
  $j.getJSON = (url, cb) => requests.push({url, cb});
  const globals = {
    console: {log() {}, error() {}, warn() {}},
    addEventListener: () => {},
    document: {getElementById: () => null, querySelectorAll: () => []},
    thisUrl: 'index.php',
    alert: (m) => list.alerts.push(m),
    $j: $j,
  };
  const sandbox = new Proxy(globals, {
    has: () => true,
    get: (target, prop) => (prop === Symbol.unscopables ? undefined : target[prop]),
    set: (target, prop, value) => {
      target[prop] = value;
      return true;
    },
  });
  globals.window = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: 'monitor.js'});
  return {globals, list, requests};
}

function manufacturerSelect(value) {
  const input = {style: {display: ''}, disabled: false, value: ''};
  const select = {value: value, form: {elements: {'newMonitor[Manufacturer]': input}}};
  return select;
}

function reply(request, names) {
  request.cb({result: 'Ok', models: names.map((n, i) => ({Id: i + 1, Name: n}))});
}

test('a single reply fills the Model list', () => {
  const {globals, list, requests} = load();
  globals['ManufacturerId_onchange'](manufacturerSelect('7')); // eslint-disable-line new-cap
  reply(requests[0], ['P3225', 'M1065']);
  assert.deepStrictEqual(list.options.slice(1), ['P3225', 'M1065']);
});

test('a late reply for the first manufacturer does not add to the second one\'s list', () => {
  const {globals, list, requests} = load();
  globals['ManufacturerId_onchange'](manufacturerSelect('7')); // eslint-disable-line new-cap
  globals['ManufacturerId_onchange'](manufacturerSelect('8')); // eslint-disable-line new-cap
  reply(requests[1], ['Hero9']);
  reply(requests[0], ['P3225', 'M1065']);
  assert.deepStrictEqual(list.options.slice(1), ['Hero9']);
});

test('the first reply arriving before the second is dropped too', () => {
  const {globals, list, requests} = load();
  globals['ManufacturerId_onchange'](manufacturerSelect('7')); // eslint-disable-line new-cap
  globals['ManufacturerId_onchange'](manufacturerSelect('8')); // eslint-disable-line new-cap
  reply(requests[0], ['P3225', 'M1065']);
  reply(requests[1], ['Hero9']);
  assert.deepStrictEqual(list.options.slice(1), ['Hero9']);
});

test('choosing the same manufacturer again is filled once', () => {
  const {globals, list, requests} = load();
  globals['ManufacturerId_onchange'](manufacturerSelect('7')); // eslint-disable-line new-cap
  globals['ManufacturerId_onchange'](manufacturerSelect('8')); // eslint-disable-line new-cap
  globals['ManufacturerId_onchange'](manufacturerSelect('7')); // eslint-disable-line new-cap
  reply(requests[0], ['P3225']);
  reply(requests[2], ['P3225']);
  reply(requests[1], ['Hero9']);
  assert.deepStrictEqual(list.options.slice(1), ['P3225']);
});

test('a reply after the manufacturer was cleared leaves the list at Unknown', () => {
  const {globals, list, requests} = load();
  globals['ManufacturerId_onchange'](manufacturerSelect('7')); // eslint-disable-line new-cap
  globals['ManufacturerId_onchange'](manufacturerSelect('')); // eslint-disable-line new-cap
  reply(requests[0], ['P3225', 'M1065']);
  assert.strictEqual(list.options.length, 1);
  assert.ok(/value=""/.test(list.options[0]));
});

test('a refused reply for the manufacturer still chosen is reported, a stale one is not', () => {
  const {globals, list, requests} = load();
  globals['ManufacturerId_onchange'](manufacturerSelect('7')); // eslint-disable-line new-cap
  globals['ManufacturerId_onchange'](manufacturerSelect('8')); // eslint-disable-line new-cap
  requests[0].cb({result: 'Error'});
  assert.deepStrictEqual(list.alerts, []);
  requests[1].cb({result: 'Error'});
  assert.deepStrictEqual(list.alerts, ['Error']);
});

console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
