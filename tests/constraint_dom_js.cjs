/*
 * constraint_dom_js.cjs — the @UVASSERT constraint mode's DOM contract.
 *
 * Drives the real QRIDConstraintInit factory through the same DOM stub the
 * other *_dom tests use, and asserts:
 *   - a false assert flags the field (custom message, aria-invalid) and a HARD
 *     rule traps the save; a true assert clears it and allows the save,
 *   - an EMPTY validated field is inert (emptiness is @UVREQUIRED's job),
 *   - editing a REFERENCED field re-checks live,
 *   - constraints work on non-text fields (a <select> dropdown), read via
 *     QRID_WHEN.readRef and anchored via QRID_findAnchor,
 *   - a "when" gate makes the whole constraint inert while false,
 *   - MODE COMPOSITION: a check rule and a constraint rule on the SAME field
 *     both attach (no false duplicate) and keep INDEPENDENT block state — a
 *     passing constraint never clears a failing check's block, and vice versa,
 *   - branched constraints (two @UVASSERT with different "when"): active branch
 *     validates; both true -> conflict, never blocks,
 *   - a constraint with no condition is a visible config error,
 *   - M-04 BLANK PARITY: "no answer" is decided with the evaluators' own
 *     charlist (" \t\r\n"), so space/tab/CRLF go inert but a Unicode NBSP is
 *     judged — what matters is that the browser and the server AGREE,
 *   - M-02 SNAPSHOT DIAGNOSTIC: a failure names the off-page fields it was
 *     compared against and when they were read; survey respondents get the
 *     designer's wording only, never a field name.
 *
 * The assert evaluator itself is parity-locked by tests/when_js.cjs +
 * when_php.php; this file tests the constraint DOM wiring around it.
 *
 * Run:  node tests/constraint_dom_js.cjs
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

// ---- 1) basic text constraint: end >= start (hard block) -------------------
{
  const start = makeEl('input'); start.name = 'start'; start.value = '2024-01-10';
  const end = makeEl('input'); end.name = 'end'; end.value = '2024-01-05'; // end < start -> invalid
  const env = boot([start, end], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['end'], assert: '[end]>=[start]',
              message: 'End date must be on or after the start date', blockSave: 'hard' }],
  });
  const msg = cMsg(env, 'end');
  check('assert false: custom message shown', /on or after the start date/.test(msg.innerHTML));
  check('assert false: aria-invalid set', end.getAttribute('aria-invalid') === 'true');
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('assert false: hard block traps the save', ev._prevented === true);

  // fix the end date -> valid
  end.value = '2024-01-20';
  end.fire('change');
  check('assert true: OK message', /OK/.test(msg.innerHTML) && !/must be on or after/.test(msg.innerHTML));
  check('assert true: aria-invalid cleared', end.getAttribute('aria-invalid') === 'false');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('assert true: save allowed', ev._prevented === false);

  // empty end -> inert (not @UVASSERT's job to require a value)
  end.value = '';
  end.fire('change');
  check('empty field: inert (no message)', msg.style.display === 'none');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('empty field: save never trapped', ev._prevented === false);
}

// ---- 1b) CRIT-01: a blank REFERENCED field never invents a violation -------
// The whole defect, at the level a data-entry clerk meets it. [dose]<=[max_dose]
// is README.md's own recipe, shipped with blockSave:"hard". With [max_dose] not
// yet entered the ordered comparison fell through to byte order, where "" sorts
// lowest, so the field turned red and the save was refused over a field nobody
// had filled in. The >= spelling passed, purely by luck of the operand order.
{
  const forms = [
    { assert: '[dose]<=[max_dose]', why: 'blank on the right, <=' },
    { assert: '[max_dose]>=[dose]', why: 'blank on the left, >=' },
    { assert: 'not([dose]>[max_dose])', why: 'the same question, negated' },
  ];
  for (const f of forms) {
    const maxd = makeEl('input'); maxd.name = 'max_dose'; maxd.value = '';   // not entered yet
    const dose = makeEl('input'); dose.name = 'dose'; dose.value = '10';
    const env = boot([dose, maxd], {
      singleFields: [], pooledFields: [],
      rules: [{ type: 'constraint', fields: ['dose'], assert: f.assert,
                message: 'Dose exceeds the protocol maximum', blockSave: 'hard' }],
    });
    const msg = cMsg(env, 'dose');
    check('CRIT-01 (' + f.why + '): no violation invented',
      !/exceeds the protocol maximum/.test(msg.innerHTML));
    check('CRIT-01 (' + f.why + '): field not flagged invalid',
      dose.getAttribute('aria-invalid') !== 'true');
    const ev = submitEv(); env.doc.fire('submit', ev);
    check('CRIT-01 (' + f.why + '): hard block does not trap the save',
      ev._prevented === false);

    // ...and the constraint still BITES once the referenced value exists.
    maxd.value = '5';
    maxd.fire('change');
    check('CRIT-01 (' + f.why + '): still enforced once max_dose is entered',
      /exceeds the protocol maximum/.test(msg.innerHTML)
      && dose.getAttribute('aria-invalid') === 'true');
  }
}

// ---- 1c) CRIT-01: the "when" gate must NOT inherit the assert's polarity ----
// makeVariant builds the assert gate and the applicability gate a few lines
// apart, and only the assert one is entitled to BLANK_PASSES. If the polarity
// argument reached the wrong gateFor call, a rule gated on an ordered condition
// would switch itself ON for every record where the gated field is still blank
// — the failure this fix exists to prevent, moved one level up.
{
  const age = makeEl('input'); age.name = 'age'; age.value = '';   // not entered yet
  const dose = makeEl('input'); dose.name = 'dose'; dose.value = '10';
  const env = boot([dose, age], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['dose'], assert: "[dose]='999'",
              when: '[age]<=18', message: 'Paediatric dose rule',
              blockSave: 'hard' }],
  });
  const msg = cMsg(env, 'dose');
  check('CRIT-01 gate: blank age leaves the rule inert', msg.style.display === 'none');
  check('CRIT-01 gate: no violation from an ungated rule',
    !/Paediatric dose rule/.test(msg.innerHTML));
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('CRIT-01 gate: save not trapped while the gate cannot answer',
    ev._prevented === false);

  // ...and the gate still fires normally once the field it reads is answered.
  age.value = '10';
  age.fire('change');
  check('CRIT-01 gate: fires once age is entered',
    /Paediatric dose rule/.test(msg.innerHTML));
}

// ---- 2) live reaction to a referenced field --------------------------------
{
  const start = makeEl('input'); start.name = 'start'; start.value = '2024-06-01';
  const end = makeEl('input'); end.name = 'end'; end.value = '2024-05-01'; // end < start
  const env = boot([start, end], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['end'], assert: '[end]>=[start]', blockSave: 'hard' }],
  });
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('referenced-field: initially blocked', ev._prevented === true);
  // move START earlier so end >= start becomes true, without touching end
  start.value = '2024-01-01';
  start.fire('change');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('referenced-field change re-checks live -> unblocked', ev._prevented === false);
}

// ---- 3) constraint on a DROPDOWN (field-type extension) ---------------------
{
  const grade = makeEl('select'); grade.name = 'grade'; grade.value = '9'; // 9 = "unknown", disallowed
  const env = boot([grade], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['grade'], assert: "[grade]<>'9'",
              message: 'Please choose a real grade', blockSave: 'hard' }],
  });
  const msg = cMsg(env, 'grade');
  check('dropdown constraint attaches (anchored on <select>)', msg && msg.getAttribute('role') === 'status');
  check('dropdown assert false: flagged', /choose a real grade/.test(msg.innerHTML) && grade.getAttribute('aria-invalid') === 'true');
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('dropdown assert false: blocked', ev._prevented === true);
  grade.value = '2';
  grade.fire('change');
  check('dropdown assert true: OK', /OK/.test(msg.innerHTML));
  ev = submitEv(); env.doc.fire('submit', ev);
  check('dropdown assert true: save allowed', ev._prevented === false);
}

// ---- 4) "when" gate: constraint inert while the gate is false ---------------
{
  const active = makeEl('select'); active.name = 'active'; active.value = '0';
  const end = makeEl('input'); end.name = 'end'; end.value = '2000-01-01';
  const start = makeEl('input'); start.name = 'start'; start.value = '2024-01-01';
  const env = boot([active, end, start], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['end'], assert: '[end]>=[start]',
              when: "[active]='1'", blockSave: 'hard' }],
  });
  const msg = cMsg(env, 'end');
  check('when false: constraint inert despite a violated assert', msg.style.display === 'none');
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('when false: save never trapped', ev._prevented === false);
  active.value = '1';
  active.fire('change');
  check('when true: constraint now enforced', end.getAttribute('aria-invalid') === 'true');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('when true: hard block traps the save', ev._prevented === true);
}

// ---- 5) MODE COMPOSITION: check rule + constraint rule on the SAME field ----
{
  const pid = makeEl('input'); pid.name = 'pid'; pid.value = 'AB1234';   // matches the check pattern
  const pid2 = makeEl('input'); pid2.name = 'pid2'; pid2.value = 'ZZ9999';
  const env = boot([pid, pid2], {
    singleFields: [], pooledFields: [],
    rules: [
      { type: 'single', fields: ['pid'], algorithm: 'none', idPattern: '[A-Z]{2}[0-9]{4}', blockSave: 'hard' },
      { type: 'constraint', fields: ['pid'], assert: '[pid]=[pid2]',
        message: 'The two IDs must match', blockSave: 'hard' },
    ],
  });
  // no "listed in more than one rule" config error should appear
  check('compose: no false duplicate notice', !env.allEls.some((e) => e.id === 'uvalidate-config-errors'));
  // check passes (pattern ok) but constraint fails (pid != pid2) -> blocked by constraint
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('compose: constraint independently blocks (check ok, assert bad)', ev._prevented === true);
  // make them match -> both pass -> allowed
  pid2.value = 'AB1234';
  pid2.fire('change');
  pid.fire('change');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('compose: both pass -> save allowed', ev._prevented === false);
  // break the CHECK (bad pattern) while keeping the assert satisfied (pid==pid2):
  // a passing constraint must NOT clear the check rule's block
  pid.value = 'XX'; pid2.value = 'XX';
  pid2.fire('change'); pid.fire('change');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('compose: passing constraint does NOT clear a failing check block', ev._prevented === true);
}

// ---- 6) branched constraints (two @UVASSERT, different "when") --------------
{
  const t = makeEl('select'); t.name = 't'; t.value = '1';
  const x = makeEl('input'); x.name = 'x'; x.value = '-5';
  const env = boot([t, x], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['x'],
      branches: [
        { assert: "[x]>'0'", when: "[t]='1'", blockSave: 'hard', message: 'Must be positive when t=1' },
        { assert: "[x]<'0'", when: "[t]='2'", blockSave: 'hard', message: 'Must be negative when t=2' },
      ] }],
  });
  const msg = cMsg(env, 'x');
  check('branch t=1: the "positive" branch is active and violated', /positive/.test(msg.innerHTML));
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('branch t=1: blocked', ev._prevented === true);
  t.value = '2';
  t.fire('change');
  check('branch t=2: the "negative" branch now applies and is satisfied (-5<0)', /OK/.test(msg.innerHTML));
  ev = submitEv(); env.doc.fire('submit', ev);
  check('branch t=2: save allowed', ev._prevented === false);
}

// ---- 7) constraint with no condition -> visible config error ---------------
{
  const x = makeEl('input'); x.name = 'x'; x.value = 'v';
  const env = boot([x], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['x'] }],
  });
  const holder = env.holders['x'];
  const cfg = holder.children.find((c) => c.id && /-cfg$/.test(c.id));
  check('no-assert constraint: config error region under the field', !!cfg && /condition/.test(cfg.innerHTML));
}

// ---- 8) generic fallback message when none is supplied ---------------------
{
  const a = makeEl('input'); a.name = 'a'; a.value = '5';
  const b = makeEl('input'); b.name = 'b'; b.value = '9';
  const env = boot([a, b], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['a'], assert: '[a]>=[b]', blockSave: 'off' }],
  });
  const msg = cMsg(env, 'a');
  check('no message: generic wording shown, still flagged', /fails its validation rule/.test(msg.innerHTML));
}

// ---- 9) CROSS-FORM, entitled viewer: the server bakes the off-page value in
//         as a ['lit', …] operand and the comparison stays LIVE. Only end_date
//         is in the DOM — start_date lives on another instrument. -----------
{
  const end = makeEl('input'); end.name = 'end_date'; end.value = '';
  const env = boot([end], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['end_date'], assert: '[end_date]>=[start_date]',
              assertAst: ['cmp', '>=', ['ref', 'end_date', null], ['lit', '2026-05-10']],
              /* the server always emits this alongside a baked literal */
              snapshotFields: ['start_date'],
              message: 'End date must be on or after the start date', blockSave: 'hard' }],
  });
  const msg = cMsg(env, 'end_date');
  check('cross-form: blank field is inert', msg.style.display === 'none');

  // the regression that started this: typing a CORRECT value must clear
  end.value = '2026-06-01';
  end.fire('change');
  check('cross-form: a valid value shows OK (was falsely flagged before 1.6.0)',
    /OK/.test(msg.innerHTML));
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('cross-form: a correct save is allowed (was hard-blocked before 1.6.0)',
    ev._prevented === false);

  // and a wrong value must still be FLAGGED live, though advisory-only
  end.value = '2020-01-01';
  end.fire('change');
  check('cross-form: an invalid value is flagged live',
    /on or after the start date/.test(msg.innerHTML));
  ev = submitEv(); env.doc.fire('submit', ev);
  /* ADVISORY: the referenced value is a page-load snapshot, so it never drives
     a block even at blockSave:"hard". The audit is the enforcement record. */
  check('cross-form: flagging it does NOT block the save (advisory)',
    ev._prevented === false);
  check('cross-form: the message names the snapshot field and says it does not block',
    /start_date/.test(msg.innerHTML) && /does not block/.test(msg.innerHTML));

  // back and forth keeps working (the verdict is not frozen)
  end.value = '2026-07-07';
  end.fire('change');
  check('cross-form: verdict tracks the field both ways', /OK/.test(msg.innerHTML));
}

