'use strict';

// bootstrap-table rebuilds the tbody from the row data it cached at init when
// it sorts or toggles a column. The cached cells hold the Mark checkbox HTML,
// so the rebuilt boxes come back unchecked and without the onclick that
// dataOnClickThis() attached at page load, while the Delete button keeps the
// enabled state configureDeleteButton() gave it. The visible bulk action then
// no longer matches the rows selected.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.join(__dirname, '../..');
const skinSrc = fs.readFileSync(
    path.join(root, 'web/skins/classic/js/skin.js'), 'utf8');

function makeMark(form) {
  return {
    name: 'markUids[]',
    checked: true,
    form: form,
    onclick: null,
    getAttribute(attr) {
      return attr === 'data-on-click-this' ? 'configureDeleteButton' : null;
    },
  };
}

const form = {deleteBtn: {disabled: false}, elements: []};
const marks = [makeMark(form), makeMark(form)];
form.elements = marks.concat([form.deleteBtn]);

const table = {
  querySelector: () => marks[0],
  closest: () => form,
};

const documentStub = {
  getElementById: () => null,
  querySelectorAll: () => marks,
  createElement: () => ({}),
  head: {appendChild() {}},
  body: {appendChild() {}},
  addEventListener() {},
};
const windowStub = {
  addEventListener() {},
  configureDeleteButton() {},
  crypto: {},
};
const $j = function() {
  return {on() {}, ready() {}, ajaxSetup() {}};
};
$j.isFunction = () => false;

const sandbox = {
  $j: $j,
  document: documentStub,
  window: windowStub,
  currentView: 'none',
  console: console,
  icons: {},
};
vm.createContext(sandbox);
vm.runInContext(skinSrc, sandbox);

assert.strictEqual(typeof sandbox.refreshMarkedTable, 'function',
    'a table refresh must reconcile marks and the Delete button');

// A sort or column toggle rebuilt the rows: boxes unchecked, inline handlers gone,
// Delete still enabled from the selection it had before the rebuild.
marks.forEach((mark) => {
  mark.checked = false;
  mark.onclick = null;
});
form.deleteBtn.disabled = false;

sandbox.refreshMarkedTable(table);

assert.strictEqual(form.deleteBtn.disabled, true,
    'Delete must be disabled when the rebuilt table has nothing marked');
assert.strictEqual(typeof marks[0].onclick, 'function',
    'rebuilt Mark box gets its click handler back');
assert.strictEqual(typeof marks[1].onclick, 'function',
    'every rebuilt Mark box gets its click handler back');

// A row that is still marked after the rebuild keeps Delete enabled.
marks[1].checked = true;
form.deleteBtn.disabled = true;
sandbox.refreshMarkedTable(table);
assert.strictEqual(form.deleteBtn.disabled, false,
    'Delete stays enabled while a rebuilt row is marked');

// The options tables must run the reconciliation after each render.
for (const view of ['_options_users.php', '_options_servers.php', '_options_roles.php']) {
  const viewSrc = fs.readFileSync(
      path.join(root, 'web/skins/classic/views', view), 'utf8');
  assert.ok(viewSrc.includes('post-body.bs.table'),
      view + ' listens for bootstrap-table body rebuilds');
  assert.ok(viewSrc.includes('refreshMarkedTable(this)'),
      view + ' reconciles the marks after a rebuild');
}

console.log('ok - options table refresh keeps marks and Delete in step');
