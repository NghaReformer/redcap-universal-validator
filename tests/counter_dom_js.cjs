/*
 * counter_dom_js.cjs — the @UVCOUNTER mode's DOM contract.
 *
 * Drives the real QRIDCounterInit factory through the DOM stub the other
 * *_dom tests use, and asserts:
 *   - the field is read-only, says so to assistive technology, and a blank
 *     box shows when the number comes; a box that holds a number keeps it
 *     and gets no placeholder; a placeholder of the designer's stays;
 *   - the counter never holds the save;
 *   - a field held by the counter reads to another mode as a field this
 *     person cannot change (QRID_cannotEdit), as @READONLY does;
 *   - a configuration error is shown under the field;
 *   - on a survey page the counter's row is hidden by a style rule;
 *   - the factory is published as counterInit.
 *
 * Run:  node tests/counter_dom_js.cjs
 */
'use strict';
const path = require('path');
const PAGE_DEFAULTS = require('./page_defaults.json').defaults;

let n = 0, fail = 0;
function check(label, cond, got) {
  n++;
  if (!cond) { fail++; console.error('FAIL: ' + label + (got !== undefined ? ' (got ' + JSON.stringify(got) + ')' : '')); }
}

function makeEl(tag) {
  return {
    tagName: (tag || 'div').toUpperCase(), id: '', name: '', value: '', innerHTML: '',
    type: '', checked: false, className: '',
    style: { set cssText(v) { this._css = v; const m = /display:\s*([a-z]+)/.exec(v); this.display = m ? m[1] : ''; },
             get cssText() { return this._css || ''; } },
    _attrs: {}, children: [], parentNode: null, readOnly: false, disabled: false,
    _handlers: {},
    setAttribute(k, v) { this._attrs[k] = String(v); if (k === 'id') this.id = String(v); },
    getAttribute(k) { return (k in this._attrs) ? this._attrs[k] : (k === 'id' ? (this.id || null) : null); },
    removeAttribute(k) { delete this._attrs[k]; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    dispatchEvent(ev) { this.fire(ev.type, ev); return true; },
    fire(type, ev) { (this._handlers[type] || []).forEach((fn) => fn.call(this, ev || {})); },
    appendChild(c) { c.parentNode = this; this.children.push(c); return c; },
    insertBefore(node, ref) {
      node.parentNode = this;
      const i = ref ? this.children.indexOf(ref) : -1;
      if (i >= 0) this.children.splice(i, 0, node); else this.children.push(node);
      return node;
    },
    getElementsByTagName(t) {
      const out = [];
      const walk = (e) => { for (const c of e.children) { if (c.tagName === t.toUpperCase()) out.push(c); walk(c); } };
      walk(this);
      return out;
    },
    closest() { return null; },
    /* class selectors only, joined by commas, as the lock asks */
    querySelectorAll(sel) {
      const classes = String(sel).split(',').map((x) => x.trim().replace(/^\./, ''));
      const out = [];
      const walk = (e) => { for (const c of e.children) { if (classes.some((k) => (' ' + c.className + ' ').indexOf(' ' + k + ' ') >= 0)) out.push(c); walk(c); } };
      walk(this);
      return out;
    },
    focus() { this._focused = true; },
    get nextSibling() {
      const i = this.parentNode ? this.parentNode.children.indexOf(this) : -1;
      return i >= 0 ? (this.parentNode.children[i + 1] || null) : null;
    },
    get firstChild() { return this.children[0] || null; },
  };
}
global.Event = function (type) { this.type = type; };

/* Boot the engine over els (each in its own holder; els with a row id share
   a row) and return the page. opts.jQuery installs a jQuery stub that
   records the widget calls and runs ready callbacks as jQuery 3 does: its
   own DOMContentLoaded listener, added when it loads (before the engine),
   runs each one in a timer, and one added after that goes straight to a
   timer. opts.late loads the engine on a page still loading, before els
   exist, then adds them and fires DOMContentLoaded, as REDCap does: it
   prints the engine above the form; timers started before the form runs
   before it is added. opts.beforeEngine(doc, win) runs before
   the engine loads (REDCap's scripts in the page head), opts.beforeForm(win)
   after it, before the form. Timers wait in a queue that flush() runs in
   order; boot runs it once the page has started, as a browser would, unless
   opts.hold. Interval callbacks are kept, so a test can run the
   silent-change poll by hand (poll()). */
function boot(els, config, opts) {
  opts = opts || {};
  const enginePath = path.join(__dirname, '..', 'js', 'engine.js');
  delete require.cache[require.resolve(enginePath)];
  const allEls = [];
  const body = makeEl('body');
  const holders = {};
  const rows = {};
  const later = [];
  const place = (el) => { if (opts.late) later.push(el); else allEls.push(el); };
  for (const el of els) {
    let holder = el._row ? rows[el._row] : null;
    if (!holder) {
      holder = makeEl('div');
      if (el._row) { holder.id = el._row; rows[el._row] = holder; }
      if (!opts.late) body.appendChild(holder);
      place(holder);
    }
    holder.appendChild(el);
    place(el);
    for (const k of el.children) place(k);
    if (el.name && !holders[el.name]) holders[el.name] = holder;
  }
  const doc = {
    body, head: makeEl('head'), readyState: opts.late ? 'loading' : 'complete', _handlers: {}, activeElement: null,
    createElement(t) { const e = makeEl(t); allEls.push(e); return e; },
    getElementById(id) { return allEls.find((e) => e.id === id) || null; },
    getElementsByName(name) { return allEls.filter((e) => e.name === name); },
    querySelector() { return null; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    fire(type, ev) { (this._handlers[type] || []).forEach((fn) => fn(ev)); },
  };
  const calls = [];
  const win = {
    _alerts: [], _confirms: [], confirmAnswer: false,
    alert(m) { this._alerts.push(m); }, confirm(m) { this._confirms.push(m); return this.confirmAnswer; },
    INSPIRE_VALIDATOR_CONFIG: Object.assign({ singleFields: [], pooledFields: [] }, PAGE_DEFAULTS, config),
  };
  if (opts.stub) win.EMStub = { UV: opts.stub.obj };
  const timers = [];
  global.setTimeout = (fn) => { const t = { fn, cleared: false }; timers.push(t); return t; };
  global.clearTimeout = (t) => { if (t && typeof t === 'object') t.cleared = true; };
  const flush = () => {
    for (let i = 0; timers.length && i < 10000; i++) { const t = timers.shift(); if (!t.cleared) t.fn(); }
  };
  if (opts.jQuery) {
    const ready = { done: doc.readyState !== 'loading', list: [] };
    if (!ready.done) doc.addEventListener('DOMContentLoaded', () => { ready.done = true; ready.list.splice(0).forEach((fn) => setTimeout(fn, 0)); });
    const jq = function (sel) {
      if (typeof sel === 'function') { if (ready.done) setTimeout(sel, 0); else ready.list.push(sel); return undefined; }
      const el = typeof sel === 'string' ? (sel[0] === '#' ? doc.getElementById(sel.slice(1)) : null) : sel;
      const w = { length: el ? 1 : 0, fn: null };
      w.on = function (events, handler) {
        for (const ev of events.split(' ')) if (el) el.addEventListener(ev.split('.')[0], handler);
        return w;
      };
      w.hasClass = (c) => !!el && (' ' + el.className + ' ').indexOf(' ' + c + ' ') >= 0;
      w.slider = (a) => {
        calls.push(['slider', el && el.id, a]);
        if (el && a === 'disable') el.className = (el.className ? el.className + ' ' : '') + 'ui-slider-disabled';
        return w;
      };
      // as jQuery UI 1.13: "disable" disables the input itself, which the form then leaves out
    w.datepicker = (a, k, v) => {
      calls.push(['datepicker', el && el.name, a]);
      if (el && a === 'disable') el.disabled = true;
      if (el && a === 'option' && k === 'beforeShow') el.__beforeShow = v;
      return w;
    };
    w.nextAll = () => ({ hide() { calls.push(['hide-trigger', el && el.name]); } });
      return w;
    };
    jq.fn = { on: true };
    win.jQuery = jq;
  }
  global.document = doc; global.window = win;
  const intervals = [];
  global.setInterval = (fn) => { intervals.push(fn); return { unref() {} }; };
  global.clearInterval = () => {};
  if (opts.beforeEngine) opts.beforeEngine(doc, win);
  require(enginePath);
  if (opts.late) {
    // the form below the engine, then DOMContentLoaded; the parser may stop between the two, so a
    // timer started while the page is still loading may run before the form exists
    if (opts.beforeForm) opts.beforeForm(win);
    flush();
    for (const el of later) { allEls.push(el); if (el.tagName === 'DIV' && !el.parentNode) body.appendChild(el); }
    doc.readyState = 'interactive';
    doc.fire('DOMContentLoaded', {});
  }
  if (!opts.hold) flush();
  return { doc, win, holders, allEls, calls, flush, NS: win.INSPIREUniversalValidator, poll() { intervals.forEach((f) => f()); } };
}
function region(env, field, suffix) {
  const kids = env.holders[field].children;
  for (const k of kids) if (k.id && new RegExp('-' + suffix + '$').test(k.id)) return k;
  return null;
}
function note(env, field) {
  const m = region(env, field, 'o');
  return m && m.style.display !== 'none' ? m.innerHTML.replace(/<[^>]*>/g, '').replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>') : '';
}
function submitEv() {
  return { _prevented: false, preventDefault() { this._prevented = true; }, stopImmediatePropagation() {} };
}
function save(env) {
  const a = env.win._alerts.length, c = env.win._confirms.length;
  const ev = submitEv(); env.doc.fire('submit', ev);
  if (env.win._alerts.length > a) return 'held';
  if (env.win._confirms.length > c) return 'asked';
  return ev._prevented ? 'prevented' : 'saved';
}
function text(name, value) { const e = makeEl('input'); e.name = name; e.type = 'text'; e.value = value; return e; }
const CT = (fields, extra) => Object.assign({ type: 'counter', fields }, extra || {});

// ---- 1) a blank box: read-only, the placeholder, the save goes through ----------------
{
  const f = text('screen_seq', '');
  const env = boot([f], { rules: [CT(['screen_seq'])] });
  check('a counter box is read-only', f.readOnly === true);
  check('... says so to assistive technology', f.getAttribute('aria-readonly') === 'true');
  check('... and a blank box says it is numbered by itself, not that this save numbers it (COUNTER-13)', f.getAttribute('placeholder') === 'Numbered automatically',
    f.getAttribute('placeholder'));
  check('... its title says why it cannot be typed in (COUNTER-13)', /cannot be typed in/.test(String(f.getAttribute('title'))), f.getAttribute('title'));
  check('... and it looks read-only (COUNTER-13)', f.style.backgroundColor === '#eeeeee' && f.style.cursor === 'default', [f.style.backgroundColor, f.style.cursor]);
  check('... the save goes through', save(env) === 'saved');
  check('... the box is not marked as a lock of the module', f.__qridLockSetRO !== true);
  check('the factory is published as counterInit', typeof env.NS.counterInit === 'function');
}
// ---- 2) a box that holds its number ---------------------------------------------------
{
  const f = text('screen_seq', '17');
  boot([f], { rules: [CT(['screen_seq'])] });
  check('a numbered box keeps its value and gets no placeholder', f.value === '17' && !f.getAttribute('placeholder'));
  const g = text('site_seq', '');
  g.setAttribute('placeholder', 'Set by the study');
  boot([g], { rules: [CT(['site_seq'])] });
  check('a placeholder of the designer is kept', g.getAttribute('placeholder') === 'Set by the study');
}
// ---- 3) beside another mode: the box reads as one this person cannot change -----------
{
  const f = text('screen_seq', '');
  const env = boot([f], { rules: [CT(['screen_seq']), { type: 'required', fields: ['screen_seq'], blockSave: 'hard' }] });
  check('a required rule on a counter box does not hold the save: the person cannot fill it in', save(env) === 'saved');
}
// ---- 4) a configuration error ---------------------------------------------------------
{
  const f = text('screen_seq', '');
  const env = boot([f], { rules: [CT(['screen_seq'], { configError: '@UVCOUNTER on "screen_seq": bad.' })] });
  const regionText = env.allEls.map((e) => e.innerHTML || '').join(' ');
  check('a configuration error is shown on the page', regionText.indexOf('@UVCOUNTER on') >= 0, regionText.slice(0, 200));
  check('... and the box is left as it is', f.readOnly !== true);
}

// ---- 5) a survey page hides the counter's row -------------------------------------------
{
  const styles = (env) => env.doc.head.children.filter((c) => c.tagName === 'STYLE' && c.getAttribute('data-qrid-counter-hide') === '1');
  const f = text('screen_seq', '');
  const env = boot([f], { context: 'survey', rules: [CT(['screen_seq', 'site_seq'])] });
  const st = styles(env);
  check('a survey page hides each counter row with one style rule', st.length === 1
    && st[0].textContent === '#screen_seq-tr,#site_seq-tr{display:none !important}', st.map((s) => s.textContent));
  const g = text('screen_seq', '');
  const env2 = boot([g], { rules: [CT(['screen_seq'])] });
  check('a data entry page hides nothing', styles(env2).length === 0);
  const h = text('screen_seq', '');
  const env3 = boot([h], { context: 'survey', rules: [CT(['x"}body{display:none'])] });
  check('a name that is no REDCap field name never reaches the style rule', styles(env3).length === 0);
  const k = text('screen_seq', '');
  const env4 = boot([k], { context: 'survey', rules: [CT(['screen_seq'], { configError: 'bad' })] });
  check('a counter with a configuration error is hidden on a survey too', styles(env4).length === 1);
}

// ---- 6) a counter box drawn after the engine started ------------------------------------
/* A slow form, or a row REDCap draws late, puts the box on the page after
   boot. The tag waits for it through the page's one late-render timer and
   observer (QRID_lateAttach) and locks it once it is there. */
{
  const other = text('age', '40');
  const env = boot([other], { rules: [CT(['screen_seq'])] });
  const f = text('screen_seq', ''); const holder = makeEl('div');
  holder.appendChild(f); env.doc.body.appendChild(holder); env.allEls.push(holder, f);
  env.poll();
  check('a counter box drawn late is made read-only', f.readOnly === true);
  check('... and gets the placeholder', f.getAttribute('placeholder') === 'Numbered automatically', f.getAttribute('placeholder'));
}

console.log('counter_dom_js: ' + n + ' checks, ' + fail + ' failure(s)');
process.exit(fail ? 1 : 0);
