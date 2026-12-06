'use strict';

// Switching monitors on the watch page while the Set Preset modal is still
// loading inserted the previous monitor's modal: its hidden mid and its preset
// labels belong to that monitor, so Save changed the old camera's preset. A
// reply for a monitor the page has since left must be ignored.

const assert = require('assert');
const {loadWatch, makeChainable} = require('./watch-sandbox');

const requests = [];
const inserted = [];

function $j(selector) {
  if (selector === '#ctrlPresetForm') return {attr: () => '{}'};
  if (selector === '#ctrlPresetForm option:selected') return {val: () => '1'};
  if (selector === '#newLabel') return {val: () => {}};
  return makeChainable();
}
$j.getJSON = () => {
  const request = {done: (fn) => (request.ok = fn, request), fail: () => request};
  requests.push(request);
  return request;
};

const globals = loadWatch({
  $j,
  monitorUrl: '',
  monitorId: 1,
  zmAuth: {appendTo: (url) => url},
  logAjaxFail() {},
  insertModalHtml: (id, html) => inserted.push(html),
});

globals.monitorId = 1;
globals.controlSetClicked();
globals.monitorId = 2;
globals.controlSetClicked();
requests[1].ok({html: 'monitor 2'});
requests[0].ok({html: 'monitor 1'});

assert.deepStrictEqual(inserted, ['monitor 2']);
console.log('ok - a late preset modal of another monitor is ignored');
