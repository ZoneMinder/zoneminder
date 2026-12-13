'use strict';

// event.php renders no player for codec=auto; it hands the decision to
// EventStream.chooseEventPlayer(), which must play the MP4 natively only when
// the browser can decode the file's codec (canPlayCodec) and otherwise fall
// back to the zms <img id="evtStream"> the rest of event.js drives. These tests
// pin that branch and the DOM each branch builds. Isaac's H.265 log-flood was a
// browser that could play HEVC being forced down the zms path regardless.

const assert = require('assert');
const path = require('path');
const ES = require(path.join(__dirname, '../../web/js/EventStream.js'));
const EventStream = ES.EventStream;

let passed = 0;
let failed = 0;
function test(name, fn) {
  try {
    fn();
    console.log('  ok ' + name);
    passed++;
  } catch (e) {
    console.error('  FAIL ' + name);
    console.error('    ' + e.message);
    failed++;
  }
}

// ---- Minimal DOM + videojs stubs -----------------------------------------

function fakeEl() {
  return {
    children: [],
    attrs: {},
    style: {},
    _listeners: {},
    setAttribute: function(k, v) {
      this.attrs[k] = v;
    },
    appendChild: function(c) {
      this.children.push(c);
      c.parentNode = this;
      return c;
    },
    addEventListener: function(type, fn) {
      (this._listeners[type] = this._listeners[type] || []).push(fn);
    },
    // Invoke the recorded listeners for a type (test helper).
    _fire: function(type) {
      (this._listeners[type] || []).forEach(function(fn) {
        fn();
      });
    },
    removeChild: function(c) {
      this.children = this.children.filter(function(x) {
        return x !== c;
      });
    }
  };
}

function installDom() {
  const created = [];
  const zoompan = fakeEl();
  zoompan.id = 'zoompan';
  // event.php renders the placeholder frame into #zoompan for codec=auto; the
  // chosen player must remove it once it has real pixels (regression #6612).
  const placeholder = fakeEl();
  placeholder.id = 'eventPlaceholder';
  zoompan.appendChild(placeholder);
  global.document = {
    _created: created,
    _zoompan: zoompan,
    getElementById: function(id) {
      if (id === 'zoompan') return zoompan;
      // videoobj / evtStream live inside zoompan once built
      const hit = zoompan.children.filter(function(c) {
        return c.id === id;
      });
      return hit.length ? hit[0] : null;
    },
    createElement: function(tag) {
      const el = fakeEl();
      el.tagName = tag;
      created.push(el);
      return el;
    }
  };
  return {zoompan: zoompan, created: created};
}

function installVideojs() {
  const calls = [];
  global.videojs = function(id, opts) {
    const handlers = {};
    calls.push({id: id, opts: opts, handlers: handlers});
    const player = {
      disposed: false,
      zoomrotate: function() {},
      on: function(type, fn) {
        (handlers[type] = handlers[type] || []).push(fn);
      },
      dispose: function() {
        this.disposed = true;
      },
      // Record one-shot handlers so a test can fire 'loadeddata'/'playing'.
      one: function(type, fn) {
        (handlers[type] = handlers[type] || []).push(fn);
      }
    };
    return player;
  };
  global.videojs._calls = calls;
}

// Fire every handler video.js recorded for an event (test helper).
function fireVideojs(type) {
  (global.videojs._calls[0].handlers[type] || []).forEach(function(fn) {
    fn();
  });
}

// Capture setInterval so a test can run the poll by hand.
function installTimers() {
  const timers = [];
  global.setInterval = function(fn, ms) {
    timers.push({fn: fn, ms: ms, cleared: false});
    return timers.length;
  };
  global.clearInterval = function(id) {
    if (timers[id - 1]) timers[id - 1].cleared = true;
  };
  return timers;
}

const realSetInterval = global.setInterval;
const realClearInterval = global.clearInterval;

function cleanup() {
  delete global.document;
  delete global.videojs;
  delete global.canPlayCodec;
  delete global.rates;
  global.setInterval = realSetInterval;
  global.clearInterval = realClearInterval;
  EventStream.onPlaceholderRemoved = null;
  EventStream.onZmsReady = null;
}

function hasPlaceholder(zoompan) {
  return zoompan.children.some(function(c) {
    return c.id === 'eventPlaceholder';
  });
}

const PLAYER_DATA = {
  codec: 'auto',
  mp4Src: 'index.php?view=view_video&eid=5&format=h264',
  hasHls: false,
  hlsSrc: '',
  zmsImgSrc: '/cgi-bin/nph-zms?source=event&mode=jpeg&event=5&connkey=123456',
  width: 1920,
  height: 1080,
  isLive: false
};
const EVENT_DATA = {Id: 5, Name: 'Event 5', DefaultVideo: '5-video.hevc.mp4'};

