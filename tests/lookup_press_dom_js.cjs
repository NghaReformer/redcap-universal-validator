/*
 * lookup_press_dom_js.cjs - the live lookups (@UVUNIQUE, @UVEXISTS) on the
 * page: the line under a field while a mouse button is down, the answer that
 * has grown old, and the words of an answer.
 *
 *   - UNIQUE-1: pressing a button leaves the field, the field asks its lookup,
 *     and a line shown then moved the button away before its click. While a
 *     press lasts the line on the page does not change; the question goes out
 *     and the save guard is set at once; the line changes after the click.
 *   - UNIQUE-3: an answer QRID_RECHECK_MS old is asked again when the field is
 *     left. It stands until the new one lands, and when none does.
 *   - UNIQUE-11: what the answer says is true of the rule: "combination" with
 *     "with", the group and the event where "scope" stays in one.
 *
 * Run:  node tests/lookup_press_dom_js.cjs
 */
'use strict';
const fs = require('fs'), path = require('path'), Module = require('module');

/* The page stand-in of unique_dom_js.cjs, without its checks. */
const from = path.join(__dirname, 'unique_dom_js.cjs');
const helpers = fs.readFileSync(from, 'utf8').split('// ---- 1) used value blocks')[0]
  + '\nmodule.exports = { makeDeferredStub, makeTransportStub, makeEl, boot, submitEv, JSMO, shift: (ms) => { clockShift += ms; } };';
/* As in a browser, cssText tells a display set on its own. */
const CSS_GET = "get() { return this._css || ''; }";
if (!helpers.includes(CSS_GET)) throw new Error('unique_dom_js.cjs: makeStyle() changed');
const standIn = helpers.replace(CSS_GET, `get() {
      const c = this._css || '', d = 'display:' + (this.display || '');
      return /display\\s*:/.test(c) ? c.replace(/display\\s*:\\s*[^;]+/, d) : (this.display ? d + ';' + c : c);
    }`);
const mod = new Module(from, module); mod.filename = from; mod.paths = Module._nodeModulePaths(__dirname);
mod._compile(standIn, from);
const { makeDeferredStub, makeTransportStub, makeEl, boot, submitEv, JSMO, shift } = mod.exports;

let n = 0, fail = 0;
function check(label, cond, got) { n++; if (!cond) { fail++; console.error('FAIL: ' + label + (got === undefined ? '' : ' (got ' + JSON.stringify(got) + ')')); } }

