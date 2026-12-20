/* Page-side times on the DOM stub: engine start with first run, one value changed, the sex changed. argv: in.json out.json */
const { open } = require('../../../../tests/support/rights_range_page.cjs'), fs = require('fs'); const out = [];
const q = (a, p) => { a = a.slice().sort((x, y) => x - y); return +a[Math.min(a.length - 1, Math.floor(p * a.length))].toFixed(2); };
for (const { kind, n, html, fields } of JSON.parse(fs.readFileSync(process.argv[2], 'utf8'))) {
  const boot = [], one = [], sex = []; let p;
  for (let r = 0; r < 4; r++) {
    p = open({ html, fields, min: true }); if (r) boot.push(p.boot);
    for (let i = 0; i < 25; i++) { const ms = p.set('x' + (i * 7 % n), (9 + i / 10).toFixed(1)); if (r) one.push(ms); }
    if (kind !== 'fixed') for (const v of ['2', '1', '2']) { const ms = p.set('sex', v); if (r) sex.push(ms); }
  }
  out.push([`page script (DOM stub): first load, ${kind}`, n, q(boot, .5), q(boot, .95)], [`page script (DOM stub): one value changed and left, ${kind}`, n, q(one, .5), q(one, .95)]);
  if (sex.length) out.push([`page script (DOM stub): sex changed, ${kind}`, n, q(sex, .5), q(sex, .95)]);
}
fs.writeFileSync(process.argv[3], JSON.stringify(out)); for (const r of out) console.log(r.join(' | '));
