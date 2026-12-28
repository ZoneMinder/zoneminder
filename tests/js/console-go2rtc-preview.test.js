'use strict';

// The Console hover preview builds its go2rtc source from the monitor's
// StreamChannel. For anything that is not a direct channel it used to ask for
// "<id>_CameraDirectPrimary". A local V4L2 monitor has an empty Path, so
// src/zm_monitor_go2rtc.cpp does not register that stream at all; with the RTSP
// restream enabled it registers <id>, <id>_h264 and <id>_ZoneMinderPrimary.
// The preview therefore played nothing.
//
// The bare monitor id is the primary stream go2rtc always registers, whether it
// points at the restream or the camera, so it is the safe name for the default
// and Restream channels.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');

const createSrc = src.match(
    /function createGo2rtcStream\(container, img, src, mid, fallbackToMjpeg\) \{[\s\S]*?\n\}\n/);
assert.ok(createSrc, 'createGo2rtcStream() not found in skin.js');

// Present after the fix; the original inlined the fallback in the function.
const nameSrc = src.match(/function go2rtcStreamName\(mid, streamChannel\) \{[\s\S]*?\n\}\n/);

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

function previewStreamName(streamChannel) {
  const created = [];
  const thenable = {
    then(callback) {
      callback();
      return thenable;
    },
    catch() {
      return thenable;
    },
  };

  function FakeElement(tagName) {
    this.tagName = tagName;
    this.style = {};
    this.handlerEventListener = {};
    this.dataset = {};
    this.src = '';
    this.appendChild = function() {};
    this.remove = function() {};
    this.setAttribute = function() {};
    this.querySelector = function() {
      return null;
    };
    created.push(this);
  }

  const globals = {
    URL, String, Number, Object, Array, JSON, parseInt,
    console: {log() {}, warn() {}, error() {}, debug() {}},
    getCookie: () => 'false',
    go2rtcApiUrl: (value) => new URL(value),
    ensureVideoStreamLoaded: () => thenable,
    document: {
      getElementById: (id) => (id === 'thumb-overlay' ? {} : null),
      createElement: (tagName) => new FakeElement(tagName),
    },
    manageEventListener: {addEventListener() {
      return 1;
    }, removeEventListener() {}},
    MutationObserver: function() {
      this.observe = function() {};
      this.disconnect = function() {};
    },
    setTimeout: () => 1,
    clearTimeout: () => {},
    disconnectVideoStream: () => {},
  };
  globals.window = globals;
  vm.createContext(globals);

  if (nameSrc) {
    vm.runInContext(nameSrc[0], globals, {filename: 'skin.js'});
  }
  vm.runInContext(createSrc[0], globals, {filename: 'skin.js'});

  const img = {
    dataset: {streamChannel: streamChannel},
    getAttribute: () => null,
  };
  globals.createGo2rtcStream({appendChild() {}}, img, 'http://localhost:1984', 6, () => {});

  const stream = created.find((el) => el.tagName === 'video-stream');
  assert.ok(stream && stream.src, 'createGo2rtcStream did not create a video-stream');
  return new URL(stream.src).searchParams.get('src');
}

// Streams src/zm_monitor_go2rtc.cpp registers for a local V4L2 monitor with an
// empty Path and the RTSP restream enabled.
const registeredForLocalRestream = ['6', '6_h264', '6_ZoneMinderPrimary'];

console.log('Console go2rtc hover preview');

test('Restream uses a stream go2rtc actually registered', () => {
  const streamName = previewStreamName('Restream');
  assert.ok(registeredForLocalRestream.includes(streamName),
      'asked go2rtc for ' + streamName + ', but only ' +
      registeredForLocalRestream.join(', ') + ' are registered');
});

test('an empty StreamChannel also uses the primary stream', () => {
  const streamName = previewStreamName('');
  assert.ok(registeredForLocalRestream.includes(streamName),
      'asked go2rtc for ' + streamName);
});

test('CameraDirectPrimary keeps its direct stream', () => {
  assert.strictEqual(previewStreamName('CameraDirectPrimary'),
      '6_CameraDirectPrimary');
});

test('CameraDirectSecondary keeps its direct stream', () => {
  assert.strictEqual(previewStreamName('CameraDirectSecondary'),
      '6_CameraDirectSecondary');
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
