/*
 * rights_justify_steps.cjs: the work @UVJUSTIFY gives a page, counted in steps, not in time.
 *
 * Boots the real engine on the DOM stub of justify_dom_js.cjs with 50 to 500 (UV_SIZES)
 * fields that have @UVRANGE and @UVJUSTIFY, and counts what one change of one
 * field, one change of a reason and one press of Save cost: element look-ups,
 * reads of a value, writes of a note. A loaded computer does not change them.
 *
 *   node tests/rights_justify_steps.cjs [out.csv]
 */
'use strict';
const fs = require('fs');
const path = require('path');
const stub = fs.readFileSync(path.join(__dirname, 'justify_dom_js.cjs'), 'utf8').split('// ---- 1)')[0];
const out = [];
const SIZES = (process.env.UV_SIZES || '50,100').split(',').map(Number);
const body = `
const count = { look: 0, read: 0, write: 0 };
const watch = (e) => {
  let v = e.value, h = e.innerHTML;
  Object.defineProperty(e, 'value', { get() { count.read++; return v; }, set(x) { v = x; }, configurable: true });
  Object.defineProperty(e, 'innerHTML', { get() { return h; }, set(x) { count.write++; h = x; }, configurable: true });
  return e;
};
const plain = makeEl; makeEl = function (t) { return watch(plain(t)); };
const steps = (fn) => { count.look = count.read = count.write = 0; fn(); return Object.assign({}, count); };
let problems = 0;
for (const shared of [false, true]) {
  for (const size of SIZES) {
    for (const tag of [false, true]) {
      const els = [], rules = [], by = {};
      for (let i = 1; i <= size; i++) { const e = text('wt_' + i, i === 1 ? '300' : '70'); els.push(e); by['wt_' + i] = e; }
      if (shared) { const w = text('why', ''); els.push(w); by.why = w; }
      else for (let i = 1; i <= size; i++) { const w = text('why_' + i, ''); els.push(w); by['why_' + i] = w; }
      for (let i = 1; i <= size; i++) rules.push({ type: 'constraint', fields: ['wt_' + i], assert: '[wt_' + i + ']<200', blockSave: 'hard', message: 'Too heavy' });
      if (tag) for (let i = 1; i <= size; i++) rules.push(J(['wt_' + i], shared ? 'why' : 'why_' + i));
      let env;
      const b = steps(() => { env = boot(els, { rules }); });
      for (const k of ['getElementById', 'getElementsByName']) { const f = env.doc[k]; env.doc[k] = function (x) { count.look++; return f.call(this, x); }; }
      const one = steps(() => type(env, by.wt_2, '71'));
      const bad = steps(() => type(env, by.wt_2, '301'));
      const why = by[shared ? 'why' : 'why_2'];
      const reason = steps(() => type(env, why, 'child'));
      const hold = steps(() => { if (save(env) !== (shared && tag ? 'saved' : 'held')) problems++; });
      const all = { 'page start': b, 'change to a good value': one, 'change to a broken value': bad, 'a reason typed': reason, 'Save pressed': hold };
      for (const k of Object.keys(all)) {
        const t = all[k].look + all[k].read + all[k].write;
        out.push([(shared ? 'one reason field for all, ' : 'a reason field each, ') + (tag ? 'with' : 'without') + ' @UVJUSTIFY: ' + k, size, all[k].look, all[k].read, all[k].write, t]);
      }
    }
  }
}
check('Save is held or let go as it should', problems === 0, problems);
/* one change costs the same on every size of form: what it does is about one field (and its reason) */
const per = {};
for (const o of out) if (/: change to (a good|a broken) value$/.test(o[0]) || /: a reason typed$/.test(o[0]) && /a reason field each/.test(o[0])) (per[o[0]] = per[o[0]] || new Set()).add(o[5]);
for (const k of Object.keys(per)) check('the same steps on every size of form: ' + k, per[k].size === 1, [...per[k]]);

`;
const run = new Function('require', '__dirname', 'out', 'SIZES', stub.replace('function makeEl(', 'var makeEl = function(').replace("'use strict';", '').replace(/\n}\nglobal\.Event/, '\n};\nglobal.Event') + body + '\nreturn { n, fail };');
const r = run(require, __dirname, out, SIZES);
console.log('what | fields | look-ups | value reads | note writes | steps');
for (const o of out) console.log(o.join(' | '));
if (process.argv[2]) fs.writeFileSync(process.argv[2], out.map((o) => '"' + o[0] + '",' + o.slice(1).join(',')).join('\n') + '\n');
console.log('rights_justify_steps: ' + r.n + ' checks, ' + r.fail + ' failure(s)');
process.exit(r.fail ? 1 : 0);
