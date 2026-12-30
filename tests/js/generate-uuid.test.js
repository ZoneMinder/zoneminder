'use strict';

// Every player tags its playback with generateUUID(). When it threw, because
// the browser had crypto.getRandomValues() but could not produce random
// numbers, the go2rtc player never started.

const assert = require('assert');
const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');
const body = source.match(/^function generateUUID\(\) \{[\s\S]*?^\}/m)[0];
const generateUUID = (crypto) => new Function('window', 'console', body + '; return generateUUID();')(
    {crypto: crypto}, {warn: () => {}, debug: () => {}});

const V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
const broken = () => {
  throw new Error('The operation failed for an operation-specific reason');
};

let failed = 0;
function test(name, fn) {
  try {
    fn();
    console.log('  ok ' + name);
  } catch (e) {
    console.error('  FAIL ' + name + ': ' + e.message);
    failed++;
  }
}

test('uses randomUUID() where the page is served over https', () => {
  assert.strictEqual(generateUUID({randomUUID: () => 'native', getRandomValues: broken}), 'native');
});
test('uses getRandomValues() on plain http', () => {
  assert.strictEqual(generateUUID({getRandomValues: (b) => b.fill(255)}), 'ffffffff-ffff-4fff-bfff-ffffffffffff');
});
for (const [name, crypto] of [
  ['getRandomValues() throws', {getRandomValues: broken}],
  ['randomUUID() throws too', {randomUUID: broken, getRandomValues: broken}],
  ['there is no Web Crypto', undefined],
]) {
  test('still makes distinct ids when ' + name, () => {
    const a = generateUUID(crypto);
    assert.ok(V4.test(a), String(a));
    assert.ok(a !== generateUUID(crypto), 'two playbacks got the same id');
  });
}

if (failed) process.exit(1);
