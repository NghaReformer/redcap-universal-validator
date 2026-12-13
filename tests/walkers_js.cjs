/*
 * walkers_js.cjs — every function of js/engine.js that looks at the kind of a
 * condition node, and what each does with a kind it was not taught (review A1
 * of reports/arithmetic-for-against-2026-11-24.md). Twin of
 * tests/walkers_php.php, which says why.
 *
 *  1. Inventory: each function of js/engine.js with code that tests a node's
 *     kind must be listed in WALKERS with what it is; a new one fails until it
 *     is listed, and a listed one that no longer tests kinds fails as stale.
 *  2. Probes: the walkers of a whole condition are given a tree with a node of
 *     each kind in QRID_WHEN_NODES around a field of its own and must reach
 *     every field, and a tree with a kind not in the map, which they must
 *     refuse (throw) rather than read as nothing. A kind added to
 *     QRID_WHEN_NODES without a sample below fails here.
 *
 * Run:  node tests/walkers_js.cjs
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

/* What each function is (see tests/walkers_php.php for the words):
   tree, visitor, shape, refs, parser, compiled, operand, unrelated. */
const WALKERS = {
  QRID_whenChildren: 'visitor',
  QRID_whenIsLeaf: 'visitor',
  QRID_temporalValue: 'compiled',
  QRID_temporalEvaluate: 'compiled',
  QRID_whenRefKey: 'refs',
  QRID_whenQualifiedRefs: 'tree',
  QRID_whenCmp: 'parser',
  QRID_whenOperandTok: 'parser',
  QRID_whenArithPrimary: 'parser',
  QRID_whenUnary: 'parser',
  QRID_whenEndsOperand: 'parser',
  QRID_whenLiteralOnly: 'parser',
  whileText: 'shape',        /* @UVCHOICES message: [field]='code' alone; anything else is given as written */
  QRID_whenArithOperandProblem: 'parser',
  QRID_whenArithComparisonProblem: 'parser',
  QRID_whenEvaluateWith: 'tree',
  QRID_whenCodeCompared: 'tree',
  QRID_whenOperandVal: 'tree',
  QRID_whenArithValue: 'tree',
  QRID_whenArithLeaf: 'tree',
  QRID_temporalNumber: 'compiled',
  QRID_whenCollectRefs: 'tree',
  walk: 'compiled',          /* QRID_whenCollectRefs on a compiled tree: every array, every kind */
  ws: 'unrelated',           /* a date field's format, QRID_DATE_FORMATS */
  makeVariant: 'operand',    /* @UVWINDOW "from", @UVRANGE inputs, @UVDELTA "vs" */
  verdictBy: 'operand',
  check: 'operand',
  growthInput: 'operand',
  growthDays: 'operand',
  growthPoint: 'operand',
  limit: 'operand',
  earlierOf: 'operand'
};

// ---- 1. inventory -------------------------------------------------------------
const kinds = Object.keys(W.nodes).concat(['temporal', 'unknown', 'value', 'guard', 'date', 'elapsed', 'set', 'aggregate', 'withheld']);
const alt = kinds.map(function(k){ return k.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }).join('|');
/* also the test written the other way round, and a kind held in a local (kind === "arith"); "and",
   "or" and "not" are left out of the second, as the lexer tests its words the same way (RT-P9) */
const nodeAlt = Object.keys(W.nodes).filter(function(k){ return ['and', 'or', 'not'].indexOf(k) < 0; }).join('|');
const kindTest = new RegExp("\\[0\\]\\s*(?:===|!==|==|!=)\\s*[\"'](?:" + alt + ")[\"']|case\\s+[\"'](?:" + alt + ")[\"']|QRID_WHEN_NODES\\[\\w+\\[0\\]\\]"
  + "|[\"'](?:" + alt + ")[\"']\\s*(?:===|!==|==|!=)\\s*\\w+(?:\\[\\w+\\])*\\[0\\]"
  + "|\\b\\w+\\s*(?:===|!==)\\s*[\"'](?:" + nodeAlt + ")[\"']");
