'use strict';

// The control caps table drops its selection on every reload (refresh, search,
// sort, page change, column toggle) without firing an uncheck event, so the
// Add New button stayed disabled and the other toolbar buttons kept acting on
// a selection that no longer existed.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const file = process.argv[2] ||
  path.join(__dirname, '../../web/skins/classic/views/js/controlcaps.js');
const src = fs.readFileSync(file, 'utf8');

function button(disabled) {
  return {disabled, prop(k, v) {
    this[k] = v;
  }};
}

let selected = [];
const handlers = {};
const table = {
  bootstrapTable: (cmd) => (cmd === 'getSelections' ? selected : undefined),
  on(names, fn) {
    names.split(/\s+/).forEach((n) => handlers[n] = fn);
    return table;
  },
  show() {},
};
const buttons = {
  '#controlTable': table,
  '#addNewBtn': button(false),
  '#editBtn': button(true),
  '#cloneBtn': button(true),
  '#deleteBtn': button(true),
};
const el = () => ({addEventListener() {}, ready() {}, prop() {}});
const sandbox = {
  $j: Object.assign((sel) => buttons[sel] || el(), {map: () => []}),
  canEdit: {Control: true}, icons: {},
  document: {referrer: '', getElementById: el, addEventListener() {}},
  window: {}, console, thisUrl: '?', strip_html: (s) => s,
  getCookie: () => 'set',
};
vm.createContext(sandbox);
vm.runInContext(src, sandbox);

// Wire the globals that the DOMContentLoaded handler normally sets.
sandbox.tableControlCaps = table;
sandbox.addNewBtnControlCaps = buttons['#addNewBtn'];
sandbox.editBtnControlCaps = buttons['#editBtn'];
sandbox.cloneBtnControlCaps = buttons['#cloneBtn'];
sandbox.deleteBtnControlCaps = buttons['#deleteBtn'];
vm.runInContext('initPageControlCaps()', sandbox);

// Fire an event the way bootstrap-table does
const fire = (name) => {
  assert.ok(handlers[name], name + ' is not bound');
  handlers[name]();
};

selected = [{Id: 1}];
fire('check.bs.table');
assert.ok(buttons['#addNewBtn'].disabled, 'add new disabled after select');
assert.strictEqual(buttons['#editBtn'].disabled, false, 'edit enabled after select');
assert.strictEqual(buttons['#cloneBtn'].disabled, false, 'clone enabled after select');
assert.strictEqual(buttons['#deleteBtn'].disabled, false, 'delete enabled after select');

// Reload: selection is gone, no uncheck event fires, only the body is redrawn
selected = [];
fire('post-body.bs.table');
assert.ok(!buttons['#addNewBtn'].disabled, 'add new enabled after reload');
assert.strictEqual(buttons['#editBtn'].disabled, true, 'edit disabled after reload');
assert.strictEqual(buttons['#cloneBtn'].disabled, true, 'clone disabled after reload');
assert.strictEqual(buttons['#deleteBtn'].disabled, true, 'delete disabled after reload');
console.log('ok - control caps buttons follow the selection across reloads');
