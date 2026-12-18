'use strict';

// Switching to event B while event A's detection is running: when both events
// share a frame id (the default "alarm"), the frame-only guard lets A's
// detections land on B's canvas, marked dirty and ready to save to B.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(process.env.TRAINING_JS ||
    path.join(__dirname, '../../web/skins/classic/views/js/training.js'), 'utf8');
const match = src.match(/AnnotationEditor\.prototype\.detect = function\(\) \{[\s\S]*?\n\};\n/);
assert.ok(match, 'detect not found in training.js');

let reply = null;
const $j = () => ({prop() {}});
$j.ajax = () => {
  const p = {
    done(cb) {
      reply = cb; return p;
    },
    fail() {
      return p;
    },
  };
  return p;
};
const sandbox = {$j, thisUrl: '?', logAjaxFail() {}, AnnotationEditor: function() {}};
vm.createContext(sandbox);
vm.runInContext(match[0], sandbox);

function editorOn(eventId) {
  const e = Object.create(sandbox.AnnotationEditor.prototype);
  Object.assign(e, {
    hasDetectScript: true, currentFrameId: 'alarm', eventId, monitorId: 2,
    annotations: [], dirty: false, translations: {},
    _setStatus() {}, _pushUndo() {}, _updateSidebar() {}, _render() {}, _clipToImage() {},
  });
  return e;
}
const found = {result: 'Ok',
  response: {detections: [{label: 'person', confidence: 0.9, bbox: [1, 2, 3, 4]}]}};

// Event A runs detect, then the user switches to event B on the same frame.
let editor = editorOn(1);
editor.detect();
editor.eventId = 2;
reply(found);
assert.strictEqual(editor.annotations.length, 0, 'event A\'s detections are not put on B');
assert.strictEqual(editor.dirty, false, 'and B is not marked dirty');

// Event B's own detection still lands.
editor = editorOn(2);
editor.detect();
reply(found);
assert.strictEqual(editor.annotations.length, 1, 'event B\'s detections are shown');
assert.strictEqual(editor.annotations[0].label, 'person', 'with their label');
assert.strictEqual(editor.dirty, true, 'and B is marked dirty');
console.log('ok - detect results stay with their event');
