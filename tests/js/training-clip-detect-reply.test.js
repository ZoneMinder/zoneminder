'use strict';

// Detection results were added as given, so a box that overhangs the frame
// from the detector was shown outside the image. They are now ordered and
// clipped to the frame, matching save.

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
// Absent before the fix, so the assertions below are what fail there
const helper = src.match(/AnnotationEditor\.prototype\._clipToImage = function\([^)]*\) \{[\s\S]*?\n\};\n/);
if (helper) vm.runInContext(helper[0], sandbox);

function detectWith(bbox) {
  const editor = Object.create(sandbox.AnnotationEditor.prototype);
  Object.assign(editor, {
    hasDetectScript: true, currentFrameId: '5', eventId: 1, monitorId: 2,
    imageNaturalW: 100, imageNaturalH: 100,
    annotations: [], dirty: false, translations: {},
    _setStatus() {}, _pushUndo() {}, _updateSidebar() {}, _render() {},
  });
  editor.detect();
  reply({result: 'Ok', response: {detections: [{label: 'person', confidence: 0.9, bbox}]}});
  return editor.annotations[0];
}

let ann = detectWith([-10, -20, 30, 40]);
assert.deepStrictEqual([ann.x1, ann.y1, ann.x2, ann.y2], [0, 0, 30, 40],
    'a detection overhanging the left and top edge is clipped');

ann = detectWith([70, 80, 130, 120]);
assert.deepStrictEqual([ann.x1, ann.y1, ann.x2, ann.y2], [70, 80, 100, 100],
    'a detection overhanging the right and bottom edge is clipped');

ann = detectWith([30, 40, -10, -20]);
assert.deepStrictEqual([ann.x1, ann.y1, ann.x2, ann.y2], [0, 0, 30, 40],
    'swapped detection corners are ordered before clipping');

console.log('ok - detect reply boxes are clipped to the frame');
