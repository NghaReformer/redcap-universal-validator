/*
 * rights_choices_perf_js.cjs: page timings of @UVCHOICES in real Chromium. It
 * prints numbers and fails nothing. Run it alone on a quiet machine.
 *
 *   node reports/tag-tests-2026-12-12/choices/browser/rights_choices_perf_js.cjs OUT.csv '[["dropdown",500,20,2,0]]'
 *
 * One entry: [field type, filtered fields, choices each, branches each, 1 = a parent of its own for each field].
 * CSV: what,size,ms_median,ms_p95,queries,bytes
 */
'use strict';
const fs = require('fs');
const K = require('./rights_choices_page.cjs');
const L = (a) => a.map((x) => [x]);
const lim = (p, ms, w) => Promise.race([p, new Promise((_, r) => setTimeout(() => r(new Error(w + ': no answer in ' + ms / 1000 + ' s')), ms))]);
const q = (a, f) => { a = [...a].sort((x, y) => x - y); return Math.round(10 * a[Math.min(a.length - 1, Math.floor(f * a.length))]) / 10; };
(async () => {
  const out = process.argv[2], plan = JSON.parse(process.argv[3]), b = await K.launch();
  for (const [type, nf, nc, nb, own] of plan) {
    const codes = Array.from({ length: nc }, (_, i) => 'S' + (i + 1)), per = Math.max(1, Math.floor(nc / nb)), rc = L(Array.from({ length: nb }, (_, i) => 'r' + (i + 1)));
    const brs = (f) => rc.map((r, i) => ({ when: '[' + f + "]='" + r[0] + "'", whenAst: ['cmp', '=', ['ref', f, null], ['lit', r[0]]], choicesShow: codes.slice(i * per, i * per + per), blockSave: 'hard' }));
    const fields = own ? [] : [{ name: 'region', type: 'dropdown', codes: rc, value: '' }], rules = [];
    for (let f = 1; f <= nf; f++) {
      if (own) fields.push({ name: 'region_' + f, type: 'dropdown', codes: rc, value: '' });
      fields.push({ name: 'site_' + f, type, codes: L(codes), value: type === 'checkbox' ? [] : '' });
      rules.push({ type: 'choices', fields: ['site_' + f], choicesAll: codes, branches: brs(own ? 'region_' + f : 'region') });
    }
    const size = nf + ' ' + type + ' x ' + nc + ' choices x ' + nb + ' branches, ' + (own ? 'a parent each' : 'one parent'), bytes = JSON.stringify(rules).length;
    const load = [], run = [], drawn = []; let fault = '';
    for (let rep = 0; rep < (nf * nc > 20000 ? 1 : 3) && !fault; rep++) {
      try {
        const p = await lim(K.open(b, fields, { rules }), 60000, 'page load');
        load.push(await lim(p.evaluate(() => window.__boot), 30000, 'engine load'));
        const t = await lim(p.evaluate(([name, vals]) => { const s = document.getElementsByName(name)[0], r = []; for (const v of vals) { s.value = v; const a = performance.now(); s.dispatchEvent(new Event('change', { bubbles: true })); const x = performance.now() - a; void document.body.offsetHeight; r.push([x, performance.now() - a]); } return r; }, [own ? 'region_1' : 'region', ['r1', 'r2', 'r1', 'r2', 'r1', 'r2', 'r1']]), 60000, 'seven changes');
        for (const x of t.slice(1)) { run.push(x[0]); drawn.push(x[1]); }
        await Promise.race([p.context().close(), new Promise((r) => setTimeout(r, 3000))]);
      } catch (e) { fault = e.message.split('\n')[0]; }
    }
    const rows = fault && !run.length ? [['engine: ' + fault, size, load.length ? q(load, 0.5) : '', '', '', bytes]]
      : [['engine: load and first run', size, q(load, 0.5), q(load, 0.95), '', bytes], ['engine: one parent change, handler', size, q(run, 0.5), q(run, 0.95), '', ''], ['engine: one parent change until laid out', size, q(drawn, 0.5), q(drawn, 0.95), '', '']];
    for (const r of rows) { const line = r.map((v) => /[",]/.test(String(v)) ? '"' + String(v).replace(/"/g, '""') + '"' : v).join(','); fs.appendFileSync(out, line + '\n'); console.log(line); }
  }
  b.end(0);
})().catch((e) => { console.error(e); process.exit(1); });
