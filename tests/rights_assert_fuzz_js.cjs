/*
 * rights_assert_fuzz_js.cjs - random @UVASSERT conditions, judged three ways.
 *
 * Each case is a random tree, written out as a condition text, with random
 * values. Three answers are compared:
 *   1. an oracle in this file, written from docs/action_tag_validation_examples.md
 *      ("The when condition language", Level 7) and not from the module;
 *   2. the browser engine (js/engine.js, whenLogic);
 *   3. php/Logic.php (tests/rights_assert_fuzz_php.php reads the file this writes).
 *
 *   node tests/rights_assert_fuzz_js.cjs [OUT.json] [cases] [seed] [arith 0|1]
 *   php  tests/rights_assert_fuzz_php.php OUT.json
 */
'use strict';
const fs = require('fs'), path = require('path');
global.window = {};
global.document = { addEventListener() {}, getElementsByName() { return []; },
  createElement() { return { style: {}, setAttribute() {}, appendChild() {}, insertBefore() {} }; },
  readyState: 'complete', body: { addEventListener() {} } };
require(path.join(__dirname, '..', 'js', process.env.UV_ENGINE || 'engine.js'));
const W = global.window.INSPIREUniversalValidator.whenLogic;
const out = process.argv[2] || path.join(require('os').tmpdir(), 'rights_assert_fuzz_' + process.pid + '.json'), N = +process.argv[3] || 3000;
let s0 = (+process.argv[4] || 1) >>> 0;
const ARITH = process.argv[5] !== '0';
function rnd() { s0 = (s0 + 0x6D2B79F5) >>> 0; let t = s0; t = Math.imul(t ^ (t >>> 15), t | 1); t ^= t + Math.imul(t ^ (t >>> 7), t | 61); return ((t ^ (t >>> 14)) >>> 0) / 4294967296; }
const pick = (a) => a[Math.floor(rnd() * a.length)];

