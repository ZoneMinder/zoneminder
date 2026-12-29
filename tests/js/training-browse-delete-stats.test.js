'use strict';

// A browse delete already returns the new dataset statistics. The page asked
// the server for the same statistics again right after, so the server scanned
// every label file twice per delete.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(process.env.TRAINING_JS ||
    path.join(__dirname, '../../web/skins/classic/views/js/training.js'), 'utf8');
const match = src.match(
    /\$j\.ajax\(\{url: thisUrl \+ '\?request=training&action=browse_delete[\s\S]*?\.fail\(function\(\) \{[\s\S]*?\n\s*\}\);\n/);
assert.ok(match, 'browse delete handler not found in training.js');

const serverStats = {total_images: 4, background_images: 1, total_classes: 2,
  images_per_class: {a: 3, b: 1}, class_labels: ['a', 'b']};

function run(response) {
  const log = {statusRequests: 0, renders: 0};
  const $j = {ajax: () => {
    const p = {done(cb) {
      cb({result: 'Ok', response: response}); return p;
    }, fail() {
      return p;
    }};
    return p;
  }};
  const self = {
    eventId: 1, currentFrameId: '9', trainingStats: {total_images: 5, total_classes: 2,
      images_per_class: {a: 4, b: 1}},
    _renderStats() {
      log.renders++;
    },
    // What the status request does: fetch the server's current statistics.
    _loadStats() {
      log.statusRequests++; self.trainingStats = serverStats; self._renderStats();
    },
  };
  const sandbox = {$j, thisUrl: '?', file: {path: 'labels/x.txt', name: 'x.txt'}, self,
    t: {}, delBtn: {prop() {}}, alert() {}, browseChanged: false,
    browseRemoveFromTree() {}, treeData: {}, selectedFileName: null, previewArea: {hide() {}},
    objectsData: {}, backgroundsData: {}, showFiles() {}, selectedDirPath: ''};
  vm.createContext(sandbox);
  vm.runInContext(match[0], sandbox);
  return {log, self};
}

let r = run({deleted: ['labels/x.txt'], stats: serverStats});
assert.strictEqual(r.log.statusRequests, 0, 'the delete response stats are reused, no second request');
assert.deepStrictEqual(r.self.trainingStats, serverStats, 'statistics shown after delete are the new ones');
assert.strictEqual(r.log.renders, 1, 'statistics are rendered once');

r = run({deleted: ['labels/x.txt']});
assert.strictEqual(r.log.statusRequests, 1, 'without stats in the response the page still asks');
assert.deepStrictEqual(r.self.trainingStats, serverStats);
console.log('ok - browse delete reuses the statistics from the delete response');
