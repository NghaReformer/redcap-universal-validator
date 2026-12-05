/* confirm_js.cjs — whether two entries of one value agree (@UVCONFIRM), in the
   browser, against tests/confirm_fixture.json. tests/confirm_php.php runs the
   same fixture through Logic::confirmVerdict, so the two runtimes cannot
   disagree about a pair.
   Run:  node tests/confirm_js.cjs */
'use strict';
global.window = {};
global.document = { addEventListener() {}, getElementsByName() { return []; }, readyState: 'complete',
                    body: { appendChild() {} } };
require('../js/engine.js');
const L = window.INSPIREUniversalValidator.confirmLogic;
const FIX = require('./confirm_fixture.json');

let n = 0, fails = 0;
function check(label, ok) { n++; if (!ok) { fails++; console.log('FAIL: ' + label); } }
function text(v) {
  if (v === null || typeof v !== 'object' || !('repeat' in v)) return v;
  return (v.prefix || '') + String(v.repeat).repeat(v.times) + (v.suffix || '');
}
function codes(list) { const o = Object.create(null); for (const c of list) o[c] = true; return o; }

check('the fixture has cases', FIX.cases.length >= 40);
for (const c of FIX.cases) {
  const got = L.verdict(c.spec, text(c.first), text(c.second), codes(c.codes));
  check('confirmVerdict: ' + c.name + ' (want ' + c.want + ', got ' + got + ')', got === c.want);
}
// a code whose map value is not true is no code: the page builds the map with true only
check('a code mapped to anything but true is no code', L.verdict({}, 'NA', '', { NA: 1 }) === 'missing');
// no codes given: the page's own (none in this harness)
check('no codes given: the page has none here', L.verdict({}, 'NA', '') === 'missing');
// booleans and objects are no value
check('a boolean first is blank', L.verdict({}, true, '', {}) === 'none');
check('an object second is blank', L.verdict({}, 'x', { a: 1 }, {}) === 'missing');
// the key keeps the three forms apart
check('a digits key never equals a text key', L.key({ digits: true }, '12') !== L.key({}, '12'));
check('a number key never equals a text key', L.key({ mark: 'point' }, '12') !== L.key({}, '12'));

// the trim walks each end once: a long run of spaces costs one pass
const t0 = Date.now();
const r = L.verdict({}, ' \t'.repeat(200000) + 'x' + '\n '.repeat(200000), 'x', {});
check('400,000 characters of spaces around a word are compared in under 250 ms (took ' + (Date.now() - t0) + ' ms)',
      r === 'match' && Date.now() - t0 < 250);

console.log('confirm_js: ' + n + ' checks, ' + fails + ' failure(s)');
process.exit(fails ? 1 : 0);
