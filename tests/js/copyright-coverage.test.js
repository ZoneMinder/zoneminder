// COPYRIGHT names every third-party library we ship, and nothing we don't.
// Run: node tests/js/copyright-coverage.test.js
'use strict';
const assert = require('assert');
const {execFileSync} = require('child_process');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '../..');
const text = fs.readFileSync(path.join(root, 'COPYRIGHT'), 'utf8');

// A stanza's patterns, where * and ? match a slash too. Skip "Files: *".
const patterns = text.split(/\n\s*\n/)
    .map((stanza) => stanza.match(/^Files:((?:.*)(?:\n[ \t]+.*)*)/))
    .filter(Boolean)
    .flatMap((m) => m[1].trim().split(/\s+/))
    .filter((pattern) => pattern !== '*');
assert.ok(patterns.length > 10, 'found the Files stanzas');
const covers = patterns.map((pattern) => new RegExp('^' +
  pattern.replace(/[.+^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*').replace(/\?/g, '.') + '$'));

function walk(dir) {
  return fs.readdirSync(path.join(root, dir), {withFileTypes: true}).flatMap((entry) => {
    const file = dir + '/' + entry.name;
    if (entry.isDirectory()) return walk(file);
    return entry.isFile() ? [file] : [];
  });
}

const thirdParty = [
  /^dep\/[^/]+\//,
  /^web\/(vendor|includes\/csrf|api\/lib|api\/app\/(Plugin|vendor))\//,
  /^web\/skins\/classic\/assets\/[^/]+\//,
  /\.min\.(js|css)$/,
  /-\d+\.\d+[^/]*(\/|\.js$)/, // a versioned file or directory
];
const ours = /^web\/skins\/classic\/assets\/audioMotion-analyzer\//; // only our note on installing it
const missing = [...walk('dep'), ...walk('web')]
    .filter((file) => thirdParty.some((re) => re.test(file)) && !ours.test(file))
    .filter((file) => !covers.some((re) => re.test(file)));
assert.deepStrictEqual(missing, [], 'third-party files that COPYRIGHT does not name');

// Submodules may not be checked out, so their patterns can match nothing here.
const submodules = [...fs.readFileSync(path.join(root, '.gitmodules'), 'utf8').matchAll(/^\s*path = (.+)$/gm)]
    .map((m) => m[1] + '/');
const tracked = execFileSync('git', ['ls-files', '-z'], {cwd: root, encoding: 'utf8', maxBuffer: 1 << 26}).split('\0');
const unused = patterns.filter((pattern, i) => !submodules.some((dir) => pattern.startsWith(dir)) &&
  !tracked.some((file) => covers[i].test(file)));
assert.deepStrictEqual(unused, [], 'COPYRIGHT patterns that match no file');

console.log('ok - COPYRIGHT names every third-party library, and every pattern matches a file');
