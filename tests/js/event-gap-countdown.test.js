'use strict';

// When there is a gap between the end of one event and the start of the next,
// vjsReplay drops a countdown over the player and starts an interval that ticks
// it down. The interval used to be kept in a local (`const x`), so pressing
// Next during the gap left it running: the old countdown kept updating the
// overlay and eventually called streamNext again. The timer has to live in a
// scope that streamNext can clear, and starting a new countdown has to clear
// the previous one.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    process.argv[2] ? path.resolve(process.argv[2])
      : path.resolve(__dirname, '../../web/skins/classic/views/js/event.js'),
    'utf8'
);

let passed = 0;
let failed = 0;
function test(name, fn) {
  try {
    fn();
    console.log('  ok ' + name);
    passed++;
  } catch (e) {
    console.error('  FAIL ' + name);
    console.error('    ' + (e.stack || e.message));
    failed++;
  }
}

// Slices a single function out of event.js. The file ends these functions with
// a column-0 `}`, sometimes followed by a comment (`} // end function ...`), so
// stop at the closing brace rather than at the end of that line.
function sliceFunction(name) {
  const match = src.match(
      new RegExp('function ' + name + '\\([^)]*\\) \\{[\\s\\S]*?\\n\\}')
  );
  assert.ok(match, 'function ' + name + ' not found in event.js');
  return match[0];
}

const RATES = [
  -1600, -1000, -500, -200, -100, -50, -25, 0,
  25, 50, 100, 200, 500, 1000, 1600,
];

function makeChainable() {
  const proxy = new Proxy(function() {}, {
    get: (target, prop) => (prop === 'then' ? undefined : proxy),
    apply: () => proxy,
  });
  return proxy;
}

// A fresh vm per test so interval bookkeeping does not leak between cases.
function loadEventJs(options) {
  const opts = options || {};
  const intervals = [];
  let nextId = 1;
  let now = opts.now || Date.parse('2026-01-01T10:00:00');
  let overlayCount = 0;
  let rateSelect = '100';
  let currentTime = 60;
  let playbackRate = 1;
  const calls = {
    goToEvent: 0, eventQuery: 0, streamReq: 0, pauseClicked: 0,
  };

  class FakeDate extends Date {
    static now() {
      return now;
    }
  }

  const chainable = {
    remove() {
      return chainable;
    },
    append() {
      return chainable;
    },
    height() {
      return 100;
    },
    html() {
      return chainable;
    },
    prop() {
      return chainable;
    },
    show() {
      return chainable;
    },
    hide() {
      return chainable;
    },
    val(v) {
      if (v === undefined) return rateSelect;
      rateSelect = String(v);
      return chainable;
    },
  };

  const sandbox = {
    Date: FakeDate,
    $j: (sel) => {
      if (sel === '#videoobj') {
        return {
          append(html) {
            if (String(html).includes('vjsMessage')) overlayCount++;
            return this;
          },
          height() {
            return 100;
          },
        };
      }
      if (sel === '.vjsMessage') {
        return {
          html() {
            return this;
          },
          remove() {
            overlayCount = 0;
            return this;
          },
        };
      }
      return chainable;
    },
    console: {log() {}, error() {}, warn() {}},
    document: {querySelector: () => null},
    vid: {
      pause() {
        if (opts.pauseCallsStreamPause) sandbox.streamPause();
      },
      play() {},
      currentTime(t) {
        if (t === undefined) return currentTime;
        currentTime = t;
      },
      playbackRate(r) {
        if (r === undefined) return playbackRate;
        playbackRate = r;
      },
    },
    replayMode: {value: 'all'},
    rates: RATES,
    prevEventId: 0,
    nextEventId: 2,
    eventData: {
      EndDateTime: '2026-01-01 10:00:00',
      Length: '60',
      Frames: '1500',
    },
    nextEventStartTime: Date.parse('2026-01-01T10:00:30'),
    formatCountdown: () => '00:00:30',
    isLightboxOpen: () => false,
    domMonitorId: () => 1,
    setButtonState() {},
    setCookie() {},
    pauseClicked() {
      calls.pauseClicked++;
    },
    goToEvent() {
      calls.goToEvent++;
    },
    eventQuery() {
      calls.eventQuery++;
    },
    streamReq() {
      calls.streamReq++;
    },
    // Records every interval so a test can see whether it was cleaned up.
    setInterval(fn, ms) {
      const record = {fn, id: nextId++, ms, cleared: false};
      intervals.push(record);
      return record.id;
    },
    clearInterval(id) {
      if (id === undefined || id === null) return;
      const record = intervals.find((r) => r.id === id);
      if (record) record.cleared = true;
    },
  };

  vm.createContext(sandbox);

  const fns = [
    'frameSeconds',
    'vjsReplay',
    'changeRate',
    'streamPause',
    'vjsPlay',
    'streamPlay',
    'stepRate',
    'streamSlowRev',
    'stopRewind',
    'stopFastRev',
    'streamFastRev',
    'streamPrev',
    'streamNext',
    'streamSeek',
  ];
  if (src.includes('function cancelGapCountdown(')) {
    fns.unshift('cancelGapCountdown');
  }
  let code = 'var intervalRewind = null;\n' +
    'var revSpeed = 0.5;\n' +
    'var prevStateStarted = null;\n' +
    fns.map(sliceFunction).join('\n');
  // The original file kept the timer in a local, so it has no top-level
  // declaration for the test to hang the interval on. Only declare it when the
  // file under test actually uses the shared name.
  if (src.includes('gapCountdownTimer')) {
    code = 'var gapCountdownTimer = null;\n' + code;
  }
  vm.runInContext(code, sandbox, {filename: 'event.js'});

  return {
    sandbox,
    intervals,
    calls,
    get overlayCount() {
      return overlayCount;
    },
    set rateSelect(v) {
      rateSelect = String(v);
    },
    advance(ms) {
      now += ms;
    },
  };
}

