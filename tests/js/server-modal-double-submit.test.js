'use strict';

// The Add New Server modal posts a native form, so two quick clicks on Save
// submitted it twice and two Servers rows were inserted. The modal now disables
// its Save button on submit and refuses a second submit; the action travels in
// a hidden field so disabling the button cannot leave it out of the POST.
//
// Run: node tests/js/server-modal-double-submit.test.js [web root]

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = process.argv[2] || path.join(__dirname, '../../web');
const src = fs.readFileSync(path.join(root, 'skins/classic/views/js/options.js'), 'utf8');
const modal = fs.readFileSync(path.join(root, 'ajax/modals/server.php'), 'utf8');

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

function load() {
  const state = {};
  function record(selector) {
    if (!state[selector]) {
      state[selector] = {handlers: {}, props: {}};
    }
    return state[selector];
  }
  function chain(selector) {
    const rec = record(selector);
    const api = {
      on(evt, fn) {
        rec.handlers[evt] = fn;
        return api;
      },
      submit(fn) {
        if (fn) rec.handlers.submit = fn;
        return api;
      },
      prop(name, value) {
        rec.props[name] = value;
        return api;
      },
      modal() {
        return api;
      },
      click(fn) {
        if (fn) rec.handlers.click = fn;
        return api;
      },
      ready(fn) {
        if (fn) rec.handlers.ready = fn;
        return api;
      },
      length: 0,
    };
    return api;
  }
  const document = {};
  const $j = (selector) => {
    if (selector === document) return chain('document');
    return chain(selector);
  };
  $j.getJSON = () => {
    const request = {
      done(fn) {
        fn({html: '<div id="ServerModal"></div>'});
        return request;
      },
      fail() {
        return request;
      },
    };
    return request;
  };

  const sandbox = {
    $j: $j,
    document: document,
    thisUrl: 'index.php',
    console: {log() {}, error() {}},
    insertModalHtml: () => {},
    logAjaxFail: () => {},
    canEdit: {System: true},
    window: {addEventListener: () => {}},
  };
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: 'options.js'});

  return {
    state: state,
    getServerModal: sandbox.getServerModal,
  };
}

console.log('double clicking Save in the Add New Server modal');

test('the modal save button is switched off when the form is submitted', () => {
  const page = load();
  page.getServerModal(0);

  const form = page.state['#serverModalForm'];
  assert.ok(form && typeof form.handlers.submit === 'function',
      'the server modal form has a submit handler');

  form.handlers.submit.call({dataset: {}}, {preventDefault() {}});

  assert.strictEqual(page.state['#serverSubmitBtn'].props.disabled, true,
      'Save is disabled as soon as the form is submitted');
});

test('a second submit is refused', () => {
  const page = load();
  page.getServerModal(0);

  const formState = page.state['#serverModalForm'];
  const form = {dataset: {}};
  let prevented = false;
  formState.handlers.submit.call(form, {preventDefault() {
    prevented = true;
  }});
  assert.strictEqual(prevented, false, 'the first submit goes through');

  formState.handlers.submit.call(form, {preventDefault() {
    prevented = true;
  }});
  assert.strictEqual(prevented, true, 'the second submit is stopped');
});

test('the action is still posted when the button is disabled', () => {
  const hiddenAction = /<input[^>]+type="hidden"[^>]+name="action"[^>]+value="save"/;
  assert.ok(hiddenAction.test(modal),
      'the server modal carries action=save in a hidden field');
});

console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
