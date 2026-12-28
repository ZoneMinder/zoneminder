'use strict';

// The Montage Review filter bar is Filter::simple_widget(), and on that page it
// is submitted natively rather than through the jQuery filter editor. A
// multiple select named [val] posts only its last option, so every list term
// simple_widget() renders must be named [val][] and its clear button must
// target that same name. Single-valued terms (Archived, DateTime) must keep the
// plain [val] name because montagereview.js looks the value element up by it.
//
// This test reads the PHP renderer and the Montage Review JS rather than
// booting either, because neither side runs in node on its own.
//
// Usage: node tests/js/filter-simple-widget-multi.test.js

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const filterPhp = fs.readFileSync(
    path.join(__dirname, '../../web/includes/Filter.php'), 'utf8');
const montageJs = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/views/js/montagereview.js'),
    'utf8');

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

// Body of a named PHP method, found by matching its braces.
function methodBody(src, signature) {
  const start = src.indexOf(signature);
  assert.ok(start >= 0, signature + ' not found');
  const open = src.indexOf('{', start);
  let depth = 0;
  for (let i = open; i < src.length; i++) {
    if (src[i] === '{') depth++;
    if (src[i] === '}' && --depth === 0) return src.slice(open, i + 1);
  }
  throw new Error('unterminated ' + signature);
}

function functionBody(src, name) {
  const start = src.indexOf('function ' + name + '(');
  assert.ok(start >= 0, name + ' not found');
  const open = src.indexOf('{', start);
  let depth = 0;
  for (let i = open; i < src.length; i++) {
    if (src[i] === '{') depth++;
    if (src[i] === '}' && --depth === 0) return src.slice(start, i + 1);
  }
  throw new Error('unterminated ' + name);
}

const body = methodBody(filterPhp, 'public function simple_widget()');

// The htmlSelect() call made by the branch for an attribute.
function branchCall(attr) {
  // lastIndexOf picks the rendering branch, not the earlier guard that skips
  // Tags when no tags exist.
  const start = body.lastIndexOf("$term['attr'] == '" + attr + "'");
  assert.ok(start >= 0, 'no branch for ' + attr);
  let end = body.indexOf('} else', start + 1);
  if (end < 0) end = body.length;
  return body.slice(start, end);
}

function selectName(block) {
  const m = block.match(/htmlSelect\(\s*"([^"]+)"/);
  assert.ok(m, 'no htmlSelect in branch');
  return m[1];
}

function clearTarget(block) {
  const m = block.match(/addButtonForFilterSelect\("([^"]+)"\)/);
  assert.ok(m, 'no clear button in branch');
  return m[1];
}

console.log('simple_widget list terms post every value');
for (const attr of ['Tags', 'Group', 'Monitor', 'MonitorName', 'ServerId',
  'StorageId', 'AlarmedZoneId', 'Notes']) {
  test(attr + ' select is named [val][] and its clear button matches', () => {
    const block = branchCall(attr);
    const name = selectName(block);
    assert.ok(/\]\[val\]\[\]$/.test(name), 'name was ' + name);
    assert.strictEqual(clearTarget(block), name);
  });
}

console.log('simple_widget single terms keep [val]');
test('Archived select stays [val]', () => {
  const name = selectName(branchCall('Archived'));
  assert.ok(/\]\[val\]$/.test(name), 'name was ' + name);
});
test('DateTime input stays [val]', () => {
  const block = branchCall('DateTime');
  assert.ok(block.indexOf("name=\"filter[Query][terms]['.$i.'][val]\"") >= 0,
      'DateTime value input was renamed');
  assert.strictEqual(block.indexOf('[val][]'), -1);
});

console.log('montagereview.js still finds list terms');
function loadEventDataBody() {
  return methodBody(montageJs, 'function loadEventData(');
}
test('the term name regex matches a [val][] select', () => {
  const m = loadEventDataBody().match(/name\.match\((\/.*?\/)\);/);
  assert.ok(m, 'no name.match in loadEventData');
  const re = vm.runInNewContext(m[1]);
  const found = 'filter[Query][terms][3][val][]'.match(re);
  assert.ok(found, 'regex did not match [val][]');
  assert.strictEqual(found[1], '3');
});
test('the DateTime lookup still asks for the plain [val] input', () => {
  assert.ok(montageJs.indexOf(
      "[name=\"filter[Query][terms]['+matches[1]+'][val]\"]") >= 0,
  'getMinMaxStartDateTimeElements no longer finds the DateTime input');
});
test('the events link still builds plain [val] parameters', () => {
  const sandbox = {encodeURIComponent};
  vm.createContext(sandbox);
  vm.runInContext(functionBody(montageJs, 'filterTermsQueryString'), sandbox);
  const query = sandbox.filterTermsQueryString([
    {attr: 'DateTime', op: '>=', val: '2024-01-02 03:04:05'},
  ]);
  assert.ok(query.indexOf(
      'filter%5BQuery%5D%5Bterms%5D%5B0%5D%5Bval%5D=') >= 0, query);
  assert.strictEqual(query.indexOf('%5Bval%5D%5B%5D'), -1, query);
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
