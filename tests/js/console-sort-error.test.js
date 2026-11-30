'use strict';

// Dragging monitors on the console posts the new order. When the server cannot
// store it, it answers 200 with result=Error; the page used to ignore that and
// keep showing the dragged order as if it had been saved.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const file = process.argv[2] ||
  path.join(__dirname, '../../web/skins/classic/views/js/console.js');
const src = fs.readFileSync(file, 'utf8');

let onResponse = null;
let tableCalls = [];
const alerts = [];
const stub = {
  bootstrapTable(cmd) {
    tableCalls.push(cmd);
    return cmd === 'getOptions' ? {sortName: 'Sequence', sortOrder: 'asc'} : stub;
  },
  on() {
    return stub;
  },
  ready() {},
  show() {},
  find() {
    return {each() {}};
  }, attr() {}, parent() {
    return stub;
  },
  sortable(cmd) {
    return cmd === 'toArray' ? ['3', '2', '1'] : stub;
  },
  length: 0,
};
const $j = () => stub;
$j.post = function(url, data, success) {
  onResponse = success;
  return {fail() {}};
};

const sandbox = {
  $j, document: {forms: {}}, window: {},
  getCookie: () => 'x', consoleRefreshTimeout: 0, showDonatePopup: false,
  icons: {}, setInterval() {}, console, thisUrl: 'x', logAjaxFail() {},
  alert: (m) => alerts.push(m),
};
vm.createContext(sandbox);
vm.runInContext(src, sandbox);

function drag(response) {
  onResponse = null;
  tableCalls = [];
  alerts.length = 0;
  sandbox.applySort.call(stub, null, null);
  assert.strictEqual(typeof onResponse, 'function', 'applySort reads the reply');
  onResponse(response);
}

drag({result: 'Error', message: 'Unable to save the monitor order: boom'});
assert.deepStrictEqual(alerts, ['Unable to save the monitor order: boom'], 'a refused order is reported');
assert.ok(tableCalls.includes('refresh'), 'a refused order reloads the table in the stored order');

drag('');
assert.deepStrictEqual(alerts, [], 'an empty reply (order saved) says nothing');
assert.ok(!tableCalls.includes('refresh'), 'an empty reply leaves the table alone');

drag(undefined);
assert.deepStrictEqual(alerts, [], 'no reply says nothing');

drag({result: 'Ok'});
assert.deepStrictEqual(alerts, [], 'an Ok reply says nothing');
assert.ok(!tableCalls.includes('refresh'), 'an Ok reply leaves the table alone');

console.log('ok console sort error');