// ---- 10) DEFERRED (survey, or no rights to the referenced form): the server
//          could not disclose the value, so the client states no verdict and
//          never blocks. The post-save audit is the enforcement point. ------
{
  const end = makeEl('input'); end.name = 'end_date'; end.value = '';
  const env = boot([end], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['end_date'], assert: '[end_date]>=[start_date]',
              assertAst: ['const', false], deferred: true,
              message: 'End date must be on or after the start date', blockSave: 'hard' }],
  });
  const msg = cMsg(env, 'end_date');
  check('deferred: inert at load', msg.style.display === 'none');

  end.value = '2026-06-01';
  end.fire('change');
  check('deferred: a correct value is NOT falsely flagged', !/on or after/.test(msg.innerHTML));
  check('deferred: no verdict is stated at all', msg.style.display === 'none');
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('deferred: the save is never blocked, whatever blockSave said',
    ev._prevented === false);

  // even a value the frozen const would have called invalid must not block
  end.value = '2020-01-01';
  end.fire('change');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('deferred: still never blocks (server audit enforces)', ev._prevented === false);
  check('deferred: aria-invalid is not asserted', end.getAttribute('aria-invalid') !== 'true');

  /* A deferred rule forces blockSave to "off" in makeVariant, so firstBlock is
     "off" and the factory registers NO save-guard entry for the field at all.
     inert() would keep the guard disarmed anyway, but that belt-and-braces is
     exactly why this needs its own assertion: without it, dropping the
     blockSave override is a silent no-op that leaves a phantom blocker in the
     guard for every deferred field on the page. */
  const items = (env.NS.guard && env.NS.guard.items) || [];
  check('deferred: registers no save-guard entry at all',
    items.filter((i) => i.__qridFieldName === 'end_date').length === 0);
}

