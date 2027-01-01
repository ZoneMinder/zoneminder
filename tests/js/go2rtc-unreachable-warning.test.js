'use strict';

// When go2rtc can't be reached, asks for a password or refuses the page's origin, live
// view fell back to another player without a word. MonitorStream.js now warns when it
// gives up on go2rtc and the websocket never opened, once per page. A go2rtc that answered
// and only failed on the stream (camera offline, codec) is not one of those cases.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const read = (file) => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8');
const urlSrc = read('web/skins/classic/js/skin.js').match(/function go2rtcApiUrl\(path\) \{[\s\S]*?\n\}\n/);
assert.ok(urlSrc, 'go2rtcApiUrl() not found in skin.js');

function load(go2rtcPath = 'http://zm.example:1984', pageHost = 'zm.example') {
  const seen = [];
  const chainable = new Proxy(function() {}, {
    get: (target, prop) => (prop === 'then' ? undefined : chainable),
    apply: () => chainable,
  });
  const globals = {
    $j: chainable,
    console: {log() {}, warn() {}, error() {}, debug() {}},
    currentView: 'watch',
    getCookie: () => 'true',
    statusRefreshTimeout: 1000,
    Object, Array, JSON, Math, URL, parseInt, Number,
    ZM_GO2RTC_PATH: go2rtcPath,
    location: {hostname: pageHost},
    zmWarning: (message) => seen.push(message),
    setTimeout: () => 0,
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
  vm.runInContext(urlSrc[0] + read('web/js/MonitorStream.js'), sandbox);
  function monitor(player, selectedPlayer = '') {
    const m = new globals.MonitorStream({
      id: 1, name: 'test', connKey: '123456', url: '',
      url_to_zms: '/zms?monitor=1&mode=jpeg', width: 640, height: 480,
    });
    for (const name of ['start', 'stop', 'kill', 'writeTextInfoBlock', 'updateStreamInfo', 'showText']) m[name] = () => {};
    m.isActive = true;
    m.Go2RTCEnabled = true;
    m.player = player;
    m.selectedPlayer = selectedPlayer;
    return m;
  }
  return {seen, monitor};
}

// go2rtc's websocket opens for this monitor: the real VideoStream.onopen().
function open(m) {
  const context = {
    console: {debug() {}, warn() {}},
    getMonitorStream: () => m,
    stringToNumber: () => 1,
    customElements: {define() {}},
    VideoRTC: class {
      onopen() {
        return ['mse'];
      }
    },
  };
  vm.createContext(context);
  vm.runInContext(read('web/js/video-stream.js').replace(/^import .*$/m, '') + ';this.VideoStream = VideoStream;', context);
  const stream = Object.create(context.VideoStream.prototype);
  stream.onmessage = {};
  stream.onopen();
}

// What a player does on an error: count it, then restart.
function fail(m, times) {
  for (let i = 0; i < times; i++) {
    m.streamErrorRegistration();
    m.restart();
  }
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

test('falling back from go2rtc to zms warns once and names the address', () => {
  const {seen, monitor} = load();
  const m = monitor('go2rtc');
  fail(m, 2);
  assert.strictEqual(m.player, 'zms');
  assert.strictEqual(seen.length, 1);
  assert.match(seen[0], /could not connect to http:\/\/zm\.example:1984 \(ZM_GO2RTC_PATH\)/);
  fail(monitor('go2rtc'), 2);
  assert.strictEqual(seen.length, 1, 'a second monitor warned again');
});

test('moving to another go2rtc mode says nothing, leaving the last one warns', () => {
  const {seen, monitor} = load();
  const m = monitor('go2rtc_webrtc');
  fail(m, 2);
  assert.strictEqual(m.player, 'go2rtc_mse');
  assert.deepStrictEqual(seen, []);
  for (let i = 0; i < 10 && m.player.indexOf('go2rtc') === 0; i++) fail(m, 2);
  assert.strictEqual(m.player, 'zms');
  assert.strictEqual(seen.length, 1);
});

test('one error says nothing', () => {
  const {seen, monitor} = load();
  fail(monitor('go2rtc'), 1);
  assert.deepStrictEqual(seen, []);
});

test('a go2rtc player the user picked warns when it stops', () => {
  const {seen, monitor} = load();
  fail(monitor('go2rtc_mse', 'go2rtc_mse'), 2);
  assert.strictEqual(seen.length, 1);
});

test('go2rtc answered and the stream failed: no warning', () => {
  const {seen, monitor} = load();
  const m = monitor('go2rtc');
  open(m);
  fail(m, 2);
  assert.strictEqual(m.player, 'zms');
  assert.deepStrictEqual(seen, []);
});

test('go2rtc turned off for the monitor but still its default player: no warning', () => {
  const {seen, monitor} = load();
  const m = monitor('go2rtc');
  m.Go2RTCEnabled = false;
  fail(m, 2);
  assert.deepStrictEqual(seen, []);
});

test('another host name gets both warnings, once each', () => {
  const {seen, monitor} = load('http://go2rtc.example:1984', 'zm.example');
  fail(monitor('go2rtc'), 2);
  fail(monitor('go2rtc'), 2);
  assert.strictEqual(seen.length, 2);
  assert.match(seen[0], /this page is on zm\.example/);
  assert.match(seen[1], /could not connect to http:\/\/go2rtc\.example:1984 .*password/);
});

test('credentials in the path are not printed', () => {
  const {seen, monitor} = load('http://user:s3cr#et@zm.example:1984/api');
  fail(monitor('go2rtc'), 2);
  assert.strictEqual(seen.length, 1);
  assert.doesNotMatch(seen[0], /s3cr|user:/);
});

test('other players failing say nothing', () => {
  const {seen, monitor} = load();
  for (const player of ['janus', 'rtsp2web_mse', 'zms']) fail(monitor(player), 2);
  assert.deepStrictEqual(seen, []);
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
