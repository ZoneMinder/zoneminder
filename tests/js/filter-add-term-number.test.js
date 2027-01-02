'use strict';

// Adding a filter term clones the last row and clears its value. DiskPercent
// terms render a number input, which the text-only clear left with the old
// value, so the new term started out matching the previous percentage.

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(
    process.argv[2] || path.join(__dirname, '../../web/skins/classic/views/js/filter.js'),
    'utf8');
const fn = src.match(/function addTerm\( element \) \{[\s\S]*?\n\}\n/);
assert.ok(fn, 'addTerm() not found in filter.js');

function makeRow(inputs) {
  const row = {
    0: {querySelectorAll: () => []},
    inputs,
    find(selector) {
      const types = selector.split(',')
          .map((part) => part.trim().match(/^input\[type="([^"]+)"\]$/))
          .filter(Boolean)
          .map((match) => match[1]);
      return {
        chosen() {
          return this;
        },
        val(value) {
          if (value !== undefined) {
            row.inputs.forEach((input) => {
              if (types.includes(input.type)) input.value = value;
            });
          }
          return this;
        },
      };
    },
    closest() {
      return row;
    },
    parent() {
      return {children: () => []};
    },
    clone() {
      return makeRow(row.inputs.map((input) => ({type: input.type, value: input.value})));
    },
    insertAfter() {
      return row;
    },
  };
  return row;
}

const original = makeRow([
  {type: 'text', value: 'old text'},
  {type: 'number', value: '95'},
]);
let newRow = null;

const $j = () => original;
const sandbox = {
  $j,
  parseRows() {},
};
vm.createContext(sandbox);
vm.runInContext(fn[0], sandbox);

// Capture the cloned row returned by insertAfter().
original.clone = function() {
  newRow = makeRow(original.inputs.map((input) => ({type: input.type, value: input.value})));
  return newRow;
};

sandbox.addTerm({});

assert.ok(newRow, 'a new row was cloned');
const numberInput = newRow.inputs.find((input) => input.type === 'number');
const textInput = newRow.inputs.find((input) => input.type === 'text');
assert.strictEqual(textInput.value, '', 'text value is cleared');
assert.strictEqual(numberInput.value, '', 'number value is cleared');
assert.strictEqual(original.inputs.find((input) => input.type === 'number').value, '95',
    'the original row keeps its value');

console.log('ok - a cloned DiskPercent filter term starts with no value');
