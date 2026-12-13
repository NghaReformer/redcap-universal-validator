/* rights_unique_steps.cjs - page work of @UVUNIQUE counted in steps, not time: how often the engine
   looks an element up as the page opens, per changed value and per save, on forms of 50, 500 and 2,000 fields. */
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
for (const [fields, tagged] of [[50, 50], [500, 30], [500, 500], [2000, 30], [2000, 2000]]) {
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
