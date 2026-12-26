'use strict';

// Behind the ZoneMinder login check, go2rtc answers 401 to a page opened under a
// host name other than the one in ZM_GO2RTC_PATH, and live view fell back to
// another player without a word. MonitorStream.js now warns, once per page.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const read = (file) => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8');

const warnSrc = read('web/js/MonitorStream.js').match(
    /let go2rtcHostWarned = false;\nfunction warnGo2rtcHostMismatch\(\) \{[\s\S]*?\n\}\n/);
assert.ok(warnSrc, 'warnGo2rtcHostMismatch() not found in MonitorStream.js');
const urlSrc = read('web/skins/classic/js/skin.js').match(
    /function go2rtcApiUrl\(path\) \{[\s\S]*?\n\}\n/);
assert.ok(urlSrc, 'go2rtcApiUrl() not found in skin.js');

function warnings(go2rtcPath, pageHost, calls) {
  const seen = [];
  const context = {
    URL,
    ZM_GO2RTC_PATH: go2rtcPath,
    window: {location: {hostname: pageHost}},
    zmWarning: (message) => seen.push(message),
  };
  vm.createContext(context);
  vm.runInContext(urlSrc[0] + warnSrc[0], context);
  for (let i = 0; i < calls; i++) context.warnGo2rtcHostMismatch();
  return seen;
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

test('another host warns once and names both hosts', () => {
  const seen = warnings('http://127.0.0.1/go2rtc/api', 'localhost', 4);
  assert.strictEqual(seen.length, 1);
  assert.match(seen[0], /ZM_GO2RTC_PATH is on 127\.0\.0\.1 but this page is on localhost/);
});

test('credentials in the path are not printed', () => {
  const seen = warnings('http://user:s3cr#et@cams.example/api', 'zm.example', 1);
  assert.strictEqual(seen.length, 1);
  assert.doesNotMatch(seen[0], /s3cr|user:/);
});

test('the same host says nothing', () => {
  assert.deepStrictEqual(warnings('http://zm.example:1984/api', 'zm.example', 2), []);
});

test('an empty or unparsable path says nothing', () => {
  assert.deepStrictEqual(warnings('', 'zm.example', 1), []);
  assert.deepStrictEqual(warnings('not a url', 'zm.example', 1), []);
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
