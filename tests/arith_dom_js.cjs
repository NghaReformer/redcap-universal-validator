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

// ---- an elapsed time inside arithmetic, as the server compiles it: 70 days is 10 weeks (integration 10)
{
  const TREE = ['temporal', ['cmp', '<=', ['arith', 'abs', [['arith', '-', [['arith', '/', [['elapsed', 'days',
    ['date', 'date', 'ymd', ['ref', 'd1', null]], ['date', 'date', 'ymd', ['lit', '2026-03-12']]], ['lit', '7']]], ['ref', 'a_val', null]]]]], ['lit', '1']]];
  const run = (d1Value, aValue) => {
    const d1 = makeEl('input'); d1.name = 'd1'; d1.value = d1Value;
    const a = makeEl('input'); a.name = 'a_val'; a.value = aValue;
    const env = boot([d1, a], {
      singleFields: [], pooledFields: [],
      rules: [{ type: 'constraint', fields: ['a_val'], assert: 'abs({ga} / 7 - [a_val]) <= 1', assertAst: TREE, message: 'Weeks differ', blockSave: 'hard' }],
    });
    const ev = submitEv(); env.doc.fire('submit', ev);
    return ev._prevented ? 'held' : 'saved';
  };
  check('elapsed: 10 weeks against 10 holds', run('2026-01-01', '10') === 'saved');
  check('elapsed: 10 weeks against 12 fails', run('2026-01-01', '12') === 'held');
  check('elapsed: a date not entered yet gives no answer', run('', '12') === 'saved');
}

// ---- a field marked for a decimal comma is read with it inside arithmetic (integration 4)
{
  const run = (aValue, marks) => {
    const t = makeEl('input'); t.name = 't'; t.value = '5';
    const a = makeEl('input'); a.name = 'a'; a.value = aValue;
    const env = boot([t, a], {
      singleFields: [], pooledFields: [], numberMarks: marks,
      rules: [{ type: 'constraint', fields: ['t'], assert: '[t] = [a] * 2',
                assertAst: ['cmp', '=', ['ref', 't', null], ['arith', '*', [['ref', 'a', null], ['lit', '2']]]],
                message: 'Twice a', blockSave: 'hard' }],
    });
    const ev = submitEv(); env.doc.fire('submit', ev);
    return ev._prevented ? 'held' : 'saved';
  };
  check('comma: 2,5 in a field marked for a decimal comma is 2.5 (5 = 2,5 * 2)', run('2,5', { a: 'comma' }) === 'saved');
  check('comma: 2,4 is read as 2.4, so the test fails', run('2,4', { a: 'comma' }) === 'held');
}

