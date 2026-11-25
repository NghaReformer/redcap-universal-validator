/*
 * arith_js.cjs — arithmetic in conditions (browser side).
 *
 * Twin of tests/arith_php.php: every case of tests/arith_fixture.json through
 * QRID_whenEvaluate in both roles and under not, and the compiled cases
 * through QRID_temporalEvaluate. Where the server says it could not work a
 * comparison out (a number past the digit limit), the page fails a test and
 * keeps a gate off, under not too (DLT-4), and the server reports the rule.
 *
 * Run:  node tests/arith_js.cjs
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
const W = window.INSPIREUniversalValidator.whenLogic;

let n = 0, fail = 0;
function check(label, cond) {
  n++;
  if (!cond) { fail++; console.error('FAIL: ' + label); }
}
/* A fixture value: a string, checkbox codes, or {prefix, repeat, times, suffix}. */
function value(v) {
  if (v === null || typeof v !== 'object' || v.repeat === undefined) return v;
  return (v.prefix || '') + v.repeat.repeat(v.times) + (v.suffix || '');
}
function values(vs) {
  const out = {};
  for (const k of Object.keys(vs)) out[k] = value(vs[k]);
  return out;
}
function tree(a) {
  if (a === null || typeof a !== 'object') return a;
  if (!Array.isArray(a) && a.repeat !== undefined) return value(a);
  return a.map(tree);
}
const ARITH = { arith: true };

const fx = JSON.parse(fs.readFileSync(path.join(__dirname, 'arith_fixture.json'), 'utf8'));
check('fixture loads', Array.isArray(fx.cases) && fx.cases.length >= 60 && fx.compiled.length >= 15);
for (const c of fx.cases) {
  const vals = values(c.values);
  for (const negated of [false, true]) {
    const expr = negated ? 'not (' + c.expr + ')' : c.expr;
    const p = W.parse(expr, ARITH);
    if (!p.ok) { check(c.name + ': ' + expr + ' parses (' + p.error + ')', false); continue; }
    for (const [role, blank] of [['test', W.BLANK_PASSES], ['gate', W.BLANK_INERT]]) {
      const got = W.evaluate(p.ast, vals, blank, false, c.numbers || {}, c.codes || []);
      let expect;
      if (c.want === 'none') expect = role === 'test';
      else if (c.want === 'limit') expect = false;
      else expect = negated ? !c.want : c.want;
      check(c.name + ': ' + expr + ' as a ' + role + ' is ' + expect + ' (got ' + got + ')', got === expect);
    }
  }
}
for (const c of fx.compiled) {
  const vals = c.values || {};
  const read = function (f) { return Object.prototype.hasOwnProperty.call(vals, f) ? vals[f] : ''; };
  const ast = tree(c.ast);
  for (const negated of [false, true]) {
    const a = negated ? ['not', ast] : ast;
    for (const [role, blank] of [['test', true], ['gate', false]]) {
      const got = W.temporalEvaluate(a, read, blank, false);
      let expect;
      if (c.want === 'none') expect = role === 'test';
      else if (c.want === 'unknown') expect = null;
      else if (c.want === 'limit') expect = false;
      else expect = negated ? !c.want : c.want;
      check('compiled ' + c.name + (negated ? ' under not' : '') + ' as a ' + role + ' is ' + expect + ' (got ' + got + ')', got === expect);
    }
  }
}

/* the parse option */
check('parse: without the option, + is refused', !W.parse('[a] + [b] > 1').ok);
check('parse: with it, + is read', W.parse('[a] + [b] > 1', ARITH).ok);
check('parse: the memo keeps the readings apart', !W.parse('[a] + [b] > 1').ok);
check('caps: 32 arithmetic operations', W.caps.maxArithOps === 32);
const refs = W.referencedFields(W.parse('[t] = [a] + [b] * -[c] and abs([d]) > [e(2)]', ARITH).ast)
  .map(function (r) { return r[0] + '(' + (r[1] === null ? '' : r[1]) + ')'; }).sort();
check('referencedFields: every field inside arithmetic (' + refs.join(' ') + ')', JSON.stringify(refs) === JSON.stringify(['a()', 'b()', 'c()', 'd()', 'e(2)', 't()']));
/* A folded tree from the server, with the off-page fields baked one at a time. */
const baked = ['cmp', '=', ['ref', 't', null], ['arith', '+', [['lit', '3'], ['lit', '4']]]];
check('folded: a baked sum is read live', W.evaluate(baked, { t: '7' }, W.BLANK_PASSES) === true
  && W.evaluate(baked, { t: '8' }, W.BLANK_PASSES) === false && W.evaluate(baked, { t: '' }, W.BLANK_INERT) === false);
const bakedBlank = ['cmp', '=', ['ref', 't', null], ['arith', '+', [['lit', '3'], ['lit', '']]]];
check('folded: a baked blank gives no answer', W.evaluate(bakedBlank, { t: '3' }, W.BLANK_PASSES) === true
  && W.evaluate(bakedBlank, { t: '3' }, W.BLANK_INERT) === false);

/* red team 2026-11-25, the twins of tests/arith_redteam_php.php */
const lit = W.parse('[a] = -5', ARITH), spaced = W.parse('[a] = - 5', ARITH);
check('RT-P7: "- 5" is the number -5', JSON.stringify(spaced.ast) === JSON.stringify(lit.ast));
check('RT-P7: ... and gives its verdict on a blank', W.evaluate(spaced.ast, { a: '' }, W.BLANK_PASSES) === W.evaluate(lit.ast, { a: '' }, W.BLANK_PASSES));
['abs(0)', '(1-1)', '(0*5)', '(0+0)', '-abs(-0)'].forEach(function (d) {
  const p = W.parse('[a] / ' + d + ' > 1', ARITH);
  check('RT-P5: "[a] / ' + d + '" is refused as a division by zero', !p.ok && /divides by zero/.test(p.error));
});
check('RT-P5: a divisor with a field in it is not worked out at parse', W.parse('[a] / ([b] - 1) > 1', ARITH).ok);
const same = W.parse('1+1=1+1', ARITH);
check('RT-P4: a value compared with itself is not called a reference (' + same.error + ')', !same.ok && /a value with itself/.test(same.error));
const quoted = W.parse("[a] / '0' > 1", ARITH);
check('RT-P4: a quoted zero divisor is refused as text (' + quoted.error + ')', !quoted.ok && /text/.test(quoted.error));
const set = W.parse('[b][any-instance] > [a] + 1', { arith: true, qualified: true });
check('RT-P4: a set compared with arithmetic says so (' + set.error + ')', !set.ok && /compares arithmetic with the set/.test(set.error));

console.log('arith_js: ' + n + ' checks, ' + fail + ' failure(s)');
process.exit(fail ? 1 : 0);
