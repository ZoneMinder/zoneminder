'use strict';

// The reports, frames and watch event tables fetch their rows through their own
// ajaxRequest(), which bootstrap-table does not abort when it asks again (it
// only does that for its built-in requests). A slow reply to an older sort,
// search or page request therefore replaced the rows of the newer one. The
// events, console and snapshots tables abort the request they supersede; so
// must these.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const {loadWatch, makeChainable} = require('./watch-sandbox');

const viewsDir = path.join(__dirname, '../../web/skins/classic/views/js/');

// jQuery calls the fail handlers of an aborted request with statusText 'abort'
// and never its done handlers.
function makeAjaxLog() {
  const log = {requests: [], successes: [], hideLoading: 0, ajaxFails: 0, alerts: 0};
  log.getJSON = (url, data) => {
    const req = {url, data, aborted: false};
    req.done = (fn) => {
      req.doneFn = fn;
      return req;
    };
    req.fail = (fn) => {
      req.failFn = fn;
      return req;
    };
    req.abort = () => {
      if (req.finished) return;
      req.aborted = true;
      req.finished = true;
      req.failFn({statusText: 'abort'}, 'abort', 'abort');
    };
    req.reply = (payload) => {
      if (req.aborted) return;
      req.finished = true;
      req.doneFn(payload);
    };
    log.requests.push(req);
    return req;
  };
  return log;
}

function chainWith(log) {
  const chain = {
    bootstrapTable: (cmd) => {
      if (cmd == 'hideLoading') log.hideLoading++;
      return chain;
    },
  };
  return new Proxy(chain, {get: (t, p) => (p in t ? t[p] : () => chain)});
}

function loadPlain(file, log, extra) {
  const src = fs.readFileSync(viewsDir + file, 'utf8');
  const chain = chainWith(log);
  const $j = Object.assign(() => chain, {getJSON: log.getJSON, each: () => {}, ready: () => {}});
  const globals = Object.assign({
    $j, thisUrl: 'index.php', eid: 5, console: {log() {}}, Array,
    deferTableRequestWhileHidden: () => false,
    logAjaxFail: () => log.ajaxFails++,
    alert: () => log.alerts++,
    document: {addEventListener() {}, getElementById: () => null, referrer: ''},
  }, extra);
  const sandbox = new Proxy(globals, {
    has: () => true,
    get: (t, p) => (p === Symbol.unscopables ? undefined : t[p]),
    set: (t, p, v) => {
      t[p] = v;
      return true;
    },
  });
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: file});
  return globals;
}

function loadWatchTable(log) {
  const chain = chainWith(log);
  const $j = new Proxy(makeChainable(), {
    get: (t, p) => {
      if (p === 'getJSON') return log.getJSON;
      if (p === 'each') return () => {};
      return t[p];
    },
    apply: () => chain,
  });
  return loadWatch({
    $j, thisUrl: 'index.php', monitorId: 1, maxDisplayEvents: 10,
    zmAuth: {}, deferTableRequestWhileHidden: () => false,
    logAjaxFail: () => log.ajaxFails++, alert: () => log.alerts++,
  });
}

const cases = [
  {name: 'reports.js', load: (log) => loadPlain('reports.js', log, {})},
  {name: 'frames.js', load: (log) => loadPlain('frames.js', log, {})},
  {name: 'watch.js', load: (log) => loadWatchTable(log)},
];

let failed = 0;
for (const c of cases) {
  const log = makeAjaxLog();
  try {
    const g = c.load(log);
    // Rows are passed through unchanged so the test can tell the replies apart.
    g.processRows = (rows) => rows;
    const params = (tag) => ({data: {tag}, success: (r) => log.successes.push(r)});

    g.ajaxRequest(params('old'));
    g.ajaxRequest(params('new'));
    assert.strictEqual(log.requests.length, 2, 'two requests were sent');

    // The newer reply arrives first, the older one last.
    log.requests[1].reply({rows: ['new'], total: 1, totalNotFiltered: 1});
    log.requests[0].reply({rows: ['old'], total: 1, totalNotFiltered: 1});

    assert.strictEqual(log.requests[0].aborted, true, 'the older request is aborted');
    assert.strictEqual(log.successes.length, 1, 'only one reply reaches the table');
    assert.ok(JSON.stringify(log.successes[0]).includes('new'), 'the table gets the newer rows');
    assert.strictEqual(log.hideLoading, 0, 'an abort is not a failure and leaves the overlay to the newer request');
    assert.strictEqual(log.ajaxFails, 0, 'an abort is not logged as an ajax failure');

    // A failed request is still reported, and the next request is not blocked by it.
    log.requests[1].finished = true;
    g.ajaxRequest(params('third'));
    log.requests[2].finished = true;
    log.requests[2].failFn({statusText: 'error'}, 'error', 'boom');
    assert.strictEqual(log.hideLoading, 1, 'a real failure still clears the loading overlay');
    assert.strictEqual(log.ajaxFails, 1, 'a real failure is still logged');
    console.log('ok   ' + c.name);
  } catch (e) {
    failed++;
    console.log('FAIL ' + c.name + ': ' + e.message);
  }
}
process.exit(failed ? 1 : 0);
