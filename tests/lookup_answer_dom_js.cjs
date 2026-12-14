/*
 * lookup_answer_dom_js.cjs - the live lookups (@UVUNIQUE, @UVEXISTS) on the
 * page: the press on Save that ends the typing, the answer that has grown
 * old, and the words of an answer.
 *
 *   - UNIQUE-1: pressing Save leaves the field, the field asks its lookup, and
 *     the line shown then moves Save away before its click. The engine gives
 *     the click to the button that was pressed (QRID_pressable, which
 *     tests/validate_messages_dom_js.cjs locks for every mode).
 *   - UNIQUE-3: an answer QRID_RECHECK_MS old is asked again when the field is
 *     left. It stands until the new one lands, and when none does.
 *   - UNIQUE-11: what the answer says is true of the rule: "combination" with
 *     "with", the group and the event where "scope" stays in one.
 *
 * Run:  node tests/lookup_answer_dom_js.cjs
 */
'use strict';
const fs = require('fs'), path = require('path'), Module = require('module');

/* The page stand-in of unique_dom_js.cjs, without its checks. */
const from = path.join(__dirname, 'unique_dom_js.cjs');
const helpers = fs.readFileSync(from, 'utf8').split('// ---- 1) used value blocks')[0]
  + '\nmodule.exports = { makeDeferredStub, makeTransportStub, makeEl, boot, submitEv, JSMO };';
/* As in a browser, cssText tells a display set on its own. */
const CSS_GET = "get() { return this._css || ''; }";
if (!helpers.includes(CSS_GET)) throw new Error('unique_dom_js.cjs: makeStyle() changed');
const standIn = helpers.replace(CSS_GET, `get() {
      const c = this._css || '', d = 'display:' + (this.display || '');
      return /display\\s*:/.test(c) ? c.replace(/display\\s*:\\s*[^;]+/, d) : (this.display ? d + ';' + c : c);
    }`);
const mod = new Module(from, module); mod.filename = from; mod.paths = Module._nodeModulePaths(__dirname);
mod._compile(standIn, from);
const { makeDeferredStub, makeTransportStub, makeEl, boot, submitEv, JSMO } = mod.exports;
/* A clock only the test moves: on a busy computer a stall of 30 seconds in
   the middle of a step made a fresh answer an old one. */
let clock = Date.now();
Date.now = () => clock;
const shift = (ms) => { clock += ms; };

let n = 0, fail = 0;
function check(label, cond, got) { n++; if (!cond) { fail++; console.error('FAIL: ' + label + (got === undefined ? '' : ' (got ' + JSON.stringify(got) + ')')); } }

/* A new page ends the one before it, as in a browser. Its timers would go on
   here, and on a slow computer the old page's look for silent changes (every
   400 ms) asked its question through the new page's stub. */
const timers = { setTimeout: [], setInterval: [] };
for (const kind of Object.keys(timers)) {
  const real = global[kind];
  global[kind] = (...a) => { const t = real(...a); timers[kind].push(t); return t; };
}
function endPage() {
  timers.setTimeout.splice(0).forEach((t) => clearTimeout(t));
  timers.setInterval.splice(0).forEach((t) => clearInterval(t));
}

/* boot() with a window that takes listeners, as a browser's does. */
function page(els, rule, stub, extra) {
  endPage();
  const handlers = {};
  const was = Object.getOwnPropertyDescriptor(global, 'window');
  let win = null;
  Object.defineProperty(global, 'window', { configurable: true, get: () => win, set: (w) => {
    win = w; w.addEventListener = (t, fn, capture) => { (handlers[t] = handlers[t] || []).push({ fn, capture }); };
  } });
  const env = boot(els, Object.assign({ singleFields: [], pooledFields: [], jsmoName: JSMO, rules: [].concat(rule) }, extra), stub);
  Object.defineProperty(global, 'window', was || { configurable: true, writable: true, value: win });
  global.window = win;
  env.win = win;
  env.mouse = (t, ev) => (handlers[t] || []).forEach((h) => h.fn(Object.assign({ type: t, target: env.doc.body }, ev)));
  env.handlers = handlers;
  return env;
}
const inp = (name, value) => { const e = makeEl('input'); e.name = name; e.value = value || ''; return e; };
const line = (env, f) => env.holders[f].children.find((k) => /^uvalidate-msg-/.test(k.id || ''));
const shown = (env, f) => { const m = line(env, f); return m.style.display === 'none' ? '' : String(m.innerHTML).replace(/<[^>]*>/g, ''); };
const type = (el, v) => { el.value = v; el.fire('input'); };
const leave = (el) => { el.fire('change'); el.fire('blur'); };
const saves = (env) => { const ev = submitEv(); env.doc.fire('submit', ev); return !ev._prevented; };
const soon = (ms) => new Promise((r) => setTimeout(r, ms || 5));

