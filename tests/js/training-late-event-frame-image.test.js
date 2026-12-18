'use strict';

// Switching to event B while event A's frame image is still loading: when
// both events open on the same frame id (the default "alarm"), the frame-only
// guard lets A's late image replace B's, along with A's dimensions.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(process.env.TRAINING_JS ||
    path.join(__dirname, '../../web/skins/classic/views/js/training.js'), 'utf8');
const match = src.match(
    /AnnotationEditor\.prototype\._loadFrameImage = function\(frameId\) \{[\s\S]*?\n\};\n/);
assert.ok(match, '_loadFrameImage not found in training.js');

const images = [];
function Image() {
  images.push(this);
}
const sandbox = {
  Image, AnnotationEditor: function() {}, thisUrl: '?',
  document: {createElement: () => ({})},
};
vm.createContext(sandbox);
vm.runInContext(match[0], sandbox);

const style = {};
const editor = Object.create(sandbox.AnnotationEditor.prototype);
Object.assign(editor, {
  eventId: 1, translations: {}, totalFrames: 100,
  image: null, imageNaturalW: 0, imageNaturalH: 0,
  canvas: {style, parentNode: null, width: 0, height: 0},
  _updateFrameInfo() {}, _render() {}, _setStatus() {}, switchFrame() {},
});

// Event A starts loading its "alarm" frame.
editor._loadFrameImage('alarm');
// The user switches to event B, which also opens on "alarm".
editor.eventId = 2;
editor._loadFrameImage('alarm');
assert.strictEqual(images.length, 2);

// Event A's image arrives late, while B owns the editor.
Object.assign(images[0], {naturalWidth: 1920, naturalHeight: 1080});
images[0].onload();
assert.notStrictEqual(editor.image, images[0], 'event A\'s late image is ignored');
assert.strictEqual(editor.imageNaturalW, 0, 'and its size is not applied');
assert.strictEqual(editor.canvas.width, 0, 'and the canvas keeps B\'s size');

// Event B's own image still loads.
Object.assign(images[1], {naturalWidth: 640, naturalHeight: 480});
images[1].onload();
assert.strictEqual(editor.image, images[1], 'event B\'s frame image is shown');
assert.strictEqual(editor.imageNaturalW, 640, 'with its own size');
assert.strictEqual(editor.canvas.width, 640, 'and canvas size');
console.log('ok - a late frame image from another event is ignored');
