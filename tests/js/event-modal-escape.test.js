'use strict';

// The event page's global keydown handler closed every modal on Escape,
// including #eventDetailModal. That modal is emitted with
// data-keyboard="false" and data-backdrop="static"
// (web/ajax/modals/eventdetail.php), so Bootstrap was told not to close it.
// Escape while typing Notes, Name or Cause therefore threw the text away.
//
// Run: node tests/js/event-modal-escape.test.js [path/to/event.js]

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const eventPath = process.argv[2] ||
    path.join(__dirname, '../../web/skins/classic/views/js/event.js');
const src = fs.readFileSync(eventPath, 'utf8');

const start = src.indexOf('$j(document).on("keydown"');
const endMarker = '\n});';
const end = src.indexOf(endMarker, start);
assert.ok(start >= 0 && end > start, 'keydown handler not found in event.js');
const block = src.slice(start, end + endMarker.length);

function load(modal) {
  const log = {hidden: 0};
  let handler = null;
  const document = {
    querySelector: (selector) => (selector === '.modal.show' ? modal : null),
  };
  function $j(selector) {
    if (selector === document) {
      return {on: (event, sel, fn) => {
        handler = fn;
      }};
    }
    if (selector === '.tag-input') return {is: () => false};
    if (selector === '.modal') {
      return {is: () => true, modal: () => {
        log.hidden++;
      }};
    }
    if (selector === '#deleteConfirm') return {is: () => false};
    if (selector === '#eventDetailModal') return {is: () => true};
    return {is: () => false, click: () => {}};
  }
  const ctx = {
    console: {log() {}},
    $j,
    document,
    isLightboxOpen: () => false,
  };
  vm.createContext(ctx);
  vm.runInContext(block, ctx, {filename: 'event.js keydown'});
  assert.ok(handler, 'no keydown handler was registered');
  return {handler, log};
}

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

function staticModal() {
  return {getAttribute: (name) => (name === 'data-keyboard' ? 'false' : null)};
}

console.log('Escape and modal keyboard dismissal');

test('Escape while typing in the event edit modal does not close it', () => {
  const modal = staticModal();
  const run = load(modal);
  run.handler({key: 'Escape', target: {tagName: 'TEXTAREA', closest: () => modal}});
  assert.strictEqual(run.log.hidden, 0, 'the modal was hidden and the typed text discarded');
});

test('Escape still respects a static modal when the target is outside it', () => {
  const run = load(staticModal());
  run.handler({key: 'Escape', target: {tagName: 'BODY'}});
  assert.strictEqual(run.log.hidden, 0);
});

test('Escape still closes a modal that allows keyboard dismissal', () => {
  const modal = {getAttribute: () => null};
  const run = load(modal);
  run.handler({key: 'Escape', target: {tagName: 'INPUT', closest: () => modal}});
  assert.strictEqual(run.log.hidden, 1);
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
