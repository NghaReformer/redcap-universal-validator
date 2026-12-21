/* rights_delta_defects_js.cjs <tags.json>: one check per browser-side defect of @UVDELTA
   found by the tag test of 2026-12-12. Every line printed as FAIL is a defect still open.
   tags.json comes from: php tests/rights_delta_tags.php tags.json
   (DELTA-4 and DELTA-5 have their page checks in rights_delta_js.cjs.) */
'use strict';
const fs = require('fs'); const { boot, notes } = require('./rights_delta_driver.cjs');
const A = JSON.parse(fs.readFileSync(process.argv[2], 'utf8')); let n = 0, fail = 0;
const plain = (c) => c.innerHTML.replace(/<[^>]+>/g, '').replace(/&#10007;/g, '✗').replace(/&#9888;/g, '⚠').trim();
function shown(name) {
  const a = A[name]; const env = boot(Object.fromEntries(Object.keys(a.types).map((f) => [f, 1])), a.cfg);
  for (const f of Object.keys(a.types)) if (a.row[f] !== undefined) env.els[f].value = a.row[f];
  for (const f of Object.keys(a.types)) for (const t of ['change', 'blur']) env.els[f].fire(t);
  return notes(env, 'w').map(plain).join(' | ');
}
function claim(id, what, ok, got) { n++; if (!ok) fail++; console.log(`${ok ? 'ok   ' : 'FAIL '}[${id}] ${what}${ok ? '' : '\n       got ' + JSON.stringify(got)}`); }
let t = shown('survey, vs hidden from respondents');
claim('DELTA-6', 'a "vs" field hidden with @HIDDEN-SURVEY: its value is not told to the respondent', t !== '' && !t.includes('61.237'), t);
t = shown('message of spaces');
claim('DELTA-8', 'a "message" of spaces: the person still reads what is wrong', t.replace(/[✗\s]/g, '') !== '', t);
{ /* DELTA-10: a percent exactly at .x5 is rounded up, not by floating point */
  const cfg = { context: 'form', singleFields: [], pooledFields: [], blockSave: 'off', rules: [{ type: 'delta', fields: ['w'], deltaVs: '[w0]',
    deltaVsOp: ['ref', 'w0', null], deltaVsLabel: '[w0]', deltaMax: '0.1', deltaGroup: 'g', blockSave: 'off' }] };
  for (const [a, b, want] of [['1.6', '1.9', '18.8%'], ['16', '19', '18.8%'], ['1.6', '1.3', '18.8%']]) {
    const env = boot({ w0: 1, w: 1 }, cfg); env.els.w0.value = a; env.els.w.value = b;
    for (const f of ['w0', 'w']) for (const t of ['change', 'blur']) env.els[f].fire(t);
    const got = notes(env, 'w').map(plain).join(' | ');
    claim('DELTA-10', `${b} after ${a}: the note reads ${want}`, got.includes('(' + want + ')'), got);
  }
}
console.log(`rights_delta_defects_js: ${n} checks, ${fail} failing`); process.exit(fail ? 1 : 0);
