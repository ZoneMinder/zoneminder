'use strict';

// The console monitors dot warns when a monitor is analysing but gets no
// analysis frames. The status query sends AnalysisFPS as a decimal string
// ('0.00'), which is truthy in JavaScript, so the old !row.AnalysisFPS check
// never fired and the row looked healthy.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const file = process.argv[2] ||
    path.join(__dirname, '../../web/skins/classic/views/js/console.js');
const src = fs.readFileSync(file, 'utf8');

const stub = {
  bootstrapTable() {
    return stub;
  },
  on() {
    return stub;
  },
  ready() {},
  show() {},
  sortable() {},
  find() {
    return {each() {}};
  },
  attr() {
    return stub;
  },
  parent() {
    return stub;
  },
  length: 0,
};

function makeElement(tag) {
  const name = tag.replace(/[<>]/g, '');
  const classes = [];
  const attrs = {};
  let content = '';
  return {
    addClass(className) {
      classes.push(className); return this;
    },
    attr(key, value) {
      attrs[key] = value; return this;
    },
    text(value) {
      if (value === undefined) return content;
      content = String(value);
      return this;
    },
    prop(propName) {
      if (propName !== 'outerHTML') return undefined;
      const classAttr = classes.length ? ' class="' + classes.join(' ') + '"' : '';
      const attrHtml = Object.keys(attrs)
          .map((key) => ' ' + key + '="' + attrs[key] + '"').join('');
      return '<' + name + classAttr + attrHtml + '>' + content + '</' + name + '>';
    },
  };
}

const $j = (arg) => (typeof arg === 'string' ? makeElement(arg) : stub);
$j.each = (rows, fn) => {
  rows.forEach((row, index) => fn(index, row));
};

function row(overrides) {
  const base = {
    Id: 1,
    Name: 'Camera',
    Deleted: false,
    Type: 'Ffmpeg',
    Status: 'Running',
    Capturing: 'Always',
    CaptureFPS: '5.00',
    AnalysisFPS: '5.00',
    Analysing: 'Always',
    ONVIF_Event_Listener: 0,
    Recording: 'None',
    UpdatedOn: new Date().toISOString(),
    Source: 'rtsp://example',
    Width: 640,
    Height: 480,
    ZoneCount: 1,
    Groups: '',
    TotalEvents: 0,
    TotalEventDiskSpace: '0 B',
    HourEvents: 0,
    HourEventDiskSpace: '0 B',
    DayEvents: 0,
    DayEventDiskSpace: '0 B',
    WeekEvents: 0,
    WeekEventDiskSpace: '0 B',
    MonthEvents: 0,
    MonthEventDiskSpace: '0 B',
    ArchivedEvents: 0,
    ArchivedEventDiskSpace: '0 B',
  };
  return Object.assign(base, overrides);
}

const sandbox = {
  $j,
  document: {forms: {}},
  window: {},
  getCookie: () => 'x',
  consoleRefreshTimeout: 0,
  showDonatePopup: false,
  icons: {},
  setInterval() {},
  console,
  canView: {Stream: true, Events: false, Monitors: false},
  canEdit: {Monitors: false},
  server_utc_offset: -new Date().getTimezoneOffset() * 60,
};
vm.createContext(sandbox);
vm.runInContext(src, sandbox);

const noAnalysis = sandbox.processRows([row({AnalysisFPS: '0.00'})])[0];
assert.strictEqual(noAnalysis._Source_class, 'warnText',
    'a monitor analysing with 0.00 analysis fps should warn');
assert.ok(noAnalysis.Name.includes('title="No analysis FPS"'),
    'the warning reason should be shown: ' + noAnalysis.Name);

const noAnalysisNumeric = sandbox.processRows([row({AnalysisFPS: 0})])[0];
assert.strictEqual(noAnalysisNumeric._Source_class, 'warnText',
    'numeric 0 analysis fps should warn too');

const healthy = sandbox.processRows([row({AnalysisFPS: '5.00'})])[0];
assert.strictEqual(healthy._Source_class, 'infoText',
    'a monitor with analysis fps should stay healthy');

console.log('ok console warns when analysis fps is 0.00');