// ---- 11) BRANCHED cross-form: deferral is per BRANCH, not per rule --------
//          branch t=1 references a field this viewer may not read (deferred);
//          branch t=2 references one they may (baked literal, live).
{
  const t = makeEl('input'); t.name = 't'; t.value = '1';
  const v = makeEl('input'); v.name = 'v'; v.value = '';
  const env = boot([t, v], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['v'], branches: [
      { when: "[t]='1'", assert: '[v]=[secret]', assertAst: ['const', false], deferred: true,
        message: 'secret branch', blockSave: 'hard' },
      { when: "[t]='2'", assert: '[v]=[open]',
        assertAst: ['cmp', '=', ['ref', 'v', null], ['lit', 'OPENVAL']],
        message: 'open branch', blockSave: 'hard' },
    ] }],
  });
  const msg = cMsg(env, 'v');

  // branch 1 active (deferred): anything typed is inert and never blocks
  v.value = 'ANYTHING'; v.fire('change');
  check('branch deferral: the deferred branch states no verdict',
    msg.style.display === 'none');
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('branch deferral: the deferred branch never blocks', ev._prevented === false);

  // switch to branch 2 (live): the same field now validates for real
  t.value = '2'; t.fire('change');
  v.value = 'WRONGVAL'; v.fire('change');
  check('branch deferral: the live branch flags a wrong value',
    /open branch/.test(msg.innerHTML));
  ev = submitEv(); env.doc.fire('submit', ev);
  check('branch deferral: the live branch DOES block', ev._prevented === true);

  v.value = 'OPENVAL'; v.fire('change');
  check('branch deferral: the live branch clears on the right value', /OK/.test(msg.innerHTML));
  ev = submitEv(); env.doc.fire('submit', ev);
  check('branch deferral: and allows the save', ev._prevented === false);

  // back to the deferred branch — the block must not linger from branch 2
  t.value = '1'; t.fire('change');
  v.value = 'WRONGVAL'; v.fire('change');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('branch deferral: switching back to deferred releases the block',
    ev._prevented === false);
}

// ---- 12) a DEFERRED constraint must not disarm a COMPOSED check rule ------
//          modes compose and keep independent block state: deferring the
//          constraint must not buy the check rule a free pass.
{
  const f = makeEl('input'); f.name = 'idf'; f.value = '';
  const env = boot([f], {
    singleFields: [], pooledFields: [],
    rules: [
      { type: 'constraint', fields: ['idf'], assert: '[idf]=[secret]',
        assertAst: ['const', false], deferred: true,
        message: 'deferred constraint', blockSave: 'hard' },
      // pattern-only (algorithm "none") so this half of the test turns purely
      // on the composed rule being satisfiable, not on check-character
      // arithmetic that a future scheme change could invalidate.
      { type: 'single', fields: ['idf'], algorithm: 'none',
        idPattern: '[1-8][A-Z]{3}-[0-9A-Z]{6}', blockSave: 'hard' },
    ],
  });
  f.value = 'NOT-A-VALID-ID'; f.fire('change');
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('compose: a deferred constraint does NOT release the check rule\'s block',
    ev._prevented === true);

  // The discriminating half: with the pattern satisfied, the ONLY thing that
  // could still hold the save is the deferred constraint (frozen const false).
  // If deferral regressed this would block, so this half fails where the first
  // half cannot.
  f.value = '8QRS-55555E'; f.fire('change');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('compose: with the check rule satisfied, the deferred constraint alone never blocks',
    ev._prevented === false);
}

// ---- 13) M-04 BLANK PARITY: what counts as "no answer" must be the SAME on
//          both sides. The client decides inertness with QRID_whenTrim, whose
//          charlist is " \t\r\n" — exactly what BOTH evaluators trim with
//          before comparing (QRID_whenCompare in js/engine.js,
//          Logic::compare in php/Logic.php) and exactly what the server's
//          constraint branch skips a blank value with
//          (UniversalValidator.php: trim((string) $value, " \t\r\n") === ''
//          -> continue).
//
//          Before the fix the client used String.prototype.trim, which ALSO
//          strips Unicode spaces (U+00A0 and friends). A field holding a
//          single NBSP therefore went silently inert in the browser while the
//          server — trimming ASCII whitespace only — still compared "\u00A0"
//          against the assert, found it false, and logged a violation the user
//          was never shown.
//
//          Per host value, what each runtime must now do:
//            " "        client inert    server skips (trim -> "")     AGREE
//            "\t"       client inert    server skips                  AGREE
//            "\r\n"     client inert    server skips                  AGREE
//            "\u00A0"   client JUDGES   server judges: NBSP is not in
//                                        the charlist, so it survives
//                                        the trim, and [x]='OK' is false  AGREE
//          The claim is not that NBSP is better treated as a real value — it
//          is that the two runtimes must not disagree about it.
//
//          The NBSP host value is written as an escape on purpose: a
//          literal U+00A0 in this source would be invisible, and one stray
//          editor normalization away from silently collapsing this case
//          into the plain-space case above it.
{
  const HOSTS = [
    { label: 'a single space', value: ' ', inert: true },
    { label: 'a tab', value: '\t', inert: true },
    { label: 'a CRLF', value: '\r\n', inert: true },
    { label: 'a Unicode NBSP (U+00A0)', value: '\u00A0', inert: false },
  ];
  for (const host of HOSTS) {
    const x = makeEl('input'); x.name = 'x'; x.value = host.value;
    const env = boot([x], {
      singleFields: [], pooledFields: [],
      rules: [{ type: 'constraint', fields: ['x'], assert: "[x]='OK'",
                message: 'x must be OK', blockSave: 'hard' }],
    });
    const msg = cMsg(env, 'x');
    const ev = submitEv(); env.doc.fire('submit', ev);
    if (host.inert) {
      // a fresh boot, so an untouched region proves no verdict was ever stated
      check(`M-04: ${host.label} is blank on BOTH sides -> inert, no verdict`,
        msg.style.display === 'none' && msg.innerHTML === '' &&
        x.getAttribute('aria-invalid') === null);
      check(`M-04: ${host.label} never traps the save`, ev._prevented === false);
    } else {
      check(`M-04: ${host.label} is blank on NEITHER side -> judged and flagged`,
        /x must be OK/.test(msg.innerHTML) && x.getAttribute('aria-invalid') === 'true');
      check(`M-04: ${host.label} blocks in the browser exactly as the server would`,
        ev._prevented === true);
    }
  }
}

