/*
 * arith_dom_js.cjs — arithmetic in conditions on the data-entry page.
 *
 * Drives the real constraint and required factories through the DOM stub of
 * tests/constraint_dom_js.cjs, with the trees the server sends (the server
 * parses every condition; the page reads its tree):
 *   - a sum that does not hold flags the field and a hard rule holds the save;
 *     correcting an item clears it, live,
 *   - a blank item gives no answer: the test passes and the save goes on,
 *   - a number past the digit limit fails the test, and a hard rule holds the
 *     save (DLT-4: the page cannot work it out, and does not pass it),
 *   - a "when" gate with arithmetic switches its rule on and off live, and a
 *     blank item keeps it off,
 *   - a condition with arithmetic that reaches the page without its tree is
 *     not read by the page's own parser, which takes no arithmetic.
 *
 * Run:  node tests/arith_dom_js.cjs
 */
'use strict';
const path = require('path');

let n = 0, fail = 0;
function check(label, cond) { n++; if (!cond) { fail++; console.error('FAIL: ' + label); } }

function makeEl(tag) {
  return {
    tagName: (tag || 'div').toUpperCase(), id: '', name: '', value: '', innerHTML: '',
    type: '', checked: false,
    style: {}, _attrs: {}, children: [], parentNode: null, readOnly: false, disabled: false,
    _handlers: {},
    setAttribute(k, v) { this._attrs[k] = String(v); if (k === 'id') this.id = String(v); },
    getAttribute(k) { return (k in this._attrs) ? this._attrs[k] : (k === 'id' ? (this.id || null) : null); },
    removeAttribute(k) { delete this._attrs[k]; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    fire(type, ev) { (this._handlers[type] || []).forEach((fn) => fn(ev || {})); },
    appendChild(c) { c.parentNode = this; this.children.push(c); return c; },
    insertBefore(node, ref) {
      node.parentNode = this;
      const i = ref ? this.children.indexOf(ref) : -1;
      if (i >= 0) this.children.splice(i, 0, node); else this.children.push(node);
      return node;
    },
    closest() { return null; },
    focus() { this._focused = true; },
    get nextSibling() {
      const i = this.parentNode ? this.parentNode.children.indexOf(this) : -1;
      return i >= 0 ? (this.parentNode.children[i + 1] || null) : null;
    },
    get firstChild() { return this.children[0] || null; },
  };
}

function boot(els, config) {
  const enginePath = path.join(__dirname, '..', 'js', 'engine.js');
  delete require.cache[require.resolve(enginePath)];
  const allEls = [];
  const body = makeEl('body');
  const holders = {};
  for (const el of els) {
    const holder = makeEl('div');
    holder.appendChild(el);
    body.appendChild(holder);
    allEls.push(el, holder);
    holders[el.name] = holder;
  }
  const doc = {
    body, readyState: 'complete', _handlers: {},
    createElement(t) { const e = makeEl(t); allEls.push(e); return e; },
    getElementById(id) { return allEls.find((e) => e.id === id) || null; },
    getElementsByName(name) { return allEls.filter((e) => e.name === name); },
    querySelector() { return null; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    fire(type, ev) { (this._handlers[type] || []).forEach((fn) => fn(ev)); },
  };
  const win = {
    _alerts: [], alert(m) { this._alerts.push(m); }, confirm() { return true; },
    INSPIRE_VALIDATOR_CONFIG: config,
  };
  global.document = doc; global.window = win;
  const origError = console.error;
  const consoleErrors = [];
  console.error = (m) => consoleErrors.push(String(m));
  try { require(enginePath); } finally { console.error = origError; }
  return { doc, win, holders, allEls, NS: win.INSPIREUniversalValidator, consoleErrors };
}
/* the constraint's status region for a field: its holder's first inserted <div>
   (the region is inserted right after the input). */
function cMsg(env, field) {
  const kids = env.holders[field].children;
  for (let i = 1; i < kids.length; i++) if (kids[i].getAttribute && kids[i].id && /^uvalidate-msg-/.test(kids[i].id)) return kids[i];
  return kids[1];
}
function submitEv() {
  return { _prevented: false, preventDefault() { this._prevented = true; }, stopImmediatePropagation() {} };
}


const SUM = ['cmp', '=', ['ref', 't', null], ['arith', '+', [['ref', 'a', null], ['ref', 'b', null]]]];

// ---- 1) a live sum with a hard block --------------------------------------------
{
  const t = makeEl('input'); t.name = 't'; t.value = '8';
  const a = makeEl('input'); a.name = 'a'; a.value = '3';
  const b = makeEl('input'); b.name = 'b'; b.value = '4';
  const env = boot([t, a, b], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['t'], assert: '[t] = [a] + [b]', assertAst: SUM,
              message: 'The total must be the sum of the parts', blockSave: 'hard' }],
  });
  const msg = cMsg(env, 't');
  check('sum: a total that is not the sum is flagged', /sum of the parts/.test(msg.innerHTML) && t.getAttribute('aria-invalid') === 'true');
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('sum: a hard rule holds the save', ev._prevented === true);
  b.value = '5'; b.fire('change');
  check('sum: correcting an item clears it, live', /OK/.test(msg.innerHTML) && t.getAttribute('aria-invalid') === 'false');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('sum: and the save goes on', ev._prevented === false);
  b.value = ''; b.fire('change');
  check('sum: a blank item gives no answer: not flagged', !/sum of the parts/.test(msg.innerHTML) && t.getAttribute('aria-invalid') !== 'true');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('sum: a blank item does not hold the save', ev._prevented === false);
  b.value = 'four'; b.fire('change');
  check('sum: an item that is not a number gives no answer', !/sum of the parts/.test(msg.innerHTML));
  b.value = '4,5'; a.value = '3'; t.value = '7.5'; b.fire('change');
  check('sum: a decimal comma in a field not marked for it is not a number', !/sum of the parts/.test(msg.innerHTML));
}

