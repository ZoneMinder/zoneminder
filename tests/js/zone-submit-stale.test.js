'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const jsPath = process.argv[2] ||
    path.join(__dirname, '../../web/skins/classic/views/js/zone.js');
const src = fs.readFileSync(jsPath, 'utf8');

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

function load(points) {
  const alerts = [];
  const listeners = {};
  const chain = new Proxy(function() {}, {
    get: (t, p) => (p === 'length' ? 0 : () => chain),
    apply: () => chain,
  });
  const ctx = {
    console, Math, JSON, parseInt, parseFloat, Array, Object,
    $j: chain,
    alert: (m) => alerts.push(m),
    selfIntersectingString: 'SELF',
    window: {addEventListener() {}},
    document: {
      zoneForm: null,
      getElementById: () => null,
      querySelectorAll: () => [],
      addEventListener: (type, fn) => {
        listeners[type] = listeners[type] || [];
        listeners[type].push(fn);
      },
    },
  };
  vm.createContext(ctx);
  vm.runInContext(src, ctx);
  ctx.zone = {Points: points, Area: 10000};
  ctx.alerts = alerts;
  ctx.listeners = listeners;
  return ctx;
}

const pts = (s) => s.split(' ').map((c) => ({x: c.split(',')[0], y: c.split(',')[1]}));
const BOWTIE = '0,0 100,100 100,0 0,100';
const SQUARE = '0,0 100,0 100,100 0,100';
const SQUARE_POINTS = '0.00,0.00 100.00,0.00 100.00,100.00 0.00,100.00';

function makeForm(staleCoords) {
  return {
    elements: {
      'newZone[Type]': {value: 'Inactive'},
      'newZone[Coords]': {value: staleCoords},
      'newZone[NumCoords]': {value: '4'},
      'newZone[Area]': {value: '0'},
      'newZone[AlarmRGB]': {value: ''},
    },
    newAlarmRgbR: {value: 0},
    newAlarmRgbG: {value: 0},
    newAlarmRgbB: {value: 0},
  };
}

function submitEvent(form) {
  return {
    target: form,
    prevented: false,
    preventDefault() {
      this.prevented = true;
    },
  };
}

console.log('zone submit reads the points on screen');

test('a native submit saves the corrected points, not the stale ones', () => {
  const ctx = load(pts(SQUARE));
  const form = makeForm(BOWTIE);
  ctx.document.zoneForm = form;
  const submit = (ctx.listeners.submit || [])[0];
  assert.strictEqual(typeof submit, 'function',
      'the form submit event must be handled');
  const event = submitEvent(form);
  submit(event);

  assert.strictEqual(form.elements['newZone[Coords]'].value, SQUARE_POINTS);
  assert.strictEqual(form.elements['newZone[NumCoords]'].value, 4);
  assert.strictEqual(form.elements['newZone[Area]'].value, 10000);
  assert.strictEqual(event.prevented, false);
  assert.deepStrictEqual(ctx.alerts, []);
});

test('a native submit with intersecting points is refused', () => {
  const ctx = load(pts(BOWTIE));
  const form = makeForm(SQUARE);
  ctx.document.zoneForm = form;
  const submit = (ctx.listeners.submit || [])[0];
  assert.strictEqual(typeof submit, 'function');
  const event = submitEvent(form);
  submit(event);

  assert.strictEqual(event.prevented, true);
  assert.deepStrictEqual(ctx.alerts, ['SELF']);
  assert.strictEqual(form.elements['newZone[Coords]'].value, SQUARE);
});

test('a submit after adding a point sends the added point', () => {
  const ctx = load(pts(SQUARE));
  const form = makeForm(SQUARE);
  ctx.document.zoneForm = form;
  const submit = (ctx.listeners.submit || [])[0];
  assert.strictEqual(typeof submit, 'function');
  ctx.zone.Points.splice(1, 0, {x: 50, y: 0});
  const event = submitEvent(form);
  submit(event);

  assert.strictEqual(form.elements['newZone[NumCoords]'].value, 5);
  assert.strictEqual(form.elements['newZone[Coords]'].value,
      '0.00,0.00 50.00,0.00 100.00,0.00 100.00,100.00 0.00,100.00');
  assert.strictEqual(event.prevented, false);
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
