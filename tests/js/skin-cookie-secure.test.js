'use strict';

// setCookie() is the sibling of zm_setcookie(): the PHP helper adds Secure on an
// https request, so the JS helper must too. Without it, JS re-stores a web cookie
// (filter values, per-monitor state, view preferences) without Secure and the
// browser sends it over plain http as well, downgrading a cookie the server had
// set with the flag.
//
// This is a behaviour test: it inspects the cookie string the helper hands to
// document.cookie on an https page and on an http page.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const skin = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');

function slice(source, startMarker, endMarker) {
  const start = source.indexOf(startMarker);
  assert.ok(start >= 0, 'missing ' + startMarker);
  return source.slice(start, source.indexOf(endMarker, start) + endMarker.length);
}

function load(protocol) {
  const written = [];
  const ctx = {
    document: {},
    sessionCookies: [],
    window: {location: {protocol: protocol}},
    Date,
    JSON,
    encodeURIComponent,
  };
  Object.defineProperty(ctx.document, 'cookie', {
    get: () => '',
    set: (v) => written.push(v),
  });
  vm.createContext(ctx);
  vm.runInContext(slice(skin, 'function setCookie', '\n}\n'), ctx);
  return {ctx, written};
}

{
  const {ctx, written} = load('https:');
  ctx.setCookie('zmWatchMuted', '1');
  assert.strictEqual(written.length, 1, 'one write');
  assert.ok(/;\s*secure(;|$)/i.test(written[0]),
      'https setCookie must include Secure, got: ' + written[0]);
  assert.ok(written[0].indexOf('; path=/') >= 0, 'keeps the path');
  assert.ok(written[0].indexOf('samesite=strict') >= 0, 'keeps SameSite');
}

{
  const {ctx, written} = load('http:');
  ctx.setCookie('zmWatchMuted', '1');
  assert.strictEqual(written.length, 1, 'one write');
  assert.ok(!/;\s*secure(;|$)/i.test(written[0]),
      'http setCookie must not add Secure, got: ' + written[0]);
}

console.log('ok');
