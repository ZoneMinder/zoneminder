'use strict';

// Switching monitors while the settings modal of the previous one is still
// loading inserted that modal on the new monitor's page, and its Save button
// then changed the previous camera.

const assert = require('assert');
const {loadWatch, makeChainable} = require('./watch-sandbox');

const requests = [];
const inserted = [];
const $j = new Proxy(makeChainable(), {
  get: (t, p) => (p === 'getJSON' ? () => {
    const req = {done: (fn) => (req.ok = fn, req), fail: () => req};
    requests.push(req);
    return req;
  } : t[p]),
});
const g = loadWatch({
  $j, monitorUrl: '', monitorId: 1, zmAuth: {appendTo: (u) => u},
  logAjaxFail() {}, insertModalHtml: (id, html) => inserted.push(html),
});

g.monitorId = 1;
g.getSettingsModal();
g.monitorId = 2;
g.getSettingsModal();
requests[1].ok({html: 'monitor 2'});
requests[0].ok({html: 'monitor 1'});
assert.deepStrictEqual(inserted, ['monitor 2']);
console.log('ok - a late settings modal of another monitor is ignored');
