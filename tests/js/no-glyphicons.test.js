// Bootstrap 4 dropped the Glyphicons font and no stylesheet loads it, so a
// glyphicon class shows nothing. Use material-icons or Font Awesome.
// Run: node tests/js/no-glyphicons.test.js
'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');

const web = path.join(__dirname, '../../web');

function walk(dir) {
  return fs.readdirSync(dir, {withFileTypes: true}).flatMap((entry) => {
    // bootstrap-table names the classes for its Bootstrap 3 theme, which we don't use
    if (entry.name.startsWith('bootstrap-table')) return [];
    const file = path.join(dir, entry.name);
    if (entry.isDirectory()) return walk(file);
    return entry.isFile() ? [file] : [];
  });
}

const files = ['ajax', 'css', 'fonts', 'includes', 'js', 'skins', 'views']
    .map((dir) => path.join(web, dir)).filter((dir) => fs.existsSync(dir)).flatMap(walk);
assert.ok(files.length > 100, 'found the web files');
const found = files.filter((file) => /glyphicon/i.test(path.basename(file)) ||
  /glyphicon/i.test(fs.readFileSync(file, 'latin1')));
assert.deepStrictEqual(found.map((file) => path.relative(web, file)), [], 'files that use Glyphicons');

console.log(`ok - none of ${files.length} web files use Glyphicons`);