function loadFullWithPlayer() {
  const intervals = [];
  let nextId = 1;
  let overlayCount = 0;
  const handlers = {};

  const fakeVid = {
    ready() {},
    on(ev, fn) {
      handlers[ev] = fn;
    },
    volume() {},
    playbackRate() {
      return 1;
    },
    pause() {
      if (handlers.pause) handlers.pause();
    },
    play() {
      if (handlers.play) handlers.play();
    },
  };

  const jq = (sel) => {
    if (sel === '#videoobj') {
      return {
        append(html) {
          if (String(html).includes('vjsMessage')) overlayCount++;
          return this;
        },
        height() {
          return 100;
        },
      };
    }
    if (sel === '.vjsMessage') {
      return {
        html() {
          return this;
        },
        remove() {
          overlayCount = 0;
          return this;
        },
      };
    }
    return makeChainable();
  };
  jq.getJSON = () => makeChainable();
  jq.each = () => {};

  const globals = {
    $j: jq,
    $: makeChainable(),
    console: {log() {}, warn() {}, error() {}, debug() {}},
    document: {
      getElementById: (id) => (id === 'videoobj' ? {} : null),
      querySelector: () => ({autoplay: false, paused: true}),
      querySelectorAll: () => [],
      addEventListener: () => {},
      referrer: '',
    },
    videojs: () => fakeVid,
    ZM_EventZmsHints: {create: () => ({})},
    zmPanZoom: {init() {}, panZoom: {}},
    addVideoTimingTrack() {},
    setButtonState() {},
    isLightboxOpen: () => false,
    isEmpty: () => true,
    isMobile: () => false,
    bindButton() {},
    getCookie: () => null,
    setCookie() {},
    setTimeout: () => 0,
    clearTimeout: () => 0,
    setInterval(fn, ms) {
      const record = {fn, id: nextId++, ms, cleared: false};
      intervals.push(record);
      return record.id;
    },
    clearInterval(id) {
      if (id === undefined || id === null) return;
      const record = intervals.find((r) => r.id === id);
      if (record) record.cleared = true;
    },
    canEdit: {Events: false},
    canView: {Events: false},
    rate: 100,
    ZM_OPT_USE_GEOLOCATION: 0,
    replayMode: {value: 'all'},
    eventData: {
      Id: 1,
      MonitorId: 1,
      StartDateTime: '2026-01-01 09:59:00',
      EndDateTime: '2026-01-01 10:00:00',
      Length: '60',
      Frames: '1500',
    },
  };

  const sandbox = new Proxy(globals, {
    has: () => true,
    get: (target, prop) => {
      if (prop === Symbol.unscopables) return undefined;
      if (prop in target) return target[prop];
      return globalThis[prop];
    },
    set: (target, prop, value) => {
      target[prop] = value;
      return true;
    },
  });
  globals.window = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: 'event.js'});

  Object.assign(sandbox, {
    changeScale: () => {},
    changeStreamQuality: () => {},
    progressBarNav: () => {},
    nearEventsQuery: () => {},
    initialAlarmCues: () => {},
    getTracksFromStream: () => {},
    getMonitorStream: () => null,
  });

  sandbox.initPage();
  sandbox.nextEventId = 2;
  sandbox.nextEventStartTime = Date.parse('2026-01-01T10:00:30');
  intervals.length = 0;

  return {
    sandbox,
    handlers,
    intervals,
    get overlayCount() {
      return overlayCount;
    },
  };
}

