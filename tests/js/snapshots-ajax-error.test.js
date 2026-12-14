'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/views/js/snapshots.js'), 'utf8');

function load() {
  const state = {tableCalls: [], alerts: [], ajaxFails: 0, req: null, logins: 0};
  const fakeEl = {
    prop: () => {},
    on: () => {},
    ready: () => {},
    bootstrapTable: (cmd) => state.tableCalls.push(cmd),
  };
  const sandbox = {
    $j: Object.assign(function() {
      return fakeEl;
    }, {
      ajax: () => {
        const req = {
          abort: () => {},
          done: (fn) => {
            req.doneFn = fn;
            return req;
          },
          fail: (fn) => {
            req.failFn = fn;
            return req;
          },
        };
        state.req = req;
        return req;
      },
      each: (arr, fn) => (arr || []).forEach((v, i) => fn(i, v)),
    }),
    document: {},
    thisUrl: 'index.php',
    deferTableRequestWhileHidden: () => false,
    logAjaxFail: () => state.ajaxFails++,
    authFailureAction: (status) => (status === 401 || status === 403) ? 'login' : 'ignore',
    goToLogin: () => {
      state.logins++;
    },
    alert: (message) => state.alerts.push(message),
    console: console,
  };
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox);
  return {sandbox, state};
}

{
  const {sandbox, state} = load();
  sandbox.ajaxRequest({data: {}, success: () => {
    throw new Error('params.success must not be called for result=Error');
  }});
  state.req.doneFn({result: 'Error', message: 'Insufficient permissions'});
  assert.ok(state.tableCalls.includes('hideLoading'));
  assert.deepStrictEqual(state.alerts, ['Insufficient permissions']);
  console.log('ok - a result=Error answer stops the loading indicator');
}

{
  const {sandbox, state} = load();
  sandbox.ajaxRequest({data: {}});
  state.req.failFn({status: 500, statusText: 'Internal Server Error'});
  assert.ok(state.tableCalls.includes('hideLoading'));
  assert.ok(!state.tableCalls.includes('refresh'), 'refresh re-runs the failing request without end');
  assert.strictEqual(state.ajaxFails, 1);
  assert.strictEqual(state.logins, 0, 'a 500 is not an auth failure');
  console.log('ok - a failed request stops the loading indicator without refreshing');
}

{
  const {sandbox, state} = load();
  sandbox.ajaxRequest({data: {}});
  state.req.failFn({status: 401, statusText: 'Unauthorized'});
  assert.strictEqual(state.logins, 1, 'a dead session must redirect to login');
  assert.strictEqual(state.ajaxFails, 0, 'the stale table is replaced by login');
  assert.ok(!state.tableCalls.includes('hideLoading'), 'goToLogin owns the page from here');
  console.log('ok - a 401 sends the user to login');
}

{
  const {sandbox, state} = load();
  sandbox.ajaxRequest({data: {}});
  state.req.failFn({status: 403, statusText: 'Forbidden'});
  assert.strictEqual(state.logins, 1, 'an expired auth hash also needs a login');
  assert.strictEqual(state.ajaxFails, 0);
  console.log('ok - a 403 sends the user to login');
}