// ---- 14) M-02 SNAPSHOT DIAGNOSTIC (data-entry form): off-page operands are
//          baked once, when the page is built. Naming them on a failure lets
//          the user tell a real violation from a stale read (someone edited
//          the other form in another tab) and reload — without it a wrong hard
//          block is a dead end with no explanation.
{
  const end = makeEl('input'); end.name = 'end_date'; end.value = '2020-01-01';
  const env = boot([end], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['end_date'], assert: '[end_date]>=[start_date]',
              assertAst: ['cmp', '>=', ['ref', 'end_date', null], ['lit', '2026-05-10']],
              snapshotFields: ['start_date'],
              message: 'End date must be on or after the start date', blockSave: 'hard' }],
  });
  const msg = cMsg(env, 'end_date');
  check('M-02: the failure still leads with the designer\'s own message',
    /on or after the start date/.test(msg.innerHTML));
  check('M-02: the failure names the off-page field it was compared against',
    /start_date/.test(msg.innerHTML));
  check('M-02: and says the value was read when this page was opened',
    /read when this page was opened/.test(msg.innerHTML));

  // a PASS needs no caveat: the note exists to explain a block, not to nag
  end.value = '2026-06-01';
  end.fire('change');
  check('M-02: no snapshot note on a passing value',
    /OK/.test(msg.innerHTML) && !/start_date/.test(msg.innerHTML));
}

// ---- 15) M-02 on a SURVEY: same rule, same block, generic wording. A
//          respondent cannot act on "start_date" and must not learn the name
//          of a field on an instrument they were never shown (the same muting
//          the branch-conflict and config-error paths already do).
{
  const end = makeEl('input'); end.name = 'end_date'; end.value = '2020-01-01';
  const env = boot([end], {
    singleFields: [], pooledFields: [], context: 'survey',
    rules: [{ type: 'constraint', fields: ['end_date'], assert: '[end_date]>=[start_date]',
              assertAst: ['cmp', '>=', ['ref', 'end_date', null], ['lit', '2026-05-10']],
              snapshotFields: ['start_date'],
              message: 'End date must be on or after the start date', blockSave: 'hard' }],
  });
  const msg = cMsg(env, 'end_date');
  check('M-02 survey: the respondent still gets the designer\'s message',
    /on or after the start date/.test(msg.innerHTML));
  check('M-02 survey: no off-page field name leaks to the respondent',
    !/start_date/.test(msg.innerHTML));
  check('M-02 survey: no "read when this page was opened" detail either',
    !/page was opened/.test(msg.innerHTML));
  const ev = submitEv(); env.doc.fire('submit', ev);
  /* Advisory-only: a snapshot never blocks, on a survey or a staff form. The
     verdict is stale the moment the other form changes, and nothing on this
     page can refresh it, so the save proceeds and the post-save audit is the
     record. The respondent still SEES the designer's message. */
  check('M-02 survey: a snapshot rule does not block the save',
    ev._prevented === false);
  check('M-02 survey: but the message is still shown',
    /on or after the start date/.test(msg.innerHTML));
}

// ---- 16) deferredWhy: shown to STAFF, withheld from survey respondents.
//
//          A deferred rule states no verdict, but it must still say WHY it
//          stopped checking — the server builds a human-readable reason and
//          discarding it is the same silent failure the reason exists to
//          prevent (M-05): the rule goes quiet and the only trace is a
//          module-log entry the person typing the value never sees.
//          Respondents are still told nothing: the reasons name other
//          instruments and fields, and a respondent cannot act on a design
//          problem. Neither path ever blocks.
{
  /* the shape UniversalValidator.php ships: an array of human-readable reasons
     attached to the first deferred rule (see the $notices loop). */
  const WHY = 'the "assert" condition reads [start_date], which is on a form not designated for this event';
  function bootDeferred(context) {
    const v = makeEl('input'); v.name = 'v'; v.value = '';
    const cfg = {
      singleFields: [], pooledFields: [],
      rules: [{ type: 'constraint', fields: ['v'], assert: '[v]=[start_date]',
                assertAst: ['const', false], deferred: true, deferredWhy: [WHY],
                message: 'v must match the start date', blockSave: 'hard' }],
    };
    if (context) cfg.context = context;
    const env = boot([v], cfg);
    return { env: env, v: v, msg: cMsg(env, 'v') };
  }

  const s = bootDeferred('survey');
  s.v.value = 'ANYTHING';
  s.v.fire('change');
  check('deferredWhy: the reason is never rendered to a survey respondent',
    !/designated for this event/.test(s.msg.innerHTML) && !/start_date/.test(s.msg.innerHTML));
  check('deferredWhy: the survey region states no verdict at all',
    s.msg.style.display === 'none' && s.msg.innerHTML === '');

  const d = bootDeferred(null);
  d.v.value = 'ANYTHING';
  d.v.fire('change');
  check('deferredWhy: staff DO see the reason on a data-entry form',
    /designated for this event/.test(d.msg.innerHTML));
  /* The wording must NOT promise a later check. A rule deferred for an
     unresolved reference is skipped by the audit too (it emits an
     "unconfigurable" note and returns), so "still checked after the save" was
     false — the same overstatement class as calling deferral "enforcement". */
  check('deferredWhy: staff are told the rule is NOT checked',
    /not being checked/i.test(d.msg.innerHTML));
  check('deferredWhy: and that saving does not check it either',
    /not checked after saving/i.test(d.msg.innerHTML));
  check('deferredWhy: it does NOT promise a post-save check',
    !/still checked after the save/i.test(d.msg.innerHTML));
  check('deferredWhy: it points at the study team, who must fix the rule',
    /study team/i.test(d.msg.innerHTML));
  check('deferredWhy: it is shown as a notice, not as a pass/fail verdict',
    !/OK\./.test(d.msg.innerHTML) && d.v.getAttribute('aria-invalid') !== 'true');
  const ev = submitEv(); d.env.doc.fire('submit', ev);
  check('deferredWhy: the deferred rule still never blocks the save',
    ev._prevented === false);
}

