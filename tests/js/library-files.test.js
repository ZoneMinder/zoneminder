// Every minified library in web/ has its readable source beside it, and every
// library file the classic skin loads exists. output_script_if_exists() skips
// a missing file without a word, so a wrong path or a deleted file only shows
// up as a feature that stopped working.
// Run: node tests/js/library-files.test.js
'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');

const web = path.join(__dirname, '../../web');
const skin = path.join(web, 'skins/classic');

function walk(dir) {
  return fs.readdirSync(dir, {withFileTypes: true}).flatMap((entry) => {
    const file = path.join(dir, entry.name);
    if (entry.isDirectory()) return walk(file);
    return entry.isFile() ? [file] : []; // the links to a versioned file are not files
  });
}

const minified = walk(web).filter((file) => /\.min\.(js|css)$/.test(file));
assert.ok(minified.length > 10, 'found the minified files');
const noSource = minified.filter((file) => !fs.existsSync(file.replace(/\.min\.(js|css)$/, '.$1')));
assert.deepStrictEqual(noSource.map((file) => path.relative(web, file)), [],
    'minified files without their source');

// The compiled Font Face Observer is not a .min.js file. Its source is split up,
// and exports.js is the file that makes FontFaceObserver a global.
const observer = path.join(web, 'js/fontfaceobserver');
const parts = fs.readdirSync(observer).filter((file) => file.endsWith('.js'));
assert.ok(parts.includes('exports.js'), 'fontfaceobserver has its exports.js');
const observerSource = parts.map((file) => fs.readFileSync(path.join(observer, file), 'utf8')).join('\n');
const modules = (call) => new Set([...observerSource.matchAll(new RegExp(`goog\\.${call}\\('([^']+)'\\)`, 'g'))]
    .map((m) => m[1]));
const provided = modules('provide');
assert.deepStrictEqual([...modules('require')].filter((name) => !provided.has(name)), [],
    'fontfaceobserver modules without their source');

const php = fs.readFileSync(path.join(skin, 'includes/functions.php'), 'utf8');
const loaded = [...php.matchAll(/'\/?((?:assets|js)\/[^'$]+\.(?:js|css))'/g)].map((m) => m[1]);
assert.ok(loaded.includes('assets/bootstrap-table/bootstrap-table.min.js'), 'found the list of scripts');
// Not in the repository: the skin uses these when they are installed.
const optional = ['assets/audioMotion-analyzer/src/audioMotion-analyzer.js'];
const missing = loaded.filter((file) => !optional.includes(file) &&
  !fs.existsSync(path.join(skin, file)) && !fs.existsSync(path.join(web, file)));
assert.deepStrictEqual(missing, [], 'files the skin loads that do not exist');

console.log(`ok - ${minified.length} minified files have a source, ${new Set(loaded).size} loaded files exist`);
