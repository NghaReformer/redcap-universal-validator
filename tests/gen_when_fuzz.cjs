/*
 * gen_when_fuzz.cjs — regenerate tests/when_fuzz.json.
 *
 * The hand-curated tests/when_fixture.json locks the cases a human thought of.
 * This adds the ones nobody thought of: a seeded generator builds conditions
 * from the grammar AND mutates them into malformed ones, records what the JS
 * twin does with each, and freezes the lot. tests/when_fuzz_php.php then makes
 * php/Logic.php recompute every case and fails on ANY disagreement — accept vs
 * reject, verdict, or referenced fields.
 *
 * Deterministic (fixed seeds, own PRNG) so the fixture is stable and a failure
 * is reproducible; CI regenerates it and fails if the committed copy drifts.
 *
 * Run:  node tests/gen_when_fuzz.cjs
 */
'use strict';
const fs = require('fs');
const path = require('path');

let seed = 0;
function srand(s) { seed = s; }
function rnd() { seed = (seed * 1103515245 + 12345) & 0x7fffffff; return seed / 0x7fffffff; }
function pick(a) { return a[Math.floor(rnd() * a.length) % a.length]; }
function int(n) { return Math.floor(rnd() * n) % n; }

const FIELDS = ['a', 'b', 'c', 'stype', 'age'];
const CODES = ['1', '2', '3'];
const OPS = ['=', '<>', '!=', '>', '<', '>=', '<='];
/* values that stress the numeric-vs-string rule: leading zeros, decimals,
   signs, exponent/hex shapes PHP and JS parse differently, padding, case */
const VALS = ['', '0', '1', '2', '02', '2.0', '2.50', '10', '9', '-1', '-2', 'a', 'A',
              'yes', 'Yes', ' 2 ', '1e3', '0x10', '+3', '.5', '00', 'abc', '2x'];
const LITS = ['1', '2', '02', '9', '10', '2.5', '-1', '', 'a', 'A', 'yes', '0', '.5', '+3'];

function operand() {
  const r = rnd();
  if (r < 0.55) return '[' + pick(FIELDS) + ']';
  if (r < 0.70) return '[cb(' + pick(CODES) + ')]';
  if (r < 0.85) { const q = rnd() < 0.5 ? "'" : '"'; return q + pick(LITS) + q; }
  return pick(['1', '2', '10', '-1', '2.5']);
}
function cmp() { return operand() + ' ' + pick(OPS) + ' ' + operand(); }
/* keywords are case-insensitive: write them as REDCap users do, in any case */
function kw(w) {
  const r = rnd();
  if (r < 0.6) return w;
  if (r < 0.8) return w.toUpperCase();
  return w.charAt(0).toUpperCase() + w.slice(1);
}
function expr(depth) {
  if (depth <= 0) return cmp();
  const r = rnd();
  if (r < 0.45) return cmp();
  if (r < 0.60) return kw('not') + ' ' + expr(depth - 1);
  if (r < 0.75) return '(' + expr(depth - 1) + ')';
  const op = ' ' + kw(rnd() < 0.5 ? 'and' : 'or') + ' ';
  const parts = [];
  const n = 2 + int(2);
  for (let i = 0; i < n; i++) parts.push(expr(depth - 1));
  return parts.join(op);
}
function values() {
  const v = {};
  for (const f of FIELDS) if (rnd() < 0.75) v[f] = pick(VALS);
  if (rnd() < 0.7) {
    const m = {};
    for (const c of CODES) if (rnd() < 0.6) m[c] = rnd() < 0.5 ? '1' : '0';
    v.cb = m;
  }
  return v;
}

const MUT_BASE = [
  "[a]='1'", "[a]='1' and [b]='2'", "[a]='1' or [b]='2' and [c]='3'",
  "[a]='1' OR [b]='2' AND NOT [c]='3'", "[a]='1' && [b]='2'", "[a]='1' || [b]='2'",
  "not [a]='1'", "not([a]='1' or [b]='2')", "([a]='1' or [b]='2') and [c]='3'",
  "[cb(2)]='1'", "[age]>'17' and [age]<='65'", "[a]<>'' and [b]!='x'",
  "'1'='1'", "[a]=[b]", "[a]>-1", "[a]='2.50'",
];
const MUT_CHARS = ['[', ']', '(', ')', "'", '"', '=', '<', '>', '!', ' ', 'a', '1', '.', ',',
                   '\\', '|', '&', '+', '-', '*', '/', '%', '$', '{', '}', ';', ':', '?', '@',
                   '\t', '\n', 'é', 'and', 'or', 'not', 'datediff', '[event]'];