// ---- 17) H-01: an unresolved BRANCH SELECTOR must not hand control to the
//          fallback. A false gate is merely inert for a plain rule, but for a
//          branched one it ACTIVATES the else branch, which then enforced --
//          flagging the field and blocking the save for a rule the designer
//          never meant to apply here. The server now marks every branch (and the
//          rule) deferred; the client must honour that on all of them.
{
  const WHY = ['references "[b_open]", which is on a different repeating instrument.'];
  const v = makeEl('input'); v.name = 'a_val'; v.value = 'X';
  const env = boot([v], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['a_val'], deferred: true, deferredWhy: WHY,
      branches: [
        { when: "[b_open]='SPECIAL'", assert: "[a_val]='X'", assertAst: ['cmp','=',['ref','a_val',null],['lit','X']],
          whenAst: ['const', false], deferred: true, deferredWhy: WHY,
          message: 'SPECIAL-branch', blockSave: 'hard' },
        { when: null, assert: "[a_val]='Y'", assertAst: ['cmp','=',['ref','a_val',null],['lit','Y']],
          deferred: true, deferredWhy: WHY,
          message: 'FALLBACK-else', blockSave: 'hard' },
      ] }],
  });
  const msg = cMsg(env, 'a_val');
  check('H-01: the fallback branch does NOT flag the field',
    !/FALLBACK-else/.test(msg.innerHTML));
  check('H-01: aria-invalid is not asserted', v.getAttribute('aria-invalid') !== 'true');
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('H-01: the fallback branch does NOT block the save', ev._prevented === false);
  check('H-01: staff are told the rule is not being checked',
    /not being checked/i.test(msg.innerHTML));
  check('H-01: and the reason names the blocking field',
    /b_open/.test(msg.innerHTML));
}

// ---- 18) the same, on a SURVEY: still no block, and no field names leak -----
{
  const WHY = ['references "[b_open]", which is on a different repeating instrument.'];
  const v = makeEl('input'); v.name = 'a_val'; v.value = 'X';
  const env = boot([v], {
    singleFields: [], pooledFields: [], context: 'survey',
    rules: [{ type: 'constraint', fields: ['a_val'], deferred: true, deferredWhy: WHY,
      branches: [
        { when: "[b_open]='SPECIAL'", assert: "[a_val]='X'", assertAst: ['cmp','=',['ref','a_val',null],['lit','X']],
          whenAst: ['const', false], deferred: true, deferredWhy: WHY,
          message: 'SPECIAL-branch', blockSave: 'hard' },
        { when: null, assert: "[a_val]='Y'", assertAst: ['cmp','=',['ref','a_val',null],['lit','Y']],
          deferred: true, deferredWhy: WHY, message: 'FALLBACK-else', blockSave: 'hard' },
      ] }],
  });
  const msg = cMsg(env, 'a_val');
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('H-01 survey: no block', ev._prevented === false);
  check('H-01 survey: no off-page field name leaks', !/b_open/.test(msg.innerHTML));
}

