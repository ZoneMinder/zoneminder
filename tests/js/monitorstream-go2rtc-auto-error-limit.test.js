'use strict';

// A player pinned to "Go2RTC Auto" keeps this.player as plain 'go2rtc' until a
// go2rtc mode reports itself. streamErrorRegistration() and
// getCountStreamErrors() matched that value against the per-mode names
// ('go2rtc_webrtc', 'go2rtc_mse', 'go2rtc_hls'), so a failure before a mode
// was known counted nothing and restart() retried the dead stream forever.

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

function load() {
  const scheduled = [];
  const globals = {
    $j: makeChainable(),
    console: {log() {}, warn() {}, error() {}, debug() {}},
    currentView: 'watch',
    getCookie: () => 'true',
    statusRefreshTimeout: 1000,
    Object, Array, JSON, Math, parseInt, Number,
    setTimeout(fn, delay) {
      scheduled.push({fn, delay});
      return scheduled.length;
    },
    clearTimeout() {},
    setInterval: () => 0,
    clearInterval: () => 0,
  };
  const sandbox = new Proxy(globals, {
    has: () => true,
    get: (target, prop) => (prop === Symbol.unscopables ? undefined : target[prop]),
  });
  globals.window = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: 'MonitorStream.js'});
  return {globals, scheduled};
}

function makeMonitor() {
  const {globals, scheduled} = load();
  const monitor = new globals.MonitorStream({
    id: 1, name: 'test', connKey: '123456', url: '',
    url_to_zms: '/zms?monitor=1&mode=jpeg', width: 640, height: 480,
  });
  const started = [];
  monitor.selectedPlayer = 'go2rtc';
  monitor.start = (channel) => started.push(channel);
  monitor.stop = () => {};
  monitor.writeTextInfoBlock = () => {};
  monitor.updateStreamInfo = () => {};
  monitor.showText = (text) => started.push('text:' + text);
  return {monitor, started, scheduled};
}

console.log('MonitorStream Go2RTC Auto error limit');

test('a plain go2rtc error counts against every go2rtc mode', () => {
  const {monitor} = makeMonitor();
  monitor.player = 'go2rtc';
  monitor.streamErrorRegistration();
  for (const p of ['go2rtc_webrtc', 'go2rtc_mse', 'go2rtc_hls']) {
    assert.strictEqual(monitor.getCountStreamErrors(p), 1,
        'error was not counted for ' + p);
  }
  assert.strictEqual(monitor.getCountStreamErrors('go2rtc'), 1);
  assert.strictEqual(monitor.getCountStreamErrors('zms'), 0);
});

test('two Go2RTC Auto errors reach the limit and stop the stream', () => {
  const {monitor, started, scheduled} = makeMonitor();
  monitor.player = 'go2rtc';
  monitor.streamErrorRegistration();
  monitor.streamErrorRegistration();
  assert.strictEqual(monitor.getCountStreamErrors('go2rtc'), monitor.limitCountErrors);

  monitor.restart();
  assert.strictEqual(scheduled.length, 0, 'restart scheduled another attempt');
  assert.ok(started.includes('text:' + `Out of ${monitor.limitCountErrors} consecutive attempts to start a stream for monitor ID=${monitor.id} using player "${monitor.player}", none were successful. The stream has been stopped.`),
      'the stop message was not shown: ' + started.join(','));
});

test('a fatal Go2RTC Auto error counts as the whole limit', () => {
  const {monitor} = makeMonitor();
  monitor.player = 'go2rtc';
  monitor.streamErrorRegistration(true);
  assert.strictEqual(monitor.getCountStreamErrors('go2rtc'), monitor.limitCountErrors);
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
