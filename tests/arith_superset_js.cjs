/*
 * arith_superset_js.cjs — JS twin of tests/arith_superset_php.php.
 *
 * The parse option arith (a project's enable-condition-arithmetic setting)
 * adds + - * /, a unary minus, brackets inside an operand and abs() to the
 * condition dialect. It must not change what any condition without them
 * means. Every case of tests/when_fixture.json and tests/when_fuzz.json is
 * parsed again with the option on:
 *
 *  - a condition that parses without the option parses to the same tree with
 *    it, gives the same verdicts in both roles and both letter-case modes, and
 *    names the same fields;
 *  - a condition refused without the option is refused with it too, unless it
 *    holds an arithmetic token outside quotes (+ - * / or "abs("), and an
 *    error case of the fixture without one keeps its message.
 *
 * Neither fixture changes. The caps include MAX_ARITH_OPS, the same number
 * as Logic::MAX_ARITH_OPS.
 *
 * Run:  node tests/arith_superset_js.cjs
 */
'use strict';
const fs = require('fs');
const path = require('path');

global.window = {};
global.document = {
  addEventListener() {},
  getElementsByName() { return []; },
  createElement() { return { style: {}, setAttribute() {}, appendChild() {}, insertBefore() {} }; },
  readyState: 'complete',
  body: { addEventListener() {} },
};
require(path.join(__dirname, '..', 'js', 'engine.js'));

const W = global.window.INSPIREUniversalValidator && global.window.INSPIREUniversalValidator.whenLogic;
if (!W || typeof W.parse !== 'function') {
  console.error('engine.js did not expose INSPIREUniversalValidator.whenLogic');
  process.exit(1);
}

