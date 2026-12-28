'use strict';

// play() starts the status poller for every non-zms player. Calling it again
// while the stream is already running (the Watch page schedules a streamCmdPlay
// for each player dropdown change) must replace that poller, not install a
// second interval that stop()/pause() can never clear.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    path.join(__dirname, '../../web/js/MonitorStream.js'), 'utf8');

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

function makeChainable() {
  const proxy = new Proxy(function() {}, {
    get: (target, prop) => (prop === 'then' ? undefined : proxy),
    apply: () => proxy,
  });
  return proxy;
}

function makeClock() {
  let nextId = 1;
  const timers = new Map();
  return {
    setInterval(fn, ms) {
      const id = nextId++;
      timers.set(id, {fn, ms});
      return id;
    },
    clearInterval(id) {
      if (id != null) timers.delete(id);
      return null;
    },
    count() {
      return timers.size;
    },
  };
}

function load(clock) {
  const globals = {
    $j: makeChainable(),
    console: {log() {}, warn() {}, error() {}, debug() {}},
    currentView: 'watch',
    getCookie: () => 'true',
    document: {getElementById: () => null, querySelector: () => null},
    statusRefreshTimeout: 1000,
    manageEventListener: {
      addEventListener: () => 1,
      removeEventListener: () => 1,
    },
    streamSessionActive: () => true,
    generateUUID: () => 'uuid',
    setInterval: clock.setInterval,
    clearInterval: clock.clearInterval,
    Object, Array, JSON, Math, parseInt, Number,
    setTimeout, clearTimeout,
  };
  const sandbox = new Proxy(globals, {
    has: () => true,
    get: (target, prop) => (prop === Symbol.unscopables ? undefined : target[prop]),
  });
  globals.window = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: 'MonitorStream.js'});
  return globals;
}

function makeMonitor(globals, player) {
  const monitor = new globals.MonitorStream({
    id: 1, name: 'test', connKey: '123456', url: '',
    url_to_zms: '/zms?monitor=1&mode=jpeg', width: 640, height: 480,
  });
  monitor.activePlayer = player;
  monitor.element = {
    play: () => Promise.resolve(),
    pause: () => {},
  };
  return monitor;
}

console.log('MonitorStream play timer');

for (const player of ['go2rtc', 'rtsp2web', 'janus']) {
  test('repeated play() keeps one status poller for ' + player, () => {
    const clock = makeClock();
    const monitor = makeMonitor(load(clock), player);

    monitor.play();
    monitor.play();
    assert.strictEqual(clock.count(), 1,
        player + ': play() left an unreachable status poller running');

    monitor.pause();
    assert.strictEqual(clock.count(), 0,
        player + ': pause() could not clear the status poller');
  });
}

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
