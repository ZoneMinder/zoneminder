'use strict';

// On Montage, one monitor can be made fullscreen. The picture's height follows
// its width, so on a screen wider than the picture the full width made it
// taller than the screen. fitFeedToFullscreen() narrows the feed until the
// picture fits both ways, and gives the feed back to its tile afterwards.
// fullscreenchanged() asks for the new size on the way in and on the way out, and
// resizeFullscreenMonitor() when the screen turns or resizes in between.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const srcPath = path.resolve(
    process.argv[2] || path.join(__dirname, '../../web/skins/classic/views/js/montage.js'));
const src = fs.readFileSync(srcPath, 'utf8');
const skin = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');

// Pull a top-level function (and only that function) out of the shipped file
// so the test runs the real implementation, not a copy of it.
function extractFunction(source, name, file) {
  const re = new RegExp('^function ' + name + '\\([^)]*\\) \\{[\\s\\S]*?^\\}', 'm');
  const match = source.match(re);
  assert.ok(match, `${file} should define ${name}()`);
  return match[0];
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

const elements = {};
const jq = {attr: () => jq, children: () => jq, html: () => jq};
const sandbox = {
  console: {log() {}, debug() {}, warn() {}, error() {}},
  document: {
    fullscreenElement: null,
    getElementById: (id) => elements[id] || null,
  },
  getComputedStyle: (el) => ({position: el.position}),
  $j: () => jq,
  zmPanZoom: {panZoom: {5: {reset() {}}}},
  changedMonitors: [],
  monitors: [],
  averageMonitorsRatio: 16 / 9,
};
vm.createContext(sandbox);
vm.runInContext(extractFunction(skin, 'stringToNumber', 'skin.js'), sandbox, {filename: 'skin.js'});
for (const name of ['getSelected', 'setRatioForMonitor', 'fitFeedToFullscreen',
  'setTriggerChangedMonitors', 'fullscreenchanged', 'resizeFullscreenMonitor']) {
  vm.runInContext(extractFunction(src, name, 'montage.js'), sandbox, {filename: 'montage.js'});
}

// Monitor 5 in a box of the given size (the screen or its tile). As in the
// browser, the feed is as wide as the box until it has a width of its own, and
// the stream fills the feed inside its border.
function makePage({camera, box, ratio = 'real', border = 0, status = null}) {
  const feed = {
    style: {},
    position: 'relative',
    get offsetWidth() {
      return this.style.width ? parseInt(this.style.width) : monitorDiv.clientWidth;
    },
    get clientWidth() {
      return this.offsetWidth - 2 * border;
    },
    offsetHeight: 100 + 2 * border,
    clientHeight: 100,
  };
  const monitorDiv = {
    id: 'monitor5',
    clientWidth: box[0],
    clientHeight: box[1],
    children: status ? [feed, status] : [feed],
  };
  const stream = {
    id: 'liveStream5',
    get clientWidth() {
      return feed.clientWidth;
    },
    naturalHeight: camera[1],
    style: {},
    parentNode: {style: {}},
    closest: (selector) => (selector === '.imageFeed' ? feed : null),
  };
  elements.monitor5 = monitorDiv;
  elements.ratio5 = {selectedIndex: 0, options: [{value: ratio}]};
  sandbox.monitors = [{id: 5, width: camera[0], height: camera[1]}];
  sandbox.document.fullscreenElement = null;
  return {feed, monitorDiv, stream};
}

function fullscreen(options) {
  const page = makePage(options);
  sandbox.document.fullscreenElement = page.monitorDiv;
  sandbox.setRatioForMonitor(page.stream);
  return page;
}

function assertPicture(page, width, height) {
  assert.deepStrictEqual([page.stream.clientWidth, page.stream.style.height], [width, height + 'px']);
}

console.log('montage size of one monitor in fullscreen');

test('a 16:9 picture on a 21:9 screen is as tall as the screen and centred', () => {
  const page = fullscreen({camera: [1280, 720], box: [2560, 1080]});
  assertPicture(page, 1920, 1080);
  assert.strictEqual(page.feed.style.margin, '0 auto');
});

test('a 16:9 picture on a 16:10 screen is as wide as the screen', () => {
  assertPicture(fullscreen({camera: [1280, 720], box: [1920, 1200]}), 1920, 1080);
});

test('a portrait picture on a 16:9 screen is as tall as the screen', () => {
  assertPicture(fullscreen({camera: [900, 1200], box: [1920, 1080]}), 810, 1080);
});

test('a camera that has not been seen yet gets a landscape picture', () => {
  const page = fullscreen({camera: [0, 0], box: [2560, 1080], ratio: '16:9'});
  assert.strictEqual(page.stream.clientWidth, 1920);
  assert.strictEqual(page.stream.parentNode.style.height, '1080px');
});

test('the ratio chosen for the monitor is used, not the camera\'s', () => {
  assertPicture(fullscreen({camera: [1280, 720], box: [1920, 1080], ratio: '4:3'}), 1440, 1080);
});

test('with the ratio on Auto the picture keeps the shape of its own camera', () => {
  sandbox.averageMonitorsRatio = 25 / 16;
  try {
    assertPicture(fullscreen({camera: [640, 480], box: [1920, 1080], ratio: 'auto'}), 1440, 1080);
    assertPicture(fullscreen({camera: [900, 1200], box: [1920, 1080], ratio: 'auto'}), 810, 1080);
  } finally {
    sandbox.averageMonitorsRatio = 16 / 9;
  }
});

test('with the ratio on Auto a tile, and a camera not seen yet, get the average shape', () => {
  sandbox.averageMonitorsRatio = 25 / 16;
  try {
    const page = fullscreen({camera: [640, 480], box: [1920, 1080], ratio: 'auto'});
    sandbox.document.fullscreenElement = null;
    page.monitorDiv.clientWidth = 625;
    sandbox.setRatioForMonitor(page.stream);
    assertPicture(page, 625, 400);
    assert.strictEqual(fullscreen({camera: [0, 0], box: [2560, 1000], ratio: 'auto'}).stream.clientWidth, 1562);
  } finally {
    sandbox.averageMonitorsRatio = 16 / 9;
  }
});

test('a status line below the picture keeps its height', () => {
  const status = {position: 'static', offsetHeight: 36};
  assertPicture(fullscreen({camera: [1280, 720], box: [2560, 1080], status}), 1856, 1044);
});

test('a status line laid over the picture takes no height', () => {
  const status = {position: 'absolute', offsetHeight: 36};
  assertPicture(fullscreen({camera: [1280, 720], box: [2560, 1080], status}), 1920, 1080);
});

test('the border of the feed is added around the picture', () => {
  const page = fullscreen({camera: [1280, 720], box: [2560, 1098], border: 9});
  assertPicture(page, 1920, 1080);
  assert.strictEqual(page.feed.style.width, '1938px');
});

test('after fullscreen the feed takes the width of its tile again', () => {
  const page = fullscreen({camera: [1280, 720], box: [2560, 1080]});
  sandbox.document.fullscreenElement = null;
  page.monitorDiv.clientWidth = 640;
  sandbox.setRatioForMonitor(page.stream);
  assertPicture(page, 640, 360);
  assert.deepStrictEqual(page.feed.style, {width: '', margin: ''});
});

test('fullscreen of the whole page leaves the feed at the width of its tile', () => {
  const page = makePage({camera: [1280, 720], box: [640, 200]});
  sandbox.document.fullscreenElement = {id: 'content'};
  sandbox.setRatioForMonitor(page.stream);
  assertPicture(page, 640, 360);
});

test('entering and leaving fullscreen of one monitor asks for a new size', () => {
  const page = makePage({camera: [1280, 720], box: [2560, 1080]});
  for (const element of [page.monitorDiv, null]) {
    sandbox.changedMonitors.length = 0;
    sandbox.document.fullscreenElement = element;
    sandbox.fullscreenchanged({target: page.monitorDiv});
    assert.deepStrictEqual(Array.from(sandbox.changedMonitors), [5]);
  }
});

test('fullscreen of the whole page asks for no new size', () => {
  sandbox.changedMonitors.length = 0;
  sandbox.document.fullscreenElement = {id: 'content'};
  sandbox.fullscreenchanged({target: sandbox.document.fullscreenElement});
  assert.deepStrictEqual(Array.from(sandbox.changedMonitors), []);
});

test('the picture follows a screen that is turned in fullscreen', () => {
  const page = fullscreen({camera: [1280, 720], box: [800, 360]});
  assertPicture(page, 640, 360);
  sandbox.changedMonitors.length = 0;
  sandbox.resizeFullscreenMonitor();
  assert.deepStrictEqual(Array.from(sandbox.changedMonitors), [5]);
  page.monitorDiv.clientWidth = 360;
  page.monitorDiv.clientHeight = 800;
  sandbox.setRatioForMonitor(page.stream);
  assertPicture(page, 360, 203);
});

test('a resize outside fullscreen of one monitor asks for no new size', () => {
  for (const element of [null, {id: 'content'}]) {
    sandbox.changedMonitors.length = 0;
    sandbox.document.fullscreenElement = element;
    sandbox.resizeFullscreenMonitor();
    assert.deepStrictEqual(Array.from(sandbox.changedMonitors), []);
  }
});

test('the page listens for the resize', () => {
  assert.match(src, /window\.addEventListener\('resize', resizeFullscreenMonitor\)/);
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