const found = Object.create(null);
let fn = '(file)';
fs.readFileSync(path.join(__dirname, '..', 'js', 'engine.js'), 'utf8').split(/\r?\n/).forEach(function(line, i){
  const m = /function\s+([A-Za-z_$][\w$]*)\s*\(/.exec(line);
  if (m) fn = m[1];
  if (kindTest.test(line)) (found[fn] = found[fn] || []).push(i + 1);
});
for (const name of Object.keys(found)) {
  check('inventory: ' + name + ' (lines ' + found[name].join(', ') + ') tests the kind of a condition node; list it in WALKERS',
        Object.prototype.hasOwnProperty.call(WALKERS, name));
}
for (const name of Object.keys(WALKERS)) {
  check('inventory: ' + name + ' is listed in WALKERS but no longer tests node kinds', !!found[name]);
}
/* Every place the page parses a condition text, by function and by what it
   parses (see PARSE_SITES in tests/walkers_php.php): cond, operand. */
const PARSE_SITES = { gateFor: 'cond', makeVariant: 'operand', limit: 'operand' };
const sites = Object.create(null);
fn = '(file)';
fs.readFileSync(path.join(__dirname, '..', 'js', 'engine.js'), 'utf8').split(/\r?\n/).forEach(function(line, i){
  const m = /function\s+([A-Za-z_$][\w$]*)\s*\(/.exec(line);
  if (m) fn = m[1];
  if (/\bQRID_whenParse\(/.test(line) && !/function\s+QRID_whenParse\(/.test(line)) (sites[fn] = sites[fn] || []).push(i + 1);
});
for (const name of Object.keys(sites)) {
  check('parse sites: ' + name + ' (lines ' + sites[name].join(', ') + ') parses a condition; list it in PARSE_SITES',
        Object.prototype.hasOwnProperty.call(PARSE_SITES, name));
}
for (const name of Object.keys(PARSE_SITES)) check('parse sites: ' + name + ' is listed but parses no condition', !!sites[name]);
/* The page parses only a rule's text fallback (the server sends every rule's
   condition as a folded tree) and operands. Neither takes arithmetic: a rule
   with arithmetic that reached the fallback goes inert, as a qualified one does. */
fn = '(file)';
fs.readFileSync(path.join(__dirname, '..', 'js', 'engine.js'), 'utf8').split(/\r?\n/).forEach(function(line, i){
  const m = /function\s+([A-Za-z_$][\w$]*)\s*\(/.exec(line);
  if (m) fn = m[1];
  if (/\bQRID_whenParse\(/.test(line) && !/function\s+QRID_whenParse\(/.test(line))
    check('parse sites: ' + fn + ' line ' + (i + 1) + ' must not take arithmetic', !/arith/.test(line));
});

// ---- 2. probes ----------------------------------------------------------------
function sampleOperand(kind, f) {
  switch (kind) {
    case 'ref': return ['ref', f, null];
    case 'lit': return ['lit', '1'];
    case 'qref': return ['qref', f, null, 'ev_one', null];
    case 'binding': return ['binding', f];
    case 'arith': return ['arith', '+', [['ref', f, null], ['arith', 'neg', [['lit', '-2']]]]];
  }
  return null;
}
function cmpOf(f) { return ['cmp', '=', ['ref', f, null], ['lit', '1']]; }
function sampleCond(kind, f) {
  switch (kind) {
    case 'or': return ['or', [cmpOf(f), cmpOf('pad_or')]];
    case 'and': return ['and', [cmpOf(f), cmpOf('pad_and')]];
    case 'not': return ['not', cmpOf(f)];
    case 'cmp': return cmpOf(f);
    case 'const': return ['and', [['const', true], cmpOf(f)]];
  }
  return null;
}
const condKinds = [], operandKinds = [];
for (const kind of Object.keys(W.nodes)) {
  if (['list', 'one', 'pair', 'const'].indexOf(W.nodes[kind]) >= 0) {
    check('probe: a sample condition of kind "' + kind + '" (teach sampleCond the new kind)', sampleCond(kind, 'x') !== null);
    condKinds.push(kind);
  } else {
    check('probe: a sample operand of kind "' + kind + '" (teach sampleOperand the new kind)', sampleOperand(kind, 'x') !== null);
    operandKinds.push(kind);
  }
}
function allKinds(skip) {
  skip = skip || [];
  const parts = condKinds.map(function(k){ return sampleCond(k, 'c_' + k); });
  operandKinds.forEach(function(k){ if (skip.indexOf(k) < 0) parts.push(['cmp', '<', sampleOperand(k, 'o_' + k), ['lit', '5']]); });
  return ['and', parts];
}
function plainFields(skip) {
  skip = skip || [];
  const out = condKinds.map(function(k){ return 'c_' + k; });
  operandKinds.forEach(function(k){
    if (skip.indexOf(k) >= 0) return;
    W.leaves(sampleOperand(k, 'o_' + k)).forEach(function(l){ if (l[0] === 'ref') out.push(l[1]); });
  });
  return out;
}
function refuses(f) { try { f(); } catch (e) { return true; } return false; }
const UNKNOWN_OPERAND = ['cmp', '=', ['zz-probe', 'x', null], ['lit', '1']];
const UNKNOWN_COND = ['and', [cmpOf('a'), ['zz-probe', [cmpOf('x')]]]];

const all = allKinds();
const plain = plainFields();
const seen = W.referencedFields(all).map(function(r){ return r[0]; });
check('probe referencedFields (QRID_whenCollectRefs): every [field] of every kind', plain.every(function(f){ return seen.indexOf(f) >= 0; }));
check('probe referencedFields: a kind it does not know is refused', refuses(function(){ W.referencedFields(UNKNOWN_OPERAND); })
      && refuses(function(){ W.referencedFields(UNKNOWN_COND); }));
const qWant = [];
operandKinds.forEach(function(k){ W.leaves(sampleOperand(k, 'o_' + k)).forEach(function(l){ if (l[0] === 'qref' || l[0] === 'binding') qWant.push(W.refKey(l)); }); });
const qSeen = W.qualifiedRefs(all).map(W.refKey);
check('probe qualifiedRefs: every event, instance and binding reference of every kind', qWant.length >= 2 && qWant.every(function(k){ return qSeen.indexOf(k) >= 0; }));
check('probe qualifiedRefs: a kind it does not know is refused', refuses(function(){ W.qualifiedRefs(UNKNOWN_OPERAND); })
      && refuses(function(){ W.qualifiedRefs(UNKNOWN_COND); }));

const values = { pad_or: '0', pad_and: '1' };
W.leaves(all).forEach(function(l){
  if (l[0] === 'ref') values[l[1]] = '1';
  if (l[0] === 'qref' || l[0] === 'binding') values[W.refKey(l)] = '1';
});
values.c_not = '0';
values.pad_or = '0';
check('probe evaluate: a condition of every kind evaluates', W.evaluate(all, values) === true);
plain.forEach(function(f){
  const v = Object.assign({}, values);
  v[f] = f === 'c_not' ? '1' : '9';
  check('probe evaluate: the verdict reads [' + f + ']', W.evaluate(all, v) === false);
});
check('probe evaluate: a kind it does not know is refused, never false', refuses(function(){ W.evaluate(UNKNOWN_OPERAND, {}); })
      && refuses(function(){ W.evaluate(UNKNOWN_COND, { a: '1' }); }));
check('probe operandValue: a kind it does not know is refused, never read as a field',
      refuses(function(){ W.operandValue(['zz-probe', 'a'], function(){ return 'x'; }, false); }));

operandKinds.forEach(function(k){
  if (k === 'qref' || k === 'binding') return;
  const op = sampleOperand(k, 'coded');
  if (!W.leaves(op).some(function(l){ return l[0] === 'ref'; })) return;
  const resolve = function(f){ return f === 'coded' ? 'UNK' : ''; };
  resolve.isMissing = function(v){ return v === 'UNK'; };
  /* codeCompared for a plain comparison, QRID_whenArithCompare for one with arithmetic */
  if (k !== 'arith') check('probe codeCompared: a Missing Data Code in a "' + k + '" operand is seen', W.codeCompared(['cmp', '>', op, ['lit', '5']], resolve) === true);
  check('probe evaluate: a Missing Data Code in a "' + k + '" operand has no answer, in both roles',
    W.evaluate(['cmp', '>', op, ['lit', '5']], { coded: 'UNK' }, W.BLANK_PASSES, false, undefined, ['UNK']) === true
    && W.evaluate(['cmp', '>', op, ['lit', '5']], { coded: 'UNK' }, W.BLANK_INERT, false, undefined, ['UNK']) === false);
});

check('probe temporalEvaluate: a kind it does not know is an unknown', W.temporalEvaluate(['zz-probe'], function(){ return '1'; }, true, false) === null
      && W.temporalEvaluate(['cmp', '=', ['zz-probe', 'a'], ['lit', '1']], function(){ return '1'; }, true, false) === null
      && W.temporalEvaluate(['not', ['zz-probe']], function(){ return '1'; }, true, false) === null);
check('probe temporalEvaluate: an unknown kind inside arithmetic is an unknown',
      W.temporalEvaluate(['cmp', '=', ['arith', '+', [['zz-probe', 'a'], ['lit', '1']]], ['lit', '2']], function(){ return '1'; }, true, false) === null);
check('probe temporalEvaluate: arithmetic reads every operand',
      W.temporalEvaluate(['cmp', '=', ['arith', '+', [['ref', 'a', null], ['lit', '2']]], ['lit', '3']], function(){ return '1'; }, true, false) === true
      && W.temporalEvaluate(['cmp', '=', ['arith', '+', [['ref', 'a', null], ['lit', '2']]], ['lit', '3']], function(){ return '2'; }, true, false) === false);
check('probe referencedFields: a compiled tree is walked whole', W.referencedFields(['temporal', ['cmp', '=', ['guard', [['g', '1']], ['ref', 'x', null]], ['zz-probe', ['ref', 'y', null]]]])
      .map(function(r){ return r[0]; }).join(',') === 'g,x,y');

console.log('walkers_js: ' + n + ' checks, ' + fail + ' failure(s)');
process.exit(fail === 0 ? 0 : 1);