console.log('pressing Next during the gap');

test('clears the countdown vjsReplay started', () => {
  const env = loadEventJs();
  env.sandbox.vjsReplay();
  assert.strictEqual(env.intervals.length, 1,
      'vjsReplay should start exactly one countdown');
  assert.strictEqual(env.intervals[0].cleared, false,
      'the countdown should be running after vjsReplay');
  assert.strictEqual(env.overlayCount, 1,
      'vjsReplay should add the countdown overlay');

  // The user presses Next while the countdown is showing.
  env.sandbox.streamNext(true);

  assert.strictEqual(env.calls.goToEvent, 1,
      'streamNext should have moved to the next event');
  assert.strictEqual(env.intervals[0].cleared, true,
      'pressing Next should clear the gap countdown');
  assert.strictEqual(env.overlayCount, 0,
      'pressing Next should remove the overlay');
});

console.log('replaying a second time');

test('clears the previous countdown before starting another', () => {
  const env = loadEventJs();
  env.sandbox.vjsReplay();
  env.sandbox.vjsReplay();

  assert.strictEqual(env.intervals.length, 2, 'two countdowns were started');
  assert.strictEqual(env.intervals[0].cleared, true,
      'the earlier countdown should be cleared');
  assert.strictEqual(env.intervals[1].cleared, false,
      'the latest countdown should keep running');
});

console.log('letting the countdown expire');

test('loads the next event when the countdown reaches zero', () => {
  const env = loadEventJs({pauseCallsStreamPause: true});
  env.sandbox.vjsReplay();
  assert.strictEqual(env.intervals.length, 1);
  assert.strictEqual(env.intervals[0].cleared, false,
      'vjsReplay pausing the player must not cancel the countdown');
  assert.strictEqual(env.overlayCount, 1);

  env.advance(10000);
  env.intervals[0].fn();
  assert.strictEqual(env.calls.goToEvent, 0,
      'next event should not load before the gap ends');
  assert.strictEqual(env.intervals[0].cleared, false);

  env.advance(20000);
  env.intervals[0].fn();
  assert.strictEqual(env.calls.goToEvent, 1,
      'next event should load at zero');
  assert.strictEqual(env.intervals[0].cleared, true);
  assert.strictEqual(env.overlayCount, 0);
});

console.log('replaying or rewinding during the gap');

test('streamPlay cancels the countdown and removes the overlay', () => {
  const env = loadEventJs();
  env.sandbox.vjsReplay();
  env.sandbox.streamPlay();

  assert.strictEqual(env.intervals[0].cleared, true,
      'playing should clear the gap countdown');
  assert.strictEqual(env.overlayCount, 0,
      'playing should remove the countdown overlay');
});

