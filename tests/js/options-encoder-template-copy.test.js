'use strict';

// The Encoder Templates page's Copy button opened the editor and then waited
// for the modal's "shown" event to turn it into a copy: clear the id, add
// " Copy" to the name and make Save add a new template. The wait was set up
// before the modal had loaded, so when the load did not produce a modal (the
// template was deleted meanwhile and the server answers result Error, or the
// request fails) it stayed in place and ran on the next modal that opened. The
// next Edit then showed "<name> Copy" with no id and Save added a template
// instead of changing the one being edited; the next New got " Copy" as its
// name. A failed request was not even logged.
// The server's own message for a refused modal is shown once, by skin.js's
// global ajaxSuccess handler; this file must not show it a second time.
//
// Run: node tests/js/options-encoder-template-copy.test.js

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const skin = fs.readFileSync(path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');
const modalReplyFailedSrc = skin.match(/function modalReplyFailed\(evt, jqxhr, settings\) \{[\s\S]*?\n {2}\}\n/)[0];

const src = fs.readFileSync(process.env.ENCODER_TEMPLATES_JS ||
    path.join(__dirname, '../../web/skins/classic/views/js/options-encoder-templates.js'), 'utf8');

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

// Just enough jQuery for this file: values, delegated and one-shot handlers
// and a modal whose 'show' fires its shown event after the call returns, as
// Bootstrap does once its fade has finished.
function load() {
  const state = {
    values: {}, handlers: {}, oneShot: [], saveClick: null,
    requests: [], ajax: [], alerts: [], failLogged: 0, initFn: null,
  };
  function wrap(sel) {
    const w = {
      length: 1,
      val(v) {
        if (v === undefined) return state.values[sel];
        state.values[sel] = v;
        return w;
      },
      prop: () => w,
      hide: () => w,
      show: () => w,
      text: () => w,
      toggle: () => w,
      data(k) {
        return sel.data[k];
      },
      closest: () => w,
      html(h) {
        state.values = Object.assign({}, h.values);
        state.container = h;
        return w;
      },
      modal(action) {
        if (action === 'show') state.shown = true;
        return w;
      },
      on(ev, a, b) {
        if (typeof a === 'function') {
          if (sel === '#EtSave') state.saveClick = a;
          state.handlers[sel + ' ' + ev] = a;
        } else {
          state.handlers[a + ' ' + ev] = b;
        }
        return w;
      },
      off() {
        if (sel === '#EtSave') state.saveClick = null;
        return w;
      },
      one(ev, selector, fn) {
        if (ev === 'shown.bs.modal') state.oneShot.push(fn);
        return w;
      },
    };
    return w;
  }
  const $j = (sel) => wrap(sel);
  $j.getJSON = (url) => {
    const p = {
      done(cb) {
        p.doneCb = cb;
        return p;
      },
      fail(cb) {
        p.failCb = cb;
        return p;
      },
    };
    state.requests.push({url, p});
    return p;
  };
  $j.ajax = (opts) => {
    state.ajax.push(opts);
    const p = {done: () => p, fail: () => p};
    return p;
  };
  const sandbox = {
    $j,
    thisUrl: 'index.php',
    Servers: {1: {urlToApi: () => 'http://zm/api'}},
    serverId: 1,
    ZM_EncoderTemplates: {parseParams: () => [], lint: () => []},
    alert: (m) => state.alerts.push(m),
    logAjaxFail: () => state.failLogged++,
    window: {addEventListener: (ev, fn) => {
      if (ev === 'DOMContentLoaded') state.initFn = fn;
    }, ZM_ENCODER_TEMPLATES: {}, confirm: () => true},
    location: {reload() {}},
    console,
  };
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: 'options-encoder-templates.js'});
  // skin.js registers this with $j(document).ajaxSuccess() for every request
  state.globalHandler = vm.runInContext('(' + modalReplyFailedSrc.replace('function modalReplyFailed', 'function') + ')', sandbox);
  state.initFn();
  return state;
}

function click(state, selector, tid) {
  const sel = {data: {tid: tid}};
  const fn = state.handlers[selector + ' click'];
  assert.ok(fn, selector + ' handler bound');
  // the handler reads $j(this).data('tid'), so give it a wrapper that does
  fn.call(sel);
}

// A 200 reply: jQuery runs the global ajaxSuccess handlers as well as the request's own done
function answer(state, index, reply) {
  const req = state.requests[index];
  state.globalHandler({}, {responseJSON: reply}, {url: req.url});
  req.p.doneCb(reply);
}

function modalReply(state, index, id, name) {
  state.shown = false;
  state.requests[index].p.doneCb({html: {values: {'#EtId': String(id || ''), '#EtName': name, '#EtEncoder': 'libx264'}}});
  if (state.shown) state.oneShot.splice(0).forEach((fn) => fn());
}

test('Copy turns the loaded modal into a new template', () => {
  const state = load();
  click(state, '.btn-copy', 5);
  modalReply(state, 0, 5, 'Fast');
  assert.strictEqual(state.values['#EtId'], '');
  assert.strictEqual(state.values['#EtName'], 'Fast Copy');
  state.saveClick();
  assert.strictEqual(state.ajax[0].method, 'POST');
  assert.ok(!/encoder_templates\/5/.test(state.ajax[0].url), 'saved as a new template: ' + state.ajax[0].url);
});

test('Edit saves over the template it opened', () => {
  const state = load();
  click(state, '.btn-edit', 6);
  modalReply(state, 0, 6, 'Slow');
  assert.strictEqual(state.values['#EtId'], '6');
  assert.strictEqual(state.values['#EtName'], 'Slow');
  state.saveClick();
  assert.strictEqual(state.ajax[0].method, 'PUT');
  assert.ok(/encoder_templates\/6\.json$/.test(state.ajax[0].url), state.ajax[0].url);
});

test('a Copy whose template is gone does not turn the next Edit into a copy', () => {
  const state = load();
  click(state, '.btn-copy', 5);
  answer(state, 0, {result: 'Error', message: 'Invalid template id'});
  click(state, '.btn-edit', 6);
  modalReply(state, 1, 6, 'Slow');
  assert.strictEqual(state.values['#EtId'], '6', 'Edit keeps its id');
  assert.strictEqual(state.values['#EtName'], 'Slow', 'and its name');
  state.saveClick();
  assert.strictEqual(state.ajax[0].method, 'PUT');
});

test('a Copy that failed does not rename the next New template', () => {
  const state = load();
  click(state, '.btn-copy', 5);
  if (state.requests[0].p.failCb) state.requests[0].p.failCb({});
  state.handlers['#NewEncoderTemplateBtn click']();
  modalReply(state, 1, 0, '');
  assert.strictEqual(state.values['#EtName'], '', 'New starts with an empty name');
});

test('a refused load is reported once, a failed request is logged', () => {
  const state = load();
  click(state, '.btn-edit', 6);
  answer(state, 0, {result: 'Error', message: 'Invalid template id'});
  assert.deepStrictEqual(state.alerts, ['Invalid template id']);
  click(state, '.btn-edit', 6);
  state.requests[1].p.failCb({});
  assert.strictEqual(state.failLogged, 1);
  assert.strictEqual(state.alerts.length, 1, 'a failed request adds no alert');
});

console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