// ---- HIGH-03: two modes on ONE field compose instead of clobbering ---------
// A check rule and a constraint rule may both govern a field (README: "modes
// compose"). Each attaches its own status region and its own save guard, but the
// OUTLINE and aria-invalid live on the shared input, so whichever validator ran
// last used to decide what the field looked like. A field holding an invalid ID
// could be painted green and announced valid because the constraint on the same
// field happened to hold — while the check rule's blocker still, correctly,
// refused the save. Nothing in the suite covered a field under two modes.
{
  const other = makeEl('input'); other.name = 'other'; other.value = '5';
  const id = makeEl('input'); id.name = 'study_id'; id.value = '';
  const env = boot([id, other], {
    singleFields: [], pooledFields: [],
    rules: [
      { type: 'single', fields: ['study_id'], algorithm: 'iso7064_mod37_36', blockSave: 'hard' },
      { type: 'constraint', fields: ['study_id'], assert: "[other]='5'",
        message: 'other must be 5', blockSave: 'hard' },
    ],
  });

  // (a) two regions, two DISTINCT ids, each named once in aria-describedby.
  const regions = env.holders['study_id'].children.filter(
    (e) => e.getAttribute && e.id && /^uvalidate-msg-/.test(e.id));
  const ids = regions.map((e) => e.id);
  check('HIGH-03: both modes attached a region', regions.length === 2);
  check('HIGH-03: region ids are distinct', new Set(ids).size === ids.length);
  check('HIGH-03: the check region keeps the bare id', ids.indexOf('uvalidate-msg-study_id') !== -1);
  check('HIGH-03: the constraint region is namespaced', ids.indexOf('uvalidate-msg-study_id-c') !== -1);
  const desc = (id.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
  check('HIGH-03: aria-describedby names both regions', desc.length === 2);
  check('HIGH-03: aria-describedby has no duplicate token',
    new Set(desc).size === desc.length);
  for (const rid of ids) {
    check('HIGH-03: aria-describedby names ' + rid, desc.indexOf(rid) !== -1);
  }

  // Mint a genuinely valid id with the engine itself, exactly as
  // tests/a11y_dom_js.cjs does, so the CHECK rule is satisfied.
  const MINT = env.NS.engine.makeScheme({ algorithm: 'iso7064_mod37_36',
    source: 'normalized_id', placement: 'append', enabled: true,
    normalize_rules: { strip_delimiters: '', uppercase: true,
                       unify_unicode_dashes: true, keep_only: null } });
  const GOOD = env.NS.engine.appendCheck('0ABC0000', MINT);

  // (b) both satisfied -> the field reads valid.
  id.value = GOOD;
  id.fire('change');
  check('HIGH-03: both modes valid -> aria-invalid false',
    id.getAttribute('aria-invalid') === 'false');

  // (c) break ONLY the check rule. The constraint is still satisfied and would,
  // on its own, paint green. Red must win, and the save must be refused.
  id.value = '0ABC00001X';                 // wrong check character
  id.fire('change');
  check('HIGH-03: one mode invalid -> field reads invalid',
    id.getAttribute('aria-invalid') === 'true');
  check('HIGH-03: one mode invalid -> outline is the error colour',
    /#c62828/.test(id.style.outline));
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('HIGH-03: the failing mode still blocks the save', ev._prevented === true);

  // (d) break ONLY the constraint, with the check rule satisfied again.
  id.value = GOOD;
  id.fire('change');
  other.value = '9';
  other.fire('change');
  check('HIGH-03: the other mode invalid -> field still reads invalid',
    id.getAttribute('aria-invalid') === 'true');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('HIGH-03: the other failing mode blocks the save', ev._prevented === true);

  // (e) both satisfied again -> the field returns to valid, not stuck red.
  other.value = '5';
  other.fire('change');
  check('HIGH-03: both valid again -> aria-invalid false',
    id.getAttribute('aria-invalid') === 'false');
  check('HIGH-03: both valid again -> outline is the ok colour',
    /#2e9e44/.test(id.style.outline));
  ev = submitEv(); env.doc.fire('submit', ev);
  check('HIGH-03: save allowed once every mode is satisfied', ev._prevented === false);
}

// ---- CASE) text compares case-insensitively unless caseSensitive is true ----
// The browser twin of the hook_php.php case tests: the same rule, the same
// typed value, and only the flag differs. Checked on a plain rule and on a
// branch, because branch configs never inherit rule-level keys on the client.
{
  const run = (rule, value) => {
    const ans = makeEl('input'); ans.name = 'answer'; ans.value = value;
    const env = boot([ans], { singleFields: [], pooledFields: [], rules: [rule] });
    const ev = submitEv(); env.doc.fire('submit', ev);
    return { msg: cMsg(env, 'answer'), ans, ev };
  };
  const base = { type: 'constraint', fields: ['answer'], assert: "[answer]='yes'",
                 message: 'Answer yes', blockSave: 'hard' };

  let r = run(base, 'YES');
  check('case default: "YES" satisfies [answer]=yes', !/Answer yes/.test(r.msg.innerHTML)
    && r.ans.getAttribute('aria-invalid') !== 'true' && r.ev._prevented === false);
  r = run(base, 'no');
  check('case default: a different word is still a violation', /Answer yes/.test(r.msg.innerHTML)
    && r.ev._prevented === true);
  r = run(Object.assign({}, base, { caseSensitive: true }), 'YES');
  check('caseSensitive:true: "YES" violates [answer]=yes', /Answer yes/.test(r.msg.innerHTML)
    && r.ans.getAttribute('aria-invalid') === 'true' && r.ev._prevented === true);
  r = run(Object.assign({}, base, { caseSensitive: true }), 'yes');
  check('caseSensitive:true: the exact spelling passes', !/Answer yes/.test(r.msg.innerHTML)
    && r.ev._prevented === false);
  r = run(Object.assign({}, base, { caseSensitive: 'true' }), 'YES');
  check('caseSensitive must be strictly true (a string stays case-insensitive)',
    !/Answer yes/.test(r.msg.innerHTML));
  // a server-folded AST takes the same flag
  r = run(Object.assign({}, base, { caseSensitive: true,
    assertAst: ['cmp', '=', ['ref', 'answer', null], ['lit', 'yes']] }), 'Yes');
  check('caseSensitive:true applies to a prebuilt assertAst', /Answer yes/.test(r.msg.innerHTML));

  // the "when" gate follows the same flag. Asserted on the message text: the
  // engine writes style.cssText, which this stub never parses back into
  // style.display, so display === 'none' cannot tell a shown verdict apart.
  const gateRun = (extra) => {
    const gated = makeEl('input'); gated.name = 'site'; gated.value = 'SITE_A';
    const ans = makeEl('input'); ans.name = 'answer'; ans.value = 'no';
    const env = boot([ans, gated], { singleFields: [], pooledFields: [],
      rules: [Object.assign({}, base, { when: "[site]='site_a'" }, extra)] });
    const ev = submitEv(); env.doc.fire('submit', ev);
    return { html: cMsg(env, 'answer').innerHTML, ev };
  };
  r = gateRun({});
  check('case default: "SITE_A" satisfies the when [site]=site_a, so the assert runs',
    /Answer yes/.test(r.html) && r.ev._prevented === true);
  r = gateRun({ caseSensitive: true });
  check('caseSensitive:true: the when does not match "SITE_A", so the rule is inert',
    !/Answer yes/.test(r.html) && r.ev._prevented === false);

  // branches carry their own flag
  const b1 = makeEl('input'); b1.name = 'answer'; b1.value = 'YES';
  const bt = makeEl('input'); bt.name = 't'; bt.value = '1';
  const envB = boot([b1, bt], { singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['answer'], branches: [
      { when: "[t]='1'", assert: "[answer]='yes'", caseSensitive: true, message: 'Branch exact', blockSave: 'hard' },
      { when: null, assert: "[answer]='yes'", message: 'Branch folded', blockSave: 'hard' },
    ] }] });
  check('case: an active branch with caseSensitive:true rejects "YES"',
    /Branch exact/.test(cMsg(envB, 'answer').innerHTML));
  bt.value = '2'; bt.fire('change');
  check('case: the fallback branch without the flag accepts "YES"',
    !/Branch folded/.test(cMsg(envB, 'answer').innerHTML) && b1.getAttribute('aria-invalid') !== 'true');
}

// ---- AST-1 / AST-2 (review 2026-10-21): number fields and "exact" ------------
{
  // config.numberMarks names the form's number fields; the condition reads
  // 12,5 on a comma-decimal field as 12.5, as the server does
  const hb = makeEl('input'); hb.name = 'hb'; hb.value = '12,5';
  const tx = makeEl('input'); tx.name = 'tx'; tx.value = '12,5';
  const env = boot([hb, tx], { singleFields: [], pooledFields: [], numberMarks: { hb: 'comma' },
    rules: [{ type: 'constraint', fields: ['hb'], assert: '[hb]>=5', message: 'Hb below 5', blockSave: 'hard' },
            { type: 'constraint', fields: ['tx'], assert: '[tx]>=5', message: 'Text below 5', blockSave: 'hard' }] });
  check('AST-1: a typed 12,5 on a comma-decimal field passes [hb]>=5',
    !/Hb below 5/.test(cMsg(env, 'hb').innerHTML) && hb.getAttribute('aria-invalid') !== 'true');
  check('AST-1: the same text on a field with no mark is text, as on the server',
    /Text below 5/.test(cMsg(env, 'tx').innerHTML));
  hb.value = '4,5'; hb.fire('change');
  check('AST-1: a typed 4,5 fails [hb]>=5', /Hb below 5/.test(cMsg(env, 'hb').innerHTML));
  hb.value = '2.5E1'; hb.fire('change');
  check('AST-3: 2.5E1 on a number field is 25', !/Hb below 5/.test(cMsg(env, 'hb').innerHTML));

  // "exact": = compares character for character; without it, by value
  const a = makeEl('input'); a.name = 'pid'; a.value = '00123';
  const c = makeEl('input'); c.name = 'pid_c'; c.value = '123';
  const l = makeEl('input'); l.name = 'pid_l'; l.value = '123';
  const envX = boot([a, c, l], { singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['pid_c'], assert: '[pid]=[pid_c]', exact: true, message: 'IDs differ', blockSave: 'hard' },
            { type: 'constraint', fields: ['pid_l'], assert: '[pid]=[pid_l]', message: 'Loose differ', blockSave: 'hard' }] });
  check('AST-2: "exact" holds 00123 confirmed as 123', /IDs differ/.test(cMsg(envX, 'pid_c').innerHTML));
  check('AST-2: without "exact", 00123 equals 123 (numbers by value)', !/Loose differ/.test(cMsg(envX, 'pid_l').innerHTML));
  let ev = submitEv(); envX.doc.fire('submit', ev);
  check('AST-2: the "exact" mismatch holds the save', ev._prevented === true);
  c.value = '00123'; c.fire('change');
  check('AST-2: the same ID typed twice passes', !/IDs differ/.test(cMsg(envX, 'pid_c').innerHTML));
  c.value = 'AB12'; a.value = 'ab12'; a.fire('change'); c.fire('change');
  check('AST-2: "exact" counts letter case', /IDs differ/.test(cMsg(envX, 'pid_c').innerHTML));
}