test('vjsPlay cancels the countdown and removes the overlay', () => {
  const env = loadEventJs();
  env.sandbox.vjsReplay();
  env.sandbox.vjsPlay();

  assert.strictEqual(env.intervals[0].cleared, true,
      'vjsPlay should clear the gap countdown');
  assert.strictEqual(env.overlayCount, 0,
      'vjsPlay should remove the countdown overlay');
});

test('streamSeek cancels the countdown and removes the overlay', () => {
  const env = loadEventJs();
  env.sandbox.vjsReplay();
  env.sandbox.streamSeek(15);

  assert.strictEqual(env.intervals[0].cleared, true,
      'seeking should clear the gap countdown');
  assert.strictEqual(env.overlayCount, 0,
      'seeking should remove the countdown overlay');
});

test('streamSlowRev cancels the countdown and removes the overlay', () => {
  const env = loadEventJs();
  env.sandbox.vjsReplay();
  env.sandbox.streamSlowRev(true);

  assert.strictEqual(env.intervals[0].cleared, true,
      'stepping back should clear the gap countdown');
  assert.strictEqual(env.overlayCount, 0,
      'stepping back should remove the countdown overlay');
});

test('streamFastRev cancels the countdown and removes the overlay', () => {
  const env = loadEventJs();
  env.sandbox.vjsReplay();
  env.sandbox.streamFastRev(true);

  assert.strictEqual(env.intervals[0].cleared, true,
      'rewinding should clear the gap countdown');
  assert.strictEqual(env.overlayCount, 0,
      'rewinding should remove the countdown overlay');
});

test('picking a reverse rate cancels the countdown and removes the overlay', () => {
  const env = loadEventJs();
  env.sandbox.vjsReplay();
  env.rateSelect = '-100';
  env.sandbox.changeRate();

  assert.strictEqual(env.intervals[0].cleared, true,
      'selecting a reverse rate should clear the gap countdown');
  assert.strictEqual(env.overlayCount, 0,
      'selecting a reverse rate should remove the countdown overlay');
});

test('streamPrev clears the countdown even when there is no previous event', () => {
  const env = loadEventJs();
  env.sandbox.prevEventId = 0;
  env.sandbox.vjsReplay();
  env.sandbox.streamPrev(true);

  assert.strictEqual(env.intervals[0].cleared, true,
      'pressing Prev should clear the gap countdown');
  assert.strictEqual(env.overlayCount, 0,
      'pressing Prev should remove the countdown overlay');
});

test('streamPlay removes the No more events overlay', () => {
  const env = loadEventJs();
  env.sandbox.nextEventId = 0;
  env.sandbox.vjsReplay();
  assert.strictEqual(env.overlayCount, 1);

  env.sandbox.streamPlay();
  assert.strictEqual(env.overlayCount, 0,
      'replaying should remove the No more events overlay');
});

console.log('video.js player events');

test('player play event cancels the countdown and removes the overlay', () => {
  const page = loadFullWithPlayer();
  page.handlers.ended();
  assert.strictEqual(page.intervals.length, 1);
  assert.strictEqual(page.intervals[0].cleared, false);
  assert.strictEqual(page.overlayCount, 1);

  page.handlers.play();
  assert.strictEqual(page.intervals[0].cleared, true,
      'video.js play event should clear the gap countdown');
  assert.strictEqual(page.overlayCount, 0,
      'video.js play event should remove the countdown overlay');
});

test('player seeking event cancels the countdown and removes the overlay', () => {
  const page = loadFullWithPlayer();
  page.handlers.ended();
  assert.strictEqual(page.intervals.length, 1);
  assert.strictEqual(page.intervals[0].cleared, false);
  assert.strictEqual(page.overlayCount, 1);

  assert.strictEqual(typeof page.handlers.seeking, 'function',
      'initPage should listen for video.js seeking events');
  page.handlers.seeking();
  assert.strictEqual(page.intervals[0].cleared, true,
      'video.js seeking event should clear the gap countdown');
  assert.strictEqual(page.overlayCount, 0,
      'video.js seeking event should remove the countdown overlay');
});

console.log('');
console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
