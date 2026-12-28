'use strict';

// The Files page select-all checkbox was toggled once and never reconciled
// with the rows. After selecting all and then clearing one row it stayed
// checked, so a second click cleared everything instead of selecting all, and
// it never showed the partial state. It also checked every row for a user who
// is not allowed to delete.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const skin = fs.readFileSync(process.env.SKIN_JS ||
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');
const files = fs.readFileSync(process.env.FILES_JS ||
    path.join(__dirname, '../../web/skins/classic/views/js/files.js'), 'utf8');

const syncStart = skin.indexOf('function syncFormCheckboxHeader');
const start = syncStart >= 0 ? syncStart : skin.indexOf('function updateFormCheckboxesByName');
const end = skin.indexOf('function configureDeleteButton');
assert.ok(start >= 0 && end > start, 'select-all functions not found');

function makeState(count, canEditSystem) {
  const header = {
    name: 'toggleCheck',
    checked: false,
    indeterminate: false,
    form: null,
    getAttribute(name) {
      return name === 'data-checkbox-name' ? 'files[]' : null;
    },
  };
  const rows = [];
  for (let i = 0; i < count; i++) {
    rows.push({name: 'files[]', value: 'file' + i, checked: false});
  }
  const elements = [header].concat(rows);
  elements['files[]'] = count === 1 ? rows[0] : rows;
  const form = {
    elements,
    querySelector(selector) {
      return selector === 'input[name="toggleCheck"]' ? header : null;
    },
  };
  header.form = form;
  const button = {disabled: true};
  const state = {
    header,
    rows,
    form,
    button,
    canEditSystem,
    document: {
      getElementById(id) {
        if (id === 'filesForm') return form;
        if (id === 'btnDeleteFiles') return button;
        return null;
      },
      querySelectorAll() {
        return [];
      },
    },
  };
  return state;
}

function load(count, canEditSystem) {
  const state = makeState(count, canEditSystem);
  const ctx = {
    canEdit: {System: canEditSystem},
    document: state.document,
    $j: () => ({ready() {}}),
    console,
  };
  vm.createContext(ctx);
  vm.runInContext(skin.slice(start, end), ctx, {filename: 'skin.js'});
  vm.runInContext(files, ctx, {filename: 'files.js'});
  state.ctx = ctx;
  return state;
}

function clickHeader(state) {
  state.header.checked = !state.header.checked;
  state.ctx.updateFormCheckboxesByName(state.header);
}

function rowChanged(state) {
  state.ctx.setButtonStates();
}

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

test('select all checks every row and the header', () => {
  const state = load(3, true);
  clickHeader(state);
  assert.deepStrictEqual(state.rows.map((r) => r.checked), [true, true, true]);
  assert.strictEqual(state.header.checked, true);
  assert.strictEqual(state.header.indeterminate, false);
  assert.strictEqual(state.button.disabled, false);
});

test('clearing one row leaves the header partial, not checked', () => {
  const state = load(3, true);
  clickHeader(state);
  state.rows[1].checked = false;
  rowChanged(state);
  assert.strictEqual(state.header.checked, false, 'header must not claim every row is selected');
  assert.strictEqual(state.header.indeterminate, true, 'header must show the partial selection');
  assert.strictEqual(state.button.disabled, false, 'a selected row still allows delete');
});

test('clicking a partial header selects all rather than clearing all', () => {
  const state = load(3, true);
  state.rows[0].checked = true;
  rowChanged(state);
  assert.strictEqual(state.header.indeterminate, true);
  clickHeader(state);
  assert.deepStrictEqual(state.rows.map((r) => r.checked), [true, true, true]);
});

test('selecting every row checks the header', () => {
  const state = load(3, true);
  state.rows.forEach((r) => {
    r.checked = true;
  });
  rowChanged(state);
  assert.strictEqual(state.header.checked, true);
  assert.strictEqual(state.header.indeterminate, false);
});

test('clearing every row clears the header and disables delete', () => {
  const state = load(3, true);
  clickHeader(state);
  state.rows.forEach((r) => {
    r.checked = false;
  });
  rowChanged(state);
  assert.strictEqual(state.header.checked, false);
  assert.strictEqual(state.header.indeterminate, false);
  assert.strictEqual(state.button.disabled, true);
});

test('select all does not check rows the user cannot delete', () => {
  const state = load(3, false);
  clickHeader(state);
  assert.deepStrictEqual(state.rows.map((r) => r.checked), [false, false, false]);
  assert.strictEqual(state.header.checked, false);
  assert.strictEqual(state.header.indeterminate, false);
  assert.strictEqual(state.button.disabled, true);
});

console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
