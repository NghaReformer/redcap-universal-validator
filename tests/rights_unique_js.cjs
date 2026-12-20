/*
 * rights_unique_js.cjs — what each kind of person sees on the page for @UVUNIQUE.
 *
 * Reuses the page stand-in of unique_dom_js.cjs (its helpers, not its checks) and
 * plays a server whose answer depends on who asks. Each check is printed as a row
 * for matrix.csv: case, person, surface, expected, actual, result.
 *
 * Run:  node tests/rights_unique_js.cjs
 */
'use strict';
const fs = require('fs'), path = require('path'), Module = require('module');

const from = path.join(__dirname, 'unique_dom_js.cjs');
const helpers = fs.readFileSync(from, 'utf8').split('// ---- 1) used value blocks')[0]
  + '\nmodule.exports = { makeDeferredStub, makeTransportStub, makeEl, boot, uMsg, submitEv, noWaitDialog, JSMO, shift: (ms) => { clockShift += ms; } };';
const m = new Module(from, module); m.filename = from; m.paths = Module._nodeModulePaths(__dirname);
m._compile(helpers, from);
const { makeDeferredStub, makeTransportStub, makeEl, boot, uMsg, submitEv, JSMO, shift } = m.exports;

const rows = []; let bad = 0;
function row(name, person, expected, actual, evidence) {
  const ok = String(expected) === String(actual);
  if (!ok) { bad++; console.log(`FAIL [${person}] ${name}\n     expected: ${expected}\n     actual:   ${actual}`); }
  rows.push([name, person, 'page', expected, actual, ok ? 'pass' : 'fail', evidence || 'tests/rights_unique_js.cjs']);
}
const text = (h) => String(h).replace(/<[^>]*>/g, '').replace(/&hellip;|&#8230;/g, '...').replace(/&#1000[0-9]*;|&#9888;/g, '').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&amp;/g, '&').trim();
const inp = (name, value, tag) => { const e = makeEl(tag || 'input'); e.name = name; e.value = value || ''; return e; };
const rule = (extra) => Object.assign({ type: 'unique', fields: ['pid'], blockSave: 'hard' }, extra);
const conf = (rules, extra) => Object.assign({ singleFields: [], pooledFields: [], jsmoName: JSMO, rules: [].concat(rules) }, extra);
const save = (env) => { const ev = submitEv(); env.doc.fire('submit', ev); return ev._prevented ? 'held' : 'goes through'; };
const put = (el, v) => { el.value = v; el.fire('input'); el.fire('change'); el.fire('blur'); };
const seen = (env, f) => { const x = uMsg(env, f || 'pid'); return x.style.display === 'none' ? '(nothing)' : text(x.innerHTML); };

/* ---- 1) the words each kind of person gets ------------------------------ */
{
  const cases = [
    ['P1', { used: true, record: '7' }, {}, {}, 'This value is already recorded (record 7).'],
    ['P8', { used: true, record: null }, {}, {}, 'This value is already recorded.'],
    ['P16', { used: true }, { context: 'survey' }, { uniqueSurveys: true }, 'This value is already recorded.'],
    ['P16', { used: true }, { context: 'survey' }, {}, '(nothing)'],
    ['P9', { error: 'group', why: 'you are in another Data Access Group now' }, {}, {}, 'Could not check whether this value is already recorded just now (you are in another Data Access Group now).'],
    ['P16', { error: 'group', why: 'x' }, { context: 'survey' }, { uniqueSurveys: true }, '(nothing)'],
    ['P16', { unknown: true, why: 'the limit' }, { context: 'survey' }, { uniqueSurveys: true }, '(nothing)'],
  ];
  for (const [who, reply, page, extra, words] of cases) {
    const stub = makeTransportStub(); stub.next = reply;
    const env = boot([inp('pid', 'A1')], conf(rule(extra), page), stub);
    row(`words for ${JSON.stringify(reply)}${page.context ? ' on a survey' : ''}${extra.uniqueSurveys ? ', surveys on' : ''}`, who, words, seen(env));
    row(`save after ${JSON.stringify(reply)}${page.context ? ' on a survey' : ''}${extra.uniqueSurveys ? ', surveys on' : ''}`, who, reply.used && (!page.context || extra.uniqueSurveys) ? 'held' : 'goes through', save(env));
  }
}

/* ---- 2) markup in anything the server or the designer sends -------------- */
{
  const x = '"><img src=x onerror=alert(1)>';
  for (const [what, reply, extra] of [['record name', { used: true, record: x }, {}], ['also field', { used: true, record: '1', field: x }, {}],
    ['why', { error: 'e', why: x }, {}], ['message', { used: true, record: null }, { message: x }]]) {
    const stub = makeTransportStub(); stub.next = reply;
    const env = boot([inp('pid', 'A1')], conf(rule(extra)), stub);
    row(`markup in the ${what} is shown as text`, 'P1', 'no tag', /<img/i.test(uMsg(env, 'pid').innerHTML) ? 'a tag' : 'no tag');
  }
}

/* ---- 3) "To ask again about a value, change it or reload the form" ------- */
for (const [what, hop] of [['typed over and back', (p) => { put(p, 'OTHER'); put(p, 'A1'); }], ['cleared and typed again', (p) => { put(p, ''); put(p, 'A1'); }]]) {
  const stub = makeTransportStub(); stub.next = { used: true, record: '7' };
  const pid = inp('pid', ''); const env = boot([pid], conf(rule()), stub);
  put(pid, 'A1');
  const first = stub.calls.length;
  /* a colleague corrects record 7 meanwhile */
  stub.next = { used: false, record: null }; shift(5 * 60000);
  hop(pid);
  const asked = stub.calls.slice(first).filter((c) => c.payload.values.pid === 'A1').length;
  row(`a held value ${what}, after the other record was corrected: is it asked again`, 'P5', 'asked again', asked ? 'asked again' : 'not asked');
  row(`a held value ${what}, after the other record was corrected: the save`, 'P5', 'goes through', save(env));
}
{
  const stub = makeTransportStub(); stub.next = { used: false, record: null };
  const pid = inp('pid', ''); const env = boot([pid], conf(rule()), stub);
  put(pid, 'A1'); stub.next = { used: true, record: '9' }; shift(30 * 60000);
  put(pid, ''); put(pid, 'A1');
  row('a free value typed again 30 minutes later, taken meanwhile: the words', 'P5', 'This value is already recorded (record 9).', seen(env));
}

/* ---- 4) two tags on one field ------------------------------------------- */
{
  const two = [rule({ when: "[site]='1'", message: 'one' }), rule({ when: "[age]>'5'", message: 'two' })];
  const go = (site, age, page) => {
    const stub = makeTransportStub(); stub.next = { used: true, record: '7' };
    const env = boot([inp('pid', 'A1'), inp('site', site), inp('age', age)], conf({ type: 'unique', fields: ['pid'], blockSave: 'hard', uniqueSurveys: true,
      branches: two.map((r) => ({ when: r.when, message: r.message, blockSave: 'hard', uniqueSurveys: true })) }, page), stub);
    return [seen(env), save(env), stub.calls.length];
  };
  row('two tags, first true', 'P5', 'one|held', go('1', '2').slice(0, 2).join('|'));
  row('two tags, second true', 'P5', 'two|held', go('2', '9').slice(0, 2).join('|'));
  row('two tags, none true', 'P5', '(nothing)|goes through|0', go('2', '2').join('|'));
  const both = go('1', '9');
  row('two tags, both true: says so, not checked, save free', 'P5', 'true|goes through|0', [/more than one "when" condition is true/.test(both[0]), both[1], both[2]].join('|'));
  const bs = go('1', '9', { context: 'survey' });
  row('two tags, both true on a survey: no condition is shown', 'P16', 'true|goes through', [/unavailable/.test(bs[0]) && !/site|age/.test(bs[0]), bs[1]].join('|'));
}

/* ---- 5) many unique fields: how many questions as the form opens --------- */
async function many() {
  for (const n of [30, 40, 45, 130]) {
    const stub = makeDeferredStub(); const els = [], names = [];
    for (let i = 0; i < n; i++) { els.push(inp('f' + i, 'V' + i)); names.push('f' + i); }
    const env = boot(els, conf(names.map((f) => rule({ fields: [f] }))), stub);
    await new Promise((r) => setTimeout(r, 60));
    const lanes = stub.calls.length;
    const sizes = stub.calls.map((c) => (c.payload.lookups || c.payload.batch || c.payload.items || [c.payload]).length);
    row(`${n} unique fields with values: requests as the form opens`, 'P5', String(Math.ceil(n / 40)), String(lanes), `sizes ${sizes.join('+')}`);
    /* the limit is reached: every field says so, and a save is not held */
    const t0 = Date.now();
    let sent = stub.calls.length; while (stub.pending.length) stub.answer('ERROR'); sent = stub.calls.length;
    await new Promise((r) => setTimeout(r, 20));
    row(`${n} unique fields, no answer: the save`, 'P5', 'goes through', save(env), `after ${Date.now() - t0} ms`);
    row(`${n} unique fields, no answer: fields that say so`, 'P5', String(n), String(names.filter((f) => /^Could not check/.test(seen(env, f))).length));
  }
}

/* ---- 6) fields nobody can type in ---------------------------------------- */
function shut() {
  for (const [what, set] of [['read-only', (e) => { e.readOnly = true; }], ['disabled (locked or e-signed form)', (e) => { e.disabled = true; }]]) {
    const stub = makeTransportStub(); stub.next = { used: true, record: '7' };
    const pid = inp('pid', 'A1'); set(pid);
    const env = boot([pid], conf(rule()), stub);
    row(`duplicate in a ${what} field: the words`, 'P14', 'This value is already recorded (record 7).', seen(env));
    row(`duplicate in a ${what} field: the save`, 'P14', 'goes through', save(env));
  }
}

/* ---- 7) words that name the wrong thing ---------------------------------- */
function wording() {
  const go = (extra, reply) => {
    const stub = makeTransportStub(); stub.next = reply;
    const env = boot([inp('bed', '12'), inp('ward', '3')], conf(Object.assign(rule(extra), { fields: ['bed'] })), stub);
    return seen(env, 'bed');
  };
  /* bed 12 is in use in many wards; only ward 3 + bed 12 is taken */
  row('"with": the words say it is the combination that is taken', 'P5', 'true', String(/combination|together|ward/.test(go({ uniqueWith: ['ward'] }, { used: true, record: '7' }))), go({ uniqueWith: ['ward'] }, { used: true, record: '7' }));
  row('"with": the green line does not say a used number was not used', 'P5', 'true', String(!/Not used before\.$/.test(go({ uniqueWith: ['ward'] }, { used: false, record: null }))), go({ uniqueWith: ['ward'] }, { used: false, record: null }));
}

(async () => {
  await many(); shut(); wording();
  fs.mkdirSync(path.join(__dirname, 'out_unique'), { recursive: true });
  const q = (s) => '"' + String(s).replace(/"/g, '""').replace(/\r?\n/g, ' ') + '"';
  fs.writeFileSync(path.join(__dirname, 'out_unique', 'matrix_dom.csv'), rows.map((r) => r.map(q).join(',')).join('\n') + '\n');
  console.log(`rights_unique_js: ${rows.length} checks, ${bad} failure(s)`);
  process.exit(bad ? 1 : 0);
})();
