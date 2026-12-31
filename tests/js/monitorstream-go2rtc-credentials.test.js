'use strict';

// select_go2rtc() builds the live-view WebSocket URL from ZM_GO2RTC_PATH via
// go2rtcApiUrl(), which deliberately keeps the credentials (zmc needs them). A
// browser rejects a WebSocket URL that carries credentials -- the constructor
// throws "URL contains embedded credentials" and never connects -- so
// select_go2rtc() must strip them from the URL it hands the player (#9120).
//
// go2rtc-api-url.test.js only asserts go2rtcApiUrl() KEEPS credentials, and
// monitorstream-go2rtc-auto.test.js stubs select_go2rtc(), so without this test
// deleting the strip would leave the suite green and reintroduce #9120. This
// drives the real select_go2rtc() and inspects the URL it assigns to stream.src.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const monitorSrc = fs.readFileSync(
    path.join(__dirname, '../../web/js/MonitorStream.js'), 'utf8');
const skinSrc = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');
// go2rtcApiUrl() lives in skin.js; select_go2rtc() calls it as a global.
const apiUrlMatch = skinSrc.match(/function go2rtcApiUrl\(path\) \{[\s\S]*?\n\}\n/);
assert.ok(apiUrlMatch, 'go2rtcApiUrl() not found in skin.js');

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

// Run the real select_go2rtc() with the DOM plumbing stubbed, and return the URL
// it assigns to the player element's .src.
function srcFor(go2rtcPath) {
  const streamEl = {};
  const globals = {
    ZM_GO2RTC_PATH: go2rtcPath,
    URL, parseInt, Number, Object, Math, String, Array, JSON,
    alert() {},
    $j: makeChainable(),
    $: makeChainable(),
    console: {log() {}, warn() {}, error() {}, debug() {}},
    currentView: 'watch',
    getCookie: () => 'true',
    setCookie: () => {},
    document: {
      getElementById: () => null,
      querySelector: () => null,
      createElement: () => ({}),
    },
    setTimeout: () => 0,
    clearTimeout: () => 0,
    setInterval: () => 0,
    clearInterval: () => 0,
    replaceDOMElement: () => streamEl,
  };
  const sandbox = new Proxy(globals, {
    has: () => true,
    get: (target, prop) => (prop === Symbol.unscopables ? undefined : target[prop]),
  });
  globals.window = sandbox;
  vm.createContext(sandbox);
  // Load go2rtcApiUrl() from skin.js first, then MonitorStream.js.
  vm.runInContext(apiUrlMatch[0] + '\n' + monitorSrc, sandbox, {filename: 'MonitorStream.js'});
  assert.strictEqual(typeof globals.MonitorStream, 'function',
      'MonitorStream.js did not define MonitorStream');

  const monitor = new sandbox.MonitorStream({
    id: 14, name: 'cam', connKey: null, url: '', url_to_zms: '',
    width: 640, height: 480, Go2RTCEnabled: true, DefaultPlayer: 'go2rtc_webrtc',
  });
  monitor.isActive = true;
  monitor.player = 'go2rtc_webrtc';
  monitor.handlerEventListener = {};
  // Isolate URL building from the DOM/analysis plumbing.
  monitor.getElement = () => ({});
  monitor.observeElement = () => {};
  monitor.getStreamSuffix = () => '_Primary';
  monitor.getAVStream = () => ({});
  monitor.handlerEventListenerStream = () => {};
  monitor.streamListenerBind = () => (() => {});
  monitor.updateAnalyseBtn = () => {};
  monitor.statusCmdQuery = () => {};

  monitor.select_go2rtc('Primary');
  return streamEl.src;
}

console.log('select_go2rtc credential stripping');

test('strips credentials from the browser WebSocket URL', () => {
  const src = srcFor('https://user:pass@zm.example.com/go2rtc');
  assert.ok(src, 'stream.src was not set');
  assert.ok(!src.includes('user:pass@'), 'credentials leaked into the URL: ' + src);
  const u = new URL(src);
  assert.strictEqual(u.username, '', 'username not stripped: ' + src);
  assert.strictEqual(u.password, '', 'password not stripped: ' + src);
  // The rest of the URL is intact.
  assert.strictEqual(u.protocol, 'wss:', src);
  assert.strictEqual(u.host, 'zm.example.com', src);
  assert.strictEqual(u.pathname, '/go2rtc/api/ws', src);
  assert.strictEqual(u.searchParams.get('src'), '14_Primary', src);
});

test('a credential-free path is unaffected', () => {
  const src = srcFor('https://zm.example.com/go2rtc');
  assert.strictEqual(src, 'wss://zm.example.com/go2rtc/api/ws?src=14_Primary');
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
