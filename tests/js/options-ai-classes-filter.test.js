'use strict';

// The AI Classes Dataset filter only hid the rows of the other datasets. A class
// marked before the filter stayed checked but invisible, so Delete stayed
// enabled and submitted the hidden class for deletion too. Filtering must clear
// the marks on rows it hides and disable Delete when nothing shown is marked.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.join(__dirname, '../..');
const skinSrc = fs.readFileSync(
    path.join(root, 'web/skins/classic/js/skin.js'), 'utf8');
const optionsSrc = fs.readFileSync(
    path.join(root, 'web/skins/classic/views/js/options.js'), 'utf8');

function makeRow(datasetId, checked) {
  return {
    datasetId: String(datasetId),
    visible: true,
    checked: checked,
    checkbox: {name: 'markIds[]', checked: checked},
  };
}

const rowA = makeRow(1, true);
const rowB = makeRow(2, false);
const rows = [rowA, rowB];
const form = {
  deleteBtn: {disabled: false},
  elements: rows.map((row) => row.checkbox),
};

function wrap(row) {
  return {
    data(name) {
      return name === 'dataset-id' ? row.datasetId : undefined;
    },
    toggle(visible) {
      row.visible = visible;
    },
    find(selector) {
      assert.ok(selector.indexOf('markIds[]') !== -1, 'marks are looked up by name');
      return {
        prop(name, value) {
          if (name === 'checked') {
            row.checked = value;
            row.checkbox.checked = value;
          }
        },
      };
    },
  };
}

const $j = function(target) {
  if (target === '#contentTable tbody tr') {
    return {
      each(callback) {
        rows.forEach((row) => callback.call(row));
      },
    };
  }
  if (rows.includes(target)) return wrap(target);
  return {on() {}, ready() {}, ajaxSetup() {}};
};
$j.isFunction = () => false;

const documentStub = {
  getElementById: () => null,
  querySelectorAll: () => [],
  forms: {classesForm: form},
  createElement: () => ({}),
  head: {appendChild() {}},
  body: {appendChild() {}},
  addEventListener() {},
};
const windowStub = {
  addEventListener() {},
  crypto: {},
};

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
vm.runInContext(optionsSrc, sandbox);

assert.strictEqual(typeof sandbox.filterAiClassesByDataset, 'function',
    'the Dataset filter must reconcile the marks it hides');
assert.ok(optionsSrc.includes('filterAiClassesByDataset($j(this).val())'),
    'the filter change handler calls the reconciliation');

// The user marked a class in dataset 1 and then filtered to dataset 2.
form.deleteBtn.disabled = false;
sandbox.filterAiClassesByDataset('2');

assert.strictEqual(rowA.visible, false, 'the other dataset is hidden');
assert.strictEqual(rowA.checked, false, 'a hidden row must not stay marked');
assert.strictEqual(rowB.visible, true, 'the selected dataset is shown');
assert.strictEqual(form.deleteBtn.disabled, true,
    'Delete is disabled when no shown row is marked');

// A row in the dataset being shown keeps its mark and the button.
rowA.checked = true;
rowA.checkbox.checked = true;
form.deleteBtn.disabled = true;
sandbox.filterAiClassesByDataset('1');

assert.strictEqual(rowA.visible, true, 'the selected dataset is shown');
assert.strictEqual(rowA.checked, true, 'a shown marked row keeps its mark');
assert.strictEqual(rowB.visible, false, 'the other dataset is hidden');
assert.strictEqual(rowB.checked, false, 'the hidden row stays unmarked');
assert.strictEqual(form.deleteBtn.disabled, false,
    'Delete is enabled for the shown marked row');

// All Datasets shows everything and does not resurrect the cleared marks.
sandbox.filterAiClassesByDataset('');
assert.strictEqual(rowA.visible, true);
assert.strictEqual(rowB.visible, true);
assert.strictEqual(rowB.checked, false, 'cleared marks stay cleared');

console.log('ok - AI Classes dataset filter clears hidden marks');
