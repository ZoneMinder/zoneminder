'use strict';

// The motion detection backend means nothing while Motion Detection is None,
// so its row hides with the other motion settings and comes back with them.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    process.argv[2] ||
    path.join(__dirname, '../../web/skins/classic/views/js/monitor.js'), 'utf8');
const match = src.match(/^function Analysing_onChange\([\s\S]*?^}/m);
assert(match, 'Analysing_onChange not found');

const shown = {};
const context = {
  $j: (selector) => ({
    toggle: (show) => selector.split(',').forEach((s) => shown[s.trim()] = show),
  }),
  document: {getElementById: () => ({elements: {}})},
  AudioDetection_onChange: () => {},
};
vm.createContext(context);
vm.runInContext(match[0], context);

context.Analysing_onChange({value: 'None'}); // eslint-disable-line new-cap
assert.strictEqual(shown['#MotionDetectionBackend'], false);
context.Analysing_onChange({value: 'Always'}); // eslint-disable-line new-cap
assert.strictEqual(shown['#MotionDetectionBackend'], true);
console.log('ok - the backend row follows Motion Detection');