console.log('EventStream.chooseEventPlayer');

test('browser can decode the codec -> native video player', () => {
  const dom = installDom();
  installVideojs();
  global.rates = [-400, -200, 0, 100, 200, 400];
  global.canPlayCodec = function() {
    return true;
  };

  const choice = EventStream.chooseEventPlayer(PLAYER_DATA, EVENT_DATA);

  assert.strictEqual(choice.mode, 'video');
  assert.ok(choice.vid, 'a videojs player is returned');
  assert.strictEqual(global.videojs._calls.length, 1, 'videojs() was called once');
  assert.strictEqual(global.videojs._calls[0].id, 'videoobj');
  // Only non-negative rates, divided by 100.
  assert.deepStrictEqual(global.videojs._calls[0].opts.playbackRates, [0, 1, 2, 4]);
  const video = dom.zoompan.children.find(function(c) {
    return c.id === 'videoobj';
  });
  assert.ok(video, '#videoobj built into #zoompan');
  assert.strictEqual(dom.zoompan.children.filter(function(c) {
    return c.id === 'evtStream';
  }).length, 0, 'no zms img built');
  cleanup();
});

test('browser cannot decode the codec -> zms img fallback', () => {
  const dom = installDom();
  installVideojs();
  global.canPlayCodec = function() {
    return false;
  };

  const choice = EventStream.chooseEventPlayer(PLAYER_DATA, EVENT_DATA);

  assert.strictEqual(choice.mode, 'zms');
  assert.strictEqual(choice.vid, null);
  assert.strictEqual(global.videojs._calls.length, 0, 'videojs() not called');
  const img = dom.zoompan.children.find(function(c) {
    return c.id === 'evtStream';
  });
  assert.ok(img, '#evtStream img built into #zoompan');
  assert.strictEqual(img.src, PLAYER_DATA.zmsImgSrc);
  cleanup();
});

test('no canPlayCodec helper -> safe zms fallback', () => {
  const dom = installDom();
  installVideojs();
  // canPlayCodec intentionally not defined

  const choice = EventStream.chooseEventPlayer(PLAYER_DATA, EVENT_DATA);

  assert.strictEqual(choice.mode, 'zms');
  assert.ok(dom.zoompan.children.find(function(c) {
    return c.id === 'evtStream';
  }));
  cleanup();
});

test('canPlayFile only says yes when canPlayCodec does', () => {
  global.canPlayCodec = function(fn) {
    return fn === '5-video.h264.mp4';
  };
  assert.strictEqual(EventStream.canPlayFile('5-video.h264.mp4'), true);
  assert.strictEqual(EventStream.canPlayFile('5-video.hevc.mp4'), false);
  cleanup();
});

test('a non-auto codec is never routed through the native probe', () => {
  const dom = installDom();
  installVideojs();
  let probed = false;
  global.canPlayCodec = function() {
    probed = true;
    return true;
  };

  const choice = EventStream.chooseEventPlayer(
      Object.assign({}, PLAYER_DATA, {codec: 'MJPEG'}), EVENT_DATA);

  assert.strictEqual(choice.mode, 'zms');
  assert.strictEqual(probed, false, 'canPlayCodec not consulted for a forced codec');
  assert.ok(dom.zoompan.children.find(function(c) {
    return c.id === 'evtStream';
  }));
  cleanup();
});

test('live HLS auto event offers the HLS source before the mp4', () => {
  const dom = installDom();
  installVideojs();
  global.canPlayCodec = function() {
    return true;
  };

  EventStream.chooseEventPlayer(
      Object.assign({}, PLAYER_DATA, {hasHls: true, hlsSrc: 'x.m3u8', isLive: true}),
      EVENT_DATA);

  const video = dom.zoompan.children.find(function(c) {
    return c.id === 'videoobj';
  });
  const srcs = video.children.filter(function(c) {
    return c.tagName === 'source';
  });
  assert.strictEqual(srcs.length, 2, 'HLS + mp4');
  assert.strictEqual(srcs[0].type, 'application/x-mpegURL');
  assert.strictEqual(srcs[1].type, 'video/mp4');
  cleanup();
});