/* ---- the oracle: numbers as BigInt fractions ------------------------------ */
const NUM = /^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)$/;
const EXP = /^([+-]?)([0-9]*)(?:\.([0-9]*))?[eE]([+-]?[0-9]+)$/;
function trim(v) { return String(v).replace(/^[ \t\r\n]+|[ \t\r\n]+$/g, ''); }
function lines(v) { return v.replace(/\r\n|\r/g, '\n'); }
/* a number text as [numerator, denominator], or null */
function frac(t) {
  let m = NUM.exec(t);
  if (m) {
    const neg = t[0] === '-', b = t.replace(/^[+-]/, '').split('.');
    const i = b[0] || '0', f = b[1] || '';
    const n = BigInt(i + f);
    return [neg ? -n : n, 10n ** BigInt(f.length)];
  }
  m = EXP.exec(t);
  if (m && (m[2] + (m[3] || '')) !== '') {
    const f = m[3] || '', e = parseInt(m[4], 10) - f.length;
    let n = BigInt(m[2] + f); if (m[1] === '-') n = -n;
    if (n === 0n) return [0n, 1n];
    if (Math.abs(e) > 3000) return 'big';
    return e >= 0 ? [n * 10n ** BigInt(e), 1n] : [n, 10n ** BigInt(-e)];
  }
  return null;
}
const cmpF = (a, b) => { const d = a[0] * b[1] - b[0] * a[1]; return d < 0n ? -1 : d > 0n ? 1 : 0; };
/* a field's value as the docs say a condition reads it: { text, num } */
function fieldNum(v, mark) {
  let t = trim(v);
  if (mark === 'comma' && t.split(',').length === 2 && t.indexOf('.') < 0) t = t.replace(',', '.');
  return frac(t);
}
const fold = (t) => t.replace(/[A-Z]/g, (c) => c.toLowerCase());
const bytes = (a, b) => { const c = Buffer.compare(Buffer.from(a, 'utf8'), Buffer.from(b, 'utf8')); return c; };
/* 2.7.0: two dates (with a time or without) compare at the part both hold, two times alone likewise; "by" names a coarser part */
const FAMILY = (t) => /^\d{4}-\d\d-\d\d(?: \d\d:\d\d(?::\d\d)?)?$/.test(t) ? 'date' : /^\d\d:\d\d(?::\d\d)?$/.test(t) ? 'time' : '';
const PART = { date: { year: 4, month: 7, day: 10, hour: 13, minute: 16, second: 19 }, time: { hour: 2, minute: 5, second: 8 } };
const ORD = { '<': 1, '>': 1, '<=': 1, '>=': 1 };
const opv = (op, c) => op === '=' ? c === 0 : (op === '<>' || op === '!=') ? c !== 0 : op === '<' ? c < 0 : op === '>' ? c > 0 : op === '<=' ? c <= 0 : c >= 0;
/* blank: what "no answer" gives; mixed: what a number against text gives; both flip under "not" */
function judge(t, E, blank, mode, mixed) {
  if (t.k === 'and') return t.c.every((c) => judge(c, E, blank, mode, mixed));
  if (t.k === 'or') return t.c.some((c) => judge(c, E, blank, mode, mixed));
  if (t.k === 'not') return !judge(t.c, E, !blank, mode, !mixed);
  if (t.l.k === 'ar' || t.r.k === 'ar') {
    const a = calc(t.l, E), b = calc(t.r, E);
    if (a === null || b === null) return blank;
    return opv(t.op, cmpF(a, b));
  }
  const exact = mode === 'exact' && !ORD[t.op];
  const side = (o) => {
    if (o.k === 'lit') { const x = lines(trim(o.v)); return { t: x, n: NUM.test(x) ? frac(x) : null, code: false }; }
    if (o.k === 'cb') { const v = E.values[o.f]; const x = v && typeof v === 'object' && String(v[o.code]) === '1' ? '1' : '0'; return { t: x, n: frac(x), code: false }; }
    const raw = E.values[o.f];
    const v = raw === undefined || raw === null ? '' : String(raw);
    const code = E.codes.indexOf(v.replace(/^[ \t\r\n\0\x0B]+|[ \t\r\n\0\x0B]+$/g, '')) >= 0;
    const x = lines(trim(v));
    const mark = E.numbers[o.f];
    return { t: x, n: mark ? fieldNum(v, mark) : (NUM.test(x) ? frac(x) : null), code };
  };
  const a = side(t.l), b = side(t.r);
  if (ORD[t.op] && (a.code || b.code)) return blank;
  const fam = FAMILY(a.t);
  if (fam && fam === FAMILY(b.t)) {
    const keep = Math.min(a.t.length, b.t.length, (t.by && PART[fam][t.by]) || 99);
    a.t = a.t.slice(0, keep); b.t = b.t.slice(0, keep); a.n = NUM.test(a.t) ? frac(a.t) : null; b.n = NUM.test(b.t) ? frac(b.t) : null;
  }
  if (exact) return (a.t === b.t) === (t.op === '=');
  if (a.n === 'big' || b.n === 'big') return 'skip';
  if (a.n && b.n) return opv(t.op, cmpF(a.n, b.n));
  if (ORD[t.op]) {
    if (a.t === '' || b.t === '') return blank;
    if (!!a.n !== !!b.n) return mixed;
  }
  const x = mode === false ? fold(a.t) : a.t, y = mode === false ? fold(b.t) : b.t;
  if (!!a.n !== !!b.n) return t.op !== '=';
  return opv(t.op, bytes(x, y));
}
function calc(o, E) {
  if (o.k === 'lit') return frac(trim(o.v));
  if (o.k === 'cb') {
    const v = E.values[o.f];
    if (v && typeof v === 'object' && E.codes.some((c) => String(v[c]) === '1')) return null;
    return [v && typeof v === 'object' && String(v[o.code]) === '1' ? 1n : 0n, 1n];
  }
  if (o.k === 'ref') {
    const v = E.values[o.f];
    if (v === undefined || v === null || typeof v === 'object') return null;
    const t = String(v);
    if (E.codes.indexOf(t.replace(/^[ \t\r\n\0\x0B]+|[ \t\r\n\0\x0B]+$/g, '')) >= 0) return null;
    if (trim(t) === '') return null;
    return fieldNum(t, E.numbers[o.f]);
  }
  const a = calc(o.a, E); if (a === null) return null;
  if (o.op === 'neg') return [-a[0], a[1]];
  if (o.op === 'abs') return [a[0] < 0n ? -a[0] : a[0], a[1]];
  const b = calc(o.b, E); if (b === null) return null;
  if (o.op === '+') return [a[0] * b[1] + b[0] * a[1], a[1] * b[1]];
  if (o.op === '-') return [a[0] * b[1] - b[0] * a[1], a[1] * b[1]];
  if (o.op === '*') return [a[0] * b[0], a[1] * b[1]];
  if (b[0] === 0n) return null;
  let n = a[0] * b[1], d = a[1] * b[0]; if (d < 0n) { n = -n; d = -d; }
  return [n, d];
}

