'use strict';

// A server-rendered bootstrap-table sorts a column on the raw html of its cells.
// makeLink() cells start with <a href="...uid=N">, so the Username, Role and
// Server columns ordered the rows by that id as text instead of by what the cell
// shows. table-helpers.js sets a column sorter that compares the displayed text,
// read with DOMParser. With the jsdom package installed the tests run on its
// DOMParser, which also covers malformed markup. Without it they run on a small
// stand-in that understands only well-formed tags and the entities used below.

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

let JSDOM;
try {
  JSDOM = require('jsdom').JSDOM;
} catch {
  JSDOM = null;
}

// Not a sanitiser and not shipped: it only lets the sorter run without jsdom.
class StandInParser {
  parseFromString(html) {
    const entities = {
      'amp': '&', 'lt': '<', 'gt': '>', 'quot': '"', 'nbsp': '\u00a0',
      '#39': '\'', '#039': '\'',
    };
    let text = '';
    for (let i = 0; i < html.length; i++) {
      if (html[i] === '<' && /[a-z/]/i.test(html[i + 1] || '')) {
        const end = html.indexOf('>', i);
        if (end === -1) break;
        i = end;
      } else if (html[i] === '&' && html.indexOf(';', i) !== -1 &&
          entities[html.slice(i + 1, html.indexOf(';', i))] !== undefined) {
        const end = html.indexOf(';', i);
        text += entities[html.slice(i + 1, end)];
        i = end;
      } else {
        text += html[i];
      }
    }
    return {body: {textContent: text}};
  }
}
const innerParser = JSDOM ? new (new JSDOM('').window.DOMParser)() : new StandInParser();

let parses = 0;
class CountingParser {
  parseFromString(html, type) {
    assert.strictEqual(type, 'text/html');
    parses++;
    return innerParser.parseFromString(html, type);
  }
}

function load(globals) {
  const columnDefaults = {};
  const sandbox = Object.assign({
    jQuery: {fn: {bootstrapTable: {columnDefaults: columnDefaults}}},
    document: {addEventListener() {}},
    console,
  }, globals);
  vm.createContext(sandbox);
  vm.runInContext(
      fs.readFileSync(path.join(__dirname, '../../web/js/table-helpers.js'), 'utf8'),
      sandbox);
  return {sandbox, columnDefaults};
}
const {sandbox, columnDefaults} = load({DOMParser: CountingParser});

// What initSort() does for one column: the column sorter first, the library's
// comparison when the sorter has no answer.
function sortColumn(cells, order) {
  const sorter = columnDefaults.sorter;
  return cells.slice().sort(function(a, b) {
    const value = typeof sorter === 'function' ? sorter(a, b) : undefined;
    if (value !== undefined) return order * value;
    return lib(a, b, order, {}, 0, 0);
  });
}
const link = (href, text) => '<a href="' + href + '">' + text + '</a>';
const user = (uid, name) => link('?view=user&amp;uid=' + uid, name);

test('a sorter is registered as the default for every column', () => {
  assert.strictEqual(typeof columnDefaults.sorter, 'function');
});

test('username links sort by the name, not by the uid in the href', () => {
  const cells = [user(1, 'zed'), user(2, 'alice'), user(3, 'mike')];
  assert.deepStrictEqual(sortColumn(cells, 1), [cells[1], cells[2], cells[0]]);
  assert.deepStrictEqual(sortColumn(cells, -1), [cells[0], cells[2], cells[1]]);
});

test('numbers inside links sort as numbers', () => {
  const cells = [user(1, '12'), user(2, '5'), user(3, '100')];
  assert.deepStrictEqual(sortColumn(cells, 1), [cells[1], cells[0], cells[2]]);
});

test('escaped characters sort as the characters they stand for', () => {
  const cells = [user(1, 'Zoo'), user(2, 'R&amp;D'), user(3, 'Ops')];
  assert.deepStrictEqual(sortColumn(cells, 1), [cells[2], cells[1], cells[0]]);
  assert.strictEqual(sandbox.cellText('<b>a &lt; b &amp; c</b>'), 'a < b & c');
});

test('an empty cell sorts first beside a link', () => {
  const cells = [user(1, 'bob'), '', user(3, 'amy')];
  assert.deepStrictEqual(sortColumn(cells, 1), [cells[1], cells[2], cells[0]]);
});

test('cells without markup are left to the library', () => {
  const sorter = columnDefaults.sorter;
  const plain = [['b', 'a'], [10, 9], ['10', '9'], ['', 'x'], ['&nbsp;', 'x'], [null, 'x'], [undefined, 3]];
  for (const pair of plain) {
    assert.strictEqual(sorter(pair[0], pair[1]), undefined, JSON.stringify(pair));
  }
  assert.deepStrictEqual(sortColumn(['10', '9', '100'], 1), ['9', '10', '100']);
  assert.deepStrictEqual(sortColumn(['b', 'C', 'a'], 1), ['a', 'b', 'C']);
});

test('each value is parsed once however often it is compared', () => {
  const cells = [];
  for (let i = 0; i < 200; i++) cells.push(user(i, 'name' + ((i * 37) % 200)));
  parses = 0;
  sortColumn(cells, 1);
  sortColumn(cells, -1);
  assert.strictEqual(parses, 200);
});

test('the cache is bounded: the oldest value is parsed again after 10000 others', () => {
  const first = user(0, 'first');
  sandbox.cellText(first);
  parses = 0;
  sandbox.cellText(first);
  assert.strictEqual(parses, 0);
  for (let i = 1; i <= 10000; i++) sandbox.cellText(user(i, 'n' + i));
  parses = 0;
  sandbox.cellText(first);
  assert.strictEqual(parses, 1);
});

test('cells without markup are never parsed', () => {
  assert.strictEqual(typeof columnDefaults.sorter, 'function');
  parses = 0;
  sortColumn(['b', 'C', 'a', '10', '9', '', '&amp;'], 1);
  assert.strictEqual(parses, 0);
});

test('without DOMParser a cell with markup is left to the library', () => {
  const plain = load({});
  assert.strictEqual(plain.columnDefaults.sorter(user(1, 'zed'), user(2, 'alice')), undefined);
});

if (JSDOM) {
  test('malformed and nested tags give the text a browser shows', () => {
    const cases = [
      ['<scr<script>ipt>alert(1)</scr</script>ipt>', 'ipt>alert(1)ipt>'],
      ['<scr<script>ipt>x', 'ipt>x'],
      ['<<b>b</b>>', '<b>'],
      ['<a title="a>b">t</a>', 't'],
      ['<img src=x onerror=alert(1)>z', 'z'],
      ['x <y', 'x'],
      ['<script>alert(1)</script>s', 's'],
      ['<b>&#60;i&#62;</b>', '<i>'],
      ['&amp;lt;b&amp;gt;<i>', '&lt;b&gt;'],
      ['<a href="?view=user&amp;uid=3">R&amp;D&nbsp;x</a>', 'R&D x'],
    ];
    for (const [markup, text] of cases) {
      assert.strictEqual(sandbox.cellText(markup), text, markup);
    }
  });

  test('a cell made of malformed tags sorts by what it shows', () => {
    const cells = ['<a title="a>b">c</a>', 'bz', '<scr<script>ipt>b'];
    assert.deepStrictEqual(sortColumn(cells, 1), [cells[1], cells[0], cells[2]]);
  });
} else {
  console.log('  skipped the malformed markup tests: jsdom is not installed');
}

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
