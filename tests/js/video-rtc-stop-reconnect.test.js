'use strict';

// MonitorStream.stop() calls stream.ondisconnect() directly instead of
// disconnectedCallback(). ondisconnect() closed the socket but left the
// RECONNECT_TIMEOUT that onclose() had armed. The element is still connected
// after Stop and wsURL is still set, so when the timer fired, onconnect()
// passed its guard and opened a new WebSocket to go2rtc. The stopped stream
// reconnected up to 30 s after the user stopped it.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    path.join(__dirname, '../../web/js/video-rtc.js'), 'utf8')
    .replace(/^export (?=class )/m, '');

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

function load() {
  const timers = new Map();
  const sockets = [];
  let next = 1;

  class FakeWebSocket {
    constructor(url) {
      this.url = url;
      sockets.push(this);
    }
    addEventListener() {}
    send() {}
    close() {
      this.closed = true;
    }
  }
  FakeWebSocket.CONNECTING = 0;
  FakeWebSocket.OPEN = 1;
  FakeWebSocket.CLOSING = 2;
  FakeWebSocket.CLOSED = 3;

  class HTMLElement {}

  const ctx = {
    console: {log() {}, warn() {}, error() {}, debug() {}},
    WebSocket: FakeWebSocket,
    HTMLElement,
    Date,
    setTimeout: (fn) => {
      const id = next++;
      timers.set(id, fn);
      return id;
    },
    clearTimeout: (id) => {
      timers.delete(id);
    },
  };
  vm.createContext(ctx);
  vm.runInContext(src + '\nthis.VideoRTC = VideoRTC;', ctx);

  return {ctx, timers, sockets};
}

// A go2rtc element in the DOM with its WebSocket open.
function makeElement(ctx) {
  const el = new ctx.VideoRTC();
  el.isConnected = true;
  el.wsURL = 'ws://go2rtc.test/api/ws?src=1';
  el.wsState = ctx.WebSocket.OPEN;
  el.connectTS = Date.now();
  el.ws = {close() {}};
  el.video = {removeAttribute() {}, srcObject: {}};
  return el;
}

function runTimers(timers) {
  for (const fn of Array.from(timers.values())) fn();
}

console.log('VideoRTC stop and a pending reconnect');

test('ondisconnect() cancels the reconnect that onclose() armed', () => {
  const {ctx, timers} = load();
  const el = makeElement(ctx);

  el.onclose();
  assert.strictEqual(timers.size, 1, 'onclose() should arm one reconnect');
  assert.ok(el.reconnectTID, 'reconnectTID should be set');

  el.ondisconnect();
  assert.strictEqual(el.reconnectTID, 0, 'ondisconnect() left reconnectTID set');
  assert.strictEqual(timers.size, 0, 'ondisconnect() left the reconnect timer armed');
});

test('a stopped stream does not open a new WebSocket when the timer fires', () => {
  const {ctx, timers, sockets} = load();
  const el = makeElement(ctx);

  el.onclose();
  el.ondisconnect();
  runTimers(timers);

  assert.strictEqual(sockets.length, 0, 'stopped stream reconnected');
  assert.strictEqual(el.ws, null, 'stopped stream has a WebSocket again');
  assert.strictEqual(el.wsState, ctx.WebSocket.CLOSED);
});

test('a stream that was not stopped still reconnects after a drop', () => {
  const {ctx, timers, sockets} = load();
  const el = makeElement(ctx);

  el.onclose();
  runTimers(timers);

  assert.strictEqual(sockets.length, 1, 'a dropped stream should reconnect');
  assert.strictEqual(el.ws, sockets[0]);
  assert.strictEqual(el.reconnectTID, 0);
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