/* ---- the generator --------------------------------------------------------- */
const TXT = ['a', 'b', 'c'], NUMF = ['n', 'm', 'p', 'q'], CB = 'cb', CBC = ['1', '2', 'x', '-9'];
const VALS = ['', ' ', '5', ' 5 ', '5.', '.5', '+5', '-0', '0', '00123', '123', '12,5', '12.5', '1,5', '1e3', '1E3', '2.5E1', '2,5e1', '1e', 'e5', '.e5',
  '0x10', '1,234.5', '1,2,3', ',5', '5,', '-,5', '+.5e2', '.e', '1.e2', '0e0', '-0e5', '0.0', '-0.0', '1e-3', '-1.5E-2',
  'UNK', 'unk', ' UNK ', '-99', '-99.0', 'NA', 'abc', 'ABC', 'Abc', '2024-01-05', '2024-01-05 09:00', '2024-01-05 09:00:00', '05-01-2024', '2024-02-29', '00:00', '09:30',
  '9007199254740993', '9007199254740992', '9223372036854775807', '9223372036854775808', '99999999999999999999', '0.30000000000000004', '0.3',
  ' 5', '5 ', '\u000b5', '5\u0000', '\t5\n', '１２', 'İ', 'i', 'I', '\u{1F600}', '￿', '', '1 000', "it's", '"q"', '<b>', '5\r\n',
  'a\r\nb', 'a\nb', 'a\rb', '00', '-', '+', '.', '5..', '--5', '1.5.2', '0.50', '.50', '10', '2', '1e1', '9', '09', '1.0e0', 'É', 'é', 'é', 'z', 'Z', '~', '{', '[a]', 'א', '1', '3', '7', '100'];
const NVALS = ['', '', '0', '1', '2', '3', '5', '7', '10', '-4', '0.1', '0.2', '0.3', '2.5', '2,5', '12,50', '1e2', '1E-2', '-99', 'UNK', 'abc', '007', '+3', '.5', '5.', '999999999999999999', '0.000000000000001', '33.333', ' 4 '];
const LITS = ['1', '0', '', ' ', '5', '-5', '12.5', 'UNK', 'abc', 'ABC', '2024-01-05', '100', '00123', '123', '-99', 'x y', ' 5 ', '0.5', '25', 'z', 'Z', '09:30', '0.30'];
const NLITS = ['0', '1', '2', '3', '5', '10', '0.1', '0.3', '2.5', '100', '-4', '-0.5', '0.000001', '15'];
const OPS = ['=', '<>', '!=', '<', '>', '<=', '>='];
const isNumText = (v) => /^-?[0-9]+(\.[0-9]+)?$/.test(v);
function lit() { return { k: 'lit', v: pick(LITS) }; }
function ref() {
  const r = rnd();
  if (r < 0.12) return { k: 'cb', f: CB, code: pick(CBC.slice(0, 3)) };
  return { k: 'ref', f: r < 0.6 ? pick(TXT) : pick(NUMF) };
}
function numLeaf() {
  const r = rnd();
  if (r < 0.7) return { k: 'ref', f: pick(NUMF) };
  if (r < 0.8) return { k: 'cb', f: CB, code: pick(CBC.slice(0, 3)) };
  return { k: 'lit', v: pick(NLITS), bare: true };
}
function arith(d) {
  const r = rnd();
  if (d > 2 || r < 0.25) return numLeaf();
  if (r < 0.33) return { k: 'ar', op: 'neg', a: arith(d + 1) };
  if (r < 0.42) return { k: 'ar', op: 'abs', a: arith(d + 1) };
  return { k: 'ar', op: pick(['+', '-', '*', '/', '+', '-']), a: arith(d + 1), b: arith(d + 1) };
}
function cmp() {
  const c = cmpBare();
  if (c.l.k !== 'ar' && c.r.k !== 'ar' && rnd() < 0.12) c.by = pick(['year', 'month', 'day', 'hour', 'minute', 'second']);
  return c;
}
function cmpBare() {
  if (ARITH && rnd() < 0.35) {
    const a = { k: 'ar', op: pick(['+', '-', '*', '/']), a: arith(1), b: arith(1) };
    const b = rnd() < 0.4 ? arith(1) : numLeaf();
    return rnd() < 0.5 ? { k: 'cmp', op: pick(OPS), l: a, r: b } : { k: 'cmp', op: pick(OPS), l: b, r: a };
  }
  return rnd() < 0.5 ? { k: 'cmp', op: pick(OPS), l: ref(), r: rnd() < 0.5 ? lit() : ref() }
    : { k: 'cmp', op: pick(OPS), l: rnd() < 0.3 ? lit() : ref(), r: ref() };
}
function tree(d) {
  const r = rnd();
  if (d > 2 || r < 0.35 + d * 0.15) return cmp();
  if (r < 0.6) return { k: 'not', c: tree(d + 1) };
  const n = rnd() < 0.8 ? 2 : 3, c = [];
  for (let i = 0; i < n; i++) c.push(tree(d + 1));
  return { k: r < 0.8 ? 'and' : 'or', c };
}
const sp = () => pick(['', ' ', ' ', '  ']);
const PREC = { '+': 1, '-': 1, '*': 2, '/': 2, neg: 3, abs: 4 };
function wOp(o, inArith) {
  if (o.k === 'ref') return '[' + (rnd() < 0.1 ? o.f.toUpperCase() : o.f) + ']';
  if (o.k === 'cb') return '[' + o.f + '(' + o.code + ')]';
  if (o.k === 'lit') {
    if (inArith || (o.bare && rnd() < 0.5) || (isNumText(o.v) && rnd() < 0.4)) return o.v[0] === '-' && inArith ? '(' + o.v + ')' : o.v;
    return rnd() < 0.5 ? "'" + o.v + "'" : '"' + o.v + '"';
  }
  if (o.op === 'abs') return pick(['abs', 'ABS']) + '(' + wOp(o.a, true) + ')';
  if (o.op === 'neg') return '-' + (o.a.k === 'ar' && o.a.op !== 'abs' || o.a.k === 'lit' ? '(' + wOp(o.a, true) + ')' : wOp(o.a, true));
  const p = PREC[o.op];
  const side = (x, right) => {
    const t = wOp(x, true);
    if (x.k !== 'ar' || x.op === 'abs') return t;
    if (x.op === 'neg') return '(' + t + ')';
    const q = PREC[x.op];
    return q < p || (right && q === p) || rnd() < 0.1 ? '(' + t + ')' : t;
  };
  return side(o.a, false) + sp() + o.op + sp() + side(o.b, true);
}
function wTree(t, parent) {
  let s;
  if (t.k === 'cmp') s = wOp(t.l, false) + sp() + t.op + sp() + wOp(t.r, false) + (t.by ? ' ' + pick(['by', 'BY', 'By']) + ' ' + t.by : '');
  else if (t.k === 'not') s = pick(['not', 'NOT', 'Not']) + (t.c.k === 'cmp' && t.c.l.k !== 'lit' && rnd() < 0.3 ? ' ' + wTree(t.c, 'not') : sp() + '(' + wTree(t.c, '') + ')');
  else s = t.c.map((c) => wTree(c, t.k)).join(pick([' ' + t.k + ' ', ' ' + t.k.toUpperCase() + ' ']));
  const need = (t.k === 'or' && (parent === 'and' || parent === 'not')) || (t.k === 'and' && parent === 'not');
  return need || rnd() < 0.08 ? '(' + s + ')' : s;
}
function marks() { const m = {}; for (const f of NUMF) m[f] = rnd() < 0.7 ? 'point' : 'comma'; return m; }