function mutate(s) {
  const n = 1 + int(3);
  for (let k = 0; k < n; k++) {
    const op = int(4);
    const i = int(Math.max(1, s.length));
    if (op === 0) s = s.slice(0, i) + pick(MUT_CHARS) + s.slice(i);
    else if (op === 1) s = s.slice(0, i) + s.slice(i + 1);
    else if (op === 2) s = s.slice(0, i) + pick(MUT_CHARS) + s.slice(i + 1);
    else s = s.slice(0, i) + s.slice(i, i + 1 + int(4)) + s.slice(i);
  }
  return s;
}
/* hand-picked hostile shapes the mutator is unlikely to hit */
const HOSTILE = [
  '', ' ', '\t\n', '[', ']', '[]', '[]=1', '[a]', '[a]=', '=[a]', "[a]==='1'",
  "[a]='1'; DROP TABLE x", "[a]='<script>'", "[a]='" + 'x'.repeat(600) + "'",
  '['.repeat(60) + 'a' + ']'.repeat(60), '('.repeat(50) + "[a]='1'" + ')'.repeat(50),
  "datediff([a],[b],'d')>3", "[event_1_arm_1][a]='1'", "[record-name]='x'",
  "[a]='1' and", "and [a]='1'", 'not', "not not [a]='1'", "[a]='1' [b]='2'",
  "[a]=[b]=[c]", "[a(1)(2)]='1'", "[a()]='1'", "[a(]='1'", "[a)]='1'",
  "[A]='1'", "[_a]='1'", "[1a]='1'", "[a b]='1'", "[a]  =  '1'",
  "[a]='it\\'s'", "[a]='é'", '[a]=1e3', '[a]=0x10', '[a]=.5', '[a]=+3', '[a]=-',
  "[a]='1'or[b]='2'", "[a]='1'and[b]='2'", "[cb(999999)]='1'", "[cb(-1)]='1'",
  "[cb(a b)]='1'", '*'.repeat(100), "[a]='1'".repeat(30),
];

global.window = {};
global.document = {
  addEventListener() {}, getElementsByName() { return []; },
  createElement() { return { style: {}, setAttribute() {}, appendChild() {}, insertBefore() {} }; },
  readyState: 'complete', body: { addEventListener() {} },
};
require(path.join(__dirname, '..', 'js', 'engine.js'));
const W = global.window.INSPIREUniversalValidator.whenLogic;

const cases = [];
function add(expr) {
  const v = values();
  const c = { expr: expr, values: v };
  const r = W.parse(expr);
  c.ok = !!r.ok;
  if (r.ok) {
    /* js / jsInert are the EXACT verdicts ("caseSensitive": true). The flag is
       passed explicitly: the evaluator's own default is case-insensitive. */
    c.js = W.evaluate(r.ast, v, W.BLANK_PASSES, true);
    /* BOTH polarities (CRIT-01). `js` is the @UVASSERT role and keeps its name
       and its meaning; `jsInert` is the "when" gate role. A blank operand in an
       ordered comparison is the ONE input where the two roles disagree, and the
       corpus is full of blanks ('' is in both VALS and LITS), so this is where
       the two runtimes are most likely to drift apart unnoticed. */
    c.jsInert = W.evaluate(r.ast, v, W.BLANK_INERT, true);
    /* Both roles again, case-insensitive: the module default for every rule
       condition unless its rule sets "caseSensitive": true. */
    c.jsCi = W.evaluate(r.ast, v, W.BLANK_PASSES, false);
    c.jsInertCi = W.evaluate(r.ast, v, W.BLANK_INERT, false);
    c.jsRefs = W.referencedFields(r.ast);
  }
  cases.push(c);
}
const SEEDS = [1, 7, 99, 20260715, 424242];
srand(11);
for (const h of HOSTILE) add(h);
for (const s of SEEDS) {
  srand(s);
  for (let i = 0; i < 400; i++) add(expr(1 + int(3)));      // valid by construction
  for (let i = 0; i < 400; i++) add(mutate(pick(MUT_BASE))); // mostly malformed
}
/* CASE batch, appended so every case above keeps its seed stream. The main
   pools hold few letters, so on their own they barely separate js from jsCi.
   These pools are mostly text differing only in case, plus non-ASCII values
   (literals must be ASCII, field values need not be) whose accented letters
   must NOT fold, and a few numbers and blanks so the fold meets the other
   domains. Swapped in place: VALS/LITS are read through pick() at call time. */
