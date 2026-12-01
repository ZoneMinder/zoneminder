'use strict';

// ZM_GO2RTC_PATH is meant to be the go2rtc API base, which go2rtc serves under
// /api, with its websocket at /api/ws. The natural thing to type is the server
// address, http://host:1984, and with that every request went to the wrong
// place: /ws is a 404 and /streams is go2rtc's RTSPtoWeb compatibility endpoint,
// so streams were never registered or played. go2rtcApiUrl() accepts either form.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');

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

// Load the real go2rtcApiUrl() from skin.js.
const match = src.match(/function go2rtcApiUrl\(path\) \{[\s\S]*?\n\}\n/);
assert.ok(match, 'go2rtcApiUrl() not found in skin.js');
const sandbox = {URL};
vm.createContext(sandbox);
vm.runInContext(match[0] + '\nthis.go2rtcApiUrl = go2rtcApiUrl;', sandbox);
const api = (p) => sandbox.go2rtcApiUrl(p).href;

console.log('go2rtcApiUrl');
test('adds /api to a bare server address', () => {
  assert.strictEqual(api('http://localhost:1984'), 'http://localhost:1984/api');
  assert.strictEqual(api('http://localhost:1984/'), 'http://localhost:1984/api');
});
test('leaves a path that already ends in /api alone', () => {
  assert.strictEqual(api('http://localhost:1984/api'), 'http://localhost:1984/api');
  assert.strictEqual(api('http://localhost:1984/api/'), 'http://localhost:1984/api');
});
test('works behind a reverse proxy sub-path', () => {
  assert.strictEqual(api('https://host/go2rtc'), 'https://host/go2rtc/api');
  assert.strictEqual(api('https://host/go2rtc/api'), 'https://host/go2rtc/api');
});
test('keeps credentials in the URL', () => {
  assert.strictEqual(api('http://user:pass@cam:1984'), 'http://user:pass@cam:1984/api');
});
test('a password with characters that end the authority is kept, encoded', () => {
  // new URL() throws on these, or reads "user:12" as a host and port and the rest as a fragment
  const cases = {
    'p#ss': 'p%23ss',
    'p?ss': 'p%3Fss',
    'p/ss': 'p%2Fss',
    'p\\ss': 'p%5Css',
    '12#ss': '12%23ss',
    'p ss': 'p%20ss',
  };
  for (const [password, encoded] of Object.entries(cases)) {
    const url = sandbox.go2rtcApiUrl('http://user:' + password + '@cam:1984');
    assert.strictEqual(url.href, 'http://user:' + encoded + '@cam:1984/api', password);
    assert.strictEqual(url.host, 'cam:1984', password);
    assert.strictEqual(url.hash, '', password);
  }
});
test('"@" and ":" in a password stay in the password', () => {
  const url = sandbox.go2rtcApiUrl('http://user:p@ss:word@cam:1984/go2rtc');
  assert.strictEqual(url.username, 'user');
  assert.strictEqual(url.password, 'p%40ss%3Aword');
  assert.strictEqual(url.href, 'http://user:p%40ss%3Aword@cam:1984/go2rtc/api');
});
test('a password that is already percent-encoded is not encoded twice', () => {
  assert.strictEqual(api('http://user:p%23ss@cam:1984'), 'http://user:p%23ss@cam:1984/api');
});
test('a user name alone, with or without a password, is kept', () => {
  assert.strictEqual(api('http://user@cam:1984'), 'http://user@cam:1984/api');
  assert.strictEqual(api('http://user:@cam:1984'), 'http://user@cam:1984/api');
});
test('an address without credentials is read as before', () => {
  assert.strictEqual(api('https://cam.example.com:8443/go2rtc/'), 'https://cam.example.com:8443/go2rtc/api');
});
test('the websocket the callers build lands on /api/ws', () => {
  const url = sandbox.go2rtcApiUrl('http://localhost:1984');
  url.protocol = 'ws:';
  url.pathname += '/ws';
  assert.strictEqual(url.href, 'ws://localhost:1984/api/ws');
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
