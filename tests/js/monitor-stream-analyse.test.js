'use strict';

/**
 * Unit tests for MonitorStream analysis frame state and button UI updates.
 *
 * Covers:
 * - Preserving the requested `analyse_frames` state when `show_analyse_frames(true)`
 *   and `updateAnalyseBtn()` are called prior to `start()` (matching the `zone.js`
 *   initialization call order before an active player is selected).
 * - Ensuring `updateAnalyseBtn()` accurately toggles `disabled`, `unavail`, `active`,
 *   and `inactive` button states across player and `status.analysing` transitions
 *   without mutating `stream.analyse_frames`.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function createJqueryStub() {
  const fn = () => createJqueryStub();
  return new Proxy(fn, {
    get(_target, prop) {
      if (prop === 'length') return 0;
      if (prop === 'prop' || prop === 'attr' || prop === 'data') {
        return (_k, v) => (v === undefined ? undefined : createJqueryStub());
      }
      return () => createJqueryStub();
    },
  });
}

function loadMonitorStream() {
  const code = fs.readFileSync(
    path.join(__dirname, '../../web/js/MonitorStream.js'),
    'utf8'
  );
  const sandbox = {
    console,
    setTimeout,
    clearTimeout,
    setInterval,
    clearInterval,
    currentView: 'watch',
    getCookie: () => 'true',
    STATE_IDLE: 0,
    AJAX_TIMEOUT: 3000,
    ANALYSING_NONE: 1,
    CMD_ANALYZE_ON: 14,
    CMD_ANALYZE_OFF: 15,
    translate: {
      'Show Analysis': 'Show Analysis',
      'Showing Analysis': 'Showing Analysis',
    },
    document: {
      getElementById: () => null,
      querySelector: () => null,
    },
    window: {
      location: { href: 'http://localhost/zm/' },
    },
    $j: createJqueryStub(),
  };
  vm.createContext(sandbox);
  vm.runInContext(code, sandbox);
  return sandbox;
}

test('show_analyse_frames(true) before start() preserves analyse_frames for zone.js call order', () => {
  const sandbox = loadMonitorStream();
  const stream = new sandbox.MonitorStream({
    id: 1,
    connKey: 12345,
    url: 'http://localhost/zm/cgi-bin/nph-zms',
    url_to_zms: 'http://localhost/zm/cgi-bin/nph-zms',
  });

  // Reproduce zone.js initialization order before stream.start()
  stream.show_analyse_frames(true);
  assert.strictEqual(stream.analyse_frames, true);

  // updateAnalyseBtn() must not overwrite requested state before a player is chosen
  stream.updateAnalyseBtn();
  assert.strictEqual(stream.analyse_frames, true);
});

test('updateAnalyseBtn() reflects canAnalyse without mutating analyse_frames', () => {
  const sandbox = loadMonitorStream();
  const props = {};
  const classes = new Set();
  const fakeBtn = {
    prop(name, val) {
      if (val === undefined) return props[name];
      props[name] = val;
      return this;
    },
    toggleClass(name, state) {
      if (state) classes.add(name);
      else classes.delete(name);
      return this;
    },
  };

  const stream = new sandbox.MonitorStream({
    id: 1,
    connKey: 12345,
    url: 'http://localhost/zm/cgi-bin/nph-zms',
    url_to_zms: 'http://localhost/zm/cgi-bin/nph-zms',
  });

  stream.setButton('analyseBtn', fakeBtn);
  assert.strictEqual(props.disabled, true);
  assert.strictEqual(classes.has('unavail'), true);

  // Simulate active zms stream with analysis enabled
  stream.activePlayer = 'zms';
  stream.status = { analysing: 2 };
  stream.analyse_frames = true;
  stream.updateAnalyseBtn();

  assert.strictEqual(props.disabled, false);
  assert.strictEqual(classes.has('unavail'), false);
  assert.strictEqual(classes.has('active'), true);
  assert.strictEqual(classes.has('inactive'), false);

  // If monitor has Analysing=None (1), button is disabled while state is preserved
  stream.status = { analysing: 1 };
  stream.updateAnalyseBtn();

  assert.strictEqual(props.disabled, true);
  assert.strictEqual(classes.has('unavail'), true);
  assert.strictEqual(classes.has('active'), false);
  assert.strictEqual(stream.analyse_frames, true);
});
