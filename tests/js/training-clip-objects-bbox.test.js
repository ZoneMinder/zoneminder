'use strict';

// Boxes from objects.json bbox were used as given, so a detector box that
// overhangs the frame was loaded and drawn outside the image. They are now
// ordered and clipped to the image, matching save.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(process.env.TRAINING_JS ||
    path.join(__dirname, '../../web/skins/classic/views/js/training.js'), 'utf8');
const match = src.match(/AnnotationEditor\.prototype\._loadDetectionData = function\([^)]*\) \{[\s\S]*?\n\};\n/);
assert.ok(match, '_loadDetectionData not found in training.js');

const sandbox = {AnnotationEditor: function() {}};
vm.createContext(sandbox);
vm.runInContext(match[0], sandbox);
// Absent before the fix, so the assertions below are what fail there
const helper = src.match(/AnnotationEditor\.prototype\._clipToImage = function\([^)]*\) \{[\s\S]*?\n\};\n/);
if (helper) vm.runInContext(helper[0], sandbox);

function load(bbox) {
  const editor = Object.create(sandbox.AnnotationEditor.prototype);
  Object.assign(editor, {
    imageNaturalW: 100, imageNaturalH: 100, annotations: [],
    _updateSidebar() {},
  });
  editor._loadDetectionData({objects: [{label: 'car', confidence: 0.8, bbox}]});
  return editor.annotations[0];
}

let ann = load([-10, -20, 30, 40]);
assert.deepStrictEqual([ann.x1, ann.y1, ann.x2, ann.y2], [0, 0, 30, 40],
    'a box overhanging the left and top edge is clipped');

ann = load([70, 80, 130, 120]);
assert.deepStrictEqual([ann.x1, ann.y1, ann.x2, ann.y2], [70, 80, 100, 100],
    'a box overhanging the right and bottom edge is clipped');

ann = load([30, 40, -10, -20]);
assert.deepStrictEqual([ann.x1, ann.y1, ann.x2, ann.y2], [0, 0, 30, 40],
    'swapped corners are ordered before clipping');

ann = load([10, 20, 30, 40]);
assert.deepStrictEqual([ann.x1, ann.y1, ann.x2, ann.y2], [10, 20, 30, 40],
    'a box inside the image is unchanged');

console.log('ok - objects.json boxes are clipped to the image');
