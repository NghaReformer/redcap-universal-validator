/* rights_unique_steps.cjs - page work of @UVUNIQUE counted in steps, not time: how often the engine
   looks an element up as the page opens, per changed value and per save. The work of opening and saving grows with
   the tagged fields alone, and that of a change not at all. "--long" adds forms of 2,000 fields. */
'use strict';
const fs = require('fs'), path = require('path'), Module = require('module');
const from = path.join(__dirname, 'unique_dom_js.cjs');
const src = fs.readFileSync(from, 'utf8').split('// ---- 1) used value blocks')[0]
  /* a page with an index, as a browser has: the stub's own search is linear */
  .replace('getElementById(id) { return', 'getElementById(id) { global.__steps.id++; return')
  .replace('getElementsByName(name) { return', 'getElementsByName(name) { global.__steps.name++; return')
  + '\nmodule.exports = { makeTransportStub, makeEl, boot, submitEv, JSMO };';
const m = new Module(from, module); m.filename = from; m.paths = Module._nodeModulePaths(__dirname);
global.__steps = { id: 0, name: 0 };
m._compile(src, from);
const { makeTransportStub, makeEl, boot, submitEv, JSMO } = m.exports;
const take = () => { const s = global.__steps; global.__steps = { id: 0, name: 0 }; return s.id + s.name; };
const out = [];
for (const [fields, tagged] of [[50, 50], [500, 30], [500, 500]].concat(process.argv.includes('--long') ? [[2000, 30], [2000, 2000]] : [])) {
  const els = []; for (let i = 0; i < fields; i++) { const e = makeEl('input'); e.name = 'f' + i; e.value = ''; els.push(e); }
  const rules = []; for (let i = 0; i < tagged; i++) rules.push({ type: 'unique', fields: ['f' + i], blockSave: 'hard' });
  const stub = makeTransportStub(); take();
  const env = boot(els, { singleFields: [], pooledFields: [], jsmoName: JSMO, rules }, stub);
  const open = take(); const asked = stub.calls.length;
  els[0].value = 'A1'; els[0].fire('input'); const key = take(); els[0].fire('change'); els[0].fire('blur'); const change = take();
  env.doc.fire('submit', submitEv()); const save = take();
  out.push([fields, tagged, open, key, change, save, asked, JSON.stringify(rules).length]);
  console.log(`${fields} fields, ${tagged} tagged: lookups of elements: opening ${open} (${(open / tagged).toFixed(1)} a rule), a key ${key}, a change ${change}, a save ${save}; requests for empty fields ${asked}; rules ${JSON.stringify(rules).length} bytes`);
}
let bad = 0;
const check = (name, ok) => { if (!ok) bad++; console.log((ok ? 'ok   ' : 'FAIL ') + name); };
for (const [fields, tagged, open, key, change, save, asked] of out) {
  const on = `${fields} fields, ${tagged} tagged: `;
  check(on + 'opening looks up at most 12 elements a rule and asks nothing for empty fields', open <= 12 * tagged && asked === 0);
  check(on + 'a key looks up none, a change at most 12, a save at most 4 a rule', key === 0 && change <= 12 && save <= 4 * tagged);
}
console.log(`rights_unique_steps: ${2 * out.length} checks, ${bad} failure(s)`);
process.exit(bad ? 1 : 0);
