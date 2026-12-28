'use strict';

// After sorting the events list by another column, the event links and the
// address bar must carry the new sort. filterQuery comes from the Filter and
// already holds the sort the page was loaded with. event.php's parseSort()
// gives filter[Query][sort_field] precedence over the top-level sort_field, so
// appending sortQuery without updating filterQuery leaves the old sort in
// charge when the event view reloads or steps to the previous/next event.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    path.join(__dirname, '../../web/skins/classic/views/js/events.js'), 'utf8');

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

function queryParam(url, name) {
  return new URLSearchParams(url.replace(/^[^?]*\?/, '').replace(/&amp;/g, '&')).get(name);
}

// Runs initPage() against a page loaded with the given sort, records the
// history URL and the sort handler, and lets a row be double-clicked.
function createEnv(options) {
  const handlers = {};
  const navigations = [];
  const captureListeners = [];
  const historyUrls = [];
  const tableEl = {
    addEventListener(type, fn, capture) {
      if (type === 'dblclick' && capture === true) captureListeners.push(fn);
    },
  };
  const table = {
    0: tableEl,
    bootstrapTable() {
      return table;
    },
    on(events, fn) {
      events.split(/\s+/).forEach((name) => {
        if (name) handlers[name] = fn;
      });
      return table;
    },
    find() {
      return {addClass() {}};
    },
    show() {},
  };
  const any = new Proxy(function() {}, {
    get(target, prop) {
      if (prop === 'length') return 0;
      if (prop === Symbol.toPrimitive) return () => '';
      return any;
    },
    apply() {
      return any;
    },
  });

  function dblclick(clicked, row) {
    captureListeners.forEach((fn) => fn({target: clicked}));
    handlers['dbl-click-row.bs.table']({target: tableEl}, row, {}, 'Name');
  }
  const element = () => ({closest: () => null});

  const $j = function(sel) {
    if (sel === '#eventTable') return table;
    return any;
  };
  $j.each = (arr, fn) => {
    if (arr) arr.forEach((value, index) => fn(index, value));
    return arr;
  };
  $j.map = (arr, fn) => (arr || []).map(fn);

  const ctx = {
    $j,
    document: {referrer: '', getElementById: () => any, addEventListener: () => {}},
    window: {
      location: {
        search: '',
        assign: (url) => navigations.push(url),
      },
      addEventListener: () => {},
    },
    history: {
      replaceState: (state, title, url) => historyUrls.push(url),
      pushState: (state, title, url) => historyUrls.push(url),
    },
    URLSearchParams,
    encodeURIComponent,
    // Strip until nothing changes, so no tag is left behind
    strip_html: (s) => {
      let text = String(s);
      let previous;
      do {
        previous = text;
        text = text.replace(/<[^>]*>/g, '');
      } while (text !== previous);
      return text;
    },
    console: {log: () => {}},
    icons: {},
    WEB_LIST_THUMBS: true,
    navbar_type: 'left',
    filterQuery: options.filterQuery,
    sortQuery: options.sortQuery,
    initThumbAnimation: () => {},
    getCookie: () => '',
    setCookie: () => {},
    isMobile: () => true,
    canView: {Events: true},
    canEdit: {Events: true},
    yesString: 'Yes',
    archivedString: 'Archived',
    emailedString: 'Emailed',
    ZM_DATETIME_FORMAT_PATTERN: '',
  };
  vm.createContext(ctx);
  vm.runInContext(src + '\n;this.initPage = initPage;', ctx);
  ctx.initPage();
  return {ctx, handlers, navigations, historyUrls, dblclick, element};
}

const oldSort = '&sort_field=StartDateTime&sort_asc=1';
const oldFilterQuery =
    '&filter%5BQuery%5D%5Bsort_asc%5D=1' +
    '&filter%5BQuery%5D%5Bsort_field%5D=StartDateTime';

console.log('Testing sort URLs in web/skins/classic/views/js/events.js:');

test('the address bar keeps the new sort after a column click', () => {
  const env = createEnv({filterQuery: oldFilterQuery, sortQuery: oldSort});
  env.handlers['sort.bs.table']({}, 'Id', 'desc');

  const url = env.historyUrls[env.historyUrls.length - 1];
  assert.strictEqual(queryParam(url, 'sort_field'), 'Id',
      'the URL must carry the sort the table now shows');
  assert.strictEqual(queryParam(url, 'sort_asc'), '0');
  assert.strictEqual(queryParam(url, 'filter[Query][sort_field]'), 'Id',
      'the Filter sort must agree, or it wins when the page reloads');
  assert.strictEqual(queryParam(url, 'filter[Query][sort_asc]'), '0');
});

test('the event row link carries only the new sort', () => {
  const env = createEnv({filterQuery: oldFilterQuery, sortQuery: oldSort});
  env.handlers['sort.bs.table']({}, 'Id', 'desc');

  const row = {
    Id: 42, Archived: 'No', Emailed: 'No', Name: 'Event 42', Monitor: 'Front',
    Cause: 'Motion', Notes: '', Frames: 10, AlarmFrames: 2, MaxScore: 10,
    DiskSpace: '1MB', Storage: 'Default', Length: 5,
  };
  const href = env.ctx.processRows([row])[0].Id.match(/href="([^"]+)"/)[1]
      .replace(/&amp;/g, '&');

  assert.strictEqual(queryParam(href, 'filter[Query][sort_field]'), 'Id',
      'the old filter sort must not override the clicked one on the event view');
  assert.strictEqual(queryParam(href, 'filter[Query][sort_asc]'), '0');
  assert.strictEqual(queryParam(href, 'sort_field'), 'Id');
  assert.strictEqual(queryParam(href, 'sort_asc'), '0');
});

test('double-clicking a row after a sort opens the new sort', () => {
  const env = createEnv({filterQuery: oldFilterQuery, sortQuery: oldSort});
  env.handlers['sort.bs.table']({}, 'Id', 'desc');

  env.dblclick(env.element(),
      {Id: '<a href="?view=event&amp;eid=42&amp;page=1">42</a>', Name: 'Event 42'});

  assert.strictEqual(env.navigations.length, 1);
  const url = env.navigations[0];
  assert.strictEqual(queryParam(url, 'filter[Query][sort_field]'), 'Id');
  assert.strictEqual(queryParam(url, 'filter[Query][sort_asc]'), '0');
  assert.strictEqual(queryParam(url, 'sort_field'), 'Id');
  assert.strictEqual(queryParam(url, 'sort_asc'), '0');
});

console.log('');
console.log(passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
