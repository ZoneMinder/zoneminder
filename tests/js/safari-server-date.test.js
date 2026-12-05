'use strict';

// Safari does not parse the server's 'YYYY-MM-DD HH:MM:SS' form in Date() or
// Date.parse(), so the event and console views showed Invalid Date. The real
// fix is to pass an ISO string with 'T' instead. These tests use a Date that
// rejects the space form, so they fail on the old call sites and pass once the
// server string is converted.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const RealDate = Date;
const sqlDateTime = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/;

function SafariDate(...args) {
  if (args.length === 1 && typeof args[0] === 'string' && sqlDateTime.test(args[0])) {
    return new RealDate(NaN);
  }
  return new RealDate(...args);
}
SafariDate.prototype = RealDate.prototype;
SafariDate.now = RealDate.now;
SafariDate.UTC = RealDate.UTC;
SafariDate.parse = function(value) {
  if (typeof value === 'string' && sqlDateTime.test(value)) return NaN;
  return RealDate.parse(value);
};

function makeChainable() {
  const proxy = new Proxy(function() {}, {
    get: (target, prop) => (prop === 'then' ? undefined : proxy),
    apply: () => proxy,
  });
  return proxy;
}

function runSource(source, globals) {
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
  vm.runInContext(source, sandbox, {filename: 'test source'});
  return globals;
}

function functionBlock(source, name, next) {
  const start = source.indexOf('function ' + name + '(');
  assert.ok(start >= 0, name + '() should be defined');
  const end = source.indexOf(next, start);
  assert.ok(end > start, 'could not find the end of ' + name + '()');
  return source.slice(start, end);
}

function secondsLater(date, seconds) {
  return new RealDate(date.getTime() + seconds * 1000).toLocaleTimeString();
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
    console.error('    ' + (e.stack || e.message));
    failed++;
  }
}

const eventSource = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/views/js/event.js'), 'utf8');
const consoleSource = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/views/js/console.js'), 'utf8');
const skinSource = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');
const serverStart = '2026-01-01 10:00:00';
const expectedStart = new RealDate('2026-01-01T10:00:00');

function eventGlobals(extra) {
  return runSource(eventSource, Object.assign({
    $j: makeChainable(),
    $: makeChainable(),
    console: {log() {}, warn() {}, error() {}, debug() {}},
    document: {
      getElementById: () => null,
      querySelector: () => null,
      querySelectorAll: () => [],
      addEventListener: () => {},
      createElement: () => ({}),
    },
    setTimeout: () => 0, clearTimeout: () => 0, setInterval: () => 0, clearInterval: () => 0,
    getCookie: () => null, setCookie: () => {},
    Date: SafariDate,
    eventData: {Id: '7', MonitorId: '1', StartDateTime: serverStart, Length: '10'},
    levelGraphSeries: () => ({samples: [], motionMax: 0, hasAudio: false, hasScores: false}),
    levelGraphBands: () => [],
    renderLevelGraph: () => '',
  }, extra));
}

console.log('server date strings in the event view');

test('alarm cue labels parse StartDateTime', () => {
  let labels = null;
  const globals = eventGlobals({
    renderLevelGraph: (opts) => {
      labels = opts.labels;
      return '';
    },
  });
  globals.cueFrames = [];
  globals.renderAlarmCues({width: () => 600});
  assert.ok(labels && labels.length, 'renderAlarmCues should build labels');
  assert.strictEqual(labels[0].text, expectedStart.toLocaleTimeString());
  assert.strictEqual(labels[1].text, secondsLater(expectedStart, 1));
});

test('the replay countdown parses EndDateTime', () => {
  let stepped = false;
  let paused = false;
  const globals = eventGlobals({});
  globals.replayMode = {value: 'all'};
  globals.nextEventId = 8;
  globals.nextEventStartTime = new RealDate('2026-01-01T11:00:00').getTime();
  globals.eventData = {EndDateTime: serverStart};
  globals.vid = {pause() {
    paused = true;
  }, play() {}};
  globals.streamNext = () => {
    stepped = true;
  };
  globals.$j = (selector) => {
    if (selector === '#videoobj') return {height: () => 10, append() {}};
    if (selector === '.vjsMessage') return {html() {}};
    return makeChainable();
  };
  globals.vjsReplay();
  assert.strictEqual(stepped, false, 'a valid end date must not skip the next event');
  assert.strictEqual(paused, true, 'the player should pause until the next event');
});

test('near event times parse with Date.parse', () => {
  const globals = eventGlobals({
    checkStreamForErrors: () => false,
    lastEventId: 0,
    vid: null,
  });
  vm.runInContext('zmsHints = {set() {}};', globals.window);
  globals.getNearEventsResponse({
    nearevents: {
      EventId: '7',
      PrevEventId: '6',
      NextEventId: '8',
      PrevEventStartTime: serverStart,
      NextEventStartTime: '2026-01-01 11:00:00',
      PrevEventDefVideoPath: '',
      NextEventDefVideoPath: '',
    },
  }, '');
  assert.strictEqual(globals.prevEventStartTime, new RealDate('2026-01-01T10:00:00').getTime());
  assert.strictEqual(globals.nextEventStartTime, new RealDate('2026-01-01T11:00:00').getTime());
});

console.log('server date strings in the console view');

