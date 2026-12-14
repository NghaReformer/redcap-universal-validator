/*
 * snapshot_note_dom_js.cjs: what a person is told when a rule rests on a field
 * of another form (findings VALIDATE-8, REQUIRED-8 and CONFIRM-7 of the tag
 * tests of 2026-12-13).
 *
 * Such a rule was settled on the server when the page was opened, so the page
 * never holds a save for it, whatever its blockSave says. For every tag whose
 * rule can be settled that way, with a failing value on the page:
 *   - the message names the field, says when it was read, and says that the
 *     save is not held;
 *   - the save is not held;
 *   - a field the person may not open ("" in the list) is not named;
 *   - a branch that names the field says so for itself;
 *   - a respondent gets no such sentence;
 *   - the same rule over this form alone holds the save and has no sentence.
 * @UVWRITEONCE, @UVJUSTIFY and @UVCOUNTER take no condition of this kind.
 *
 * Run:  node tests/snapshot_note_dom_js.cjs
 */
'use strict';
const path = require('path');
const { modes } = require('../php/modes.json');

let n = 0, fail = 0;
function check(label, cond, seen) {
  n++;
  if (!cond) { fail++; console.error('FAIL: ' + label + (seen === undefined ? '' : ' (got ' + JSON.stringify(seen) + ')')); }
}

