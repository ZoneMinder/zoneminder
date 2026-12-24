// The Debian-style copyright files name every third-party library we ship.
// Run: node tests/js/copyright-coverage.test.js
'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '../..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const files = ['distros/ubuntu2004/copyright', 'distros/beowulf/copyright'];
const text = read(files[0]);
assert.strictEqual(read(files[1]), text, files.join(' and ') + ' are the same');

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
assert.deepStrictEqual(missing, [], 'third-party files that ' + files[0] + ' does not name');

console.log('ok - the copyright files name every third-party library');
