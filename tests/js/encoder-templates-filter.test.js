'use strict';

// The Encoder Templates "Filter By Encoder" control hid rows in the DOM only.
// bootstrap-table cached the rows at init and rebuilt them from that cache on
// the next sort or column toggle, so the hidden rows came back while the filter
// still showed the chosen encoder. The filter has to go through the table so
// every rebuild keeps it.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(process.env.ENCODER_TEMPLATES_JS ||
    path.join(__dirname, '../../web/skins/classic/views/js/options-encoder-templates.js'), 'utf8');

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

// Stand-in for bootstrap-table: it renders rows from its cached data and only
// keeps a row in view when the active filter matches. render() is what a sort
// or a column toggle does, and it discards any display:none left in the DOM.
function load() {
  const state = {
    rows: [
      {id: 1, encoder: 'libx264', visible: true},
      {id: 2, encoder: 'libx265', visible: true},
      {id: 3, encoder: 'libx264', visible: true},
      {id: 4, encoder: 'h264_nvenc', visible: true},
    ],
    filter: '',
    handlers: {},
    initFn: null,
  };
  const table = {
    filterColumns: null,
    bootstrapTable(action, arg) {
      if (action === 'filterBy') {
        table.filterColumns = arg;
        render();
      }
      return table;
    },
  };
  function render() {
    const filter = table.filterColumns;
    for (const row of state.rows) {
      if (!filter || !Object.keys(filter).length) {
        row.visible = true;
      } else {
        row.visible = Object.entries(filter).every(([key, value]) => {
          return key === '_data.encoder' ? row.encoder === value : true;
        });
      }
    }
  }
  function wrap(selector, element) {
    const wrapper = {
      length: 1,
      val(value) {
        if (value === undefined) return state.filter;
        state.filter = value;
        return wrapper;
      },
      on(event, a, b) {
        const fn = typeof a === 'function' ? a : b;
        const key = typeof a === 'function' ? selector + ' ' + event : a + ' ' + event;
        state.handlers[key] = fn;
        return wrapper;
      },
      each(callback) {
        state.rows.forEach((row) => callback.call(row));
        return wrapper;
      },
      toggle(value) {
        if (element) element.visible = !!value;
        return wrapper;
      },
      data(key) {
        return element ? element[key] : undefined;
      },
      bootstrapTable(action, arg) {
        return table.bootstrapTable(action, arg);
      },
      html() {
        return wrapper;
      },
      text() {
        return wrapper;
      },
      hide() {
        return wrapper;
      },
      show() {
        return wrapper;
      },
      prop() {
        return wrapper;
      },
      off() {
        return wrapper;
      },
      modal() {
        return wrapper;
      },
      closest() {
        return wrapper;
      },
    };
    if (selector === '#contentTable') wrapper.bootstrapTable = (a, b) => table.bootstrapTable(a, b);
    return wrapper;
  }
  function $j(selector) {
    if (state.rows.includes(selector)) return wrap(selector, selector);
    return wrap(selector);
  }
  const sandbox = {
    $j,
    thisUrl: 'index.php',
    Servers: {1: {urlToApi: () => 'http://zm/api'}},
    serverId: 1,
    ZM_EncoderTemplates: {parseParams: () => [], lint: () => []},
    logAjaxFail() {},
    window: {
      addEventListener(event, fn) {
        if (event === 'DOMContentLoaded') state.initFn = fn;
      },
      ZM_ENCODER_TEMPLATES: {},
    },
    location: {reload() {}},
    console,
  };
  vm.createContext(sandbox);
  vm.runInContext(src, sandbox, {filename: 'options-encoder-templates.js'});
  state.initFn();
  state.render = render;
  state.table = table;
  return state;
}

function chooseEncoder(state, encoder) {
  state.filter = encoder;
  state.handlers['#encoderFilter change']();
}

test('filtering by encoder leaves only that encoder visible after a sort', () => {
  const state = load();
  chooseEncoder(state, 'libx264');
  state.render();
  assert.deepStrictEqual(
      state.rows.filter((r) => r.visible).map((r) => r.id), [1, 3]);
});

test('a column toggle keeps the filtered rows filtered', () => {
  const state = load();
  chooseEncoder(state, 'libx264');
  state.render();
  state.render();
  assert.deepStrictEqual(
      state.rows.filter((r) => r.visible).map((r) => r.id), [1, 3]);
});

test('clearing the filter shows every row again', () => {
  const state = load();
  chooseEncoder(state, 'libx264');
  state.render();
  chooseEncoder(state, '');
  state.render();
  assert.deepStrictEqual(
      state.rows.filter((r) => r.visible).map((r) => r.id), [1, 2, 3, 4]);
});

console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
