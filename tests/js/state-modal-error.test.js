'use strict';

// stateStuff() posts a run state change and reloads the console on success.
// A refused change (for example a reserved name such as "start") renders the
// error in the console page that the request returns, but stateStuff() used to
// reload instead, dropping the message. It must show that error in the modal
// and keep the modal open, and still reload after a successful change.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(process.env.SKIN_JS ||
    path.join(__dirname, '../../web/skins/classic/js/skin.js'), 'utf8');
const match = src.match(/function stateStuff\(action, runState, newState\) \{[\s\S]*?\n\}\n/);
assert.ok(match, 'stateStuff() not found in skin.js');

const classes = {pleasewait: new Set(), stateError: new Set(['hidden'])};
const text = {};
let reloaded = false;
let doneCb = null;

function $j(sel) {
  const id = sel.replace(/^#/, '');
  const set = classes[id] || (classes[id] = new Set());
  const el = {
    addClass(c) {
      set.add(c); return el;
    },
    removeClass(c) {
      set.delete(c); return el;
    },
    toggleClass(c) {
 set.has(c) ? set.delete(c) : set.add(c); return el;
    },
    text(v) {
      if (arguments.length) {
        text[id] = v; return el;
      }
      return text[id];
    },
  };
  return el;
}
$j.ajax = function() {
  const p = {
    done(cb) {
      doneCb = cb; return p;
    },
    fail() {
      return p;
    },
  };
  return p;
};

class DOMParser {
  parseFromString(html) {
    const m = String(html).match(/<div id="error">([\s\S]*?)<\/div>/);
    return {
      getElementById(id) {
        return (id === 'error' && m) ? {textContent: m[1]} : null;
      },
    };
  }
}

const sandbox = {
  $j,
  thisUrl: '?',
  DOMParser,
  location: {reload: () => {
    reloaded = true;
  }},
  logAjaxFail: () => {},
};
vm.createContext(sandbox);
vm.runInContext(match[0], sandbox);

sandbox.stateStuff('save', undefined, 'start');
assert.ok(doneCb, 'the response is handled');
doneCb('<html><body><div id="error">A run state cannot be named start</div></body></html>');
assert.strictEqual(text.stateError, 'A run state cannot be named start',
    'the refused save message is shown');
assert.ok(!classes.stateError.has('hidden'), 'the message is visible');
assert.ok(classes.pleasewait.has('hidden'), 'Please wait is hidden again');
assert.ok(!reloaded, 'the page is not reloaded over the message');

reloaded = false;
classes.pleasewait.delete('hidden');
sandbox.stateStuff('save', undefined, 'night');
doneCb('<html><body><div id="content">console</div></body></html>');
assert.ok(reloaded, 'a successful save still reloads the console');

console.log('ok - stateStuff shows a refused run state save instead of reloading');