// ---- 2) a number past the digit limit ------------------------------------------
{
  const big = '1' + '0'.repeat(2100);
  const t = makeEl('input'); t.name = 't'; t.value = '1';
  const a = makeEl('input'); a.name = 'a'; a.value = big;
  const env = boot([t, a], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['t'], assert: '[t] < [a] * [a]',
              assertAst: ['cmp', '<', ['ref', 't', null], ['arith', '*', [['ref', 'a', null], ['ref', 'a', null]]]],
              message: 'Too big to check', blockSave: 'hard' }],
  });
  const msg = cMsg(env, 't');
  check('limit: a product past the digit limit fails the test', /Too big to check/.test(msg.innerHTML));
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('limit: and a hard rule holds the save', ev._prevented === true);
  a.value = '12'; a.fire('change');
  check('limit: a short number is worked out', /OK/.test(msg.innerHTML));
}

// ---- 3) a "when" gate with arithmetic -------------------------------------------------
{
  const v = makeEl('input'); v.name = 'v'; v.value = 'x';
  const a = makeEl('input'); a.name = 'a'; a.value = '6';
  const env = boot([v, a], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['v'], assert: "[v] = 'y'", assertAst: ['cmp', '=', ['ref', 'v', null], ['lit', 'y']],
              when: '[a] * 2 > 10', whenAst: ['cmp', '>', ['arith', '*', [['ref', 'a', null], ['lit', '2']]], ['lit', '10']],
              message: 'Must be y when a is over 5', blockSave: 'hard' }],
  });
  const msg = cMsg(env, 'v');
  check('gate: on when its arithmetic holds', /Must be y/.test(msg.innerHTML));
  a.value = '5'; a.fire('change');
  check('gate: off when it does not', msg.style.display === 'none' && v.getAttribute('aria-invalid') !== 'true');
  a.value = ''; a.fire('change');
  check('gate: a blank item keeps it off', msg.style.display === 'none' && v.getAttribute('aria-invalid') !== 'true');
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('gate: and the save goes on', ev._prevented === false);
}