// ---- a gate past the digit limit does not know: the page defers, never enforces the fallback (RT-S4)
/* The server refuses to choose a branch whose selector it cannot work out.
   Reading the selector as false chose the else branch here and enforced it,
   so a value the server never judged held the save. */
{
  const big = '1' + '0'.repeat(2100);
  const LIMIT_GATE = ['cmp', '>', ['arith', '*', [['ref', 'a', null], ['ref', 'a', null]]], ['lit', '100']];
  const v = makeEl('input'); v.name = 'v'; v.value = '500';
  const a = makeEl('input'); a.name = 'a'; a.value = big;
  const env = boot([v, a], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['v'], blockSave: 'hard', branches: [
      { blockSave: 'hard', assert: '[v] <= 1000', assertAst: ['cmp', '<=', ['ref', 'v', null], ['lit', '1000']],
        when: '[a] * [a] > 100', whenAst: LIMIT_GATE, message: 'At most 1000' },
      { blockSave: 'hard', assert: '[v] <= 10', assertAst: ['cmp', '<=', ['ref', 'v', null], ['lit', '10']], when: null, message: 'At most 10' },
    ] }],
  });
  const text = shownText(env, 'v');
  check('limit gate: the else branch is not enforced (' + text + ')', !/At most 10/.test(text) && v.getAttribute('aria-invalid') !== 'true');
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('limit gate: and the save goes on', ev._prevented === false);
  a.value = '5'; a.fire('change');
  check('limit gate: a short number chooses the else branch', /At most 10/.test(shownText(env, 'v')));
  ev = submitEv(); env.doc.fire('submit', ev);
  check('limit gate: which then holds the save', ev._prevented === true);
  a.value = '50'; a.fire('change');
  check('limit gate: and the first branch when it holds', !/At most 10/.test(shownText(env, 'v')));
}
{
  const big = '1' + '0'.repeat(2100);
  const LIMIT_GATE = ['cmp', '>', ['arith', '*', [['ref', 'a', null], ['ref', 'a', null]]], ['lit', '100']];
  const run = (ast) => {
    const v = makeEl('input'); v.name = 'v'; v.value = 'x';
    const a = makeEl('input'); a.name = 'a'; a.value = big;
    const b = makeEl('input'); b.name = 'b'; b.value = '1';
    const env = boot([v, a, b], {
      singleFields: [], pooledFields: [],
      rules: [{ type: 'constraint', fields: ['v'], assert: "[v] = 'y'", assertAst: ['cmp', '=', ['ref', 'v', null], ['lit', 'y']],
                when: 'gate', whenAst: ast, message: 'Must be y', blockSave: 'hard' }],
    });
    const ev = submitEv(); env.doc.fire('submit', ev);
    return { held: ev._prevented, text: shownText(env, 'v') };
  };
  const B1 = ['cmp', '=', ['ref', 'b', null], ['lit', '1']], B2 = ['cmp', '=', ['ref', 'b', null], ['lit', '2']];
  let r = run(LIMIT_GATE);
  check('limit gate: a "when" past the limit holds no save', r.held === false);
  check('limit gate: and the page says it cannot work it out (' + r.text + ')', /not being checked/.test(r.text) && !/Must be y/.test(r.text));
  r = run(['or', [LIMIT_GATE, B1]]);
  check('limit gate: "or" with a true term is decided: the rule applies', r.held === true && /Must be y/.test(r.text));
  r = run(['and', [LIMIT_GATE, B2]]);
  check('limit gate: "and" with a false term is decided: the rule is off', r.held === false && !/Must be y/.test(r.text));
  r = run(['and', [LIMIT_GATE, B1]]);
  check('limit gate: "and" with only true terms stays unknown', r.held === false && !/Must be y/.test(r.text) && /not being checked/.test(r.text));
  r = run(['not', LIMIT_GATE]);
  check('limit gate: "not" of an unknown is unknown, not true', r.held === false && !/Must be y/.test(r.text) && /not being checked/.test(r.text));
}

// ---- a test that cannot be read holds no save (RT-S5) --------------------------------------
{
  const t = makeEl('input'); t.name = 't'; t.value = '8';
  const a = makeEl('input'); a.name = 'a'; a.value = '3';
  const env = boot([t, a], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['t'], assert: '[t] = [a] +', message: 'Broken', blockSave: 'hard' }],
  });
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('broken test: the save goes on', ev._prevented === false);
  check('broken test: and nothing reads as a failure', t.getAttribute('aria-invalid') !== 'true' && !/Broken/.test(shownText(env, 't')));
}

// ---- a checkbox marked with a Missing Data Code gives arithmetic no answer (E8) -------------
/* REDCap 17 keeps each option as a mirror named __chk__<field>_RC_<code> whose
   value is filled while it is ticked; a code set with the "M" button is one
   more option of that kind. */
{
  const t = makeEl('input'); t.name = 't'; t.value = '1';
  const o1 = makeEl('input'); o1.name = '__chk__cb_RC_1'; o1.type = 'text'; o1.value = '';
  const o2 = makeEl('input'); o2.name = '__chk__cb_RC_2'; o2.type = 'text'; o2.value = '';
  const unk = makeEl('input'); unk.name = '__chk__cb_RC_UNK'; unk.type = 'text'; unk.value = 'UNK';
  const env = boot([t, o1, o2, unk], {
    singleFields: [], pooledFields: [], missingCodes: ['UNK'],
    rules: [{ type: 'constraint', fields: ['t'], assert: '[cb(1)] + [cb(2)] >= 1',
              assertAst: ['cmp', '>=', ['arith', '+', [['ref', 'cb', '1'], ['ref', 'cb', '2']]], ['lit', '1']],
              message: 'Tick one option', blockSave: 'hard' }],
  });
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('coded checkbox: a checkbox marked UNK gives no answer: not flagged, the save goes on (' + shownText(env, 't') + ')',
    ev._prevented === false && !/Tick one option/.test(shownText(env, 't')));
  unk.value = ''; unk.fire('change'); t.fire('change');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('coded checkbox: with the code cleared and no option ticked the test fails', ev._prevented === true && /Tick one option/.test(shownText(env, 't')));
  o2.value = '2'; o2.fire('change'); t.fire('change');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('coded checkbox: an option ticked passes', ev._prevented === false);
}

console.log(`arith_dom_js: ${n} checks, ${fail} failure(s)`);
process.exit(fail === 0 ? 0 : 1);
