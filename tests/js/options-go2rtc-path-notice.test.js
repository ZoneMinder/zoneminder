'use strict';

// Options > System: browsers don't get the password in ZM_GO2RTC_PATH, so a go2rtc
// they reach directly stops playing. The option says so when the URL has a password
// and isn't on the address the page was opened on; go2rtc behind the web server
// needs the password there too (for zmc) and gets no notice.
// Run as: node tests/js/options-go2rtc-path-notice.test.js

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const read = (file) => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8');
const urlSrc = read('web/skins/classic/js/skin.js').match(/function go2rtcApiUrl\(path\) \{[\s\S]*?\n\}\n/);
assert.ok(urlSrc, 'go2rtcApiUrl() not found in skin.js');
const noticeSrc = read('web/skins/classic/views/js/options.js').match(/function updateGo2rtcPathNotice\(\) \{[\s\S]*?\n\}\n/);
assert.ok(noticeSrc, 'updateGo2rtcPathNotice() not found in options.js');

function shown(value, origin) {
  const notice = {hidden: true};
  const byId = {ZM_GO2RTC_PATH: {value}, go2rtcPathNotice: notice};
  const context = {
    URL,
    window: {location: {origin}},
    document: {getElementById: (id) => byId[id]},
  };
  vm.createContext(context);
  vm.runInContext(urlSrc[0] + noticeSrc[0] + 'updateGo2rtcPathNotice();', context);
  return !notice.hidden;
}

const cases = [
  ['password, go2rtc on its own port', 'http://admin:pw@zm.lan:1984', 'http://zm.lan', true],
  ['password, go2rtc on another host', 'http://admin:pw@go2rtc.lan:1984/api', 'http://zm.lan', true],
  ['password with raw # ? / @', 'http://admin:p#a?s/s@w@zm.lan:1984/api', 'http://zm.lan', true],
  ['user name only', 'http://admin@zm.lan:1984/api', 'http://zm.lan', true],
  ['behind the web server', 'https://go2rtc:pw@zm.example.com/go2rtc/api', 'https://zm.example.com', false],
  ['behind the web server, default port written out', 'https://go2rtc:pw@zm.example.com:443/go2rtc/api', 'https://zm.example.com', false],
  ['no password', 'http://zm.lan:1984', 'http://zm.lan', false],
  ['empty', '', 'http://zm.lan', false],
  ['not a URL', 'not a url', 'http://zm.lan', false],
];

let failed = 0;
function test(name, fn) {
  try {
    fn();
    console.log('  ok ' + name);
  } catch (e) {
    console.error('  FAIL ' + name + '\n    ' + (e.stack || e.message));
    failed++;
  }
}

for (const [name, value, origin, want] of cases) {
  test(name + (want ? ': notice' : ': no notice'), () => assert.strictEqual(shown(value, origin), want));
}
console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