const MODES = {
  unique: { rule: { type: 'unique', fields: ['pid'], blockSave: 'hard' }, free: { used: false, record: null }, taken: { used: true, record: '7' },
    asking: /checking whether this value/, good: /No other record holds this value/, bad: /already recorded/ },
  exists: { rule: { type: 'exists', fields: ['pid'], blockSave: 'hard' }, free: { state: 'found', record: '3' }, taken: { state: 'not-found' },
    asking: /checking/, good: /Found/, bad: /not saved where it should be/ },
};

(async () => {
  for (const [mode, M] of Object.entries(MODES)) {
    /* ---- 1) the press that ends the typing ------------------------------ */
    {
      const stub = makeDeferredStub(), pid = inp('pid', ''), save = makeEl('button');
      const env = page([pid], M.rule, stub);
      let clicks = 0;
      save.click = () => { clicks++; };
      save.contains = (t) => t === save;
      save.offsetWidth = save.offsetHeight = 24;
      env.doc.documentElement = { contains: () => true };
      save.getBoundingClientRect = () => ({ left: 10, top: 80 + (shown(env, 'pid') === '' ? 0 : 34) });
      const at = { button: 0, clientX: 40, clientY: 90, isTrusted: true };
      type(pid, 'A1');
      env.mouse('mousedown', Object.assign({ target: save }, at));
      leave(pid);
      check(mode + ': leaving the field by pressing Save asks at once, and the line moves Save',
        stub.calls.length === 1 && save.getBoundingClientRect().top === 114, [stub.calls.length, shown(env, 'pid')]);
      env.mouse('mouseup', Object.assign({ target: env.doc.body }, at));
      await soon(20);
      check(mode + ': Save gets the click it was pressed for, once', clicks === 1, clicks);
      env.mouse('mousedown', Object.assign({ target: save }, at));
      env.mouse('mouseup', Object.assign({ target: save }, at));
      await soon(20);
      check(mode + ': a press released on it is left to the browser', clicks === 1, clicks);
    }
    /* ---- 2) an old answer ----------------------------------------------- */
    {
      const stub = makeDeferredStub(), pid = inp('pid', '');
      const env = page([pid], M.rule, stub);
      type(pid, 'A1'); leave(pid); stub.answer(M.taken);
      shift(29000); leave(pid);
      check(mode + ': an answer 29 s old is not asked again', stub.calls.length === 1, stub.calls.length);
      shift(1000); pid.fire('change');
      check(mode + ': one 30 s old is, once', stub.calls.length === 2, stub.calls.length);
      pid.fire('blur');
      check(mode + ': not twice while that question is out', stub.calls.length === 2, stub.calls.length);
      check(mode + ': the old answer stays on the line', M.bad.test(shown(env, 'pid')), shown(env, 'pid'));
      check(mode + ': and holds the save without waiting', saves(env) === false && env.win._alerts.length === 1 && stub.calls.length === 2);
      stub.answer(M.free);
      check(mode + ': the new answer replaces it', M.good.test(shown(env, 'pid')), shown(env, 'pid'));
      check(mode + ': and lets the save through', saves(env) === true);
      leave(pid);
      check(mode + ': the new answer is fresh', stub.calls.length === 2, stub.calls.length);
      shift(31000); leave(pid); stub.answer('ERROR'); await soon();
      check(mode + ': with no usable answer the old one stands', M.good.test(shown(env, 'pid')) && saves(env) === true, shown(env, 'pid'));
      leave(pid);
      check(mode + ': and is not asked again at once', stub.calls.length === 3, stub.calls.length);
      shift(31000); leave(pid); stub.answer({ unknown: true, state: 'unknown', record: null, why: 'too many checks in the last minute' });
      check(mode + ': a server that cannot say changes nothing either', M.good.test(shown(env, 'pid')), shown(env, 'pid'));
      shift(31000); check(mode + ': Save asks nothing, however old the answer', saves(env) === true && stub.calls.length === 4, stub.calls.length);
      leave(pid); type(pid, 'A2');
      stub.answer(M.taken);
      check(mode + ': an answer for a value typed over is not shown', shown(env, 'pid') === '', shown(env, 'pid'));
      type(pid, 'A1'); leave(pid);
      check(mode + ': but it is the one the page goes by from then on', M.bad.test(shown(env, 'pid')) && stub.calls.length === 5, [shown(env, 'pid'), stub.calls.length]);
      shift(31000); leave(pid); stub.answer({ unknown: true, state: 'unknown', record: null, why: 'too many checks in the last minute' });
      check(mode + ': nor does a server that cannot say free a value known to be refused',
        M.bad.test(shown(env, 'pid')) && saves(env) === false && stub.calls.length === 6, [shown(env, 'pid'), stub.calls.length]);
    }
    /* ---- 3) a page without window listeners ----------------------------- */
    {
      const stub = makeTransportStub(); stub.next = M.taken;
      const pid = inp('pid', 'A1');
      const env = boot([pid], { singleFields: [], pooledFields: [], jsmoName: JSMO, rules: [M.rule] }, stub);
      check(mode + ': a window that takes no listeners still shows the answer', M.bad.test(shown(env, 'pid')), shown(env, 'pid'));
    }
  }

  /* ---- 4) what an answer says ------------------------------------------- */
  const says = (extra, reply, ctx) => {
    const stub = makeTransportStub(); stub.next = reply;
    const env = page([inp('pid', 'A1'), inp('site', '2')], Object.assign({ type: 'unique', fields: ['pid'], blockSave: 'off' }, extra), stub, ctx);
    return shown(env, 'pid').replace(/^&#\d+; /, '');
  };
  const FREE = { used: false, record: null }, USED = { used: true, record: '7' }, survey = { context: 'survey' }, W = { uniqueWith: ['site'] };
  for (const [extra, reply, ctx, words] of [
    [{}, USED, null, 'This value is already recorded (record 7).'],
    [W, USED, null, 'This combination is already recorded (record 7).'],
    [{}, FREE, null, 'No other record holds this value.'],
    [W, FREE, null, 'No other record holds this combination.'],
    [{ uniqueScope: 'dag' }, FREE, null, 'No other record of the same Data Access Group holds this value.'],
    [{ uniqueScope: 'event' }, FREE, null, 'No other record holds this value in this event.'],
    [Object.assign({ uniqueScope: 'event' }, W), FREE, null, 'No other record holds this combination in this event.'],
    [{ uniqueMax: 3 }, FREE, null, 'Fewer than 3 other records hold this value.'],
    [Object.assign({ uniqueMax: 3 }, W), FREE, null, 'Fewer than 3 other records hold this combination.'],
    [W, { unknown: true }, null, 'Could not check whether this combination is already recorded just now.'],
    [{ uniqueSurveys: true }, FREE, survey, 'Not used before.'],
    [Object.assign({ uniqueSurveys: true, uniqueScope: 'dag' }, W), FREE, survey, 'This combination was not used before.'],
    [Object.assign({ uniqueSurveys: true }, W), { used: true }, survey, 'This combination is already recorded.'],
  ]) check(`words: ${JSON.stringify(extra)} ${JSON.stringify(reply)}${ctx ? ' on a survey' : ''}`, says(extra, reply, ctx) === words, says(extra, reply, ctx));

  /* ---- 5) a long record name wraps on a narrow screen (UNIQUE-14) -------- */
  for (const [mode, M] of Object.entries(MODES)) {
    const stub = makeTransportStub(); stub.next = M.taken;
    const css = line(page([inp('pid', 'A1')], M.rule, stub), 'pid').style.cssText;
    check(mode + ': the line breaks inside a long word', /overflow-wrap:\s*anywhere/.test(css), css);
  }

  console.log(`lookup_answer_dom_js: ${n} checks, ${fail} failure(s)`);
  process.exit(fail ? 1 : 0);
})();