test('finished HLS auto event plays the mp4 directly, no HLS source', () => {
  const dom = installDom();
  installVideojs();
  global.canPlayCodec = function() {
    return true;
  };

  EventStream.chooseEventPlayer(
      Object.assign({}, PLAYER_DATA, {hasHls: true, hlsSrc: 'x.m3u8', isLive: false}),
      EVENT_DATA);

  const video = dom.zoompan.children.find(function(c) {
    return c.id === 'videoobj';
  });
  const srcs = video.children.filter(function(c) {
    return c.tagName === 'source';
  });
  assert.strictEqual(srcs.length, 1, 'mp4 only');
  assert.strictEqual(srcs[0].type, 'video/mp4');
  cleanup();
});

test('native player removes the #eventPlaceholder once it is ready (regression #6612)', () => {
  const dom = installDom();
  installVideojs();
  global.canPlayCodec = function() {
    return true;
  };

  EventStream.chooseEventPlayer(PLAYER_DATA, EVENT_DATA);

  // While the player loads, the placeholder still overlays it (no vertical stack:
  // the .zoompan-auto grid puts both in one cell; see event.css).
  assert.ok(dom.zoompan.children.find(function(c) {
    return c.id === 'eventPlaceholder';
  }), 'placeholder present until the player signals ready');

  // video.js fires loadeddata when the first frame is decoded.
  dom.zoompan.children.find(function(c) {
    return c.id === 'videoobj';
  }); // player lives in zoompan
  global.videojs._calls[0].handlers['loadeddata'].forEach(function(fn) {
    fn();
  });

  assert.strictEqual(dom.zoompan.children.filter(function(c) {
    return c.id === 'eventPlaceholder';
  }).length, 0, 'placeholder removed, leaving only the player');
  cleanup();
});

test('zms fallback removes the #eventPlaceholder on the first frame (regression #6612)', () => {
  const dom = installDom();
  installVideojs();
  global.canPlayCodec = function() {
    return false;
  };

  EventStream.chooseEventPlayer(PLAYER_DATA, EVENT_DATA);

  assert.ok(dom.zoompan.children.find(function(c) {
    return c.id === 'eventPlaceholder';
  }), 'placeholder present until the first zms frame loads');

  const img = dom.zoompan.children.find(function(c) {
    return c.id === 'evtStream';
  });
  img._fire('load');

  assert.strictEqual(dom.zoompan.children.filter(function(c) {
    return c.id === 'eventPlaceholder';
  }).length, 0, 'placeholder removed once the stream img has a frame');
  cleanup();
});

test('a Matroska recording is offered as video/x-matroska, not video/mp4', () => {
  const dom = installDom();
  installVideojs();
  global.canPlayCodec = function() {
    return true;
  };

  EventStream.chooseEventPlayer(PLAYER_DATA, Object.assign({}, EVENT_DATA, {DefaultVideo: '5-video.hevc.mkv'}));

  const video = dom.zoompan.children.find(function(c) {
    return c.id === 'videoobj';
  });
  const srcs = video.children.filter(function(c) {
    return c.tagName === 'source';
  });
  assert.strictEqual(srcs.length, 1);
  assert.strictEqual(srcs[0].type, 'video/x-matroska');
  cleanup();
});

test('videoMimeType maps the container extension', () => {
  assert.strictEqual(EventStream.videoMimeType('5-video.h264.mp4'), 'video/mp4');
  assert.strictEqual(EventStream.videoMimeType('5-video.hevc.MKV'), 'video/x-matroska');
  assert.strictEqual(EventStream.videoMimeType('5-video.av1.webm'), 'video/webm');
  assert.strictEqual(EventStream.videoMimeType('5-video.h264.avi'), '');
  assert.strictEqual(EventStream.videoMimeType(''), '');
});

test('a finished event the native player cannot decode falls back to zms', () => {
  installDom();
  installVideojs();
  global.canPlayCodec = function() {
    return true; // canPlayType said "maybe"
  };
  let fellBack = 0;

  const choice = EventStream.chooseEventPlayer(PLAYER_DATA, EVENT_DATA, function() {
    fellBack++;
  });
  assert.strictEqual(choice.mode, 'video');

  fireVideojs('error');
  fireVideojs('error');

  assert.strictEqual(fellBack, 1, 'the fallback runs once');
  assert.strictEqual(choice.vid.disposed, true, 'the failed player is disposed');
  cleanup();
});

test('a live event keeps retrying its own player instead of falling back', () => {
  installDom();
  installVideojs();
  global.canPlayCodec = function() {
    return true;
  };
  let fellBack = 0;

  EventStream.chooseEventPlayer(
      Object.assign({}, PLAYER_DATA, {hasHls: true, hlsSrc: 'x.m3u8', isLive: true}),
      EVENT_DATA, function() {
        fellBack++;
      });
  // The live HLS retry handler owns errors; nothing hands the event to zms.
  assert.strictEqual(global.videojs._calls[0].handlers.error.length, 1, 'only the retry handler');
  assert.strictEqual(fellBack, 0);
  cleanup();
});

