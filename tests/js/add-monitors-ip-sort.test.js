'use strict';

// The Add Monitors table sorts a column of text, so the IP Address column put
// 192.168.1.100 before 192.168.1.20. The column has a sorter that compares the
// digits of an address as numbers.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const jsFile = process.argv[2] ||
  path.join(__dirname, '../../web/skins/classic/views/js/add_monitors.js');
const phpFile = path.join(__dirname, '../../web/skins/classic/views/add_monitors.php');

let passed = 0;
let failed = 0;
function test(name, fn) {
  try {
    fn();
    console.log('  ok ' + name);
    passed++;
  } catch (e) {
    console.error('  FAIL ' + name);
    console.error('    ' + e.message);
    failed++;
  }
}

// The library's own comparison, taken from the shipped bootstrap-table.
const libSrc = fs.readFileSync(path.join(__dirname,
    '../../web/skins/classic/assets/bootstrap-table-1.28.0/bootstrap-table.js'), 'utf8');
const isNumericSrc = libSrc.match(/function isNumeric\(n\) \{[\s\S]*?\n  \}\n/)[0];
const sortSrc = libSrc.match(/function sort\(a, b, order, options, aPosition, bPosition\) \{[\s\S]*?\n  \}\n/)[0];
const lib = vm.runInNewContext(isNumericSrc + sortSrc + '; sort;');

const ctx = {
  $j: function() {
    return {on() {}, each() {}, ready() {}, show() {}, bootstrapTable() {}, modal() {}};
  },
  console: console,
  document: {getElementById: () => ({addEventListener() {}})},
  window: {},
};
vm.createContext(ctx);
vm.runInContext(fs.readFileSync(jsFile, 'utf8'), ctx);

// What bootstrap-table does with the data-sorter named on the column header:
// that function when there is one, its own comparison otherwise.
const header = fs.readFileSync(phpFile, 'utf8').match(/<th[^>]*data-field="camera\.ip"[^>]*>/)[0];
const named = header.match(/data-sorter="([^"]+)"/);
function sortColumn(values, order) {
  const sorter = named ? ctx[named[1]] : undefined;
  return values.slice().sort(function(a, b) {
    const value = typeof sorter === 'function' ? sorter(a, b) : undefined;
    return value !== undefined ? order * value : lib(a, b, order, {}, 0, 0);
  });
}

test('the IP Address column names a sorter', () => {
  assert.ok(named, header);
  assert.strictEqual(typeof ctx[named[1]], 'function');
});

test('addresses sort by their numbers, not as text', () => {
  const ips = ['192.168.1.100', '192.168.1.9', '192.168.1.20', '10.0.0.5', '192.168.1.3'];
  assert.deepStrictEqual(sortColumn(ips, 1),
      ['10.0.0.5', '192.168.1.3', '192.168.1.9', '192.168.1.20', '192.168.1.100']);
  assert.deepStrictEqual(sortColumn(ips, -1),
      ['192.168.1.100', '192.168.1.20', '192.168.1.9', '192.168.1.3', '10.0.0.5']);
});

test('empty cells, host names and IPv6 addresses still sort', () => {
  const values = ['cam2.local', '', '192.168.1.9', 'cam10.local', 'fe80::2', undefined, null];
  const sorted = sortColumn(values, 1);
  assert.strictEqual(sorted.length, values.length);
  assert.ok(sorted.indexOf('cam2.local') < sorted.indexOf('cam10.local'));
  assert.strictEqual(sortColumn(['b', 'a'], 1)[0], 'a');
  assert.strictEqual(sortColumn(['10.0.0.1', '10.0.0.1'], 1).length, 2);
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