/* boot() with a window that takes listeners, as a browser's does. */
function page(els, rule, stub, extra) {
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
    /* ---- 1) the line does not move while the mouse is down -------------- */
    {
      const stub = makeDeferredStub(), pid = inp('pid', '');
      const env = page([pid], M.rule, stub);
      type(pid, 'A1');
      const before = [line(env, 'pid').style.cssText, line(env, 'pid').innerHTML].join('|');
      env.mouse('pointerdown'); env.mouse('mousedown');
      leave(pid);
      check(mode + ': leaving the field by pressing a button asks at once', stub.calls.length === 1, stub.calls.length);
      check(mode + ': the line does not change while the button is down',
        [line(env, 'pid').style.cssText, line(env, 'pid').innerHTML].join('|') === before, shown(env, 'pid'));
      check(mode + ': the outline of the field, which moves nothing, is set at once or left', typeof pid.style.outline === 'string');
      env.mouse('pointerup'); env.mouse('mouseup'); env.mouse('click');
      check(mode + ': nor in the task of the click itself', shown(env, 'pid') === '', shown(env, 'pid'));
      await soon();
      check(mode + ': after the click the line says it is checking', M.asking.test(shown(env, 'pid')), shown(env, 'pid'));
      stub.answer(M.taken);
      check(mode + ': and then the answer', M.bad.test(shown(env, 'pid')), shown(env, 'pid'));
    }
    /* ---- 2) an answer that lands during a press ------------------------- */
    {
      const stub = makeDeferredStub(), pid = inp('pid', '');
      const env = page([pid], M.rule, stub);
      type(pid, 'A1'); leave(pid);
      check(mode + ': with no press the line shows at once', M.asking.test(shown(env, 'pid')), shown(env, 'pid'));
      env.mouse('mousedown');
      stub.answer(M.taken);
      await Promise.resolve();
      check(mode + ': an answer during a press waits with its line', M.asking.test(shown(env, 'pid')), shown(env, 'pid'));
      check(mode + ': but decides a save made now', saves(env) === false);
      check(mode + ': and marks the field', pid.getAttribute('aria-invalid') === 'true');
      env.mouse('mouseup'); await soon();
      check(mode + ': the answer shows after the press', M.bad.test(shown(env, 'pid')), shown(env, 'pid'));
    }
    /* ---- 3) how a press ends ------------------------------------------- */
    for (const [what, end] of [
      ['the next key', (env) => env.mouse('keydown', { key: 'a' })],
      ['a movement with no button down', (env) => env.mouse('mousemove', { buttons: 0 })],
      ['the window losing the focus', (env) => env.mouse('blur', { target: env.win })],
      ['a touch that became a scroll', async (env) => { env.mouse('pointercancel'); await soon(); }],
    ]) {
      const stub = makeDeferredStub(), pid = inp('pid', '');
      const env = page([pid], M.rule, stub);
      type(pid, 'A1'); env.mouse('mousedown'); leave(pid);
      env.mouse('mousemove', { buttons: 1 }); env.mouse('blur', { target: pid });
      check(mode + ': a drag and a field losing the focus do not end the press', shown(env, 'pid') === '', shown(env, 'pid'));
      await end(env);
      check(mode + ': ' + what + ' ends it', M.asking.test(shown(env, 'pid')), shown(env, 'pid'));
    }
    {
      const stub = makeDeferredStub(), pid = inp('pid', '');
      const env = page([pid], M.rule, stub);
      type(pid, 'A1'); env.mouse('pointerdown'); env.mouse('pointerup');
      env.mouse('mousedown'); leave(pid);
      await soon();
      check(mode + ': a tap (pointer, then mouse events) is one press until the last release', shown(env, 'pid') === '', shown(env, 'pid'));
      await soon(2100);
      check(mode + ': a press whose end no event reports ends after QRID_PRESS_MAX_MS', M.asking.test(shown(env, 'pid')), shown(env, 'pid'));
    }
    {
      /* typed over during a press: the line that comes back is the last one written */
      const stub = makeDeferredStub(), pid = inp('pid', '');
      const env = page([pid], M.rule, stub);
      type(pid, 'A1'); leave(pid); stub.answer(M.taken);
      env.mouse('mousedown'); type(pid, '');  leave(pid);
      check(mode + ': a cleared field keeps its line during the press', M.bad.test(shown(env, 'pid')), shown(env, 'pid'));
      env.mouse('mouseup'); await soon();
      check(mode + ': and loses it after', shown(env, 'pid') === '', shown(env, 'pid'));
    }
    /* ---- 4) an old answer ----------------------------------------------- */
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
    }
    /* ---- 5) pages without window listeners, and none bound without a rule */
    {
      const stub = makeTransportStub(); stub.next = M.taken;
      const pid = inp('pid', 'A1');
      const env = boot([pid], { singleFields: [], pooledFields: [], jsmoName: JSMO, rules: [M.rule] }, stub);
      check(mode + ': a window that takes no listeners still shows the answer', M.bad.test(shown(env, 'pid')), shown(env, 'pid'));
    }
  }
  {
    const env = page([inp('pid', '')], { type: 'required', fields: ['pid'], blockSave: 'hard' }, makeTransportStub());
    check('a page with no lookup watches no press', !(env.handlers.mousedown || env.handlers.pointerdown));
  }

  /* ---- 6) what an answer says ------------------------------------------- */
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

  console.log(`lookup_press_dom_js: ${n} checks, ${fail} failure(s)`);
  process.exit(fail ? 1 : 0);
})();
