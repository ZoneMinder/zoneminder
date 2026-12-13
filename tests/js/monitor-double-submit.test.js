'use strict';

// Two quick clicks on Save or Save and Close ran saveMonitorDataPrepare twice.
// Each run looked the name up and then POSTed action=save, so a new monitor
// was inserted twice. The button now disables itself before the first request
// and is only handed back when the request could not save.
//
// Run: node tests/js/monitor-double-submit.test.js [path/to/monitor.js]

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(process.argv[2] ||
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
    console.error('    ' + (e.stack || e.message));
    failed++;
  }
}

function chain() {
  const api = {length: 0};
  const methods = ['prop', 'click', 'on', 'submit', 'hide', 'show', 'modal',
    'fadeIn', 'fadeOut', 'each', 'empty', 'append', 'attr', 'css', 'data',
    'find', 'closest', 'remove', 'replaceWith', 'chosen', 'bootstrapTable',
    'sortable', 'ready', 'text', 'html', 'addClass', 'removeClass',
    'toggleClass', 'tooltip', 'popover'];
  methods.forEach((name) => {
    api[name] = () => api;
  });
  api.serialize = () => '';
  api.serializeArray = () => [];
  api.val = () => '';
  return api;
}

function load() {
  const elements = {};
  function element(id) {
    if (!elements[id]) {
      const handlers = {};
      elements[id] = {
        id: id,
        disabled: false,
        checked: false,
        value: '',
        style: {},
        hidden: false,
        classList: {add() {}, remove() {}, toggle() {}},
        addEventListener(evt, fn) {
          handlers[evt] = fn;
        },
        handlers: handlers,
        setAttribute() {},
        removeAttribute() {},
        getAttribute() {
          return null;
        },
        querySelectorAll() {
          return [];
        },
      };
    }
    return elements[id];
  }

  const form = element('contentForm');
  form.elements = {
    'newMonitor[Type]': {value: 'WebSite'},
    'newMonitor[Name]': {value: 'Front door'},
  };
  form.querySelectorAll = () => [];
  form.serialize = () => '';
  form.submit = () => {};

  let jsonCalls = 0;
  let ajaxCalls = 0;
  let doneCallback = null;
  let failCallback = null;
  const alerts = [];

  const $j = (selector) => {
    if (selector === '#contentForm') {
      const api = chain();
      api.serialize = () => '';
      return api;
    }
    return chain();
  };
  $j.getJSON = () => {
    jsonCalls++;
    const request = {
      done(fn) {
        doneCallback = fn;
        return request;
      },
      fail(fn) {
        failCallback = fn;
        return request;
      },
    };
    return request;
  };
  $j.ajax = () => {
    ajaxCalls++;
  };

  const sandbox = {
    console: {log() {}, error() {}, warn() {}, trace() {}},
    $j: $j,
    document: {
      getElementById: element,
      querySelectorAll: () => [],
      getElementsByName: () => [],
      addEventListener: () => {},
      referrer: '',
    },
    window: {addEventListener: () => {}},
    hasOnvif: false,
    useAuth: false,
    thisUrl: 'index.php',
    mid: 0,
    logAjaxFail: () => {},
    alert: (message) => alerts.push(message),
    setTimeout: () => 0,
    clearTimeout: () => {},
    setInterval: () => 0,
    clearInterval: () => {},
  };
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: 'monitor.js'});
  sandbox.initPage();

  return {
    elements: elements,
    alerts: alerts,
    jsonCalls: () => jsonCalls,
    ajaxCalls: () => ajaxCalls,
    done: (data) => doneCallback(data),
    fail: () => failCallback({status: 500}, 'error', 'Internal Server Error'),
  };
}

console.log('double clicking a monitor save button');

test('a double click on Save only sends one save', () => {
  const page = load();
  const button = page.elements.saveBtn;
  const handler = button.handlers.click;
  assert.strictEqual(typeof handler, 'function', 'Save has a click handler');
  const evt = {preventDefault() {}};

  handler.call(button, evt);
  handler.call(button, evt);

  assert.strictEqual(page.jsonCalls(), 1,
      'the second click must not start another save');
});

test('a double click on Save and Close only sends one save', () => {
  const page = load();
  const button = page.elements.saveAndCloseBtn;
  const handler = button.handlers.click;
  assert.strictEqual(typeof handler, 'function', 'Save and Close has a click handler');
  const evt = {preventDefault() {}};

  handler.call(button, evt);
  handler.call(button, evt);

  assert.strictEqual(page.jsonCalls(), 1,
      'the second click must not start another save');
});

test('the button comes back when the name is refused', () => {
  const page = load();
  const button = page.elements.saveBtn;
  button.handlers.click.call(button, {preventDefault() {}});
  assert.strictEqual(button.disabled, true, 'the button is held while the name is checked');

  page.done({response: false, messageBadNameChars: 'bad name'});

  assert.strictEqual(button.disabled, false, 'the button is usable again');
  assert.strictEqual(page.alerts.length, 1, 'the name problem is shown');
});

test('the button comes back when the name request fails', () => {
  const page = load();
  const button = page.elements.saveBtn;
  button.handlers.click.call(button, {preventDefault() {}});
  page.fail();
  assert.strictEqual(button.disabled, false, 'the button is usable after a failed request');
});

console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
