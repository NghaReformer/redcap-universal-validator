/* rights_confirm_growth.cjs - how the page work of @UVCONFIRM grows with the number of
   confirmed pairs, counted on the DOM stub of confirm_dom_js.cjs: calls, not milliseconds,
   so a busy computer does not change them. CPU time of the stub is given as a hint only.
   Fails when the page is searched more than once for one event, however many pairs there are.
   Run:  node tests/rights_confirm_growth.cjs [--csv FILE] */
'use strict';
const fs = require('fs'), path = require('path'), Module = require('module');
const file = path.join(__dirname, 'confirm_dom_js.cjs');
let src = fs.readFileSync(file, 'utf8');
src = src.slice(0, src.indexOf('// ---- 1) the four states'));
src = src.replace('getElementsByName(name) { return allEls.filter((e) => e.name === name); }',
  'getElementsByName(name) { C.byName++; if(!this._n||this._len!==allEls.length){ this._n=new Map(); this._len=allEls.length; allEls.forEach((e)=>{ if(e.name){ if(!this._n.has(e.name)) this._n.set(e.name,[]); this._n.get(e.name).push(e);} }); } return this._n.get(name)||[]; }')
  .replace('getElementById(id) { return allEls.find((e) => e.id === id) || null; }',
  'getElementById(id) { C.byId++; if(!this._i) this._i=new Map(); let e=this._i.get(id); if(e&&e.id===id) return e; e=allEls.find((x)=>x.id===id)||null; if(e) this._i.set(id,e); return e; }')
  .replace('querySelectorAll(sel) { return body.querySelectorAll(sel); }', 'querySelectorAll(sel) { C.queryAll++; return receivers; }')
  .replace('setProperty(p, v, pr) {', 'setProperty(p, v, pr) { C.style++;');
if (!/C\.byName\+\+/.test(src) || !/C\.queryAll\+\+/.test(src)) { console.error('the stub changed: fix the replacements'); process.exit(2); }
const m = new Module(file); m.filename = file; m.paths = Module._nodeModulePaths(__dirname);
m._compile('const C = { byName: 0, byId: 0, queryAll: 0, style: 0 }; let receivers = [];\n' + src + '\nmodule.exports = { C, boot, text, makeEl, typing, type, flush, setReceivers(r) { receivers = r; } };', file);
const H = m.exports, out = [], rows = []; let fail = 0;
function cost(env, fn, n = 20) {
  Object.keys(H.C).forEach((k) => { H.C[k] = 0; });
  const t = process.cpuUsage();
  for (let i = 0; i < n; i++) fn(i);
  const u = process.cpuUsage(t);
  return { queryAll: H.C.queryAll / n, byName: H.C.byName / n, byId: H.C.byId / n, style: H.C.style / n, cpu: (u.user + u.system) / 1000 / n };
}
for (const pairs of [1, 10, 100, 250, 1000]) {
  for (const state of ['blank', 'each first hidden']) {
    const els = [], rules = [];
    for (let i = 0; i < pairs; i++) {
      els.push(H.text('a' + i, state === 'blank' ? '' : '6771' + i), H.text('b' + i, ''));
      rules.push({ type: 'confirm', fields: ['b' + i], confirmOf: ['a' + i], blockSave: 'hard' });
    }
    els.push(H.text('town', ''));
    H.setReceivers([]);
    let env;
    const start = cost(null, () => { env = H.boot(els.map((e) => H.text(e.name, e.value)), { rules }); }, 1);
    const el = (n) => env.doc.getElementsByName(n)[0];
    const now = { 'page start': start,
      'one key in another field': cost(env, (i) => H.typing(env, el('town'), 'x' + i)),
      'leave another field': cost(env, (i) => H.type(env, el('town'), 'y' + i)),
      'one key in a second entry': cost(env, (i) => H.typing(env, el('b0'), '6' + i)),
      'leave a second entry': cost(env, (i) => H.type(env, el('b0'), '7' + i)),
      'one change of the page (a line, a label, a piped value)': cost(env, () => env.mutate()),
      'REDCap runs doBranching() once (after each change on a form with branching)': cost(env, () => { env.win.doBranching(); H.flush(); }),
      'one beat of the page\'s timer': cost(env, () => env.poll()) };
    for (const [what, c] of Object.entries(now)) {
      const r = (x) => Math.round(x * 100) / 100;
      console.log(`${String(pairs).padStart(5)} pairs, ${state.padEnd(18)} ${what.padEnd(58)} page searches ${String(r(c.queryAll)).padStart(7)}  by name ${String(r(c.byName)).padStart(8)}  styles ${String(r(c.style)).padStart(6)}  stub CPU ${r(c.cpu)} ms`);
      if (what !== 'page start' && c.queryAll > 1) { fail++; console.log(`FAIL: ${what}, ${pairs} pairs: the page is searched ${r(c.queryAll)} times, not once`); }
      rows.push([`${what}, ${state}: searches of the whole page`, `${pairs} pairs`, '', '', r(c.queryAll), '']);
    }
  }
}
const at = process.argv.indexOf('--csv');
if (at > 0) fs.writeFileSync(process.argv[at + 1], rows.map((r) => r.map((x) => /[",\n]/.test(String(x)) ? '"' + String(x).replace(/"/g, '""') + '"' : x).join(',')).join('\n') + '\n');
process.exit(fail ? 1 : 0);
