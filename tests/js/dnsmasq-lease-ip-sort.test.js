'use strict';

// The DNSMasq leases table renders each IP as an <input value="...">. The
// shared markup sorter reads only text content, which is empty for an input, so
// every cell compared equal and clicking the IP header did not reorder the
// leases. Even with the value read, an address is not a number or plain text:
// 192.168.1.9 has to come before 192.168.1.10. The column has a sorter that
// reads the input value and compares the digits numerically.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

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

// Not a sanitiser and not shipped. For these fixtures it only needs the text a
// browser sees inside a cell, which for an input is nothing.
class StandInParser {
  parseFromString(html) {
    return {body: {textContent: html.replace(/<[^>]*>/g, '')}};
  }
}

// table-helpers.js registers the shared markup sorter as the default, so it is
// the comparison this table used before the IP column named its own.
const columnDefaults = {};
const ctx = {
  $j: function() {
    return {ready() {}, on() {}, each() {}, show() {}, bootstrapTable() {}, modal() {}};
  },
  jQuery: {fn: {bootstrapTable: {columnDefaults: columnDefaults}}},
  DOMParser: StandInParser,
  console: console,
  document: {addEventListener() {}},
  window: {},
};
vm.createContext(ctx);
vm.runInContext(
    fs.readFileSync(path.join(__dirname, '../../web/js/table-helpers.js'), 'utf8'), ctx);
vm.runInContext(
    fs.readFileSync(path.join(__dirname,
        '../../web/skins/classic/views/js/options.js'), 'utf8'), ctx);

const phpFile = path.join(__dirname, '../../web/skins/classic/views/_options_dnsmasq.php');
const header = fs.readFileSync(phpFile, 'utf8').match(/<th[^>]*data-field="ip"[^>]*>/)[0];
const named = header.match(/data-sorter="([^"]+)"/);

// What bootstrap-table does with the data-sorter named on the column header:
// that function when there is one, the default (markup text) sorter otherwise,
// and the library's own comparison when the sorter has no answer.
function sortColumn(values, order) {
  const sorter = named ? ctx[named[1]] : columnDefaults.sorter;
  return values.slice().sort(function(a, b) {
    const value = typeof sorter === 'function' ? sorter(a, b) : undefined;
    return value !== undefined ? order * value : lib(a, b, order, {}, 0, 0);
  });
}

const leaseCell = (ip) => '<input type="text" pattern="\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}" ' +
    'name="config[dhcp-host][00:11:22:33:44:55]" value="' + ip + '"/>';
const addressOf = (cell) => cell.match(/value="([^"]*)"/)[1];

test('the IP Address column names a sorter', () => {
  assert.ok(named, header);
  assert.strictEqual(typeof ctx[named[1]], 'function');
});

test('lease inputs sort by the address value, not the markup text', () => {
  const cells = ['192.168.1.100', '192.168.1.9', '192.168.1.20', '10.0.0.5', '192.168.1.3']
      .map(leaseCell);
  assert.deepStrictEqual(sortColumn(cells, 1).map(addressOf),
      ['10.0.0.5', '192.168.1.3', '192.168.1.9', '192.168.1.20', '192.168.1.100']);
  assert.deepStrictEqual(sortColumn(cells, -1).map(addressOf),
      ['192.168.1.100', '192.168.1.20', '192.168.1.9', '192.168.1.3', '10.0.0.5']);
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
