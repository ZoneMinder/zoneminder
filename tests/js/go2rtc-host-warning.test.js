'use strict';

// Behind the ZoneMinder login check, go2rtc answers 401 to a page opened under a
// host name other than the one in ZM_GO2RTC_PATH, and live view fell back to
// another player without a word. MonitorStream.js now warns, once per page.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const read = (file) => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8');

const warnSrc = read('web/js/MonitorStream.js').match(
    /let go2rtcHostWarned = false;\nfunction warnGo2rtcHostMismatch\(\) \{[\s\S]*?\n\}\n/);
assert.ok(warnSrc, 'warnGo2rtcHostMismatch() not found in MonitorStream.js');
const urlSrc = read('web/skins/classic/js/skin.js').match(
    /function go2rtcApiUrl\(path\) \{[\s\S]*?\n\}\n/);
assert.ok(urlSrc, 'go2rtcApiUrl() not found in skin.js');

function warnings(go2rtcPath, pageHost, calls) {
  const seen = [];
  const context = {
    URL,
    ZM_GO2RTC_PATH: go2rtcPath,
    window: {location: {hostname: pageHost}},
    zmWarning: (message) => seen.push(message),
  };
  vm.createContext(context);
  vm.runInContext(urlSrc[0] + warnSrc[0], context);
  for (let i = 0; i < calls; i++) context.warnGo2rtcHostMismatch();
  return seen;
}

// The same warning reached the way a player reaches it: through
// streamErrorRegistration() on a MonitorStream.
function streamErrorWarnings(player, errors, pageHost = 'localhost') {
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
    ZM_GO2RTC_PATH: 'http://127.0.0.1/go2rtc/api',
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
  const monitor = new globals.MonitorStream({
    id: 1, name: 'test', connKey: '123456', url: '',
    url_to_zms: '/zms?monitor=1&mode=jpeg', width: 640, height: 480,
  });
  monitor.player = player;
  for (let i = 0; i < errors; i++) monitor.streamErrorRegistration();
  return seen;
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

test('another host warns once and names both hosts', () => {
  const seen = warnings('http://127.0.0.1/go2rtc/api', 'localhost', 4);
  assert.strictEqual(seen.length, 1);
  assert.match(seen[0], /ZM_GO2RTC_PATH is on 127\.0\.0\.1 but this page is on localhost/);
});

test('credentials in the path are not printed', () => {
  const seen = warnings('http://user:s3cr#et@cams.example/api', 'zm.example', 1);
  assert.strictEqual(seen.length, 1);
  assert.doesNotMatch(seen[0], /s3cr|user:/);
});

test('the same host says nothing', () => {
  assert.deepStrictEqual(warnings('http://zm.example:1984/api', 'zm.example', 2), []);
});

test('an empty or unparsable path says nothing', () => {
  assert.deepStrictEqual(warnings('', 'zm.example', 1), []);
  assert.deepStrictEqual(warnings('not a url', 'zm.example', 1), []);
});

test('a stream error on any go2rtc player warns once', () => {
  for (const player of ['go2rtc', 'go2rtc_webrtc', 'go2rtc_mse', 'go2rtc_hls']) {
    assert.strictEqual(streamErrorWarnings(player, 2).length, 1, player);
  }
});

test('a stream error on another player says nothing', () => {
  for (const player of ['zms', 'janus', 'rtsp2web_webrtc']) {
    assert.deepStrictEqual(streamErrorWarnings(player, 1), [], player);
  }
});

test('a go2rtc stream error on the same host says nothing', () => {
  assert.deepStrictEqual(streamErrorWarnings('go2rtc', 1, '127.0.0.1'), []);
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
