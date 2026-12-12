'use strict';

// Choosing event B while event A is still loading: A's reply then replaced B's
// frame list, event path and monitor, and loaded A's default frame.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(process.env.TRAINING_JS ||
    path.join(__dirname, '../../web/skins/classic/views/js/training.js'), 'utf8');
const match = src.match(
    /AnnotationEditor\.prototype\._loadEventData = function\(eid, preferredFrame\) \{[\s\S]*?\n\};\n/);
assert.ok(match, '_loadEventData not found in training.js');

const requests = [];
const $j = {getJSON: () => {
  const req = {done: (fn) => (req.ok = fn, req), fail: (fn) => (req.bad = fn, req)};
  requests.push(req);
  return req;
}};
const sandbox = {$j, AnnotationEditor: function() {}, thisUrl: '?', logAjaxFail() {}};
vm.createContext(sandbox);
vm.runInContext(match[0], sandbox);

const seen = [];
const editor = Object.create(sandbox.AnnotationEditor.prototype);
Object.assign(editor, {
  translations: {},
  _applyEventData: (resp) => seen.push('apply ' + resp.name),
  _loadFrameImage: (f) => seen.push('frame ' + f),
  _loadSavedAnnotations: (e, f) => seen.push('saved ' + e + ' ' + f),
  _setStatus: (m) => seen.push('status ' + m),
});

editor.eventId = '1';
editor._loadEventData(1);
editor.eventId = '2';
editor._loadEventData(2);
requests[1].ok({response: {name: 'B', defaultFrameId: 20}});
requests[0].ok({response: {name: 'A', defaultFrameId: 10}});
requests[0].bad({});
assert.deepStrictEqual(seen, ['apply B', 'frame 20', 'saved 2 20']);
console.log('ok - a late event reply does not replace the current event');