// ---- 4) no tree: the page's own parser takes no arithmetic ------------------------------
/* The server sends every condition as a tree; a rule that reaches the page
   with its text only is not read as some other condition: the page says on
   the console that the rule is disabled, as for an event reference. */
{
  const t = makeEl('input'); t.name = 't'; t.value = '8';
  const a = makeEl('input'); a.name = 'a'; a.value = '3';
  const b = makeEl('input'); b.name = 'b'; b.value = '4';
  const env = boot([t, a, b], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['t'], assert: '[t] = [a] + [b]', message: 'The total must be the sum of the parts', blockSave: 'hard' }],
  });
  check('no tree: the page reads no arithmetic from text and says the rule is disabled',
    env.consoleErrors.some(function (e) { return /unexpected character "\+"/.test(e) && /rule disabled/.test(e); }));
}

// ---- 5) an operand is one field: the window and delta readers take no arithmetic ----------
/* The server never sends one (ModeRegistry::operandRef refuses it); a page
   handed one says it cannot read the operand rather than reading a field of it. */
function shownText(env, field) {
  return env.holders[field].children.map(function (c) { return c.innerHTML || ''; }).join(' ');
}
{
  const d = makeEl('input'); d.name = 'v2'; d.value = '2026-03-15';
  const env = boot([d], { singleFields: [], pooledFields: [], rules: [{ type: 'window', fields: ['v2'],
    windowFrom: '[bl] + 1', windowFromOp: ['arith', '+', [['ref', 'bl', null], ['lit', '1']]], windowLo: 21, windowHi: 35, windowUnit: 'days',
    dateType: 'date', dateFormat: 'ymd', fromType: 'date', fromFormat: 'ymd', blockSave: 'hard' }] });
  check('window: a "from" operand with arithmetic is not read (' + shownText(env, 'v2') + ')',
    /cannot read its (&quot;|")from(&quot;|") date/.test(shownText(env, 'v2')));
}
{
  const w = makeEl('input'); w.name = 'weight'; w.value = '74';
  const env = boot([w], { singleFields: [], pooledFields: [], rules: [{ type: 'delta', fields: ['weight'],
    deltaVs: '[w0] + 1', deltaVsOp: ['arith', '+', [['ref', 'w0', null], ['lit', '1']]], deltaVsLabel: '[w0]', deltaMax: '5',
    deltaUnit: 'kg', deltaText: 'a change of at most 5 kg', deltaGroup: '[w0] both', blockSave: 'hard' }] });
  check('delta: a "vs" operand with arithmetic is not read (' + shownText(env, 'weight') + ')',
    /cannot read its (&quot;|")vs(&quot;|") value/.test(shownText(env, 'weight')));
}

// ---- an aggregate with a live member: a Missing Data Code is not entered, a decimal comma is read (RT-E1, RT-E7)
{
  const AGG = ['temporal', ['cmp', '>=', ['arith', '+', [['ref', 'a', null], ['aggregate', 'sum', [['ref', 'b', null], ['lit', '11']]]]], ['lit', '15']]];
  const run = (bValue, marks) => {
    const a = makeEl('input'); a.name = 'a'; a.value = '5';
    const b = makeEl('input'); b.name = 'b'; b.value = bValue;
    const env = boot([a, b], {
      singleFields: [], pooledFields: [], missingCodes: ['-99', 'UNK'], numberMarks: marks || {},
      rules: [{ type: 'constraint', fields: ['a'], assert: '[a] + {s} >= 15', assertAst: AGG, message: 'Too small', blockSave: 'hard' }],
    });
    const ev = submitEv(); env.doc.fire('submit', ev);
    return ev._prevented ? 'held' : 'saved';
  };
  check('aggregate: a live member saved as -99 is not summed (5 + 11 >= 15)', run('-99') === 'saved');
  check('aggregate: ... nor one saved as UNK', run('UNK') === 'saved');
  check('aggregate: a live member with a decimal comma is read with it (5 + 11 - 2,5 < 15)', run('-2,5', { b: 'comma' }) === 'held');
  check('aggregate: ... and a number is summed (5 + 11 - 2 < 15)', run('-2') === 'held');
}

console.log(`arith_dom_js: ${n} checks, ${fail} failure(s)`);
process.exit(fail === 0 ? 0 : 1);