function makeEl(tag) {
  return {
    tagName: (tag || 'div').toUpperCase(), id: '', name: '', value: '', innerHTML: '', type: '', checked: false, text: '',
    style: {}, _attrs: {}, children: [], parentNode: null, readOnly: false, disabled: false, _handlers: {},
    setAttribute(k, v) { this._attrs[k] = String(v); if (k === 'id') this.id = String(v); },
    getAttribute(k) { return (k in this._attrs) ? this._attrs[k] : (k === 'id' ? (this.id || null) : null); },
    removeAttribute(k) { delete this._attrs[k]; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    removeEventListener() {},
    fire(type, ev) { (this._handlers[type] || []).slice().forEach((fn) => fn(ev || {})); },
    appendChild(c) { c.parentNode = this; this.children.push(c); return c; },
    insertBefore(node, ref) {
      node.parentNode = this;
      const i = ref ? this.children.indexOf(ref) : -1;
      if (i >= 0) this.children.splice(i, 0, node); else this.children.push(node);
      return node;
    },
    removeChild(c) { const i = this.children.indexOf(c); if (i >= 0) this.children.splice(i, 1); c.parentNode = null; return c; },
    getElementsByTagName() { return []; },
    querySelectorAll() { return []; },
    querySelector() { return null; },
    closest() { return null; },
    focus() {},
    get options() { return this.children; },
    get nextSibling() {
      const i = this.parentNode ? this.parentNode.children.indexOf(this) : -1;
      return i >= 0 ? (this.parentNode.children[i + 1] || null) : null;
    },
    get firstChild() { return this.children[0] || null; },
  };
}

/* One rule on field "f", whose page also holds "g". answer: what the server
   says to a lookup. choices: "f" is a dropdown with these codes. */
function boot(rule, o) {
  const all = [];
  const body = makeEl('body');
  const add = (tag, name, value) => {
    const el = makeEl(tag), holder = makeEl('div');
    el.name = name; el.value = value || ''; if (tag === 'input') el.type = 'text';
    holder.appendChild(el); body.appendChild(holder); all.push(el, holder);
    return el;
  };
  const g = add('input', 'g', o.other);
  const f = add(o.choices ? 'select' : 'input', 'f');
  (o.choices || []).forEach((c) => { const x = makeEl('option'); x.value = c; x.text = c; f.appendChild(x); });
  f.value = o.value;
  const doc = {
    body, readyState: 'complete', documentElement: body, _handlers: {},
    createElement(t) { const e = makeEl(t); all.push(e); return e; },
    getElementById(id) { return all.find((e) => e.id === id) || null; },
    getElementsByName(name) { return all.filter((e) => e.name === name); },
    querySelector() { return null; }, querySelectorAll() { return []; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
  };
  const held = [];
  global.document = doc;
  global.window = {
    alert(m) { held.push(m); }, confirm() { return true; }, addEventListener() {},
    EMStub: { UV: { ajax() { return { then(ok) { ok(JSON.parse(JSON.stringify(o.answer))); } }; } } },
    INSPIRE_VALIDATOR_CONFIG: {
      singleFields: [], pooledFields: [], jsmoName: 'EMStub.UV', context: o.survey ? 'survey' : 'form',
      rules: [Object.assign({ fields: ['f'], blockSave: 'hard' }, rule)],
    },
  };
  const enginePath = path.join(__dirname, '..', 'js', 'engine.js');
  delete require.cache[require.resolve(enginePath)];
  require(enginePath);
  f.fire('input'); f.fire('change'); f.fire('blur');
  const ev = { _prevented: false, target: body, preventDefault() { this._prevented = true; }, stopImmediatePropagation() {} };
  const text = f.parentNode.children.filter((c) => c !== f).map((c) => c.innerHTML).join('');
  (doc._handlers.submit || []).forEach((fn) => fn(ev));
  return { text, held: ev._prevented };
}

const CHECK = { type: 'single', algorithm: 'iso7064_mod37_36', strip: '-/ _|\\', idPattern: 'FC[1-9]-[0-9]{4}[0-9A-Z]' };
/* Each case: the rule and a page on which it fails. said: the words before the
   names, where the tag has its own. */
const CASES = {
  check: { rule: CHECK, page: { value: 'FC1-0589D' } },
  'check, pooled': { rule: { type: 'pooled', algorithm: 'iso7064_mod37_36', strip: '-/ _|\\', idPattern: '[0-9A-Z]{9}', idLengths: [9] }, page: { value: '0ABC0000H 0ABC0001X' } },
  'check, too long': { rule: CHECK, page: { value: 'F'.repeat(5000) } },
  constraint: { rule: { type: 'constraint', assert: "[f]<>'9'" }, page: { value: '9' }, said: 'compared against' },
  required: { rule: { type: 'required' }, page: { value: '' } },
  unique: { rule: { type: 'unique' }, page: { value: 'A1', answer: { used: true, record: null } } },
  'unique, in the record': { rule: { type: 'unique', uniqueRecordAsts: { f: ['cmp', '<>', ['ref', 'f', null], ['lit', 'A1']] } }, page: { value: 'A1' }, said: 'compared against' },
  choices: { rule: { type: 'choices', choicesHide: ['9'], choicesAll: ['1', '9'] }, page: { value: '9', choices: ['', '1', '9'] } },
  window: { rule: { type: 'window', windowFrom: '[g]', windowFromOp: ['ref', 'g', null], windowLo: 21, windowHi: 35, windowUnit: 'days',
    dateType: 'date', dateFormat: 'ymd', fromType: 'date', fromFormat: 'ymd' }, page: { value: '2026-03-15', other: '2026-03-01' }, said: 'counted from' },
  exists: { rule: { type: 'exists' }, page: { value: 'A1', answer: { state: 'not-found' } } },
  'exists, filtered': { rule: { type: 'exists' }, page: { value: 'A1', answer: { state: 'not-found', filtered: true } } },
  range: { rule: { type: 'range', rangeHardLo: '10', rangeHardHi: '20', rangeHardBlock: 'hard', rangeHardText: '10 to 20' }, page: { value: '30' }, said: 'limits chosen from' },
  delta: { rule: { type: 'delta', deltaVs: 'g', deltaVsOp: ['ref', 'g', null], deltaVsLabel: 'g', deltaMax: '5', deltaText: '5' }, page: { value: '90', other: '70' }, said: 'compared with' },
  confirm: { rule: { type: 'confirm', confirmOf: ['g'] }, page: { value: '456', other: '123' } },
  'confirm, second blank': { rule: { type: 'confirm', confirmOf: ['g'] }, page: { value: '', other: '123' } },
  'confirm, first blank': { rule: { type: 'confirm', confirmOf: ['g'] }, page: { value: '456', other: '' } },
};

/* every mode with a "blockSave" and a "when" has a case here */
for (const m of modes) {
  if (m.branchKeys.indexOf('blockSave') < 0 && m.clientKeys.indexOf('snapshotFields') < 0) continue;
  check('a case for ' + m.mode, Object.keys(CASES).some((k) => k.split(',')[0] === m.mode));
}

for (const name of Object.keys(CASES)) {
  const c = CASES[name], how = c.said || 'checked because of';
  const gate = { when: '[kind]=1', whenAst: ['const', true] };

  let p = boot(c.rule, c.page);
  check(name + ': this form alone holds the save', p.held, p.text);
  check(name + ': and has no such sentence', p.text !== '' && !/does not block saving/.test(p.text), p.text);

  p = boot(Object.assign({}, c.rule, gate, { snapshotFields: ['kind', 'arm'] }), c.page);
  check(name + ': the message names the fields, when they were read, and that the save is not held',
    p.text.indexOf('(' + how + ' kind, arm, read when this page was opened') > 0 && /does not block saving/.test(p.text), p.text);
  check(name + ': the sentence stands once', p.text.split('does not block saving').length === 2, p.text);
  check(name + ': the save is not held', !p.held);

  p = boot(Object.assign({}, c.rule, gate, { snapshotFields: ['kind', ''] }), c.page);
  check(name + ': a field this person may not open is not named', p.text.indexOf('(' + how + ' kind and a value on another form, read') > 0, p.text);
  p = boot(Object.assign({}, c.rule, gate, { snapshotFields: [''] }), c.page);
  check(name + ': nor is the only one', p.text.indexOf('(' + how + ' a value on another form, read') > 0, p.text);
  p = boot(Object.assign({}, c.rule, gate, { snapshotFields: ['<img src=x>'] }), c.page);
  check(name + ': a name is text, never markup', p.text.indexOf('<img') < 0 && p.text.indexOf('&lt;img') > 0, p.text);

  const own = Object.assign({}, c.rule); delete own.type;
  p = boot({ type: c.rule.type, branches: [Object.assign({ blockSave: 'hard' }, own, gate, { snapshotFields: ['kind'] })] }, c.page);
  check(name + ': a branch says it for itself', p.text.indexOf('(' + how + ' kind, read') > 0 && !p.held, p.text);

  /* the list on the rule, for every branch: the condition that picks one was read from another form */
  if (!c.said) {
    p = boot({ type: c.rule.type, snapshotFields: ['arm'], branches: [Object.assign({ blockSave: 'hard' }, own, gate)] }, c.page);
    check(name + ': the fields of the whole rule are named in a branch', p.text.indexOf('(' + how + ' arm, read') > 0 && !p.held, p.text);
  }

  /* a lookup answers a survey only when the rule opts in */
  const opt = { uniqueSurveys: true, existsSurveys: true };
  p = boot(Object.assign({}, c.rule, gate, opt, { snapshotFields: [''] }), Object.assign({ survey: true }, c.page));
  check(name + ': a respondent gets no such sentence', p.text !== '' && !/another form|does not block/.test(p.text), p.text);
}

console.log('snapshot_note_dom_js: ' + n + ' checks, ' + fail + ' failure(s)');
process.exit(fail ? 1 : 0);
