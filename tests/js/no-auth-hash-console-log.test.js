'use strict';

// Normal AJAX refreshes carry a new auth hash (auth_relay, or the bare auth
// field) whenever authentication is on. The page update path used to write it
// to the browser console: "Updated auth to <hash>" in setNavBar() and "Changed
// auth to <hash>" in MonitorStream's status handlers and event.js's
// getCmdResponse(). zmAuth.hash is the bare hash stamped into zms stream URLs,
// so the console (readable by extensions, and captured in support
// screenshots) must not receive it.
//
// The runtime case drives MonitorStream.getStatusCmdResponse() with a reply
// that changes the hash and checks nothing is printed. The source cases cover
// every normal-path caller, since three of the four blocks are inside large
// browser scripts that cannot be loaded on their own.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SECRET = 'auth-hash-secret-0123456789abcdef';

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

// Minimal jQuery: element lookups report length 0 so the status handler skips
// the DOM work, while the jQuery statics the constructor touches exist.
function jqStub() {
  const el = {
    length: 0,
    text: () => '',
    html: () => '',
    val: () => '',
    addClass() {
      return el;
    },
    removeClass() {
      return el;
    },
    prop() {
      return el;
    },
    hasClass() {
      return false;
    },
    hide() {
      return el;
    },
    show() {
      return el;
    },
    on() {
      return el;
    },
    done() {
      return el;
    },
    fail() {
      return el;
    },
  };
  return el;
}
jqStub.ajaxSetup = () => jqStub();
jqStub.getJSON = () => jqStub();
jqStub.ajax = () => jqStub();

function loadMonitorStream(logs) {
  const src = fs.readFileSync(
      path.join(__dirname, '../../web/js/MonitorStream.js'), 'utf8');
  const globals = {
    parseInt, Number, Object, Math, String, Array, JSON,
    console: {
      log: (m) => logs.push(String(m)),
      warn: (m) => logs.push(String(m)),
      error: (m) => logs.push(String(m)),
      debug: (m) => logs.push(String(m)),
    },
    currentView: 'watch',
    getCookie: () => 'true',
    setCookie: () => {},
    canEdit: {Monitors: false},
    document: {
      getElementById: () => null,
      querySelector: () => null,
      createElement: () => ({}),
    },
    $j: jqStub,
    $: jqStub,
    setTimeout: () => 0,
    clearTimeout: () => 0,
    setInterval: () => 0,
    clearInterval: () => 0,
    zmAuth: {
      hash: SECRET,
      relay: 'auth=' + SECRET,
      update() {
        return true;
      },
      appendTo(u) {
        return u;
      },
      applyTo(u) {
        return u;
      },
    },
  };
  const sandbox = new Proxy(globals, {
    has: () => true, // every bare identifier resolves against this object
    get: (target, prop) => (prop === Symbol.unscopables ? undefined : target[prop]),
  });
  globals.window = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: 'MonitorStream.js'});
  return sandbox;
}

test('a status reply that changes the auth hash prints no credential', () => {
  const logs = [];
  const sandbox = loadMonitorStream(logs);
  const monitor = new sandbox.MonitorStream({
    id: 2, name: 'test', connKey: '1', url: '', url_to_zms: '',
    width: 640, height: 480,
  });
  monitor.status = {};
  monitor.buttons = {};
  monitor.setAlarmState = () => {};
  monitor.getStatusCmdResponse(
      {result: 'Ok', monitor: {FrameRate: '', Status: 'Idle'}}, '');
  assert.deepStrictEqual(logs, [], 'console output: ' + JSON.stringify(logs));
});

// Every console call on a normal auth-refresh path must leave the credential
// out. A console line that interpolates zmAuth.hash or zmAuth.relay fails.
const files = [
  'web/skins/classic/js/skin.js',
  'web/js/MonitorStream.js',
  'web/skins/classic/views/js/event.js',
];
for (const rel of files) {
  test(rel + ' logs no auth hash', () => {
    const lines = fs.readFileSync(path.join(__dirname, '../..', rel), 'utf8')
        .split('\n');
    const bad = [];
    lines.forEach((line, i) => {
      if (/console\.(log|warn|error|info|debug)\s*\(/.test(line) &&
          /zmAuth\.(hash|relay)/.test(line)) {
        bad.push((i + 1) + ': ' + line.trim());
      }
    });
    assert.deepStrictEqual(bad, [], 'credential logged at ' + bad.join('; '));
  });
}


// Stream URLs carry the credential too (auth=, token= or user/pass).
test('MonitorStream does not print stream URLs', () => {
  const src = fs.readFileSync(
      path.join(__dirname, '../../web/js/MonitorStream.js'), 'utf8');
  const offending = src.split('\n').filter((line) =>
    /^[^/]*console\.\w+\(.*(\.src\b|[+,(] *src\b|newSrc|url_to_zms)/.test(line));
  assert.deepStrictEqual(offending, []);
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
