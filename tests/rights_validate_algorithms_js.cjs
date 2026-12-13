/* The page verdict (registry .test of a live single rule) against the same file.
 *   node tests/rights_validate_algorithms_js.cjs [file.tsv]   default tests/rights_validate_ids.tsv */
'use strict';
const fs = require('fs'), path = require('path'), readline = require('readline');
const names = ['iso7064_mod37_36','iso7064_mod11_10','iso7064_mod97_10','iso7064_mod11_2','iso7064_mod37_2','iso7064_letters1','iso7064_letters2','damm','verhoeff','luhn','gs1_mod10','aba_mod10','mrz_mod10','weighted_mod11'];
global.document = { body: null, readyState: 'complete', getElementById: () => null, getElementsByName: () => [], querySelector: () => null, addEventListener() {}, createElement: () => ({ style: {}, setAttribute() {} }) };
global.window = { INSPIRE_VALIDATOR_CONFIG: Object.assign({}, require('./page_defaults.json').defaults, { singleFields: [], pooledFields: [], rules: names.map((a) => ({ type: 'single', fields: ['f_' + a], algorithm: a })) }) };
const timers = []; const si = global.setInterval; global.setInterval = (f, ms) => { const t = si(f, ms); if (t.unref) t.unref(); return t; };
require(path.join(__dirname, '..', 'js', process.env.UV_MIN ? 'engine.min.js' : 'engine.js'));
const V = global.window.INSPIREUniversalValidator.validators;
(async () => {
  const t = Date.now(); let n = 0; const bad = {}, ex = {}, cnt = {};
  for await (const l of readline.createInterface({ input: fs.createReadStream(process.argv[2] || path.join(__dirname, 'rights_validate_ids.tsv')) })) {
    const [a, kind, v, want] = l.split('\t'); n++;
    const r = V['f_' + a].test(v); const got = r && r.ok === true ? '1' : '0';
    (cnt[a] = cnt[a] || {})[kind] = (cnt[a][kind] || 0) + 1;
    if (got !== want) { (bad[a] = bad[a] || {})[kind] = (bad[a][kind] || 0) + 1; (ex[a] = ex[a] || []).length < 5 && ex[a].push(`${v} want ${want} got ${got}`); }
  }
  console.log(`js: ${n} values, ${(Date.now() - t) / 1000} s`);
  for (const a of names) console.log(a, JSON.stringify(cnt[a]), 'mismatches', JSON.stringify(bad[a] || 0), JSON.stringify(ex[a] || []));
  process.exit(Object.keys(bad).length || n === 0 ? 1 : 0);
})();