// ---- review 2026-11-13: AST-5 line ends, AST-7 text in a number field, AST-8 exact numbers ----
{
  // AST-5: a Notes value typed here holds LF; the other form's copy, baked in
  // by the server, holds CR LF. They are the same text.
  const note = makeEl('textarea'); note.name = 'note_c'; note.value = 'line 1\nline 2';
  const envN = boot([note], { singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['note_c'], assert: '[note]=[note_c]', message: 'Notes differ', blockSave: 'hard',
              assertAst: ['cmp', '=', ['lit', 'line 1\r\nline 2'], ['ref', 'note_c', null]] }] });
  check('AST-5: LF typed here equals the CR LF saved on the other form', !/Notes differ/.test(cMsg(envN, 'note_c').innerHTML));
  let ev = submitEv(); envN.doc.fire('submit', ev);
  check('AST-5: and the save is not held', ev._prevented === false);
  note.value = 'line 1\nline 3'; note.fire('change');
  check('AST-5: a different line still differs', /Notes differ/.test(cMsg(envN, 'note_c').innerHTML));

  // AST-7: text typed into a number field fails both spellings of one rule.
  const a1 = makeEl('input'); a1.name = 'age1'; a1.value = '12O';
  const a2 = makeEl('input'); a2.name = 'age2'; a2.value = '12O';
  const envM = boot([a1, a2], { singleFields: [], pooledFields: [], numberMarks: { age1: 'point', age2: 'point' },
    rules: [{ type: 'constraint', fields: ['age1'], assert: '[age1]<=120', message: 'Plain', blockSave: 'hard' },
            { type: 'constraint', fields: ['age2'], assert: 'not([age2]>120)', message: 'Negated', blockSave: 'hard' }] });
  check('AST-7: [age]<=120 flags 12O', a1.getAttribute('aria-invalid') === 'true');
  check('AST-7: not([age]>120) flags 12O too', a2.getAttribute('aria-invalid') === 'true');
  check('AST-7: both say the value is not a number', /not a number/.test(cMsg(envM, 'age1').innerHTML) && /not a number/.test(cMsg(envM, 'age2').innerHTML));
  ev = submitEv(); envM.doc.fire('submit', ev);
  check('AST-7: the save is held', ev._prevented === true);
  a1.value = '50'; a2.value = '50'; a1.fire('change'); a2.fire('change');
  check('AST-7: a number in range passes both', a1.getAttribute('aria-invalid') === 'false' && a2.getAttribute('aria-invalid') === 'false');
  a2.value = '500'; a2.fire('change');
  check('AST-7: a number out of range still fails the negated spelling', a2.getAttribute('aria-invalid') === 'true');

  // AST-8: "exact" reads a number field as typed, and a date as REDCap stores it.
  const n1 = makeEl('input'); n1.name = 'n1'; n1.value = '100';
  const n2 = makeEl('input'); n2.name = 'n2'; n2.value = '1e2';
  const n3 = makeEl('input'); n3.name = 'n3'; n3.value = '1e2';
  const d1 = makeEl('input'); d1.name = 'd1'; d1.value = '05-01-2024';
  const d2 = makeEl('input'); d2.name = 'd2'; d2.value = '05-01-2024';
  const envE = boot([n1, n2, n3, d1, d2], { singleFields: [], pooledFields: [],
    numberMarks: { n1: 'point', n2: 'point', n3: 'point' }, dateFormats: { d1: ['date', 'dmy'], d2: ['date', 'dmy'] },
    rules: [{ type: 'constraint', fields: ['n2'], assert: '[n1]=[n2]', exact: true, message: 'Exact differ', blockSave: 'hard' },
            { type: 'constraint', fields: ['n3'], assert: '[n1]=[n3]', message: 'Loose differ', blockSave: 'hard' },
            { type: 'constraint', fields: ['d2'], assert: '[d1]=[d2]', exact: true, message: 'Dates differ', blockSave: 'hard' }] });
  check('AST-8: "exact" on number fields tells 1e2 from 100', /Exact differ/.test(cMsg(envE, 'n2').innerHTML));
  check('AST-8: without "exact" they are one number', !/Loose differ/.test(cMsg(envE, 'n3').innerHTML));
  check('AST-8: "exact" on two D-M-Y dates still compares the stored date', !/Dates differ/.test(cMsg(envE, 'd2').innerHTML));
  n2.value = '100'; n2.fire('change');
  check('AST-8: the same characters pass "exact"', !/Exact differ/.test(cMsg(envE, 'n2').innerHTML));
  d2.value = '06-01-2024'; d2.fire('change');
  check('AST-8: another day fails', /Dates differ/.test(cMsg(envE, 'd2').innerHTML));
}

// A datetime field to the second and one to the minute meet at the minute,
// shown D-M-Y or Y-M-D, as the server compares the stored values
// (Logic::sharedWhenLength).
{
  const started = makeEl('input'); started.name = 'started'; started.value = '09-12-2026 14:21';
  const result = makeEl('input'); result.name = 'result'; result.value = '09-12-2026 14:21:18';
  const t0 = makeEl('input'); t0.name = 't0'; t0.value = '2026-12-09 14:21';
  const t1 = makeEl('input'); t1.name = 't1'; t1.value = '2026-12-09 14:21:00';
  const env = boot([started, result, t0, t1], { singleFields: [], pooledFields: [],
    dateFormats: { started: ['datetime', 'dmy'], result: ['datetime_seconds', 'dmy'] },
    rules: [{ type: 'constraint', fields: ['result'], assert: '[result]>=[started]', message: 'Result before start', blockSave: 'hard' },
            { type: 'constraint', fields: ['t1'], assert: '[t1]=[t0]', message: 'Not the same time', blockSave: 'hard' }] });
  check('minute: a result 18 seconds into the start minute passes', !/Result before start/.test(cMsg(env, 'result').innerHTML));
  check('minute: 14:21:00 equals 14:21', !/Not the same time/.test(cMsg(env, 't1').innerHTML));
  result.value = '09-12-2026 14:20:59'; result.fire('change');
  check('minute: a result in the minute before the start fails', /Result before start/.test(cMsg(env, 'result').innerHTML));
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('minute: the save is held', ev._prevented === true);
  result.value = '09-12-2026 14:21:00'; result.fire('change');
  check('minute: a result at 14:21:00 passes', !/Result before start/.test(cMsg(env, 'result').innerHTML));
  t1.value = '2026-12-09 14:21:59'; t1.fire('change');
  check('minute: 14:21:59 is in 14:21', !/Not the same time/.test(cMsg(env, 't1').innerHTML));
  t1.value = '2026-12-09 14:22:00'; t1.fire('change');
  check('minute: 14:22:00 is not', /Not the same time/.test(cMsg(env, 't1').innerHTML));
}

