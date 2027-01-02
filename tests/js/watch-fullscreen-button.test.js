'use strict';

// The Watch page's fullscreen button kept its "exit fullscreen" icon and title
// after the browser left fullscreen itself (for example with Escape). The next
// click then ran closeFullscreen() instead of entering fullscreen again.

const assert = require('assert');
const {loadWatch, runner} = require('./watch-sandbox');
const {test, done} = runner();

function setup() {
  const listeners = {};
  const content = {id: 'content'};
  const button = {
    firstElementChild: {innerHTML: 'fullscreen'},
    attrs: {},
    setAttribute(name, value) {
      this.attrs[name] = value;
    },
  };
  const doc = {
    fullscreenElement: null,
    getElementById(id) {
      if (id === 'fullscreenBtn') return button;
      if (id === 'content') return content;
      return null;
    },
    querySelector: () => null,
    querySelectorAll: () => [],
    addEventListener(type, fn) {
      (listeners[type] = listeners[type] || []).push(fn);
    },
    createElement: () => ({}),
  };
  const g = loadWatch({
    document: doc,
    openFullscreen(el) {
      doc.fullscreenElement = el;
    },
    closeFullscreen() {
      doc.fullscreenElement = null;
    },
    translate: {'Exit Fullscreen': 'Exit Fullscreen', 'Fullscreen': 'Fullscreen'},
  });
  return {g, doc, button, content, listeners};
}

console.log('watch.js fullscreen button state');

test('leaving fullscreen with Escape restores the button', () => {
  const {g, doc, button, listeners} = setup();
  g.watchFullscreen();
  assert.strictEqual(button.firstElementChild.innerHTML, 'fullscreen_exit');
  assert.strictEqual(button.attrs.title, 'Exit Fullscreen');

  doc.fullscreenElement = null;
  (listeners.fullscreenchange || []).forEach((fn) => fn({}));

  assert.strictEqual(button.firstElementChild.innerHTML, 'fullscreen',
      'button should show the enter fullscreen icon again');
  assert.strictEqual(button.attrs.title, 'Fullscreen',
      'button title should say Fullscreen again');
});

test('the next click enters fullscreen after leaving it', () => {
  const {g, doc, button, content, listeners} = setup();
  g.watchFullscreen();
  doc.fullscreenElement = null;
  (listeners.fullscreenchange || []).forEach((fn) => fn({}));
  g.watchFullscreen();
  assert.strictEqual(doc.fullscreenElement, content);
  assert.strictEqual(button.firstElementChild.innerHTML, 'fullscreen_exit');
});

done();