const cases = []; let refused = 0, jsWrong = 0, shown = 0, judged = 0, skipped = 0; const why = {};
const NUMBERS = marks();
while (cases.length < N) {
  const t = tree(0), e = wTree(t, '');
  const numbers = rnd() < 0.2 ? marks() : NUMBERS;
  const codes = rnd() < 0.5 ? ['UNK', '-99', 'NA', '-9'] : [];
  const values = {};
  for (const f of TXT) if (rnd() > 0.08) values[f] = pick(VALS);
  for (const f of NUMF) if (rnd() > 0.08) values[f] = rnd() < 0.75 ? pick(NVALS) : pick(VALS);
  if (rnd() > 0.1) { values[CB] = {}; for (const c of CBC) values[CB][c] = c === '-9' ? (rnd() < 0.1 ? '1' : '0') : pick(['1', '0']); }
  const p = W.parse(e, ARITH ? { arith: true } : {});
  const c = { e, values, numbers, codes, ok: !!p.ok, error: p.ok ? null : p.error, ast: p.ok ? p.ast : null, js: [], want: [] };
  if (!p.ok) { refused++; why[p.error.replace(/"[^"]*"/g, '""').slice(0, 70)] = (why[p.error.replace(/"[^"]*"/g, '""').slice(0, 70)] || 0) + 1; }
  else for (const blank of [true, false]) for (const mode of [false, true, 'exact']) {
    let v; try { v = W.evaluate(p.ast, values, blank, mode, numbers, codes); } catch (x) { v = 'THROW ' + x.message; }
    let w; try { w = judge(t, { values, numbers, codes }, blank, mode, false); } catch (x) { w = 'skip'; }
    c.js.push(v); c.want.push(w);
    if (w === 'skip') { skipped++; continue; }
    judged++;
    if (v !== w) { jsWrong++; if (shown++ < 25) console.log('ORACLE <> JS', JSON.stringify({ e, values, numbers, codes, blank, mode, want: w, js: v })); }
  }
  cases.push(c);
}
fs.writeFileSync(out, JSON.stringify({ arith: ARITH, cases }));
console.log('rights_assert_fuzz_js: ' + cases.length + ' conditions (' + refused + ' refused), ' + judged + ' verdicts against the oracle, ' + jsWrong + ' differ, ' + skipped + ' skipped');
console.log(JSON.stringify(why));
if (!process.argv[2]) fs.unlinkSync(out);   // the cases are kept only for the PHP half that asked for them
process.exit(jsWrong ? 1 : 0);