// A date field and a datetime field meet at the day, in any display format, and "by"
// with a unit compares two datetimes by it. Off-page dates arrive as literals.
{
  const visit = makeEl('input'); visit.name = 'visit'; visit.value = '09-12-2026';
  const xray = makeEl('input'); xray.name = 'xray'; xray.value = '12-09-2026 08:15';
  const d0 = makeEl('input'); d0.name = 'd0'; d0.value = '2026-12-09 08:00';
  const d1 = makeEl('input'); d1.name = 'd1'; d1.value = '2026-12-09 17:30';
  const env = boot([visit, xray, d0, d1], { singleFields: [], pooledFields: [],
    dateFormats: { visit: ['date', 'dmy'], xray: ['datetime', 'mdy'] },
    rules: [{ type: 'constraint', fields: ['xray'], assert: '[xray]<=[visit]', message: 'X-ray after the visit', blockSave: 'hard' },
            { type: 'constraint', fields: ['d1'], assert: '[d1]=[d0] by day', message: 'Another day', blockSave: 'hard' },
            { type: 'constraint', fields: ['d0'], assert: '[d0]>=[off]', message: 'Before the consent',
              assertAst: ['cmp', '>=', ['ref', 'd0', null], ['lit', '2026-12-09'] ] }] });
  check('day: an X-ray at 08:15 on the visit day passes', !/X-ray after/.test(cMsg(env, 'xray').innerHTML));
  check('day: the same day by day', !/Another day/.test(cMsg(env, 'd1').innerHTML));
  check('day: a datetime on the day of an off-page date passes', !/Before the consent/.test(cMsg(env, 'd0').innerHTML));
  xray.value = '12-10-2026 00:00'; xray.fire('change');
  check('day: the first minute of the next day fails', /X-ray after/.test(cMsg(env, 'xray').innerHTML));
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('day: the save is held', ev._prevented === true);
  visit.value = '10-12-2026'; visit.fire('change');
  check('day: a visit moved to that day passes again', !/X-ray after/.test(cMsg(env, 'xray').innerHTML));
  d1.value = '2026-12-10 00:00'; d1.fire('change');
  check('day: by day tells the next day', /Another day/.test(cMsg(env, 'd1').innerHTML));
  d0.value = '2026-12-08 23:59'; d0.fire('change');
  check('day: the day before an off-page date fails', /Before the consent/.test(cMsg(env, 'd0').innerHTML));
}

// ---- survey page shape (AST-5): placeholder texts, names kept as present only ----
// A survey page's config carries no condition text next to a settled answer,
// and a snapshot without its field names (ModeRegistry::clientShape). The
// page must judge exactly as it did with the full config.
{
  const q = makeEl('input'); q.name = 's_q'; q.value = '1';
  const env = boot([q], {
    singleFields: [], pooledFields: [], context: 'survey',
    rules: [{ type: 'constraint', fields: ['s_q'], when: '(condition)', whenAst: ['const', true],
              assert: '(condition)', assertAst: ['cmp', '>', ['ref', 's_q', null], ['lit', '3']],
              snapshotFields: [''], message: 'Answer it', blockSave: 'hard' }],
  });
  const msg = cMsg(env, 's_q');
  check('survey shape: a settled gate with a placeholder text still applies the rule', /Answer it/.test(msg.innerHTML));
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('survey shape: a snapshot without names still makes the rule advisory', ev._prevented === false);
  check('survey shape: no console error for the placeholder', env.consoleErrors.length === 0);
  q.value = '5'; q.fire('change');
  check('survey shape: the live test still reads the field', !/Answer it/.test(msg.innerHTML));
}
{
  const q = makeEl('input'); q.name = 's_q'; q.value = '1';
  const env = boot([q], {
    singleFields: [], pooledFields: [], context: 'survey',
    rules: [{ type: 'constraint', fields: ['s_q'], when: '(condition)', whenAst: ['const', false],
              assert: '(condition)', assertAst: ['cmp', '>', ['ref', 's_q', null], ['lit', '3']],
              message: 'Answer it', blockSave: 'hard' }],
  });
  check('survey shape: a gate settled false leaves the rule inert', !/Answer it/.test(cMsg(env, 's_q').innerHTML));
}
{
  // A rule deferred as a whole arrives with a placeholder and a fixed constant.
  const dose = makeEl('input'); dose.name = 's_dose'; dose.value = '55';
  const env = boot([dose], {
    singleFields: [], pooledFields: [], context: 'survey',
    rules: [{ type: 'constraint', fields: ['s_dose'], assert: '(condition)', assertAst: ['const', true],
              deferred: true, message: 'Too much', blockSave: 'hard' }],
  });
  const msg = cMsg(env, 's_dose');
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('survey shape: a rule deferred as a whole shows nothing and blocks nothing',
    !/Too much|not set up|unavailable/.test(msg ? msg.innerHTML : '') && ev._prevented === false && env.consoleErrors.length === 0);
}

// ---- LIVE-5 (review 2026-10-21): name the real cause -------------------------
{
  // Text in a number field fails [dose]<=100; the rule's message would call it
  // "above the maximum".
  const dose = makeEl('input'); dose.name = 'dose'; dose.value = 'abc';
  const env = boot([dose], { singleFields: [], pooledFields: [], numberMarks: { dose: 'point' },
    rules: [{ type: 'constraint', fields: ['dose'], assert: '[dose]<=100', message: 'Above the maximum of 100', blockSave: 'hard' }] });
  check('LIVE-5: text in a number field reads "not a number"',
    /This value is not a number\./.test(cMsg(env, 'dose').innerHTML) && !/Above the maximum/.test(cMsg(env, 'dose').innerHTML)
    && dose.getAttribute('aria-invalid') === 'true');
  dose.value = '150'; dose.fire('change');
  check('LIVE-5: a number past the limit keeps the rule message', /Above the maximum of 100/.test(cMsg(env, 'dose').innerHTML));
  dose.value = '1e3'; dose.fire('change');
  check('LIVE-5: an exponent is a number', /Above the maximum of 100/.test(cMsg(env, 'dose').innerHTML));
  // The same text in a field that holds no number keeps the message.
  const t = makeEl('input'); t.name = 'tdose'; t.value = 'abc';
  const envT = boot([t], { singleFields: [], pooledFields: [],
    rules: [{ type: 'constraint', fields: ['tdose'], assert: '[tdose]<=100', message: 'Above the maximum of 100', blockSave: 'hard' }] });
  check('LIVE-5: a field with no number mark keeps the rule message', /Above the maximum of 100/.test(cMsg(envT, 'tdose').innerHTML));
}
{
  // A full-width digit or an invisible character is not a check-character typo.
  const ids = { wide: '\uFF10ABC00001X', zw: '0ABC0\u200B0001X', typo: '0ABC00001X' };
  const out = {};
  for (const k of Object.keys(ids)) {
    const sid = makeEl('input'); sid.name = 'sid_' + k; sid.value = ids[k];
    const env = boot([sid], { singleFields: [], pooledFields: [],
      rules: [{ type: 'single', fields: ['sid_' + k], algorithm: 'iso7064_mod37_36', blockSave: 'hard' }] });
    out[k] = env.holders['sid_' + k].children[1].innerHTML;
  }
  check('LIVE-5: a full-width digit is named as a character not allowed', /character that is not allowed/.test(out.wide) && !/typo/.test(out.wide));
  check('LIVE-5: a zero-width space is named the same way', /character that is not allowed/.test(out.zw));
  check('LIVE-5: an ASCII typo is still a check-character typo', /check character/i.test(out.typo) && !/not allowed/.test(out.typo));
}

console.log(`constraint_dom_js: ${n} checks, ${fail} failure(s)`);
process.exit(fail === 0 ? 0 : 1);
