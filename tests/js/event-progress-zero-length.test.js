'use strict';

// updateProgressBar divides elapsed time by the event length. An event that is
// still being recorded, or a SaveJPEGs-only event before zmc flushes a length,
// can report Length 0. Dividing by it made the progress box width Infinity%
// (clamped to 100, so the bar jumped to the end) or NaN% (so it never moved).
// A zero length event should leave the bar at 0 and keep normal progress intact.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/views/js/event.js'), 'utf8');
const updateSrc = src.match(
    /^function updateProgressBar\(\) \{[\s\S]*?^\} \/\/ end function updateProgressBar/m)[0];

let passed = 0;
let failed = 0;
function test(name, fn) {
  try {
    fn();
    console.log('  ok ' + name);
    passed++;
  } catch (e) {
    console.error('  FAIL ' + name);
    console.error('    ' + e.message);
    failed++;
  }
}

function run(eventLength, progress) {
  const shown = {};
  const $j = function(sel) {
    if (sel === '#progressBox') {
      return {
        css(prop, value) {
          shown[prop] = value;
          return this;
        },
        attr(prop, value) {
          shown[prop] = value;
          return this;
        },
      };
    }
    if (sel === '#currentTimeValue') {
      return {
        html(value) {
          shown.currentTime = value;
          return this;
        },
      };
    }
    return {};
  };
  const sandbox = {
    $j,
    eventData: {Length: eventLength, StartDateTime: '2026-11-01 00:00:00'},
    streamStatus: {progress},
    vid: null,
    console: {log() {}, warn() {}, error() {}},
  };
  vm.createContext(sandbox);
  vm.runInContext(updateSrc + '\nupdateProgressBar();', sandbox);
  return shown;
}

test('a zero length event with progress keeps the bar at 0, not the end', () => {
  const shown = run('0', 5);
  assert.strictEqual(shown.width, '0%');
});

test('a zero length event with no progress keeps the bar at 0, not NaN', () => {
  const shown = run('0', 0);
  assert.strictEqual(shown.width, '0%');
});

test('a normal event still scales progress to the bar', () => {
  const shown = run('10', 5);
  assert.strictEqual(shown.width, '50%');
});

console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
