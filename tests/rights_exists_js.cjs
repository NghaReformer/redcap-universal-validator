/*
 * rights_exists_js.cjs - what the page does with an @UVEXISTS answer, on the DOM stub (no browser).
 *
 * Uses the stub of exists_dom_js.cjs (everything above its first test block).
 * With UV_MATRIX=<file> each check becomes a row of matrix.csv.
 *
 * Run:  node tests/rights_exists_js.cjs
 */
'use strict';
const fs = require('fs'), path = require('path');
const src = fs.readFileSync(path.join(__dirname, 'exists_dom_js.cjs'), 'utf8');
const stubCode = src.slice(0, src.indexOf('// ---- 0)')).replace("'use strict';", '');
const run = new Function('require', '__dirname', 'process', stubCode + `
const out = [];
const t = (name, person, surface, want, got) => out.push([name, person, surface, String(want), String(got)]);
const state = (m) => /Found/.test(m.innerHTML) && m.style.display !== 'none' ? 'found' : /not saved/.test(m.innerHTML) ? 'not found' : /Could not check/.test(m.innerHTML) ? 'could not check' : /checking/.test(m.innerHTML) ? 'checking' : 'nothing';
// The message says "record it there first". The person does so in another tab and comes back.
for (const [how, wait, act] of [
  ['leaves the field again at once', 0, (f) => { f.fire('focus'); f.fire('blur'); }],
  ['leaves the field again after a minute', 60000, (f) => { f.fire('focus'); f.fire('blur'); }],
  ['clears the field and types the value again after a minute', 60000, (f) => { f.value = ''; f.fire('input'); f.fire('change'); f.value = 'SP-9'; f.fire('input'); f.fire('change'); f.fire('blur'); }],
]) {
  const x = one('SP-9', { blockSave: 'hard' });
  x.stub.next = { state: 'not-found' };
  const env = boot([x.spec], x.cfg, x.stub), msg = xMsg(env, 'spec');
  t('not found, then recorded in another tab: first the page says', 'P5', 'page', 'not found', state(msg));
  x.stub.next = { state: 'found', record: '4' };          // it is saved now
  clockShift += wait;
  act(x.spec); flush();
  if (wait) {   // a found answer grows old after 30 seconds; this one should too
    t('not found, then recorded in another tab: the person ' + how, 'P5', 'page', 'found', state(msg));
    t('not found, then recorded in another tab: the person ' + how + ': the save', 'P5', 'save', true, saved(env));
  }
}
// A failure never holds the save. (No answer at all, and the 1.5 seconds: tests/lookup_save_hold_dom_js.cjs, part 3.)
for (const [name, reply] of [['the request fails', 'ERROR'], ['the limit of 120 is reached', { state: 'unknown', why: 'too many checks in the last minute', throttled: true }], ['the person may not open the form looked in', { state: 'unknown', why: 'you do not have access to every form this lookup reads' }], ['an answer nobody knows', { hello: 1 }]]) {
  const x = one('SP-9', { blockSave: 'hard' });
  x.stub.next = reply;
  const env = boot([x.spec], x.cfg, x.stub);
  t(name + ': the save goes through with "blockSave":"hard"', name.indexOf('may not') > 0 ? 'P11' : 'P5', 'save', true, saved(env));
}
global.setTimeout = realSetTimeout; global.clearTimeout = realClearTimeout; console.error = realConsoleError;
return out;`);
const rows = run(require, __dirname, process);
let bad = 0;
for (const [name, person, surface, want, got] of rows) {
  if (want !== got) { bad++; console.log(`FAIL [${person} ${surface}] ${name}\n     expected ${want}\n     got      ${got}`); }
  if (process.env.UV_MATRIX) {
    const q = (s) => '"' + String(s).replace(/"/g, '""') + '"';
    fs.appendFileSync(process.env.UV_MATRIX, [name, person, surface, want, got, want === got ? 'pass' : 'fail', 'tests/rights_exists_js.cjs'].map(q).join(',') + '\n');
  }
}
console.log(`${rows.length - bad} passed, ${bad} failed`);
process.exit(bad ? 1 : 0);
