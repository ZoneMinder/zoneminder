'use strict';

// The New Storage, Add Task (cron) and group modals post a native form, so a
// second click on Save while the first request was loading posted it again
// and inserted a second Storage, CronJobs or Groups row. Each modal now
// refuses a second submit, as the server modal does since #8778.
//
// Run: node tests/js/modal-double-submit.test.js [web root]

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = process.argv[2] || path.join(__dirname, '../../web');
function read(file) {
  return fs.readFileSync(path.join(root, 'skins/classic/views/js', file), 'utf8');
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
    console.error('    ' + (e.stack || e.message));
    failed++;
  }
}

// Runs one view script against a jQuery stub that records handlers by
// selector and answers every getJSON at once.
function load(file) {
  const state = {};
  function chain(selector) {
    if (!state[selector]) state[selector] = {handlers: {}};
    const rec = state[selector];
    const api = {
      on(evt, fn) {
        rec.handlers[evt] = fn;
        return api;
      },
      submit(fn) {
        if (fn) rec.handlers.submit = fn;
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
      data() {
        return 0;
      },
      prop() {
        return api;
      },
      modal() {
        return api;
      },
      chosen() {
        return api;
      },
      remove() {
        return api;
      },
      length: 0,
    };
    return api;
  }
  const document = {getElementById: () => null};
  const $j = (selector) => chain(selector === document ? 'document' : selector);
  $j.getJSON = () => {
    const request = {
      done(fn) {
        fn({html: '<div></div>'});
        return request;
      },
      fail() {
        return request;
      },
    };
    return request;
  };
  const sandbox = {
    $j, document,
    thisUrl: 'index.php',
    console: {log() {}, error() {}, warn() {}},
    insertModalHtml: () => {},
    logAjaxFail: () => {},
    dataOnChange: () => {},
    dataOnInput: () => {},
    getDelConfirmModal: () => {},
    canEdit: {System: true},
    window: {addEventListener: () => {}},
  };
  vm.createContext(sandbox);
  vm.runInContext(read(file), sandbox, {filename: file});
  return {state, sandbox};
}

// Submits the form twice through its handler; returns whether each was stopped.
function submitTwice(formState) {
  assert.ok(formState && typeof formState.handlers.submit === 'function',
      'the modal form has a submit handler');
  const form = {dataset: {}};
  const stopped = [];
  for (let i = 0; i < 2; i++) {
    let prevented = false;
    formState.handlers.submit.call(form, {preventDefault() {
      prevented = true;
    }});
    stopped.push(prevented);
  }
  return stopped;
}

console.log('double clicking Save in the storage, cron and group modals');

test('New Storage: the first submit goes through and a second is refused', () => {
  const page = load('options.js');
  page.sandbox.getStorageModal(0);
  assert.deepStrictEqual(submitTwice(page.state['#storageModalForm']), [false, true]);
});

test('Add Task: the first submit goes through and a second is refused', () => {
  const page = load('cron.js');
  page.state['document'].handlers.ready();
  page.state['#NewCronJobBtn'].handlers.click({preventDefault() {}});
  assert.deepStrictEqual(submitTwice(page.state['#cronJobModalForm']), [false, true]);
});

test('New Group: the first submit goes through and a second is refused', () => {
  const page = load('groups.js');
  page.sandbox.newGroup();
  assert.deepStrictEqual(submitTwice(page.state['#groupForm']), [false, true]);
});

console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
