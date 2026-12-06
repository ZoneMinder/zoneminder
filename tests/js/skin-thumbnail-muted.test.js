'use strict';

// The thumbnail hover preview and the recorded-event popup play camera audio.
// Like the Watch page, they must start muted unless the zmWatchMuted cookie
// says exactly 'false'. They tested for 'true' instead, so a fresh profile
// (no cookie) unmuted them while the Watch page stayed muted, and the browser
// could refuse the unmuted autoplay or the popup contradicted the user's
// sound setting.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const skin = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');

let passed = 0;
let failed = 0;

function sliceFunction(name) {
  const startMarker = 'function ' + name + '(';
  const start = skin.indexOf(startMarker);
  assert.ok(start >= 0, 'missing ' + name + ' in skin.js');
  const end = skin.indexOf('\n}\n', start);
  assert.ok(end >= 0, 'unterminated ' + name + ' in skin.js');
  return skin.slice(start, end + 3);
}

function fakeVideo() {
  return {
    muted: undefined,
    autoplay: false,
    style: {},
    playbackRate: 1,
    readyState: 0,
    src: '',
    addEventListener() {},
    removeAttribute() {},
    remove() {},
    canPlayType() {
      return '';
    },
    play() {
      return Promise.resolve();
    },
  };
}

function load(name, cookie, extras) {
  const globals = Object.assign({
    console: {log() {}, warn() {}, error() {}, debug() {}},
    setTimeout: () => 0,
    clearTimeout: () => {},
    setInterval: () => 0,
    clearInterval: () => {},
    getCookie: (n) => (n === 'zmWatchMuted' ? cookie : null),
  }, extras);
  vm.createContext(globals);
  // createGo2rtcStream() calls this helper
  if (name === 'createGo2rtcStream') {
    vm.runInContext(sliceFunction('go2rtcStreamName'), globals, {filename: 'skin.js'});
  }
  vm.runInContext(sliceFunction(name), globals, {filename: 'skin.js'});
  return globals;
}

const tick = () => new Promise((resolve) => setImmediate(resolve));

const cases = [
  ['no cookie defaults to muted', null, true],
  ['cookie true stays muted', 'true', true],
  ['cookie false unmutes', 'false', false],
  ['an empty cookie stays muted', '', true],
];

function check(label, got, want) {
  if (got === want) {
    console.log('  ok ' + label);
    passed++;
  } else {
    console.error('  FAIL ' + label + ': got ' + got + ', want ' + want);
    failed++;
  }
}

function videoMutedByCreateVideoElement(cookie) {
  const video = fakeVideo();
  const g = load('createVideoElement', cookie, {
    getPreviewRate: () => 5,
    document: {createElement: () => video},
  });
  g.createVideoElement({appendChild() {}}, 'event.mp4', 0, {});
  return video.muted;
}

async function videoMutedByPlayEventHLS(cookie) {
  const video = fakeVideo();
  const g = load('playEventHLS', cookie, {
    ensureHlsLoaded: () => Promise.resolve(),
    Hls: {isSupported: () => false},
    document: {getElementById: () => ({}), createElement: () => video},
    tryPlayMp4: () => {},
  });
  g.playEventHLS({appendChild() {}}, {dataset: {videoHlsSrc: 'event.m3u8'}}, 1, () => {}, {}, 0);
  await tick();
  return video.muted;
}

async function videoMutedByCreateRtsp2webStream(cookie) {
  const video = fakeVideo();
  const g = load('createRtsp2webStream', cookie, {
    ensureHlsLoaded: () => Promise.resolve(),
    rtsp2webUrl: () => new URL('http://127.0.0.1:1984/stream/1/channel/0/hls/live/index.m3u8'),
    Hls: {isSupported: () => false},
    document: {getElementById: () => ({}), createElement: () => video},
    hlsDestroy: () => {},
    thumbnailVideoPlay: () => {},
  });
  const img = {dataset: {rtsp2webSrc: 'http://127.0.0.1:1984', streamChannel: 'primary'}};
  g.createRtsp2webStream({appendChild() {}}, img, 1, () => {}, 0, {querySelector: () => null});
  await tick();
  return video.muted;
}

async function streamMutedByCreateGo2rtcStream(cookie) {
  const stream = {
    handlerEventListener: {},
    style: {},
    muted: undefined,
    background: false,
    querySelector: () => null,
    remove() {},
    getAttribute() {
      return '';
    },
  };
  const g = load('createGo2rtcStream', cookie, {
    ensureVideoStreamLoaded: () => Promise.resolve(),
    go2rtcApiUrl: () => new URL('http://127.0.0.1:1984/api'),
    document: {getElementById: () => ({}), createElement: () => stream},
    manageEventListener: {addEventListener: () => ({})},
    MutationObserver: class {
      observe() {}
      disconnect() {}
    },
    disconnectVideoStream: () => {},
  });
  const img = {dataset: {streamChannel: 'primary'}};
  g.createGo2rtcStream({appendChild() {}}, img, 'http://127.0.0.1:1984', 1, () => {});
  await tick();
  return stream.muted;
}

(async function() {
  console.log('thumbnail and event popup mute from zmWatchMuted');

  for (const [label, cookie, want] of cases) {
    check('createVideoElement, ' + label, await videoMutedByCreateVideoElement(cookie), want);
  }
  for (const [label, cookie, want] of cases) {
    check('playEventHLS, ' + label, await videoMutedByPlayEventHLS(cookie), want);
  }
  for (const [label, cookie, want] of cases) {
    check('createRtsp2webStream, ' + label, await videoMutedByCreateRtsp2webStream(cookie), want);
  }
  for (const [label, cookie, want] of cases) {
    check('createGo2rtcStream, ' + label, await streamMutedByCreateGo2rtcStream(cookie), want);
  }

  console.log('\n' + passed + ' passed, ' + failed + ' failed');
  process.exit(failed ? 1 : 0);
})();