test('removing the placeholder tells the page once, so Scale=Auto can resize', () => {
  installDom();
  let resized = 0;
  EventStream.onPlaceholderRemoved = function() {
    resized++;
  };

  EventStream.removePlaceholder();
  EventStream.removePlaceholder();

  assert.strictEqual(resized, 1, 'called only when a placeholder was removed');
  cleanup();
});

test('zms fallback removes the placeholder when a frame shows without a load event', () => {
  const dom = installDom();
  installVideojs();
  const timers = installTimers();
  global.canPlayCodec = function() {
    return false;
  };

  EventStream.chooseEventPlayer(PLAYER_DATA, EVENT_DATA);
  const img = dom.zoompan.children.find(function(c) {
    return c.id === 'evtStream';
  });
  assert.strictEqual(timers.length, 1, 'a readiness poll is running');

  img.naturalWidth = 0;
  timers[0].fn();
  assert.ok(hasPlaceholder(dom.zoompan), 'kept while no frame is decoded');

  // multipart/x-mixed-replace can paint frames without ever firing load.
  img.naturalWidth = 1920;
  timers[0].fn();
  assert.ok(!hasPlaceholder(dom.zoompan), 'removed once the img has pixels');
  assert.strictEqual(timers[0].cleared, true, 'the poll stops');
  cleanup();
});

test('the zms readiness poll gives up after its time limit', () => {
  const dom = installDom();
  installVideojs();
  const timers = installTimers();
  global.canPlayCodec = function() {
    return false;
  };
  const realNow = Date.now;
  let now = 1000000;
  Date.now = function() {
    return now;
  };
  try {
    EventStream.chooseEventPlayer(PLAYER_DATA, EVENT_DATA);
    now += EventStream.PLACEHOLDER_POLL_MAX_MS + 1;
    timers[0].fn();
    assert.strictEqual(timers[0].cleared, true);
    assert.ok(hasPlaceholder(dom.zoompan), 'no frame: the placeholder stays');
  } finally {
    Date.now = realNow;
    cleanup();
  }
});

test('zms readiness is reported once, even when the placeholder is already gone', () => {
  const dom = installDom();
  installVideojs();
  const timers = installTimers();
  let ready = 0;
  EventStream.onZmsReady = function() {
    ready++;
  };
  // A native-player fallback: the placeholder went when that player loaded.
  EventStream.removePlaceholder();
  assert.ok(!hasPlaceholder(dom.zoompan));

  EventStream.buildZmsImg(PLAYER_DATA, EVENT_DATA);
  const img = dom.zoompan.children.find(function(c) {
    return c.id === 'evtStream';
  });
  img.naturalWidth = 0;
  timers[0].fn();
  assert.strictEqual(ready, 0, 'not ready before a frame');
  assert.strictEqual(timers[0].cleared, false, 'the poll keeps running without a placeholder');

  img.naturalWidth = 1920;
  timers[0].fn();
  assert.strictEqual(ready, 1);
  assert.strictEqual(timers[0].cleared, true);
  cleanup();
});

test('withZmsRate sets only the rate parameter', () => {
  const src = 'https://h/zm/cgi-bin/nph-zms?source=event&mode=jpeg&event=5&frame=1&scale=100&rate=200' +
      '&maxfps=30&replay=gapless&auth=a%2Bb';
  const out = EventStream.withZmsRate(src, 100);
  assert.strictEqual(out, src.replace('rate=200', 'rate=100'));
  assert.ok(out.indexOf('auth=a%2Bb') > 0, 'other parameters keep their encoding');
  assert.strictEqual(EventStream.withZmsRate('/zm/cgi-bin/nph-zms?event=5&rate=-50', 100),
      '/zm/cgi-bin/nph-zms?event=5&rate=100');
  assert.strictEqual(EventStream.withZmsRate('/zm/cgi-bin/nph-zms?event=5', 100),
      '/zm/cgi-bin/nph-zms?event=5&rate=100');
  assert.strictEqual(EventStream.withZmsRate('/zm/cgi-bin/nph-zms', 100), '/zm/cgi-bin/nph-zms?rate=100');
  // framerate= is a different parameter.
  assert.strictEqual(EventStream.withZmsRate('/z?framerate=5&rate=400', 100), '/z?framerate=5&rate=100');
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
