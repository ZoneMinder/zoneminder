'use strict';

// Opening the training editor on an event, as the event page's Training button
// does with no frame in the URL, showed the detector's boxes (or none) for the
// default frame and never the boxes already saved for it. Saving then wrote over
// that frame's label file.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(process.env.TRAINING_JS ||
    path.join(__dirname, '../../web/skins/classic/views/js/training.js'), 'utf8');
function method(name) {
  const m = src.match(new RegExp('AnnotationEditor\\.prototype\\.' + name +
      ' = function\\([^)]*\\) \\{[\\s\\S]*?\\n\\};\\n'));
  assert.ok(m, name + ' not found in training.js');
  return m[0];
}

const requests = [];
const $j = () => ({});
$j.getJSON = (url) => {
  const req = {url, done: null};
  requests.push(req);
  const p = {
    done(cb) {
      req.done = cb; return p;
    },
    fail() {
      return p;
    },
  };
  return p;
};
const sandbox = {$j, thisUrl: '?', logAjaxFail() {}, AnnotationEditor: function() {}};
vm.createContext(sandbox);
vm.runInContext(method('_loadEventData') + method('_loadSavedAnnotations'), sandbox);

function editor() {
  requests.length = 0;
  const e = Object.create(sandbox.AnnotationEditor.prototype);
  Object.assign(e, {
    eventId: 1, currentFrameId: null, annotations: [], dirty: false, translations: {},
    _applyEventData(resp) {
      this.annotations = (resp.detectionData || []).map((d) => ({label: d.label, x1: 0, y1: 0, x2: 9, y2: 9}));
    },
    _loadFrameImage(fid) {
      this.currentFrameId = fid;
    },
    _updateSidebar() {}, _render() {}, _setStatus() {},
  });
  return e;
}
const saved = {result: 'Ok', response: {annotations: [{x1: 1, y1: 2, x2: 3, y2: 4, label: 'person'}]}};
const none = {result: 'Ok', response: {annotations: []}};
const detected = [{label: 'car'}];

// No frame in the URL: the server's default frame is the one shown.
let e = editor();
e._loadEventData(1);
requests[0].done({result: 'Ok', response: {defaultFrameId: 'alarm', detectionData: detected}});
let load = requests.find((r) => /action=load_saved&eid=1&fid=alarm$/.test(r.url));
assert.ok(load, 'the default frame\'s saved annotations are requested');
load.done(saved);
assert.strictEqual(e.annotations.map((a) => a.label).join(), 'person', 'and replace the detector\'s boxes');
assert.strictEqual(e.dirty, false, 'without marking the frame dirty');

// Nothing saved for the frame: the detector's boxes stay.
e = editor();
e._loadEventData(1);
requests[0].done({result: 'Ok', response: {defaultFrameId: 7, detectionData: detected}});
load = requests.find((r) => /action=load_saved&eid=1&fid=7$/.test(r.url));
assert.ok(load, 'a numeric default frame is requested too');
load.done(none);
assert.strictEqual(e.annotations.map((a) => a.label).join(), 'car', 'detector boxes are kept when nothing was saved');

// No default frame from the server: the editor falls back to the alarm frame.
e = editor();
e._loadEventData(1);
requests[0].done({result: 'Ok', response: {}});
assert.ok(requests.find((r) => /action=load_saved&eid=1&fid=alarm$/.test(r.url)), 'fallback frame is alarm');

// A frame in the URL is requested once, not twice.
e = editor();
e._loadEventData(1, '12');
requests[0].done({result: 'Ok', response: {defaultFrameId: 'alarm'}});
assert.strictEqual(requests.filter((r) => /load_saved/.test(r.url)).length, 1, 'one request');
assert.ok(/fid=12$/.test(requests[1].url), 'for the frame asked for');

// A failed load shows nothing and asks for nothing.
e = editor();
e._loadEventData(1);
requests[0].done({result: 'Error', message: 'x'});
assert.strictEqual(requests.length, 1, 'no saved-annotation request after an error');
console.log('ok - opening the editor loads the default frame\'s saved annotations');