let n = 0, fail = 0, shown = 0;
function check(label, cond) {
  n++;
  if (!cond) { fail++; if (shown++ < 20) console.error('FAIL: ' + label); }
}
/* Whether expr holds an arithmetic token outside quoted text and [brackets]: + - * / or "abs(". */
function hasArithToken(expr) {
  const s = String(expr).replace(/'[^']*'|"[^"]*"|\[[^\]]*\]|\{[^}]*\}/g, ' ');
  return /[+\-*/]|\babs\s*\(/i.test(s);
}
const ARITH = { arith: true };

const fx = JSON.parse(fs.readFileSync(path.join(__dirname, 'when_fixture.json'), 'utf8'));
const fz = JSON.parse(fs.readFileSync(path.join(__dirname, 'when_fuzz.json'), 'utf8'));
check('fixtures load', fx && fx.eval && fx.errors && fx.refs && fz && fz.cases && fz.cases.length > 0);

const php = fs.readFileSync(path.join(__dirname, '..', 'php', 'Logic.php'), 'utf8');
const m = /const MAX_ARITH_OPS = (\d+);/.exec(php);
check('caps maxArithOps is Logic::MAX_ARITH_OPS', m && W.caps.maxArithOps === Number(m[1]));

/* Every verdict the dialect gives for ast on the row's values: both roles, three letter-case modes. */
function verdicts(ast, c) {
  const out = [];
  for (const blank of [W.BLANK_PASSES, W.BLANK_INERT]) {
    for (const cs of [true, false, W.EXACT]) out.push(W.evaluate(ast, c.values || {}, blank, cs, c.numbers || undefined, c.codes || undefined));
  }
  return JSON.stringify(out);
}
function samePlain(label, c) {
  const off = W.parse(c.expr);
  const on = W.parse(c.expr, ARITH);
  check(label + ' parses with arithmetic', !!on.ok);
  if (!on.ok || !off.ok) return;
  check(label + ' same tree', JSON.stringify(on.ast) === JSON.stringify(off.ast));
  check(label + ' same verdicts', verdicts(on.ast, c) === verdicts(off.ast, c));
  check(label + ' same fields', JSON.stringify(W.referencedFields(on.ast)) === JSON.stringify(W.referencedFields(off.ast)));
}

// ---- when_fixture.json ----
let rows = 0;
for (const c of fx.eval) {
  if (c.expr === undefined) continue;
  rows++;
  samePlain('eval ' + c.name, c);
}
for (const c of fx.refs) { rows++; samePlain('refs ' + c.name, c); }
let excepted = 0;
for (const c of fx.errors) {
  rows++;
  const on = W.parse(c.expr, ARITH);
  if (hasArithToken(c.expr)) { excepted++; continue; }
  check('error ' + c.name + ' still refused with arithmetic', !on.ok);
  check('error ' + c.name + ' keeps its message ("' + c.errorContains + '")',
    !on.ok && on.error.toLowerCase().indexOf(c.errorContains.toLowerCase()) !== -1);
}
check('fixture row "arithmetic" is the one excepted error row', excepted === 1);
{
  const r = W.parse("[a]+1>'2'", ARITH);
  check('fixture row "arithmetic" parses with the option', r.ok && r.ast[2][0] === 'arith');
}

// ---- when_fuzz.json: same acceptance, verdicts and fields ----
let okBoth = 0, rejBoth = 0, newOk = 0;
const newOkPlain = [];
const has = (c, k) => Object.prototype.hasOwnProperty.call(c, k);
fz.cases.forEach((c, i) => {
  const on = W.parse(c.expr, ARITH);
  if (c.ok) {
    okBoth++;
    const off = W.parse(c.expr);
    check('fuzz ' + i + ' ' + JSON.stringify(c.expr) + ' parses with arithmetic', !!on.ok);
    if (!on.ok || !off.ok) return;
    check('fuzz ' + i + ' same tree', JSON.stringify(on.ast) === JSON.stringify(off.ast));
    const v = c.values || {};
    check('fuzz ' + i + ' same verdict (assert)', W.evaluate(on.ast, v, W.BLANK_PASSES, true) === c.js);
    if (has(c, 'jsInert')) check('fuzz ' + i + ' same verdict (gate)', W.evaluate(on.ast, v, W.BLANK_INERT, true) === c.jsInert);
    if (has(c, 'jsCi')) check('fuzz ' + i + ' same verdict (assert, case-insensitive)', W.evaluate(on.ast, v, W.BLANK_PASSES, false) === c.jsCi);
    if (has(c, 'jsInertCi')) check('fuzz ' + i + ' same verdict (gate, case-insensitive)', W.evaluate(on.ast, v, W.BLANK_INERT, false) === c.jsInertCi);
    check('fuzz ' + i + ' same fields', JSON.stringify(W.referencedFields(on.ast)) === JSON.stringify(c.jsRefs));
    return;
  }
  check('fuzz ' + i + ' rejected without the option (corpus is current)', !W.parse(c.expr).ok);
  if (on.ok) {
    newOk++;
    if (!hasArithToken(c.expr)) newOkPlain.push(c.expr);
    return;
  }
  rejBoth++;
});
check('fuzz: no rejection without an arithmetic token is accepted with the option: ' + JSON.stringify(newOkPlain.slice(0, 5)), newOkPlain.length === 0);

// ---- the option is read on every call (the browser keeps no parse memo) ----
for (const e of ['[a]+1>2', '-[a]<0', 'abs([a])>1', '([a])=1']) {
  const a = W.parse(e), b = W.parse(e, ARITH), c2 = W.parse(e);
  check('option: ' + e + ' refused without it, before and after a parse with it', !a.ok && !c2.ok && a.error === c2.error);
  check('option: ' + e + ' parses with it', !!b.ok);
}

console.log('arith_superset_js: ' + n + ' checks, ' + fail + ' failure(s); fixture rows ' + rows + ', fuzz both-accept ' + okBoth +
  ', both-reject ' + rejBoth + ', newly accepted ' + newOk + ' (all with arithmetic tokens)');
process.exit(fail === 0 ? 0 : 1);