test('last seen time parses UpdatedOn', () => {
  const now = new RealDate();
  const updated = new RealDate(now.getTime() - 10 * 60 * 1000);
  const pad = (value) => ('0' + value).slice(-2);
  const sql = updated.getFullYear() + '-' + pad(updated.getMonth() + 1) + '-' +
      pad(updated.getDate()) + ' ' + pad(updated.getHours()) + ':' +
      pad(updated.getMinutes()) + ':' + pad(updated.getSeconds());

  const stub = makeChainable();
  const makeElement = () => {
    let content = '';
    const element = {
      addClass() {
        return element;
      },
      attr() {
        return element;
      },
      text(value) {
        if (value === undefined) return content;
        content = String(value);
        return element;
      },
      prop(name) {
        return name === 'outerHTML' ? '<span>' + content + '</span>' : undefined;
      },
    };
    return element;
  };
  const $j = function() {
    const arg = arguments[0];
    if (typeof arg === 'string') return makeElement();
    return stub;
  };
  $j.each = (rows, fn) => rows.forEach((row, index) => fn(index, row));
  const globals = runSource(consoleSource, {
    $j,
    document: {forms: {}},
    window: {},
    getCookie: () => 'x',
    consoleRefreshTimeout: 0,
    showDonatePopup: false,
    icons: {},
    setInterval() {},
    console,
    canView: {Stream: true, Events: false, Monitors: false},
    canEdit: {Monitors: false},
    server_utc_offset: -now.getTimezoneOffset() * 60,
    Date: SafariDate,
  });

  const row = {
    Id: 1,
    Name: 'Camera',
    Deleted: false,
    Type: 'Ffmpeg',
    Status: 'Running',
    Capturing: 'Always',
    CaptureFPS: '5.00',
    AnalysisFPS: '5.00',
    Analysing: 'None',
    ONVIF_Event_Listener: 0,
    Recording: 'None',
    UpdatedOn: sql,
    Source: 'rtsp://example',
    Width: 640,
    Height: 480,
    ZoneCount: 1,
    Groups: '',
    TotalEvents: 0,
    TotalEventDiskSpace: '0 B',
    HourEvents: 0,
    HourEventDiskSpace: '0 B',
    DayEvents: 0,
    DayEventDiskSpace: '0 B',
    WeekEvents: 0,
    WeekEventDiskSpace: '0 B',
    MonthEvents: 0,
    MonthEventDiskSpace: '0 B',
    ArchivedEvents: 0,
    ArchivedEventDiskSpace: '0 B',
  };

  const result = globals.processRows([row])[0];
  assert.ok(result.Function.includes('Offline'), 'an old row should be offline');
  assert.ok(result.Function.includes('10 min ago'),
      'the age should come from UpdatedOn: ' + result.Function);
});

console.log('server date strings in the shared skin');

function skinContext(extra) {
  const ctx = Object.assign({
    Date: SafariDate,
    console: {log() {}, warn() {}, error() {}},
    formatDateTime: (date) => {
      if (!(date instanceof Date) || isNaN(date)) return '';
      return date.toLocaleTimeString();
    },
  }, extra);
  vm.createContext(ctx);
  return ctx;
}

test('updateTimeWallClock starts from StartDateTime', () => {
  const ctx = skinContext();
  vm.runInContext(functionBlock(skinSource, 'updateTimeWallClock', '\nfunction checkM3u8File'), ctx);
  const handlers = {};
  const timeDisplay = {textContent: ''};
  const video = {
    currentTime: 5,
    addEventListener(evt, fn) {
      handlers[evt] = fn;
    },
  };
  const statusBar = {querySelector: () => timeDisplay};
  ctx.updateTimeWallClock(video, serverStart, statusBar);
  assert.ok(handlers.timeupdate, 'a valid start time should register the clock update');
  handlers.timeupdate();
  assert.strictEqual(timeDisplay.textContent, secondsLater(expectedStart, 5));
});

test('tryPlayMp4 writes the event start into the status bar', () => {
  const ctx = skinContext();
  vm.runInContext(functionBlock(skinSource, 'tryPlayMp4', '\nfunction playEventHLS'), ctx);
  const img = {
    dataset: {videoDurationSecs: '10', eventStart: serverStart},
    getAttribute: (name) => (name === 'video_src' ? 'event.mp4' : null),
  };
  const statusBar = {innerHTML: ''};
  ctx.currentView = 'watch';
  ctx.createVideoElement = () => ({addEventListener() {}, remove() {}});
  ctx.thumbnailVideoPlay = () => {};
  ctx.clearTimeout = () => {};
  ctx.clearInterval = () => {};
  ctx.setTimeout = () => 0;
  ctx.tryPlayMp4({}, img, 1, () => {}, statusBar);
  assert.ok(statusBar.innerHTML.includes(expectedStart.toLocaleTimeString()),
      'status bar should show the parsed start time: ' + statusBar.innerHTML);
});

test('the thumbnail overlay writes the event start into the status bar', () => {
  const ctx = skinContext();
  vm.runInContext(functionBlock(skinSource, 'createThumbnailOverlay', '\n// Format date/time'), ctx);
  const made = [];
  ctx.document = {
    getElementById: () => null,
    createElement: () => {
      const el = {style: {}, innerHTML: '', className: '', appendChild() {}};
      made.push(el);
      return el;
    },
    body: {appendChild() {}},
  };
  ctx.calculateOverlayScale = () => 100;
  ctx.currentView = 'watch';
  const img = {
    src: 'thumb.jpg',
    dataset: {eventStart: serverStart},
    getAttribute: () => null,
  };
  ctx.createThumbnailOverlay(img, 'overlay.jpg', {width: 100, height: 100}, 'mjpeg', 1, '', '', false, false);
  const statusBar = made.find((el) => el.className === 'thumb-overlay-status');
  assert.ok(statusBar, 'the overlay should create a status bar');
  assert.ok(statusBar.innerHTML.includes(expectedStart.toLocaleTimeString()),
      'status bar should show the parsed start time: ' + statusBar.innerHTML);
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
