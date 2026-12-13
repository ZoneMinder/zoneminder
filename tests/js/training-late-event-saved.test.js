'use strict';

// Switching to event B while event A's saved annotations are loading: when
// both events share a frame id (the default "alarm"), A's reply passes the
// frame-only guard and its saved boxes appear on B, ready to be saved to B.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(process.env.TRAINING_JS ||
    path.join(__dirname, '../../web/skins/classic/views/js/training.js'), 'utf8');
const match = src.match(
    /AnnotationEditor\.prototype\._loadSavedAnnotations = function\(eid, fid\) \{[\s\S]*?\n\};\n/);
assert.ok(match, '_loadSavedAnnotations not found in training.js');

const requests = [];
const $j = {getJSON: (url) => {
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
}};
const sandbox = {$j, thisUrl: '?', logAjaxFail() {}, AnnotationEditor: function() {}};
vm.createContext(sandbox);
vm.runInContext(match[0], sandbox);

function editorOn(eventId) {
  const e = Object.create(sandbox.AnnotationEditor.prototype);
  Object.assign(e, {
    eventId, currentFrameId: 'alarm', annotations: [], dirty: false,
    selectedIndex: -1, translations: {},
    _render() {}, _updateSidebar() {}, _setStatus() {},
  });
  return e;
}
const saved = {result: 'Ok',
  response: {annotations: [{x1: 1, y1: 2, x2: 3, y2: 4, label: 'person'}]}};

// Event A asks for its saved annotations, then the user switches to event B.
let editor = editorOn(1);
editor._loadSavedAnnotations('1', 'alarm');
const late = requests[requests.length - 1];
editor.eventId = 2;
late.done(saved);
assert.strictEqual(editor.annotations.length, 0, 'event A\'s saved boxes are not shown on B');
assert.strictEqual(editor.dirty, false, 'and B is not marked dirty');

// Event B's own reply is applied.
editor = editorOn(2);
editor._loadSavedAnnotations('2', 'alarm');
requests[requests.length - 1].done(saved);
assert.strictEqual(editor.annotations.length, 1, 'event B\'s saved boxes are shown');
assert.strictEqual(editor.annotations[0].label, 'person', 'with their label');
console.log('ok - a late saved-annotations reply from another event is ignored');