const CASE_SEED = 20260914;
const CASE_VALS = ['yes', 'Yes', 'YES', 'no', 'NO', 'abc', 'ABC', 'Abc', 'b', 'B', 'a1', 'A1',
                   'École', 'école', 'CAFé', 'café', 'Z', '[', '_', '', ' yes ', '2', '10'];
const CASE_LITS = ['yes', 'YES', 'No', 'abc', 'ABC', 'b', 'B', 'A1', 'z', 'Z', '_', '', '2'];
{
  const keepVals = VALS.splice(0, VALS.length, ...CASE_VALS);
  const keepLits = LITS.splice(0, LITS.length, ...CASE_LITS);
  srand(CASE_SEED);
  for (let i = 0; i < 2000; i++) add(expr(1 + int(2)));
  VALS.splice(0, VALS.length, ...keepVals);
  LITS.splice(0, LITS.length, ...keepLits);
}

/* DATE batch, appended for the same reason: dates and times of every stored
   form and near misses, and a unit after some comparisons ("by day"). */
const DATE_SEED = 20261213;
const DATE_VALS = ['2026-12-09', '2026-12-09 14:21', '2026-12-09 14:21:18', '2026-12-09 14:21:00', '2026-12-09 14:59', '2026-12-09 23:59:59',
                   '2026-12-10', '2026-12-10 00:00', '2026-11-30 23:59', '2025-12-09 14:21', '14:21', '14:21:18', '14:59', '15:00:00',
                   '2026/12/09', '2026-12-09T14:21', '9:30', '2026-12-09 14:2', '2026', ' 2026-12-09 ', '', 'abc', '2'];
const DATE_LITS = ['2026-12-09', '2026-12-09 14:21', '2026-12-09 14:21:18', '2026-12-10', '14:21', '14:21:18', '2026', '', 'abc'];
const UNITS = ['year', 'month', 'day', 'hour', 'minute', 'second'];
const BY = [' by ', ' BY ', ' By  ', '  by '];
{
  const keepVals = VALS.splice(0, VALS.length, ...DATE_VALS);
  const keepLits = LITS.splice(0, LITS.length, ...DATE_LITS);
  srand(DATE_SEED);
  for (let i = 0; i < 1000; i++) {
    /* a unit after a comparison at the end, before a ")" or before a keyword */
    let e = expr(1 + int(2));
    if (rnd() < 0.7) e = e.replace(/(?=\)|$| and | or )/gi, (m, at) => (rnd() < 0.5 && e.charAt(at - 1) !== ')') ? pick(BY) + (rnd() < 0.95 ? pick(UNITS) : pick(['days', 'week', '', 'day2'])) : '');
    add(e);
  }
  VALS.splice(0, VALS.length, ...keepVals);
  LITS.splice(0, LITS.length, ...keepLits);
}

const out = path.join(__dirname, 'when_fuzz.json');
fs.writeFileSync(out, JSON.stringify({
  note: 'GENERATED by tests/gen_when_fuzz.cjs — do not hand-edit. Seeded conditions (valid and mutated) with the JS twin\'s verdicts frozen in BOTH blank-operand roles (js = @UVASSERT, jsInert = when-gate) plus both roles case-insensitive (jsCi, jsInertCi); tests/when_fuzz_php.php makes php/Logic.php recompute them and fails on any disagreement.',
  seeds: SEEDS,
  caseSeed: CASE_SEED,
  dateSeed: DATE_SEED,
  cases: cases,
}, null, 1) + '\n');
const ok = cases.filter((c) => c.ok).length;
console.log(`gen_when_fuzz: ${cases.length} cases (accepted ${ok}, rejected ${cases.length - ok}) -> tests/when_fuzz.json`);
