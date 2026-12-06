'use strict';

// With the Zone Test replay controls showing, Left/Right are that player's
// frame-step keys (skin.js handleKeydownGeneral). The zone editor also listens
// for Left/Right to nudge the selected vertex, so one press did both: it
// stepped the recording and silently edited the zone. The zone handler must
// stand down while the replay controls own the keys.
//
// Run: node tests/js/zone-replay-arrow-conflict.test.js [path/to/zone.js] [path/to/skin.js]

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const zonePath = process.argv[2] ||
    path.join(__dirname, '../../web/skins/classic/views/js/zone.js');
const skinPath = process.argv[3] ||
    path.join(__dirname, '../../web/skins/classic/js/skin.js');
const zoneSrc = fs.readFileSync(zonePath, 'utf8');
const skinSrc = fs.readFileSync(skinPath, 'utf8');

const visibleFn = skinSrc.match(/^function isElementReallyVisible\(el\) \{[\s\S]*?^\}/m);
const handlerFn = skinSrc.match(/^function handleKeydownGeneral\(evt\) \{[\s\S]*?^\}/m);
assert.ok(visibleFn && handlerFn, 'keyboard handlers not found in skin.js');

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

function load(replayVisible) {
  const point = {x: 10, y: 20};
  const inputs = {};
  ['x', 'y'].forEach((axis) => {
    inputs['newZone[Points][0][' + axis + ']'] = {
      value: point[axis].toFixed(2),
      getAttribute: (name) => (name === 'data-point-index' ? '0' : null),
    };
  });

  const poly = {points: {
    numberOfItems: 1,
    getItem: () => ({}),
    clear() {},
    appendItem() {},
  }};
  const controls = replayVisible ?
    {offsetWidth: 200, offsetHeight: 40, getBoundingClientRect: () => ({
      width: 200, height: 40, top: 0, left: 0, bottom: 40, right: 200,
    })} :
    {offsetWidth: 0, offsetHeight: 0, getBoundingClientRect: () => ({
      width: 0, height: 0, top: 0, left: 0, bottom: 0, right: 0,
    })};

  const listeners = {};
  const document = {
    addEventListener: (type, fn) => {
      (listeners[type] = listeners[type] || []).push(fn);
    },
    querySelector: () => null,
    querySelectorAll: () => [],
    getElementById: (id) => {
      if (id === 'imageFeed1') return {clientWidth: 400, clientHeight: 300};
      if (id === 'zonePoly') return poly;
      if (id === 'replayControls') return controls;
      if (inputs[id]) return inputs[id];
      return null;
    },
  };
  const chain = new Proxy(function() {}, {
    get: (target, prop) => (prop === 'length' ? 1 : () => chain),
    apply: () => chain,
  });
  const stepCalls = [];
  const ctx = {
    console, Math, JSON, parseInt, parseFloat, isFinite, TypeError, Array, Object,
    $j: chain, maxX: 100, maxY: 100,
    currentView: 'zone', navbar_type: 'top',
    isLightboxOpen: () => false,
    zoneObjectSize_stepReplay: (direction) => stepCalls.push(direction),
    window: {addEventListener() {}, innerHeight: 800, innerWidth: 1000},
    document,
  };
  vm.createContext(ctx);
  vm.runInContext(zoneSrc, ctx);
  vm.runInContext(visibleFn[0] + '\n' + handlerFn[0] +
      '\nthis.handleKeydownGeneral = handleKeydownGeneral;', ctx);

  ctx.zone = {MonitorId: 1, Points: [{x: point.x, y: point.y}]};
  ctx.updateArea = function() {};
  ctx.checkDirty = function() {};

  const pointNode = {
    classList: {contains: (name) => name === 'zonePoint'},
    getAttribute: (name) => (name === 'data-point-index' ? '0' : null),
    parentNode: null,
  };
  (listeners.focusin || []).forEach((fn) => fn({target: pointNode}));

  function keydown() {
    const event = {
      key: 'ArrowRight', code: 'ArrowRight',
      shiftKey: false, ctrlKey: false, altKey: false, metaKey: false,
      target: {tagName: 'DIV'},
      defaultPrevented: false,
      preventDefault() {
        this.defaultPrevented = true;
      },
    };
    (listeners.keydown || []).forEach((fn) => fn(event));
    ctx.handleKeydownGeneral(event);
    return event;
  }

  return {ctx, stepCalls, keydown};
}

console.log('zone arrows while the replay controls are up');

test('an arrow key steps the replay and does not move the selected point', () => {
  const run = load(true);
  const event = run.keydown();
  assert.strictEqual(run.ctx.zone.Points[0].x, 10, 'the zone point was nudged as well');
  assert.deepStrictEqual(run.stepCalls, [1]);
  assert.strictEqual(event.defaultPrevented, true);
});

test('an arrow key with the replay controls hidden still nudges the point', () => {
  const run = load(false);
  const event = run.keydown();
  assert.strictEqual(run.ctx.zone.Points[0].x, 11);
  assert.deepStrictEqual(run.stepCalls, []);
  assert.strictEqual(event.defaultPrevented, true);
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
