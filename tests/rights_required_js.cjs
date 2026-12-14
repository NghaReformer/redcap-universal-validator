/*
 * rights_required_js.cjs - @UVREQUIRED on the page without a real browser
 * (tag test 2026-12-12): how many times the page must be laid out again for N
 * fields, and the twins of the failing checks of tests/rights_required_browser.py.
 * Uses the DOM stub of tests/required_dom_js.cjs.
 * Run:  node tests/rights_required_js.cjs [--matrix=<file.csv>]
 */
'use strict';
const fs = require('fs'), path = require('path');
const src = fs.readFileSync(path.join(__dirname, 'required_dom_js.cjs'), 'utf8');
const stub = src.slice(src.indexOf('function makeEl('), src.indexOf('// ---- 1) unconditional'));
const { makeEl, boot, rMsg, submitEv } = new Function('require', '__dirname', 'path', stub + '\nreturn { makeEl, boot, rMsg, submitEv };')(require, __dirname, path);

let n = 0, fail = 0; const rows = [];
function is(what, person, surface, want, got) {
  n++; const w = JSON.stringify(want), g = JSON.stringify(got), ok = w === g;
  if (!ok) { fail++; console.error('FAIL: ' + what + '\n   want ' + w + '\n   got  ' + g); }
  rows.push([what, person, surface, w, g, ok ? 'pass' : 'fail', 'tests/rights_required_js.cjs']);
}
const P = 'P5 no design rights';
const input = (name, o) => Object.assign(makeEl((o && o.tag) || 'input'), { name, type: 'text', value: '' }, o || {});
const cfg = (rules) => ({ singleFields: [], pooledFields: [], rules: rules.map((r) => Object.assign({ type: 'required', blockSave: 'hard' }, r)) });
const save = (env) => { env.win._alerts.length = 0; const e = submitEv(); env.doc.fire('submit', e); return e._prevented; };

// ---- the steps the browser repeats: a style read that follows a write makes it lay the page out again ----
function steps(N) {
  const log = [], els = [input('a')], names = [];
  for (let i = 0; i < N; i++) { els.push(input('f' + i)); names.push('f' + i); }
  const env = boot(els, cfg([{ fields: names, when: "[a]='1'" }]), { rows: true, before(w) {
    w.doBranching = function () {};
    w.getComputedStyle = function (el) { log.push('r'); return { display: el.style.display || 'block' }; };
  } });
  const spy = (o, k) => { let v = o[k]; Object.defineProperty(o, k, { configurable: true, get() { return v; }, set(x) { v = x; log.push('w'); } }); };
  for (const f of names) { const m = rMsg(env, f); spy(m, 'innerHTML'); spy(m.style, 'cssText'); spy(m.style, 'display'); }
  const layouts = (fn) => { log.length = 0; fn(); let k = 0; for (let i = 1; i < log.length; i++) if (log[i] === 'r' && log[i - 1] === 'w') k++; return k; };
  const out = {};
  out.on = layouts(() => { els[0].value = '1'; els[0].fire('change'); });
  out.branching = layouts(() => env.win.doBranching());
  out.save = layouts(() => save(env));
  return out;
}
/* The rules bind when the form is there. The first check of each field waits for the end of the pass, so the rows are
   read together. Counted on the notices, which the engine makes itself. */
