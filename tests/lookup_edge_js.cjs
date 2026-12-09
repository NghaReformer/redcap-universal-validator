/*
 * lookup_edge_js.cjs - the page's lookup keys against the server's, on
 * hostile values.
 *
 * tests/lookup_edge_fixture.json holds 600 and more values made of space,
 * no-break space, NUL, vertical tab, invisible characters (zero width space,
 * byte order mark, line separator, soft hyphen), letters with and without
 * accents, the Kelvin sign, dotted I, digits of other scripts, emoji and
 * long runs of zeros, each with the trim and the four keys the server gives
 * it (Logic::lookupTrim, Logic::lookupKey under [fold, text], [exact, text],
 * [fold, point] and [exact, comma]). php tests/lookup_edge_php.php
 * --write-fixture writes it and checks the server against it; this file
 * checks QRID_lookupTrim and QRID_lookupKey (js/engine.js) against the
 * same rows, so the page and the server key every value alike.
 *
 * Run:  node tests/lookup_edge_js.cjs
 */
'use strict';
const fs = require('fs');
const path = require('path');

global.window = {};
global.document = {
  addEventListener() {},
  getElementsByName() { return []; },
  createElement() { return { style: {}, setAttribute() {}, appendChild() {}, insertBefore() {} }; },
  readyState: 'complete',
  body: { addEventListener() {} },
};
require(path.join(__dirname, '..', 'js', 'engine.js'));

const L = global.window.INSPIREUniversalValidator && global.window.INSPIREUniversalValidator.lookupLogic;
if (!L || typeof L.key !== 'function' || typeof L.trim !== 'function') {
  console.error('engine.js did not expose INSPIREUniversalValidator.lookupLogic');
  process.exit(1);
}

let n = 0;
let fail = 0;
function check(label, cond) {
  n++;
  if (!cond) { fail++; console.error('FAIL: ' + label); }
}

const fx = JSON.parse(fs.readFileSync(path.join(__dirname, 'lookup_edge_fixture.json'), 'utf8'));
const rows = Array.isArray(fx.values) ? fx.values : [];
check('the fixture holds at least 600 values (' + rows.length + ')', rows.length >= 600);

const ways = [[true, null], [false, null], [true, 'point'], [false, 'comma']];
let bad = 0;
for (const row of rows) {
  const t = L.trim(row.in);
  if (t !== row.trim) {
    if (bad++ < 10) check('trim ' + JSON.stringify(row.in) + ' = ' + JSON.stringify(row.trim) + ', got ' + JSON.stringify(t), false);
    continue;
  }
  ways.forEach(function (w, i) {
    const k = L.key(row.in, w[0], w[1]);
    if (k !== row.keys[i] && bad++ < 10) {
      check('key ' + JSON.stringify([row.in, w[0], w[1]]) + ' = ' + JSON.stringify(row.keys[i]) + ', got ' + JSON.stringify(k), false);
    }
  });
}
check('every value has the server\'s trim and keys (' + bad + ' differ)', bad === 0);

// The same properties the server suite checks, on the page's side.
check('a value ending in a zero width space keeps it', L.key('A1​', true, null) !== L.key('A1', true, null));
check('a byte order mark is part of a value', L.trim('﻿A1') === '﻿A1');
check('letter case folds A to Z only', L.key('É', true, null) !== L.key('é', true, null)
  && L.key('K', true, null) !== L.key('k', true, null) && L.key('ABC', true, null) === L.key('abc', true, null));
check('a full-width 7 is text, not a number', L.key('７', true, 'point') === '=７');

// A timing ratio, not a wall-clock limit: a key of 400,000 characters of
// space around a word costs no more than 40 times 1,000 short keys.
function best(f) { let b = Infinity; for (let r = 0; r < 3; r++) { const t = process.hrtime.bigint(); f(); b = Math.min(b, Number(process.hrtime.bigint() - t)); } return b / 1e6; }
const long = ' \t '.repeat(100000) + 'A1' + '  '.repeat(100000);
const tl = best(function () { L.key(long, true, 'point'); });
const ts = best(function () { for (let i = 0; i < 1000; i++) L.key('  A1  ', true, 'point'); });
check('a key of 400,000 characters of space costs no more than 40 times 1,000 short keys (' + tl.toFixed(2) + ' ms against ' + ts.toFixed(2) + ' ms)',
  tl <= 40 * ts + 2);

console.log('lookup_edge_js: ' + n + ' checks, ' + fail + ' failure(s)');
process.exit(fail ? 1 : 0);
