'use strict';

// The first webrtc/candidate message arms a 3 s check that restarts the
// player when no video has arrived. MonitorStream.stop() calls
// stream.ondisconnect(), which did not cancel that check, and stop() leaves
// the playback session current. Pressing Stop within 3 s of a WebRTC
// negotiation therefore restarted the stream the user had just stopped.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const rtcSrc = fs.readFileSync(
    path.join(__dirname, '../../web/js/video-rtc.js'), 'utf8')
    .replace(/^export (?=class )/m, '');
const streamSrc = fs.readFileSync(
    path.join(__dirname, '../../web/js/video-stream.js'), 'utf8')
    .replace(/^import .*$/m, '');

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
  let next = 1;
  const monitorStream = {
    restarts: 0,
    playbackSessionId: 'session-1',
    currentChannelStream: 'default',
    streamErrorRegistration() {},
    restart() {
      this.restarts++;
    },
    writeTextInfoBlock() {},
    showText() {},
  };

  class FakeWebSocket {}
  FakeWebSocket.CONNECTING = 0;
  FakeWebSocket.OPEN = 1;
  FakeWebSocket.CLOSING = 2;
  FakeWebSocket.CLOSED = 3;

  class HTMLElement {
    dispatchEvent() {}
    closest() {
      return null;
    }
    setAttribute() {}
  }

  const ctx = {
    console: {log() {}, warn() {}, error() {}, debug() {}},
    WebSocket: FakeWebSocket,
    HTMLElement,
    CustomEvent: class {},
    customElements: {define() {}},
    Date,
    setTimeout: (fn, delay, ...args) => {
      const id = next++;
      timers.set(id, () => fn(...args));
      return id;
    },
    clearTimeout: (id) => {
      timers.delete(id);
    },
    getMonitorStream: () => monitorStream,
    stringToNumber: (v) => Number(v),
    streamSessionActive: (stream, id) => stream.playbackSessionId === id,
  };
  vm.createContext(ctx);
  vm.runInContext(rtcSrc + '\n' + streamSrc +
      '\nthis.VideoRTC = VideoRTC; this.VideoStream = VideoStream;', ctx);
  // The base class opens real connections; only the subclass handler matters here.
  ctx.VideoRTC.prototype.onopen = function() {
    return ['webrtc'];
  };
  ctx.VideoRTC.prototype.ondisconnect = function() {};

  return {ctx, timers, monitorStream};
}

// A go2rtc player that has started WebRTC negotiation.
function negotiating(ctx) {
  const el = new ctx.VideoStream();
  el.id = 'liveStream1';
  el.mode = 'webrtc';
  el.playbackSessionId = 'session-1';
  el.onmessage = {};
  el.onopen();
  el.onmessage['stream']({type: 'webrtc/candidate'});
  return el;
}

function runTimers(timers) {
  for (const fn of Array.from(timers.values())) fn();
}

console.log('VideoStream stop and the WebRTC no-video check');

test('ondisconnect() cancels the pending no-video check', () => {
  const {ctx, timers} = load();
  const el = negotiating(ctx);
  assert.strictEqual(timers.size, 1, 'webrtc/candidate should arm one check');

  el.ondisconnect();
  assert.strictEqual(timers.size, 0, 'ondisconnect() left the check armed');
  assert.strictEqual(el.waitingWebrtcPlayback, null);
});

test('a stopped player is not restarted when the check would have fired', () => {
  const {ctx, timers, monitorStream} = load();
  const el = negotiating(ctx);

  el.ondisconnect();
  runTimers(timers);
  assert.strictEqual(monitorStream.restarts, 0, 'stopped player was restarted');
});

test('a player that gets no video is still restarted', () => {
  const {ctx, timers, monitorStream} = load();
  negotiating(ctx);

  runTimers(timers);
  assert.strictEqual(monitorStream.restarts, 1, 'no-video check should restart');
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