function startLayouts(N) {
  const log = [], els = [], names = [];
  for (let i = 0; i < N; i++) { els.push(input('f' + i)); names.push('f' + i); }
  boot(els, cfg([{ fields: names }]), { rows: true, before(w) {
    w.getComputedStyle = function (el) { log.push('r'); return { display: el.style.display || 'block' }; };
    const doc = global.document, make = doc.createElement;
    doc.createElement = function (t) {
      const e = make.call(doc, t); let v = '';
      Object.defineProperty(e.style, 'cssText', { get() { return v; }, set(x) { v = x; if (/border:1px solid #e0b4b0/.test(x)) log.push('w'); } });
      return e;
    };
  } });
  let k = 0; for (let i = 1; i < log.length; i++) if (log[i] === 'r' && log[i - 1] === 'w') k++;
  return [k, log.filter((x) => x === 'w').length];
}
for (const N of [50, 500]) is(`${N} fields always required: the form opens, every notice is written, no row is read after one`, P, 'page', [0, N], startLayouts(N));
for (const N of [50, 500, 2000]) {
  const s = steps(N);
  is(`${N} fields, one condition: the click that turns it on lays the page out at most twice`, P, 'page', true, s.on <= 2 ? true : s.on + ' times');
  is(`${N} fields: one doBranching() lays the page out at most twice`, P, 'page', true, s.branching <= 2 ? true : s.branching + ' times');
  is(`${N} blank fields: one Save lays the page out at most twice`, P, 'save', true, s.save <= 2 ? true : s.save + ' times');
}

// ---- a notice that did not change is not written again ----
{
  const els = [input('a', { value: '1' })]; for (let i = 0; i < 10; i++) els.push(input('f' + i));
  const env = boot(els, cfg([{ fields: els.slice(1).map((e) => e.name), when: "[a]='1'" }]), { rows: true, before(w) { w.doBranching = function () {}; } });
  let writes = 0;
  for (let i = 0; i < 10; i++) { const m = rMsg(env, 'f' + i); let v = m.innerHTML; Object.defineProperty(m, 'innerHTML', { get() { return v; }, set(x) { v = x; writes++; } }); }
  env.win.doBranching();
  is('ten standing notices: a branching pass that changes nothing writes none of them again', P, 'page', 0, writes);
}

// ---- fields with nothing to pick ----
function choices(name, list) {
  const s = input(name, { tag: 'select', type: 'select-one' });
  s.options = [{ value: '', disabled: false, style: {} }].concat(list.map(([v, off]) => ({ value: v, disabled: !!off, style: {} })));
  return s;
}
for (const [what, list, held] of [['one choice is left', [['1', true], ['2', false]], true], ['an SQL list with no entries', [], false], ['every choice is disabled', [['1', true], ['2', true]], false]]) {
  const env = boot([choices('q', list)], cfg([{ fields: ['q'] }]), { rows: true });
  is('a blank list holds the save only when something can be picked: ' + what, P, 'save', held, save(env));
}

for (const [what, left, held] of [['one button is left', [true, false], true], ['every button is disabled', [true, true], false]]) {
  const b = left.map((off, i) => input('q___radio', { type: 'radio', value: String(i + 1), disabled: off }));
  const env = boot([input('q')].concat(b), cfg([{ fields: ['q'] }]), { rows: true, rowOf: { q___radio: 'q' } });
  is('a blank radio field holds the save only when something can be picked: ' + what, P, 'save', held, save(env));
  is('a blank radio field shows its notice either way: ' + what, P, 'page', true, /must not be left blank/.test(env.holders.q.children.map((c) => c.innerHTML).join('')));
}
{
  const env = boot([choices('q', [['1', true]])], cfg([{ fields: ['q'], blockSave: 'confirm' }]), { rows: true });
  let asked = 0; env.win.confirm = () => { asked++; return false; };
  is('nothing to pick and "confirm": the person is not asked about a question nobody can answer', P, 'save', [false, 0], [save(env), asked]);
}

// ---- the rich text editor keeps its own copy of the text ----
for (const [what, box, editor, held] of [
  ['text typed, box not filled yet', '', '<p>seen</p>', false], ['emptied, box still holds the old text', '<p>old</p>', '', true],
  ['a space only', '', '<p>&nbsp;</p>', true], ['a line break only', '', '<p><br></p>', true], ['a picture only', '', '<p><img src="x"></p>', false],
]) {
  const q = input('q', { tag: 'textarea', type: 'textarea', value: box }), on = {};
  const ed = { targetElm: q, getContent: () => editor, on(names, fn) { names.split(' ').forEach((k) => { on[k] = fn; }); } };
  const env = boot([q], cfg([{ fields: ['q'] }]), { rows: true, before(w) { w.tinymce = { editors: [ed] }; } });
  is('rich text editor, ' + what, P, 'save', held, save(env));
  if (what === 'text typed, box not filled yet') {
    ed.getContent = () => ''; if (on.blur) on.blur();
    is('rich text editor: the notice comes back when the text is taken out again', P, 'page', true, /must not be left blank/.test(rMsg(env, 'q').innerHTML));
  }
}

// ---- beside @UVCOUNTER ----
{
  const env = boot([input('q')], cfg([{ type: 'counter', fields: ['q'] }, { fields: ['q'] }]), { rows: true });
  is('beside @UVCOUNTER: no notice asks for a number the person cannot type', P, 'page', false, /must not be left blank/.test(env.holders.q.children.map((c) => c.innerHTML).join('')));
  is('beside @UVCOUNTER: the save goes through', P, 'save', false, save(env));
}

// ---- a label that is cut says so ----
{
  const long = 'Which of the following signs did the participant report at the last visit to the clinic, and since when?';
  for (const [text, want] of [[long, long.slice(0, 79) + '…'], ['x'.repeat(80), 'x'.repeat(80)]]) {
    const q = input('q'); q.closest = () => ({ querySelector: () => ({ textContent: text, cloneNode() { return { textContent: text, querySelectorAll: () => [] }; } }) });
    q.setAttribute('aria-labelledby', 'label-q');
    const lab = Object.assign(makeEl('label'), { textContent: text }); lab.cloneNode = () => ({ textContent: text, querySelectorAll: () => [] });
    const env = boot([q], cfg([{ fields: ['q'] }]), { rows: true, before() { const d = global.document, g = d.getElementById; d.getElementById = (id) => id === 'label-q' ? lab : g.call(d, id); } });
    save(env);
    is(`a label of ${text.length} characters in the save message`, P, 'save', '• ' + want, (env.win._alerts[0] || '').split('\n')[1]);
  }
}

// ---- the order in the save message ----
{
  const els = []; for (let i = 1; i <= 6; i++) els.push(input('q' + i));
  const env = boot(els, cfg([{ fields: ['q1', 'q3', 'q5'], message: 'A' }, { fields: ['q2', 'q4', 'q6'], message: 'B' }]), { rows: true });
  env.doc.querySelectorAll = () => els.slice();
  save(env);
  is('the save message names the fields in the order of the form', P, 'save', ['• q1', '• q2', '• q3', '• q4', '• q5', '• q6'], (env.win._alerts[0] || '').split('\n').slice(1));
}

// ---- a rule over another form ----
{
  const env = boot([input('q')], cfg([{ fields: ['q'], when: "[s]='1'", whenAst: ['const', true], snapshotFields: ['s'] }]), { rows: true });
  is('a hard rule over another form: the notice names the field it was read from', P, 'page', true, /based on|read when|\[?s\]?.*reload/i.test(rMsg(env, 'q').innerHTML.replace(/while:.*$/, '')));
  is('a hard rule over another form: the save goes through', P, 'save', false, save(env));
}

// ---- the buttons of a radio field ----
{
  const b1 = input('q___radio', { type: 'radio', value: '1' }), b2 = input('q___radio', { type: 'radio', value: '2' });
  const env2 = boot([input("q", { type: "hidden" }), b1, b2], cfg([{ fields: ['q'] }]), { rows: true, rowOf: { q___radio: 'q' } });
  is('a blank radio field: its buttons tell a screen reader of the notice', P, 'page', true, !!(b1.getAttribute('aria-describedby') || b1.getAttribute('aria-invalid')));
  is('a blank radio field: the save is held', P, 'save', true, save(env2));
}

const out = process.argv.find((a) => a.startsWith('--matrix='));
if (out) fs.writeFileSync(out.slice(9), rows.map((r) => r.map((c) => '"' + String(c).replace(/"/g, '""') + '"').join(',')).join('\n') + '\n');
console.log(`rights_required_js: ${n} checks, ${fail} failure(s)`);
process.exit(fail ? 1 : 0);
