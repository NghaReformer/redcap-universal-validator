/*
 * confirm_dom_js.cjs — the @UVCONFIRM mode's DOM contract.
 *
 * Drives the real QRIDConfirmInit factory through the DOM stub the other
 * *_dom tests use, and asserts the four states of the two-field design:
 *   1. not started: both blank, or both holding equal saved values; nothing
 *      is hidden and nothing is said; a saved pair that differs (an import)
 *      shows the difference on load and hides the first;
 *   2. first typed: once the first is left with no matching second it is
 *      hidden (its input type unchanged), a Show button and a note for a
 *      screen reader sit after it, and the second says to type it again;
 *   3. second typed: the verdict comes when the second is left, never while
 *      it is typed; a match shows the first again with a tick, a difference
 *      keeps it hidden and holds the save (hard by default, "confirm" asks,
 *      "off" only shows), and after three differences in a row the message
 *      adds that the first may be the wrong one;
 *   4. first changed after a match: hidden again, and the second is never
 *      emptied: its old value now differs and says so;
 * and around them: a second typed before the first, hidden with a Show of
 * its own while the first is blank; paste, drop and the browser's other
 * insertions refused in the second while the first holds a value (typing
 * and dictation are not), by the one variant that applies or, with none, a
 * conflict or a deferral, by any variant that refuses; copy, cut and drag
 * out of either entry refused while no variant reads the pair as confirmed,
 * whatever the gates, the masks and "paste" say; Show and Hide, pressed off
 * by a new value; the fallback mask where the browser has no
 * -webkit-text-security (transparent text, a row of dots over the box drawn
 * only while it hides, a transparent selection, the colour put back);
 * suggested text and autocomplete off while a box is hidden or paste is
 * refused, the box's own values put back; REDCap's live piping of the
 * hidden entry and the fields worked out from it (confirmEcho) hidden, also
 * when REDCap draws them later; @PASSWORDMASK boxes keep their own mask;
 * regions written only when they change; a "when" that is false makes it
 * inert; a Missing Data Code first needs no second, and a code REDCap's menu
 * puts in a read-only second still holds the save; numbers, comma decimals
 * and "digits" compare as on the server; a save while the second is still
 * typed, by Save or by Enter; a survey page turn is not held; a hidden row
 * never holds the save; branching and a value set by a script are heard; a
 * configuration error is shown; and the module never changes either value.
 *
 * The style stub is a browser's: setProperty, removeProperty and
 * getPropertyValue with priorities, the camelCase keys on the same list
 * (TD-1); one case runs a style object without them.
 *
 * Run:  node tests/confirm_dom_js.cjs
 */
'use strict';
const path = require('path');
const PAGE_DEFAULTS = require('./page_defaults.json').defaults;

let n = 0, fail = 0;
function check(label, cond, got) {
  n++;
  if (!cond) { fail++; console.error('FAIL: ' + label + (got !== undefined ? ' (got ' + JSON.stringify(got) + ')' : '')); }
}

/* A style declaration as a browser has it: setProperty, removeProperty,
   getPropertyValue and getPropertyPriority over one list of properties; the
   camelCase keys (style.color, style.webkitTextSecurity) read and write the
   same list, and cssText is parsed into it. */
function cssName(k) { return k.replace(/[A-Z]/g, (c) => '-' + c.toLowerCase()).replace(/^webkit-/, '-webkit-'); }
function browserStyle() {
  const props = new Map();
  const api = {
    setProperty(p, v, pr) { if (v === '' || v === null || v === undefined) props.delete(p); else props.set(p, { v: String(v), pr: pr || '' }); },
    removeProperty(p) { const o = props.get(p); props.delete(p); return o ? o.v : ''; },
    getPropertyValue(p) { const o = props.get(p); return o ? o.v : ''; },
    getPropertyPriority(p) { const o = props.get(p); return o ? o.pr : ''; },
  };
  return new Proxy(api, {
    get(t, k) {
      if (typeof k !== 'string') return undefined;
      if (k === 'cssText') return [...props].map(([p, o]) => p + ': ' + o.v + (o.pr ? ' !' + o.pr : '') + ';').join(' ');
      if (k in t) return t[k];
      return t.getPropertyValue(cssName(k));
    },
    set(t, k, v) {
      if (k !== 'cssText') { t.setProperty(cssName(k), v); return true; }
      props.clear();
      String(v).split(';').forEach((d) => {
        const i = d.indexOf(':');
        if (i <= 0) return;
        let val = d.slice(i + 1).trim(), pr = '';
        const m = /\s*!\s*important\s*$/i.exec(val);
        if (m) { pr = 'important'; val = val.slice(0, m.index).trim(); }
        if (val !== '') props.set(d.slice(0, i).trim().toLowerCase(), { v: val, pr });
      });
      return true;
    },
  });
}
/* The style object of a browser with no setProperty: plain keys. */
function plainStyle() {
  return { set cssText(v) { this._css = v; const m = /display:\s*([a-z-]+)/.exec(v); this.display = m ? m[1] : ''; },
           get cssText() { return this._css || ''; } };
}
let PLAIN = false;

function makeEl(tag) {
  return {
    tagName: (tag || 'div').toUpperCase(), nodeType: 1, id: '', name: '', value: '', innerHTML: '', textContent: '',
    type: '', checked: false, className: '',
    style: PLAIN ? plainStyle() : browserStyle(),
    _attrs: {}, children: [], parentNode: null, readOnly: false, disabled: false,
    _handlers: {},
    setAttribute(k, v) { this._attrs[k] = String(v); if (k === 'id') this.id = String(v); },
    getAttribute(k) { return (k in this._attrs) ? this._attrs[k] : (k === 'id' ? (this.id || null) : null); },
    removeAttribute(k) { delete this._attrs[k]; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    removeEventListener(type, fn) { const l = this._handlers[type]; const i = l ? l.indexOf(fn) : -1; if (i >= 0) l.splice(i, 1); },
    dispatchEvent(ev) { this.fire(ev.type, ev); return true; },
    /* a listener removed while the event runs is not called, as in a browser */
    fire(type, ev) { (this._handlers[type] || []).slice().forEach((fn) => { if ((this._handlers[type] || []).indexOf(fn) >= 0) fn.call(this, ev || {}); }); },
    appendChild(c) { if (c.parentNode) c.parentNode.removeChild(c); c.parentNode = this; this.children.push(c); return c; },
    insertBefore(node, ref) {
      if (node.parentNode) node.parentNode.removeChild(node);
      node.parentNode = this;
      const i = ref ? this.children.indexOf(ref) : -1;
      if (i >= 0) this.children.splice(i, 0, node); else this.children.push(node);
      return node;
    },
    removeChild(c) { const i = this.children.indexOf(c); if (i >= 0) this.children.splice(i, 1); c.parentNode = null; return c; },
    getElementsByTagName(t) {
      const out = [];
      const walk = (e) => { for (const c of e.children) { if (c.tagName === t.toUpperCase()) out.push(c); walk(c); } };
      walk(this);
      return out;
    },
    closest() { return null; },
    querySelectorAll(sel) {
      const classes = String(sel).split(',').map((x) => x.trim().replace(/^\./, ''));
      const out = [];
      const walk = (e) => { for (const c of e.children) { if (classes.some((k) => (' ' + c.className + ' ').indexOf(' ' + k + ' ') >= 0)) out.push(c); walk(c); } };
      walk(this);
      return out;
    },
    getBoundingClientRect() { return { left: 10, top: 20, width: 120, height: 22 }; },
    focus() { this._focused = true; },
    get nextSibling() {
      const i = this.parentNode ? this.parentNode.children.indexOf(this) : -1;
      return i >= 0 ? (this.parentNode.children[i + 1] || null) : null;
    },
    get firstChild() { return this.children[0] || null; },
  };
}
global.Event = function (type) { this.type = type; };

let timers = [], timerSeq = 0;
global.setTimeout = (fn, ms) => { const id = ++timerSeq; timers.push({ id, fn, ms: ms || 0 }); return id; };
global.clearTimeout = (id) => { timers = timers.filter((t) => t.id !== id); };
function flush() {
  for (let round = 0; round < 20; round++) {
    const due = timers.filter((t) => t.ms < 5000);
    if (!due.length) return;
    timers = timers.filter((t) => t.ms >= 5000);
    due.forEach((t) => t.fn());
  }
}

/* A MutationObserver that reports when a test says the page changed. */
let observers = [];
class FakeObserver {
  constructor(cb) { this.cb = cb; this.watching = false; observers.push(this); }
  observe(target, opts) { this.watching = true; this.target = target; this.opts = opts; }
  disconnect() { this.watching = false; }
}

/* Boot the engine over els (each in its own holder; els with a row id share
   a row). opts.native: whether the browser has -webkit-text-security.
   opts.submit: REDCap's dataEntrySubmit, put on window before the engine. */
function boot(els, config, opts) {
  opts = opts || {};
  const enginePath = path.join(__dirname, '..', 'js', 'engine.js');
  delete require.cache[require.resolve(enginePath)];
  timers = [];
  observers = [];
  global.MutationObserver = FakeObserver;
  const allEls = [];
  const body = makeEl('body');
  const holders = {};
  const rows = {};
  for (const el of els) {
    let holder = el._row ? rows[el._row] : null;
    if (!holder) {
      holder = makeEl(el._row && /-tr$/.test(el._row) ? 'tr' : 'div');
      if (el._row) { holder.id = el._row; rows[el._row] = holder; }
      body.appendChild(holder);
      allEls.push(holder);
    }
    holder.appendChild(el);
    allEls.push(el);
    if (el.name && !holders[el.name]) holders[el.name] = holder;
  }
  const doc = {
    body, readyState: 'complete', _handlers: {}, activeElement: null,
    createElement(t) { const e = makeEl(t); allEls.push(e); return e; },
    getElementById(id) { return allEls.find((e) => e.id === id) || null; },
    getElementsByName(name) { return allEls.filter((e) => e.name === name); },
    querySelector() { return null; },
    querySelectorAll(sel) { return body.querySelectorAll(sel); },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    fire(type, ev) { (this._handlers[type] || []).forEach((fn) => fn(ev)); },
  };
  const win = {
    _alerts: [], _confirms: [], confirmAnswer: false, _handlers: {}, pageXOffset: 0, pageYOffset: 100,
    alert(m) { this._alerts.push(m); }, confirm(m) { this._confirms.push(m); return this.confirmAnswer; },
    doBranching() {},
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    removeEventListener(type, fn) { const l = this._handlers[type]; const i = l ? l.indexOf(fn) : -1; if (i >= 0) l.splice(i, 1); },
    getComputedStyle() { return { color: 'rgb(33, 37, 41)', paddingLeft: '4px', paddingRight: '4px', borderLeftWidth: '1px', borderRightWidth: '1px', fontSize: '13px' }; },
    INSPIRE_VALIDATOR_CONFIG: Object.assign({ singleFields: [], pooledFields: [] }, PAGE_DEFAULTS, config),
  };
  if (opts.submit) win.dataEntrySubmit = opts.submit;
  global.CSS = { supports(p, v) { return opts.native !== false && p === '-webkit-text-security' && v === 'disc'; } };
  global.document = doc; global.window = win;
  const intervals = [];
  global.setInterval = (fn) => { intervals.push(fn); return { unref() {} }; };
  global.clearInterval = () => {};
  require(enginePath);
  flush();
  return {
    doc, win, holders, allEls, body, NS: win.INSPIREUniversalValidator,
    /* poll: one beat of the page's timers (QRID_lateAttach, the silent-change poll) */
    poll() { intervals.forEach((f) => f()); flush(); },
    /* the page changed: every observer watching hears it */
    mutate() { observers.filter((o) => o.watching).forEach((o) => o.cb([])); flush(); },
    watching() { return observers.filter((o) => o.watching).length; },
    /* an element drawn into the page after boot */
    add(el) { body.appendChild(el); allEls.push(el); return el; },
  };
}
function region(env, field, suffix) {
  const id = 'uvalidate-msg-' + field + '-' + suffix;
  return env.allEls.find((e) => e.id === id) || null;
}
function shown(env, field, suffix) {
  const m = region(env, field, suffix || 'v');
  return m && m.style.display !== 'none' ? m.innerHTML.replace(/<[^>]+>/g, '').replace(/&#10003; |&#10007; /g, '') : '';
}
function submitEv() {
  return { _prevented: false, preventDefault() { this._prevented = true; }, stopImmediatePropagation() {} };
}
function save(env, by) {
  const a = env.win._alerts.length, c = env.win._confirms.length;
  const ev = submitEv();
  if (by) { const b = makeEl('button'); b.setAttribute('name', by); ev.submitter = b; }
  env.doc.fire('submit', ev);
  if (env.win._alerts.length > a) return 'held';
  if (env.win._confirms.length > c) return 'asked';
  return ev._prevented ? 'prevented' : 'saved';
}
function said(env) { return env.win._alerts[env.win._alerts.length - 1] || env.win._confirms[env.win._confirms.length - 1] || ''; }
function text(name, value, extra) { const e = makeEl('input'); e.name = name; e.type = 'text'; e.value = value; e.id = name; return Object.assign(e, extra || {}); }
/* Typed and left: input, change, blur. */
function type(env, el, value) { el.value = value; el.fire('input'); el.fire('change'); el.fire('blur'); flush(); }
/* Typed, still in the box. */
function typing(env, el, value) { env.doc.activeElement = el; el.value = value; el.fire('input'); flush(); }
function ev(extra) { return Object.assign({ _prevented: false, preventDefault() { this._prevented = true; } }, extra || {}); }
/* Whether the browser hides the box's text (read as a browser reads it). */
function masked(el) { return el.style.getPropertyValue('-webkit-text-security') === 'disc'; }
function showBtn(env, field) { return env.allEls.find((e) => e.getAttribute && e.getAttribute('data-uv-confirm-show') === field) || null; }
function dotsOf(env, field) { return env.allEls.find((e) => e.getAttribute && e.getAttribute('data-uv-confirm-dots') === field) || null; }
/* Whether event type is refused on el now. */
function refused(el, type, extra) { const e = ev(extra); el.fire(type, e); flush(); return e._prevented === true; }
function describedBy(el, id) { return (el.getAttribute('aria-describedby') || '').split(' ').indexOf(id) >= 0; }
function receiver(cls, value) { const s = makeEl('span'); s.className = 'piping_receiver ' + cls; s.innerHTML = value || ''; return s; }
/* Counts the writes of el's text from now on. */
function countWrites(el) {
  let v = el.innerHTML, k = 0;
  Object.defineProperty(el, 'innerHTML', { get() { return v; }, set(x) { v = x; k++; }, configurable: true });
  return () => k;
}
const R = (extra) => Object.assign({ type: 'confirm', fields: ['phone2'], confirmOf: ['phone'], blockSave: 'hard' }, extra || {});
const HINT = 'Type “phone” again here, from the source. The first entry is hidden until the two match.';
const NO_FIRST = 'Type the first entry in “phone” too, from the source, or empty this box. This entry is hidden until the two match.';
const DIFFER = 'The two entries differ. Check the source and type the second one again.';
const AGAIN = 'If they keep differing, check the source document: the first entry may be the wrong one.';
const MATCH = 'The two entries match.';
const NO_PASTE = 'Paste and suggested text are turned off here: type the value.';
const HIDDEN = 'Hidden, so that the next box is typed without looking at this one.';
const HIDDEN_SECOND = 'Hidden, so that the first entry is typed without looking at this one.';

// ---- 1) the four states ------------------------------------------------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  check('state 1: nothing hidden, nothing said', !masked(a) && shown(env, 'phone2') === '' && showBtn(env, 'phone').style.display === 'none');
  check('state 1: the save goes through', save(env) === 'saved');
  check('the input keeps its type', a.type === 'text');

  type(env, a, '677123456');
  check('state 2: the first is hidden once left', masked(a));
  check('state 2: Show sits after it', showBtn(env, 'phone').style.display === 'inline-block' && a.parentNode.children.indexOf(showBtn(env, 'phone')) === a.parentNode.children.indexOf(a) + 1);
  check('state 2: a note says why, and the first is described by it',
    shown(env, 'phone', 'vh') === 'Hidden, so that the next box is typed without looking at this one.'
    && (a.getAttribute('aria-describedby') || '').split(' ').indexOf(region(env, 'phone', 'vh').id) >= 0, a.getAttribute('aria-describedby'));
  check('state 2: the second says to type it again', shown(env, 'phone2') === HINT, shown(env, 'phone2'));
  check('state 2: the save is held', save(env) === 'held' && /phone2/.test(said(env)), said(env));
  check('state 2: the input still keeps its type', a.type === 'text' && a.value === '677123456');

  typing(env, b, '677');
  check('state 3: no verdict while the second is typed', shown(env, 'phone2') === HINT, shown(env, 'phone2'));
  type(env, b, '677123465');
  check('state 3: a difference, once left, is said', shown(env, 'phone2') === DIFFER, shown(env, 'phone2'));
  check('state 3: ... the second is left as typed', b.value === '677123465');
  check('state 3: ... the first stays hidden', masked(a));
  check('state 3: ... and the save is held', save(env) === 'held');
  type(env, b, '677123456');
  check('state 3: a match shows the first again', !masked(a) && showBtn(env, 'phone').style.display === 'none');
  check('state 3: ... with a tick', shown(env, 'phone2') === MATCH, shown(env, 'phone2'));
  check('state 3: ... the note is emptied, so nothing reads it', region(env, 'phone', 'vh').innerHTML === '');
  check('state 3: ... and the save goes through', save(env) === 'saved');

  type(env, a, '677123457');
  check('state 4: changing the first hides it again', masked(a));
  check('state 4: the second is never emptied', b.value === '677123456');
  check('state 4: its old value now differs, and says so', shown(env, 'phone2') === DIFFER, shown(env, 'phone2'));
  check('state 4: the save is held', save(env) === 'held');
  check('the module never changed either value', a.value === '677123457' && b.value === '677123456');
}

// ---- 2) three differences in a row ----------------------------------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  type(env, a, '111');
  type(env, b, '112');
  b.fire('blur'); flush();
  type(env, b, '112');
  check('leaving the same value again is no new difference', shown(env, 'phone2') === DIFFER, shown(env, 'phone2'));
  type(env, b, '113');
  check('two in a row: no more yet', shown(env, 'phone2') === DIFFER);
  type(env, b, '114');
  check('three in a row: the first may be the wrong one', shown(env, 'phone2') === DIFFER + ' ' + AGAIN, shown(env, 'phone2'));
  check('... it never says what either holds', !/111|114/.test(shown(env, 'phone2')));
  type(env, b, '111');
  check('a match starts the count again', shown(env, 'phone2') === MATCH);
  type(env, b, '115');
  check('... one difference after it is one', shown(env, 'phone2') === DIFFER);
}

// ---- 3) the rule's own message, escaped ------------------------------------------------
{
  const a = text('phone', '1'), b = text('phone2', '2');
  const env = boot([a, b], { rules: [R({ message: 'The two <b>phones</b> differ.' })] });
  check('the rule\'s message replaces the default', region(env, 'phone2', 'v').innerHTML.indexOf('The two &lt;b&gt;phones&lt;/b&gt; differ.') >= 0, region(env, 'phone2', 'v').innerHTML);
}

// ---- 4) a saved pair on load ---------------------------------------------------------------
{
  const a = text('phone', '677123456'), b = text('phone2', '677123456');
  const env = boot([a, b], { rules: [R()] });
  check('a saved equal pair: nothing hidden, no tick on load', !masked(a) && shown(env, 'phone2') === '');
  check('... the save goes through', save(env) === 'saved');
}
{
  const a = text('phone', '677123456'), b = text('phone2', '677000000');
  const env = boot([a, b], { rules: [R()] });
  check('a saved pair that differs (an import): said on load', shown(env, 'phone2') === DIFFER, shown(env, 'phone2'));
  check('... the first is hidden, so the second is typed from the source', masked(a));
  check('... and the save is held', save(env) === 'held');
}
{
  const a = text('phone', '677123456'), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  check('a first saved before the tag: hidden, and asked for again', masked(a) && shown(env, 'phone2') === HINT);
}

// ---- 5) blockSave -----------------------------------------------------------------------
{
  const a = text('phone', '1'), b = text('phone2', '2');
  const env = boot([a, b], { rules: [R({ blockSave: 'confirm' })] });
  check('confirm: the save asks', save(env) === 'asked');
}
{
  const a = text('phone', '1'), b = text('phone2', '2');
  const env = boot([a, b], { rules: [R({ blockSave: 'off' })] });
  check('off: the difference is shown', shown(env, 'phone2') === DIFFER);
  check('... and the save goes through', save(env) === 'saved');
}
{
  const a = text('phone', '1'), b = text('phone2', '2');
  const rule = R(); delete rule.blockSave;
  const env = boot([a, b], { rules: [rule] });
  check('a rule with no blockSave (the page default is off) is shown and does not block', shown(env, 'phone2') === DIFFER && save(env) === 'saved');
}

// ---- 6) paste, drop and the browser's insertions ------------------------------------------
{
  const a = text('phone', '677123456'), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  check('the second asks the browser not to fill it in', b.getAttribute('autocomplete') === 'off');
  let e = ev(); b.fire('paste', e); flush();
  check('paste into the second is refused', e._prevented === true);
  check('... and says why', shown(env, 'phone2') === HINT + ' ' + NO_PASTE, shown(env, 'phone2'));
  e = ev(); b.fire('drop', e);
  check('drop is refused', e._prevented === true);
  for (const t of ['insertFromPaste', 'insertFromPasteAsQuotation', 'insertFromDrop', 'insertFromYank', 'insertReplacementText']) {
    e = ev({ inputType: t }); b.fire('beforeinput', e);
    check(t + ' is refused', e._prevented === true);
  }
  for (const t of ['insertText', 'insertCompositionText', 'deleteContentBackward', 'insertLineBreak']) {
    e = ev({ inputType: t }); b.fire('beforeinput', e);
    check(t + ' is not', e._prevented === false);
  }
  e = ev(); a.fire('paste', e);
  check('paste into the first is the person\'s own business', e._prevented === false);
  type(env, b, '677123456');
  check('the note about paste goes with the next verdict', shown(env, 'phone2') === MATCH, shown(env, 'phone2'));
}
{
  const a = text('phone', '1'), b = text('phone2', '');
  const env = boot([a, b], { rules: [R({ confirmPaste: 'allow' })] });
  let e = ev(); b.fire('paste', e);
  check('"paste":"allow": paste is not refused', e._prevented === false);
  e = ev({ inputType: 'insertFromPaste' }); b.fire('beforeinput', e);
  check('... nor insertFromPaste', e._prevented === false);
  check('... and the second keeps its autocomplete', b.getAttribute('autocomplete') === null);
  e = ev(); a.fire('copy', e);
  check('copy out of the hidden first stays refused', e._prevented === true);
}
{
  // WG-3: a "when" the person answers does not lift the refusals
  const a = text('phone', '1'), b = text('phone2', ''), w = text('taken', '0');
  const env = boot([a, b, w], { rules: [R({ when: "[taken]='1'" })] });
  check('"when" false: paste is still refused, as the rule refuses it', refused(b, 'paste'));
  check('... and so is copy out of the first, the pair not confirmed', refused(a, 'copy'));
  check('... and the second still asks for no autocomplete', b.getAttribute('autocomplete') === 'off');
}

// ---- 7) copy, cut and drag out of either entry ----------------------------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  check('nothing typed: copy is free', !refused(a, 'copy') && !refused(b, 'copy'));
  type(env, a, '677123456');
  for (const t of ['copy', 'cut', 'dragstart']) {
    check(t + ' out of the hidden first is refused', refused(a, t));
    check(t + ' out of the blank second is refused too', refused(b, t));
  }
  type(env, b, '677123456');
  check('a match: copy is free from both', !refused(a, 'copy') && !refused(b, 'copy') && !refused(b, 'dragstart'));
}

// ---- 8) Show and Hide --------------------------------------------------------------------
{
  const a = text('phone', '677123456'), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  const btn = showBtn(env, 'phone');
  check('the button is a plain button, labelled Show, not pressed', btn.getAttribute('type') === 'button'
    && btn.innerHTML === 'Show' && btn.getAttribute('aria-pressed') === 'false' && btn.getAttribute('aria-controls') === 'phone');
  const e = ev(); btn.fire('click', e);
  check('Show: the text shows', !masked(a) && btn.innerHTML === 'Hide' && btn.getAttribute('aria-pressed') === 'true' && e._prevented === true);
  check('... the save is still held', save(env) === 'held');
  btn.fire('click', ev());
  check('Hide: hidden again', masked(a) && btn.innerHTML === 'Show');
  btn.fire('click', ev());
  type(env, b, '677123456');
  check('a match ends the showing', !masked(a) && btn.style.display === 'none' && btn.getAttribute('aria-pressed') === 'false');
  type(env, a, '1');
  check('... and the next mask starts hidden', masked(a));
}

// ---- 9) the fallback mask ---------------------------------------------------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  a.style.color = 'navy';
  const env = boot([a, b], { rules: [R()] }, { native: false });
  check('the browser reports no text security', env.NS.confirmLogic.textSecurity() === false);
  type(env, a, '677 12');
  const dots = dotsOf(env, 'phone');
  check('fallback: the text is made transparent, the caret kept', a.style.color === 'transparent' && a.style.caretColor === 'rgb(33, 37, 41)', [a.style.color, a.style.caretColor]);
  check('fallback: no -webkit-text-security is set', a.style.webkitTextSecurity === undefined || a.style.webkitTextSecurity === '');
  check('fallback: a row of dots, one per character, lies over the box', dots && dots.textContent === '••••••' && dots.style.display === 'block'
    && dots.parentNode === env.body && dots.getAttribute('aria-hidden') === 'true', dots && dots.textContent);
  check('fallback: placed over the text, inside the border and padding', dots.style.left === '15px' && dots.style.top === '120px'
    && dots.style.width === '110px' && dots.style.height === '22px', [dots.style.left, dots.style.top, dots.style.width]);
  a.value = '677 123'; a.fire('input');
  check('fallback: typing in the hidden first grows the dots', dots.textContent === '•••••••');
  a.value = '6😀'; a.fire('input');
  check('fallback: a character outside the BMP is one dot', dots.textContent === '••');
  a.value = '677 12'; a.fire('change'); a.fire('blur'); flush();
  type(env, b, '677 12');
  check('fallback: a match puts the colour back', a.style.color === 'navy' && a.style.caretColor === '' && dots.style.display === 'none' && dots.textContent === '', [a.style.color, a.style.caretColor]);
}

// ---- 10) REDCap's live piping of the first -------------------------------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  const pipe = makeEl('span'); pipe.className = 'piping_receiver piperec-351-phone';
  const other = makeEl('span'); other.className = 'piping_receiver piperec-351-phone_2';
  const env = boot([a, b, pipe, other], { rules: [R()] });
  type(env, a, '677');
  check('a piped copy of the first is hidden while the mask is on', pipe.style.visibility === 'hidden');
  check('... another field\'s piping is not', other.style.visibility === undefined || other.style.visibility === '');
  type(env, b, '677');
  check('... and shown again with the first', pipe.style.visibility === '');
}

// ---- 11) @PASSWORDMASK ----------------------------------------------------------------------
{
  // PAGE-8: REDCap hides the text; the module hides only its piping
  const a = text('phone', '', { type: 'password' }), b = text('phone2', '');
  const pipe = receiver('piperec-351-phone');
  const env = boot([a, b, pipe], { rules: [R()] });
  type(env, a, '1234');
  check('a password box keeps REDCap\'s own mask: no Show, no note, no text hiding', showBtn(env, 'phone') === null
    && region(env, 'phone', 'vh') === null && !masked(a) && a.getAttribute('spellcheck') === null);
  check('... its live piping is hidden', pipe.style.visibility === 'hidden');
  check('... the pair is still compared', shown(env, 'phone2') === HINT && save(env) === 'held');
  type(env, b, '1234');
  check('... and released on a match, the piping shown again', save(env) === 'saved' && pipe.style.visibility === '');
}

// ---- 12) "when", Missing Data Codes, numbers, digits -----------------------------------------
{
  const a = text('phone', '1'), b = text('phone2', '2'), w = text('taken', '0');
  const env = boot([a, b, w], { rules: [R({ when: "[taken]='1'" })] });
  check('"when" false: nothing hidden, nothing said, nothing held', !masked(a) && shown(env, 'phone2') === '' && save(env) === 'saved');
  type(env, w, '1');
  check('"when" true: the difference is said and held', shown(env, 'phone2') === DIFFER && masked(a) && save(env) === 'held', shown(env, 'phone2'));
  type(env, w, '0');
  check('"when" false again: inert', !masked(a) && shown(env, 'phone2') === '' && save(env) === 'saved');
}
{
  const a = text('phone', 'UNK'), b = text('phone2', '');
  const env = boot([a, b], { missingCodes: ['UNK'], rules: [R()] });
  check('a Missing Data Code first needs no second', !masked(a) && shown(env, 'phone2') === '' && save(env) === 'saved');
  type(env, a, '677');
  type(env, b, 'UNK');
  check('a code typed second against a value differs', shown(env, 'phone2') === DIFFER && save(env) === 'held');
}
{
  const a = text('phone', '5'), b = text('phone2', '5.0');
  const env = boot([a, b], { rules: [R({ confirmMark: 'point' })] });
  check('a number field: 5 and 5.0 agree', save(env) === 'saved' && shown(env, 'phone2') === '', [said(env), shown(env, 'phone2')]);
}
{
  const a = text('phone', '5,5'), b = text('phone2', '5.5');
  const env = boot([a, b], { rules: [R({ confirmMark: 'comma' })] });
  check('a comma-decimal field: 5,5 and 5.5 agree', save(env) === 'saved');
}
{
  const a = text('phone', '5'), b = text('phone2', '5.0');
  const env = boot([a, b], { rules: [R()] });
  check('a text field: 5 and 5.0 are two texts', save(env) === 'held');
}
{
  const a = text('phone', '677 12 34 56'), b = text('phone2', '677-123-456');
  const env = boot([a, b], { rules: [R({ confirmCompare: 'digits' })] });
  check('"digits": spaces and dashes do not count', save(env) === 'saved');
}
{
  const a = text('phone', 'abc'), b = text('phone2', 'ABC');
  const env = boot([a, b], { rules: [R()] });
  check('letter case is ignored', save(env) === 'saved');
  const env2 = boot([text('phone', 'abc'), text('phone2', 'ABC')], { rules: [R({ caseSensitive: true })] });
  check('... unless caseSensitive', save(env2) === 'held');
}

// ---- 13) a survey page turn ------------------------------------------------------------------
{
  const PARTIAL = { buttons: ['submit-btn-saveprevpage', 'submit-btn-savereturnlater'], types: ['confirm'] };
  const a = text('phone', '1'), b = text('phone2', '2');
  const env = boot([a, b], { context: 'survey', partialSave: PARTIAL, rules: [R()] });
  for (const nm of PARTIAL.buttons) check(nm + ': not held', save(env, nm) === 'saved', said(env));
  check('Next / Submit: held', save(env, 'submit-btn-saverecord') === 'held');
}

// ---- 14) a hidden row ---------------------------------------------------------------------------
{
  const a = text('phone', '1'), b = text('phone2', '2', { _row: 'phone2-tr' });
  const env = boot([a, b], { rules: [R()] });
  check('shown: held', save(env) === 'held');
  env.holders.phone2.style.display = 'none';
  check('a second entry branching logic hides never holds the save', save(env) === 'saved');
}
{
  const a = text('phone', '1', { _row: 'phone-tr' }), b = text('phone2', '2');
  const env = boot([a, b], { rules: [R()] });
  env.holders.phone.style.display = 'none';
  check('a first entry branching logic hides: nothing to confirm', save(env) === 'saved');
}

// ---- 15) a field not on the page, and a configuration error ---------------------------------
{
  const b = text('phone2', '2');
  const env = boot([b], { rules: [R()] });
  check('a first entry not on this page: the tag waits and holds nothing', save(env) === 'saved' && shown(env, 'phone2') === '');
}
{
  const a = text('phone', '1'), b = text('phone2', '2');
  const env = boot([a, b], { rules: [{ type: 'confirm', fields: ['phone2'], configError: '@UVCONFIRM on "phone2": "of" names "[nope]", which is not a field of this project.' }] });
  const err = env.allEls.filter((e) => /not a field of this project/.test(e.innerHTML || ''));
  check('a configuration error is shown under the field', err.length >= 1);
  check('... and holds nothing', save(env) === 'saved');
}
{
  const a = text('phone', '1'), b = text('phone2', '2');
  const env = boot([a, b], { rules: [R({ confirmOf: ['Bad name'] })] });
  check('an "of" that is no field name is a configuration error', env.allEls.some((e) => /needs the field whose value this field types again/.test(e.innerHTML || '')));
}

// ---- 16) the per-field registry -------------------------------------------------------------------
{
  const a = text('phone', '1'), b = text('phone2', '2');
  const env = boot([a, b], { rules: [R()] });
  const v = env.NS.validators && env.NS.validators.phone2;
  const list = Array.isArray(v) ? v : (v ? [v] : []);
  const mine = list.find((x) => x && x.type === 'confirm');
  check('the registry answers for the pair', mine && mine.test() === false);
  b.value = '1';
  check('... and follows it', mine && mine.test() === true);
}

// ---- 17) a field drawn after the engine started ----------------------------------------------------
/* A slow form, or a row REDCap draws late, puts the first entry on the page
   after boot. The tag waits for both fields through the page's one
   late-render timer and observer (QRID_lateAttach). */
{
  const b = text('phone2', '677123465');
  const env = boot([b], { rules: [R()] });
  check('the first entry not on the page yet: nothing is judged', shown(env, 'phone2') === '' && save(env) === 'saved');
  const a = text('phone', '677123456'); const holder = makeEl('div');
  holder.appendChild(a); env.body.appendChild(holder); env.allEls.push(holder, a);
  env.poll();
  check('the first entry drawn late: the pair is judged', shown(env, 'phone2') === DIFFER && masked(a), shown(env, 'phone2'));
  check('... and the save is held', save(env) === 'held');
}

// ---- 18) holes the mutation runner found (tests/confirm_mutations.py) ----------------------------
{
  // a second entry with no first: asks for the first, and the blank first is not hidden
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  type(env, b, '123');
  check('a second with no first asks for the first, and the blank first is not hidden', shown(env, 'phone2') === NO_FIRST
    && !masked(a) && showBtn(env, 'phone').style.display === 'none', shown(env, 'phone2'));
  check('... it holds the save', save(env) === 'held');
  // the first typed to match the second, and left: the tick answers it
  type(env, a, '123');
  check('a first typed to match a second already there gets the tick once left', shown(env, 'phone2') === MATCH, shown(env, 'phone2'));
}
{
  // Show pressed while nothing is hidden does nothing, so a later mask hides
  const a = text('phone', '1'), b = text('phone2', '1');
  const env = boot([a, b], { rules: [R()] });
  showBtn(env, 'phone').fire('click', ev());
  type(env, b, '2');
  check('Show pressed with no mask on leaves the next mask hiding', masked(a) && showBtn(env, 'phone').innerHTML === 'Show'
    && showBtn(env, 'phone').getAttribute('aria-pressed') === 'false');
}
{
  // a page whose config names no blockSave at all: the save is held
  const a = text('phone', '1'), b = text('phone2', '2');
  const rule = R(); delete rule.blockSave;
  const env = boot([a, b], { blockSave: undefined, rules: [rule] });
  check('with no blockSave anywhere the save is held', save(env) === 'held');
}
{
  // leaving the first is no miss: only a second entry left counts
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  type(env, a, '123');
  for (const v of ['124', '125', '126']) { b.value = v; a.fire('blur'); flush(); }
  check('three verdicts on leaving the first add no "check the source"', shown(env, 'phone2') === DIFFER, shown(env, 'phone2'));
}
{
  // the first field's label goes into the note escaped
  const a = text('phone', '1'), b = text('phone2', '');
  a.setAttribute('aria-label', 'Phone <b>&</b>');
  const env = boot([a, b], { rules: [R()] });
  check('the first field\'s label is escaped in the note', region(env, 'phone2', 'v').innerHTML.indexOf('“Phone &lt;b&gt;&amp;&lt;/b&gt;”') >= 0,
    region(env, 'phone2', 'v').innerHTML);
}

// ---- 19) TD-1: the style a browser has, and one without setProperty -----------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  a.style.setProperty('color', 'navy', 'important');
  const env = boot([a, b], { rules: [R()] }, { native: false });
  type(env, a, '12');
  check('TD-1: the fallback colours go in with priority', a.style.getPropertyValue('color') === 'transparent'
    && a.style.getPropertyPriority('color') === 'important' && a.style.getPropertyPriority('caret-color') === 'important');
  type(env, b, '12');
  check('... and the box\'s own colour comes back with its priority', a.style.getPropertyValue('color') === 'navy'
    && a.style.getPropertyPriority('color') === 'important' && a.style.getPropertyValue('caret-color') === '');
}
{
  PLAIN = true;
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  type(env, a, '677');
  check('TD-1: a style with no setProperty: the mask is set by its key', a.style.webkitTextSecurity === 'disc');
  type(env, b, '677');
  check('... and taken off', a.style.webkitTextSecurity === '');
  const c = text('phone', ''), d = text('phone2', '');
  c.style.color = 'navy';
  const env2 = boot([c, d], { rules: [R()] }, { native: false });
  type(env2, c, '12');
  check('... the fallback sets the colours by key', c.style.color === 'transparent' && c.style.caretColor === 'rgb(33, 37, 41)');
  type(env2, d, '12');
  check('... and puts them back', c.style.color === 'navy' && c.style.caretColor === '');
  PLAIN = false;
}

// ---- 20) WG-1 / WG-2: the second typed before the first ------------------------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  b.setAttribute('aria-label', 'Phone again');
  const env = boot([a, b], { rules: [R()] });
  type(env, b, '677123456');
  check('WG-1: a second typed first is hidden while the first is blank', masked(b) && !masked(a));
  const sb = showBtn(env, 'phone2');
  check('... with a Show of its own beside it', !!sb && sb.style.display === 'inline-block' && showBtn(env, 'phone').style.display === 'none'
    && b.parentNode.children.indexOf(sb) === b.parentNode.children.indexOf(b) + 1 && sb.getAttribute('aria-label') === 'Show Phone again');
  check('... and a note of its own', shown(env, 'phone2', 'vh') === HIDDEN_SECOND && describedBy(b, 'uvalidate-msg-phone2-vh'), shown(env, 'phone2', 'vh'));
  check('... the line asks for the first', shown(env, 'phone2') === NO_FIRST, shown(env, 'phone2'));
  for (const t of ['copy', 'cut', 'dragstart']) check('WG-1: ' + t + ' out of the second is refused', refused(b, t));
  check('... paste into the second is not, with no first to copy from', !refused(b, 'paste'));
  typing(env, a, '677');
  check('WG-1: the second stays hidden while the first is typed', masked(b));
  check('WG-2: copy and cut out of the first before it is left are refused', refused(a, 'copy') && refused(a, 'cut') && refused(a, 'dragstart'));
  sb.fire('click', ev());
  check('the second\'s Show shows it', !masked(b) && sb.getAttribute('aria-label') === 'Hide Phone again');
  sb.fire('click', ev());
  type(env, a, '677123465');
  check('the first left with another value: the first hidden, the second shown', masked(a) && !masked(b)
    && sb.style.display === 'none' && shown(env, 'phone2', 'vh') === '');
  check('... and the difference said', shown(env, 'phone2') === DIFFER, shown(env, 'phone2'));
  type(env, a, '677123456');
  check('the first typed to match: both shown, copy free', !masked(a) && !masked(b) && !refused(a, 'copy') && !refused(b, 'copy'));
}
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R({ confirmPaste: 'allow' })] });
  typing(env, a, '677123456');
  check('WG-2: with "paste":"allow" the first is not copied before it is left either', refused(a, 'copy') && refused(a, 'cut'));
}
{
  // copy is judged by every variant, whatever its gate
  const a = text('phone', 'ABC'), b = text('phone2', 'abc'), k = text('kind', '1');
  const rule = { type: 'confirm', fields: ['phone2'], branches: [
    { confirmOf: ['phone'], blockSave: 'hard', when: "[kind]='1'", caseSensitive: true },
    { confirmOf: ['phone'], blockSave: 'hard', when: "[kind]='2'" }] };
  const env = boot([a, b, k], { rules: [rule] });
  check('the case-sensitive variant applies and holds the save', save(env) === 'held');
  check('... yet a variant that reads a match lets copy through', !refused(a, 'copy'));
  type(env, b, 'abd');
  check('no variant reads a match: copy refused from both', refused(a, 'copy') && refused(b, 'copy'));
  type(env, k, '');
  check('... also with no variant applying', refused(a, 'copy') && refused(b, 'cut'));
}

// ---- 21) WG-3: which variant decides paste ----------------------------------------------------------
{
  const a = text('phone', '677'), b = text('phone2', ''), k = text('kind', '1');
  const rule = { type: 'confirm', fields: ['phone2'], branches: [
    { confirmOf: ['phone'], blockSave: 'hard', when: "[kind]='1'", confirmPaste: 'allow' },
    { confirmOf: ['phone'], blockSave: 'hard', when: "[kind]='2'" }] };
  const env = boot([a, b, k], { rules: [rule] });
  check('WG-3: the one variant that applies allows paste: not refused', !refused(b, 'paste'));
  type(env, k, '2');
  check('... the one that applies refuses: refused', refused(b, 'paste'));
  type(env, k, '3');
  check('... none applies: refused, as one variant refuses', refused(b, 'paste') && refused(b, 'beforeinput', { inputType: 'insertFromPaste' }));
}
{
  const a = text('phone', '677'), b = text('phone2', ''), k = text('kind', '3');
  const rule = { type: 'confirm', fields: ['phone2'], branches: [
    { confirmOf: ['phone'], blockSave: 'hard', when: "[kind]='1'", confirmPaste: 'allow' },
    { confirmOf: ['phone'], blockSave: 'hard', when: "[kind]='2'", confirmPaste: 'allow' }] };
  const env = boot([a, b, k], { rules: [rule] });
  check('WG-3: none applies and no variant refuses: not refused', !refused(b, 'paste') && b.getAttribute('autocomplete') === null);
}
{
  const a = text('phone', '677'), b = text('phone2', ''), k = text('kind', '1');
  const rule = { type: 'confirm', fields: ['phone2'], branches: [
    { confirmOf: ['phone'], blockSave: 'hard', when: "[kind]='1'", confirmPaste: 'allow', deferred: true,
      deferredWhy: ['"of" reads a value this page cannot.'] },
    { confirmOf: ['phone'], blockSave: 'hard', when: "[kind]='2'" }] };
  const env = boot([a, b, k], { rules: [rule] });
  check('WG-3: the variant that applies is deferred: it does not decide alone, paste refused', /not being checked/.test(shown(env, 'phone2'))
    && refused(b, 'paste'), shown(env, 'phone2'));
}

// ---- 22) TD-4: a branch conflict and a deferred rule ----------------------------------------------
{
  const a = text('phone', '677123456'), b = text('phone2', '677000000'), w = text('taken', '1'), x = text('other', '1');
  const rule = { type: 'confirm', fields: ['phone2'], branches: [
    { confirmOf: ['phone'], blockSave: 'hard', when: "[taken]='1'", confirmPaste: 'allow' },
    { confirmOf: ['phone'], blockSave: 'hard', when: "[other]='1'" }] };
  const env = boot([a, b, w, x], { rules: [rule] });
  check('TD-4: a branch conflict is shown', /Validation conflict/.test(shown(env, 'phone2')) && /NOT compared/.test(shown(env, 'phone2')), shown(env, 'phone2'));
  check('... never holds the save', save(env) === 'saved');
  check('... and hides nothing', !masked(a) && !masked(b) && showBtn(env, 'phone').style.display === 'none');
  check('... paste is refused, as one variant refuses', refused(b, 'paste'));
  check('... copy is refused, the pair not confirmed', refused(a, 'copy'));
}
{
  const a = text('phone', '677123456'), b = text('phone2', '677000000');
  const env = boot([a, b], { rules: [R({ deferred: true, deferredOnSave: true, deferredChecked: true,
    deferredWhy: ['"when" reads a field of another event.'] })] });
  check('TD-4: a deferred variant is not judged: its notice shows, no verdict', /not being checked/.test(shown(env, 'phone2'))
    && shown(env, 'phone2').indexOf(DIFFER) < 0, shown(env, 'phone2'));
  check('... nothing is hidden', !masked(a) && !masked(b));
  check('... the save is not held', save(env) === 'saved');
  check('... paste is refused, as the rule refuses it', refused(b, 'paste') && b.getAttribute('autocomplete') === 'off');
}
{
  const a = text('phone', '677123456'), b = text('phone2', '677000000');
  const env = boot([a, b], { rules: [R({ deferred: true, deferredWhy: ['"of" reads a value this page cannot.'] })] });
  check('a rule deferred as a whole: its notice shows, nothing hidden or held', /not being checked/.test(shown(env, 'phone2'))
    && !masked(a) && save(env) === 'saved', shown(env, 'phone2'));
  const msg = region(env, 'phone2', 'v'), writes = countWrites(msg);
  env.win.doBranching(); flush();
  check('... and its notice is not written again', writes() === 0);
  check('... paste is refused', refused(b, 'paste'));
}

// ---- 23) TD-2: saving while the second is still typed ------------------------------------------
{
  const calls = [];
  const a = text('phone', '677123456'), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] }, { submit(ob) { calls.push(ob); return 'saved by REDCap'; } });
  typing(env, b, '677123465');
  check('TD-2: a differing second, never left: Save is held', save(env) === 'held');
  check('... and the difference is said', shown(env, 'phone2') === DIFFER, shown(env, 'phone2'));
  typing(env, b, '677123456');
  check('TD-2: a matching second, never left: Save goes through', save(env) === 'saved');
  flush();
  const btn = makeEl('input'); btn.setAttribute('name', 'submit-btn-saverecord');
  typing(env, b, '677123465');
  b.fire('blur'); flush();
  check('TD-2: Enter in a differing second never reaches REDCap', env.win.dataEntrySubmit(btn) === false && calls.length === 0);
  typing(env, b, '677123466');
  check('... nor a save button with no blur first', env.win.dataEntrySubmit(btn) === false && calls.length === 0);
  typing(env, b, '677123456');
  b.fire('blur'); flush();
  check('TD-2: Enter in a matching second saves', env.win.dataEntrySubmit(btn) === 'saved by REDCap' && calls.length === 1);
}

// ---- 24) WG-4: a code REDCap's menu puts in the second ------------------------------------------
{
  const calls = [];
  const a = text('phone', '677123456'), b = text('phone2', '');
  const env = boot([a, b], { missingCodes: ['UNK'], rules: [R()] }, { submit(ob) { calls.push(ob); return 'ok'; } });
  b.value = 'UNK'; b.readOnly = true; env.poll();
  check('TD-10: a code set with no event is judged', shown(env, 'phone2') === DIFFER, shown(env, 'phone2'));
  check('WG-4: a read-only second holding a code still holds the save', save(env) === 'held');
  flush();
  const btn = makeEl('input'); btn.setAttribute('name', 'submit-btn-saverecord');
  check('... and Enter', env.win.dataEntrySubmit(btn) === false && calls.length === 0);
  b.disabled = true;
  check('... a disabled box is not sent, and holds nothing', save(env) === 'saved');
  flush();
  b.disabled = false;
  b.value = '677000000'; env.poll();
  check('a read-only second with no code holds nothing, as before (UX-003)', save(env) === 'saved');
}
{
  const a = text('phone', '677123456'), b = text('phone2', 'UNK', { readOnly: true, _row: 'phone2-tr' });
  const env = boot([a, b], { missingCodes: ['UNK'], rules: [R()] });
  check('WG-4: shown, a read-only coded second holds the save', save(env) === 'held');
  env.holders.phone2.style.display = 'none';
  check('... a row branching hides holds nothing, code or not', save(env) === 'saved');
}
{
  const a = text('phone', 'UNK'), b = text('phone2', 'UNK', { readOnly: true });
  const env = boot([a, b], { missingCodes: ['UNK'], rules: [R()] });
  check('the same code in both: nothing said, nothing held', shown(env, 'phone2') === '' && save(env) === 'saved');
}

// ---- 25) TD-10: branching and values set by a script ---------------------------------------------
{
  const a = text('phone', '677123456'), b = text('phone2', '677000000', { _row: 'phone2-tr' });
  const env = boot([a, b], { rules: [R()] });
  check('judged on load', shown(env, 'phone2') === DIFFER && masked(a));
  env.holders.phone2.style.display = 'none';
  env.win.doBranching(); flush();
  check('TD-10: branching hides the second\'s row: nothing said, nothing hidden', shown(env, 'phone2') === '' && !masked(a));
  env.holders.phone2.style.display = '';
  env.win.doBranching(); flush();
  check('... shows it again: judged again', shown(env, 'phone2') === DIFFER && masked(a));
}
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  a.value = '677'; env.poll();
  check('TD-10: a first a script sets is hidden, and the second asked for', masked(a) && shown(env, 'phone2') === HINT, shown(env, 'phone2'));
  b.value = '677'; env.poll();
  check('... a matching second a script sets shows it again', !masked(a) && shown(env, 'phone2') === '');
}

// ---- 26) WG-5 / PAGE-3: piping REDCap draws while a mask is on ----------------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  const before = env.watching();
  type(env, a, '677123456');
  check('the mask on: one more observer watches the page', env.watching() === before + 1, [before, env.watching()]);
  const late = env.add(receiver('piperec-351-phone-label', '677123456'));
  env.mutate();
  check('WG-5: a receiver drawn after the mask went on is hidden', late.style.visibility === 'hidden');
  typing(env, b, '6');
  const later = env.add(receiver('piperec-351-phone', '677123456'));
  env.mutate();
  check('... also while the second is typed', later.style.visibility === 'hidden');
  const other = env.add(receiver('piperec-351-phone_2', 'x'));
  env.mutate();
  check('... another field\'s piping is left alone', other.style.visibility === '');
  type(env, b, '677123456');
  check('a match: shown again, and the observer stops', late.style.visibility === '' && later.style.visibility === '' && env.watching() === before);
}
{
  const a = text('phone', '1'), b = text('phone2', ''), c = text('email', '1'), d = text('email2', '');
  const env = boot([a, b, c, d], { rules: [R(), R({ fields: ['email2'], confirmOf: ['email'] })] });
  const w = env.watching();
  type(env, b, '1');
  check('one pair confirmed, the other still hidden: the observer stays', env.watching() === w && masked(c));
  type(env, d, '1');
  check('none hidden: the one observer they share stops', env.watching() === w - 1);
}
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b, receiver('piperec-351-phone')], { rules: [R()] });
  const Real = global.RegExp;
  let made = 0;
  global.RegExp = new Proxy(Real, { construct(t, args) { if (/piperec/.test(String(args[0]))) made++; return Reflect.construct(t, args); } });
  try {
    type(env, a, '677'); env.mutate(); typing(env, b, '6'); env.mutate(); type(env, b, '677');
  } finally { global.RegExp = Real; }
  check('the piping pattern is compiled once per mask, not at each look', made === 0, made);
}

// ---- 27) PAGE-1: the fallback draws its dots only while it hides -----------------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] }, { native: false });
  const on = (t) => (env.win._handlers[t] || []).length;
  check('nothing hidden: nothing listens to scroll or resize', on('scroll') === 0 && on('resize') === 0 && (a._handlers.focus || []).length === 0);
  type(env, a, '677123456');
  check('hidden: the dots follow the box', on('scroll') === 1 && on('resize') === 1 && (a._handlers.focus || []).length === 1);
  type(env, b, '677123456');
  const d = dotsOf(env, 'phone');
  check('PAGE-1: a match takes the listeners off', on('scroll') === 0 && on('resize') === 0 && (a._handlers.focus || []).length === 0);
  a.fire('focus'); a.fire('blur'); flush();
  check('... and focusing the shown first draws no dots', d.style.display === 'none' && d.textContent === '' && a.style.color === '');
}
{
  const a = text('phone', '677123456'), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] }, { native: false });
  const d = dotsOf(env, 'phone');
  check('hidden on load: the dots show', d.style.display === 'block' && d.textContent === '•••••••••');
  showBtn(env, 'phone').fire('click', ev());
  check('PAGE-1: Show in the fallback: no dots, the text in its colour', d.style.display === 'none' && d.textContent === '' && a.style.color === '');
  (env.win._handlers.scroll || []).slice().forEach((f) => f());
  a.fire('focus');
  check('... a scroll or a focus draws none', d.style.display === 'none' && d.textContent === '' && (env.win._handlers.scroll || []).length === 0);
  showBtn(env, 'phone').fire('click', ev());
  check('Hide: the dots again', d.style.display === 'block' && d.textContent === '•••••••••' && a.style.color === 'transparent');
}

// ---- 28) PAGE-2: a new value presses Show off -------------------------------------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  type(env, a, '677123456');
  type(env, b, '677000000');
  const btn = showBtn(env, 'phone');
  btn.fire('click', ev());
  check('Show pressed: the first shows', !masked(a));
  type(env, a, '699999999');
  check('PAGE-2: the first changed: hidden again, Show not pressed', masked(a) && btn.innerHTML === 'Show' && btn.getAttribute('aria-pressed') === 'false');
  btn.fire('click', ev());
  a.value = '611111111'; a.fire('input');
  check('... a keystroke in it presses Show off at once', masked(a) && btn.getAttribute('aria-pressed') === 'false');
  btn.fire('click', ev());
  a.value = '622222222'; env.poll();
  check('... and so does a value a script sets', masked(a) && btn.getAttribute('aria-pressed') === 'false');
}

// ---- 29) PAGE-4: selection, suggested text and autocomplete while hidden -------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  a.setAttribute('autocomplete', 'tel');
  // paste allowed, so the mask alone sets the first box's attributes
  const env = boot([a, b], { rules: [R({ confirmPaste: 'allow' })] }, { native: false });
  const sheets = () => env.allEls.filter((e) => e.tagName === 'STYLE' && e.getAttribute('data-uv-confirm-selection') === '1');
  check('nothing hidden: no style sheet', sheets().length === 0);
  type(env, a, '677');
  check('PAGE-4: the hidden box is marked for the selection rule', a.getAttribute('data-uv-confirm-masked') === '1');
  check('... one style sheet makes its selection transparent', sheets().length === 1 && sheets()[0].parentNode === env.body
    && sheets()[0].textContent.indexOf('[data-uv-confirm-masked]::selection{color:transparent;background:transparent}') >= 0
    && sheets()[0].textContent.indexOf('[data-uv-confirm-masked]::-moz-selection{color:transparent;background:transparent}') >= 0);
  check('... no suggested text and no autocomplete', a.getAttribute('spellcheck') === 'false' && a.getAttribute('autocomplete') === 'off');
  type(env, b, '677');
  check('shown again: the mark goes, the box\'s own autocomplete comes back, spellcheck as it was', a.getAttribute('data-uv-confirm-masked') === null
    && a.getAttribute('autocomplete') === 'tel' && a.getAttribute('spellcheck') === null);
  type(env, a, '678');
  check('hidden again: still one style sheet', sheets().length === 1 && a.getAttribute('data-uv-confirm-masked') === '1');
}
{
  const a = text('phone', ''), b = text('phone2', '');
  a.setAttribute('spellcheck', 'true');
  const env = boot([a, b], { rules: [R({ confirmPaste: 'allow' })] });
  type(env, a, '677');
  check('native mask: no suggested text and no autocomplete either, no selection mark', a.getAttribute('spellcheck') === 'false'
    && a.getAttribute('autocomplete') === 'off' && a.getAttribute('data-uv-confirm-masked') === null);
  showBtn(env, 'phone').fire('click', ev());
  check('Show: the box\'s own spellcheck is back', a.getAttribute('spellcheck') === 'true' && a.getAttribute('autocomplete') === null);
}

// ---- 30) PAGE-5: a refused paste gives no verdict ----------------------------------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  type(env, a, '677123456');
  typing(env, b, '677');
  check('a paste refused while the second is typed', refused(b, 'paste'));
  check('PAGE-5: ... adds its note to the line shown, with no verdict', shown(env, 'phone2') === HINT + ' ' + NO_PASTE
    && b.getAttribute('aria-invalid') === null && b.style.outline === '', shown(env, 'phone2'));
  check('... a second refusal adds no second note', refused(b, 'drop') && shown(env, 'phone2') === HINT + ' ' + NO_PASTE);
  b.fire('blur'); flush();
  check('... the next verdict drops the note', shown(env, 'phone2') === DIFFER, shown(env, 'phone2'));
}
{
  // the paste note does not outlast a "when" that turns true (live sheet D4)
  const kind = text('kind', '0'), a = text('phone', '677123456'), b = text('phone2', '');
  const env = boot([kind, a, b], { rules: [R({ when: "[kind]='1'" })] });
  typing(env, b, '677');
  check('with the "when" false, paste is still refused', refused(b, 'paste') && shown(env, 'phone2') === NO_PASTE, shown(env, 'phone2'));
  kind.value = '1'; env.poll();
  check('... and once it turns true the line has no stale note', shown(env, 'phone2') !== '' && shown(env, 'phone2').indexOf(NO_PASTE) < 0, shown(env, 'phone2'));
}
{
  // a profile autofilled into both boxes would match untyped: autocomplete off in both
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  check('the first entry asks for no autocomplete while paste is refused, blank or not', a.getAttribute('autocomplete') === 'off' && b.getAttribute('autocomplete') === 'off');
  const c = text('phone', ''), d = text('phone2', '');
  boot([c, d], { rules: [R({ confirmPaste: 'allow' })] });
  check('... and keeps its own with "paste":"allow"', c.getAttribute('autocomplete') === null && d.getAttribute('autocomplete') === null);
}
{
  const a = text('phone', '677'), b = text('phone2', '677');
  const env = boot([a, b], { rules: [R()] });
  typing(env, b, '67');
  check('PAGE-5: with no line shown, a refused paste shows its note alone', refused(b, 'paste') && shown(env, 'phone2') === NO_PASTE, shown(env, 'phone2'));
}

// ---- 31) PAGE-6: misses, a second with no first, paste with no first, a saved second -------------
{
  const a = text('phone', 'UNK'), b = text('phone2', '');
  const env = boot([a, b], { missingCodes: ['UNK'], rules: [R()] });
  for (const v of ['1', '2', '3', '4']) type(env, b, v);
  check('PAGE-6a: against a code first, leaving the second adds no "check the source"', shown(env, 'phone2') === DIFFER, shown(env, 'phone2'));
  check('... a first that holds a code is never hidden', !masked(a) && !masked(b));
  check('PAGE-6c: paste is not refused against a code first', !refused(b, 'paste'));
  check('... nor suggested text', b.getAttribute('spellcheck') === null);
}
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  for (const v of ['1', '2', '3', '4']) type(env, b, v);
  check('PAGE-6b: a second with no first asks for the first', shown(env, 'phone2') === NO_FIRST, shown(env, 'phone2'));
  type(env, a, '9');
  check('PAGE-6a: the first typed after: no miss was counted without it', shown(env, 'phone2') === DIFFER, shown(env, 'phone2'));
}
{
  const a = text('phone', '111'), b = text('phone2', '112');
  const env = boot([a, b], { rules: [R()] });
  b.fire('change'); b.fire('blur'); flush();
  type(env, b, '113'); type(env, b, '114');
  check('PAGE-6d: leaving the saved second unchanged is no miss: two new values are two', shown(env, 'phone2') === DIFFER, shown(env, 'phone2'));
  type(env, b, '115');
  check('... the third is three', shown(env, 'phone2') === DIFFER + ' ' + AGAIN, shown(env, 'phone2'));
}

// ---- 32) PAGE-7: regions written only when they change; the note and Show -----------------------
{
  const a = text('phone', ''), b = text('phone2', ''), other = text('weight', '');
  a.setAttribute('aria-label', 'Phone number');
  const env = boot([a, b, other], { rules: [R()] });
  type(env, a, '677123456');
  type(env, b, '677000000');
  const note = region(env, 'phone', 'vh'), msg = region(env, 'phone2', 'v'), btn = showBtn(env, 'phone');
  check('PAGE-7: the note under the hidden first is no live region', note.getAttribute('role') === null
    && note.getAttribute('aria-live') === null && note.getAttribute('aria-atomic') === null);
  check('... the verdict\'s region is one', msg.getAttribute('role') === 'status' && msg.getAttribute('aria-live') === 'polite');
  check('PAGE-7: Show is named by its field', btn.getAttribute('aria-label') === 'Show Phone number', btn.getAttribute('aria-label'));
  btn.fire('click', ev());
  check('... Hide too', btn.getAttribute('aria-label') === 'Hide Phone number');
  btn.fire('click', ev());
  const nNote = countWrites(note), nMsg = countWrites(msg), nBtn = countWrites(btn);
  for (let i = 0; i < 3; i++) { other.value = String(60 + i); env.win.doBranching(); flush(); }
  b.fire('blur'); flush(); a.fire('blur'); flush();
  check('PAGE-7: checks that change nothing write nothing', nNote() === 0 && nMsg() === 0 && nBtn() === 0, [nNote(), nMsg(), nBtn()]);
  typing(env, b, '677123456');
  b.fire('change'); b.fire('blur'); flush();
  check('... a match writes the region once', nMsg() === 1 && shown(env, 'phone2') === MATCH, nMsg());
}

// ---- 33) PAGE-9: autocomplete and suggested text follow the paste rule ----------------------------
{
  const a = text('phone', '677'), b = text('phone2', ''), k = text('kind', '1');
  b.setAttribute('autocomplete', 'tel');
  const rule = { type: 'confirm', fields: ['phone2'], branches: [
    { confirmOf: ['phone'], blockSave: 'hard', when: "[kind]='1'", confirmPaste: 'allow' },
    { confirmOf: ['phone'], blockSave: 'hard', when: "[kind]='2'" }] };
  const env = boot([a, b, k], { rules: [rule] });
  check('PAGE-9: paste allowed: the second keeps its own autocomplete and spellcheck', b.getAttribute('autocomplete') === 'tel' && b.getAttribute('spellcheck') === null);
  type(env, k, '2');
  check('... paste refused: no autocomplete, no suggested text', b.getAttribute('autocomplete') === 'off' && b.getAttribute('spellcheck') === 'false');
  type(env, k, '1');
  check('... allowed again: its own values back', b.getAttribute('autocomplete') === 'tel' && b.getAttribute('spellcheck') === null);
}
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  check('PAGE-9: a blank first: autocomplete off by the rule, suggested text left on', b.getAttribute('autocomplete') === 'off' && b.getAttribute('spellcheck') === null);
  type(env, a, '677');
  check('... the first holds a value: suggested text off', b.getAttribute('spellcheck') === 'false');
}

// ---- 34) confirmEcho: the fields REDCap works out from the first ----------------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  const calc = text('phone_calc', '', { readOnly: true });
  const notes = makeEl('textarea'); notes.name = 'phone_note'; notes.id = 'phone_note';
  const pick = makeEl('select'); pick.name = 'phone_pick';
  const piped = receiver('piperec-351-phone_calc-label');
  const env = boot([a, b, calc, notes, pick, piped], { rules: [R({ confirmEcho: ['phone_calc', 'phone_note', 'phone_pick'] })] });
  const vis = (e) => e.style.visibility;
  check('confirmEcho: nothing hidden yet', vis(calc) === '' && vis(notes) === '' && vis(piped) === '');
  type(env, a, '677');
  check('confirmEcho: the first hidden: the boxes worked out from it are hidden', vis(calc) === 'hidden' && vis(notes) === 'hidden');
  check('... with their piping', vis(piped) === 'hidden');
  check('... a field that is no box is left alone', vis(pick) === '');
  check('... and they get no Show of their own', showBtn(env, 'phone_calc') === null && showBtn(env, 'phone_note') === null);
  showBtn(env, 'phone').fire('click', ev());
  check('Show: they show with the first', vis(calc) === '' && vis(notes) === '' && vis(piped) === '');
  showBtn(env, 'phone').fire('click', ev());
  check('Hide: hidden again', vis(calc) === 'hidden' && vis(notes) === 'hidden');
  const late = env.add(receiver('piperec-351-phone_note', '677'));
  env.mutate();
  check('... their piping drawn later is hidden too', vis(late) === 'hidden');
  type(env, b, '677');
  check('a match: all shown again', vis(calc) === '' && vis(notes) === '' && vis(piped) === '' && vis(late) === '');
}
{
  const a = text('phone', '', { type: 'password' }), b = text('phone2', ''), calc = text('phone_calc', '');
  const env = boot([a, b, calc], { rules: [R({ confirmEcho: ['phone_calc'] })] });
  type(env, a, '1234');
  check('confirmEcho: a password first hides its echo too', calc.style.visibility === 'hidden');
  type(env, b, '1234');
  check('... and shows it on a match', calc.style.visibility === '');
}

// ---- 35) the findings of the 2026-12-12 test (reports/tag-tests-2026-12-12/confirm/findings.md) ----
/* Text put into a box in one go, as the browser tells it: the events that can be refused first. False when refused. */
function putIn(env, el, value, kind, refusable) {
  if (refusable !== false && ((kind === 'insertFromPaste' && refused(el, 'paste')) || refused(el, 'beforeinput', { inputType: kind }))) return false;
  el.value = value; el.fire('input', { inputType: kind, isTrusted: true }); flush();
  return el.value === value;
}
/* One pick from a saved profile: the value is written, marked :autofill and announced, and the browser leaves the box. */
function autofill(env, el, value) {
  el.value = value;
  let mark = true;
  el.matches = (sel) => mark && sel === ':autofill';
  Object.defineProperty(el, 'value', { get() { return value; }, set(v) { value = String(v); mark = false; }, configurable: true });
  el.fire('input', { isTrusted: true }); el.fire('change', { isTrusted: true }); el.fire('blur', { isTrusted: true }); flush();
}
{
  /* CONFIRM-16: a dropdown whose choice pipes the first entry; REDCap writes the value into it after the box is left */
  const DOTS = '\u2022\u2022\u2022\u2022\u2022\u2022';
  const a = text('phone', ''), b = text('phone2', '');
  const pick = makeEl('select'); pick.name = 'call_on'; pick.id = 'call_on';
  const opt = (value, t) => ({ value, text: t });
  pick.options = [opt('', ''), opt('1', '______'), opt('2', 'Another number')];
  const env = boot([a, b, pick], { rules: [R({ confirmHint: ['call_on'] })] });
  type(env, a, '677');
  pick.options[1].text = '677'; env.mutate();
  check('CONFIRM-16: the choice that shows the hidden first entry shows dots, the others are left', pick.options[1].text === DOTS && pick.options[2].text === 'Another number', pick.options.map((o) => o.text));
  check('... the box itself stays, to be chosen in', pick.style.visibility !== 'hidden');
  type(env, a, '6789'); pick.options[1].text = '6789'; env.mutate();
  check('... a new value REDCap writes is hidden too', pick.options[1].text === DOTS);
  type(env, b, '6789');
  check('... and shows again with the match', pick.options[1].text === '6789', pick.options[1].text);
}
const NO_PASTE_FIRST = 'This entry was pasted or filled in by the browser, so paste and suggested text are turned off in “phone”: type it.';
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  check('CONFIRM-1: with no first yet, paste goes into the second', putIn(env, b, '677', 'insertFromPaste'));
  b.fire('change'); b.fire('blur'); flush();
  check('CONFIRM-1: ... then not into the first', !putIn(env, a, '677', 'insertFromPaste') && a.value === '');
  check('... and the line says which box to type in', shown(env, 'phone2') === NO_FIRST + ' ' + NO_PASTE_FIRST, shown(env, 'phone2'));
  check('... nor by a drop', refused(a, 'drop') && refused(a, 'beforeinput', { inputType: 'insertFromDrop' }));
  check('... the save is held', save(env) === 'held');
  type(env, a, '677');
  check('CONFIRM-1: the first typed: a match', shown(env, 'phone2') === MATCH && save(env) === 'saved', shown(env, 'phone2'));
}
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  putIn(env, b, '677', 'insertFromPaste');
  type(env, b, '');
  type(env, b, '677');
  check('CONFIRM-1: the second emptied and typed: paste goes into the first', putIn(env, a, '677', 'insertFromPaste'));
}
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  putIn(env, b, '677', 'insertFromPaste');
  typing(env, b, ''); typing(env, b, '6'); typing(env, b, '677');
  b.fire('change'); b.fire('blur'); flush();
  check('CONFIRM-1: the second emptied and typed again without leaving the box: paste goes into the first', putIn(env, a, '677', 'insertFromPaste'));
}
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R({ confirmPaste: 'allow' })] });
  check('CONFIRM-1: "paste":"allow": both pastes go in', putIn(env, b, '677', 'insertFromPaste') && putIn(env, a, '677', 'insertFromPaste'));
}
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  type(env, a, '111'); type(env, b, '222'); type(env, a, '');
  putIn(env, b, '677', 'insertFromPaste');
  check('CONFIRM-1: the first emptied, the second pasted: the first is not pasted', !putIn(env, a, '677', 'insertFromPaste'));
}
{
  const a = text('mail', ''), b = text('mail2', '');
  const rule = R({ fields: ['mail2'], confirmOf: ['mail'] });
  const env = boot([a, b], { rules: [rule] });
  autofill(env, a, 'a@example.org'); autofill(env, b, 'a@example.org');
  check('CONFIRM-2: one pick from a saved profile fills the first entry only', a.value === 'a@example.org' && b.value === '', [a.value, b.value]);
  check('... the line says so, also once the browser has left the box', shown(env, 'mail2').slice(-NO_PASTE.length) === NO_PASTE, shown(env, 'mail2'));
  check('... the save is held', save(env) === 'held');
  type(env, b, 'a@example.org');
  check('... the second typed: a match', shown(env, 'mail2') === MATCH, shown(env, 'mail2'));
}
{
  const a = text('mail', ''), b = text('mail2', '');
  const env = boot([a, b], { rules: [R({ fields: ['mail2'], confirmOf: ['mail'] })] });
  autofill(env, b, 'a@example.org'); autofill(env, a, 'a@example.org');
  check('CONFIRM-2: the second filled before the first: the first stays blank, to be typed', a.value === '' && b.value === 'a@example.org', [a.value, b.value]);
  check('... the save is held', save(env) === 'held');
}
{
  const a = text('phone', '677'), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  typing(env, b, '67');
  check('CONFIRM-2: suggested text a browser does not let the page stop is taken out again', !putIn(env, b, '677', 'insertReplacementText', false) && b.value === '67', b.value);
  b.value = '677'; b.fire('input', { isTrusted: true });
  check('... a box filled by assistive software (no kind, no autofill mark) keeps its text', b.value === '677');
  type(env, b, '');
  b.value = '677'; b.matches = () => true; b.fire('input', { isTrusted: false });
  check('... and so does one a script of the page writes (the camera scan button)', b.value === '677');
}
{
  const a = text('phone', '677'), b = text('phone2', '');
  const env = boot([a, b], { rules: [R({ confirmPaste: 'allow' })] });
  autofill(env, b, '677');
  check('CONFIRM-2: "paste":"allow" lets autofill in', b.value === '677' && save(env) === 'saved');
}
for (const [second, line, why] of [['', 'This value was not typed a second time.', 'no second entry'], ['688', 'The two entries differ.', 'two that differ']]) {
  for (const how of ['the server says read only', 'both boxes are disabled']) {
    const off = how === 'both boxes are disabled' ? { disabled: true } : {};
    const a = text('phone', '677', off), b = text('phone2', second, off);
    const env = boot([a, b], Object.assign({ rules: [R()] }, off.disabled ? {} : { formReadOnly: true }));
    check('CONFIRM-4: ' + how + ', ' + why + ': the saved value shows', !masked(a) && showBtn(env, 'phone').style.display === 'none');
    check('... and the line asks for nothing', shown(env, 'phone2') === line, shown(env, 'phone2'));
    check('... copy is free, and no save is held', !refused(a, 'copy') && save(env) === 'saved');
  }
}
{
  const a = text('phone', ''), b = text('phone2', '688');
  const env = boot([a, b], { rules: [R()], formReadOnly: true });
  check('CONFIRM-4: a second with no first, read only: shown, and said', !masked(b) && shown(env, 'phone2') === 'This entry has no first entry in “phone”.', shown(env, 'phone2'));
}
{
  const a = text('phone', '677', { disabled: true }), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  check('CONFIRM-4: one box alone disabled is no read-only form', masked(a) && shown(env, 'phone2') === HINT);
}
{
  const a = text('phone', ''), b = text('phone2', ''), k = text('kind', '1');
  const env = boot([a, b, k], { rules: [R({ when: "[kind]='1'" })] });
  const look = (el) => { env.doc.hasFocus = () => false; env.doc.activeElement = el; el.fire('change'); env.win.doBranching(); el.fire('blur'); env.poll(); env.doc.hasFocus = () => true; };
  typing(env, a, '67'); look(a);
  check('CONFIRM-5: another window looked at: the half-typed first stays in sight', !masked(a) && shown(env, 'phone2') === '', shown(env, 'phone2'));
  env.doc.activeElement = null; type(env, a, '677');
  for (const v of ['6', '67', '671']) { typing(env, b, v); look(b); }
  check('CONFIRM-5: ... a half-typed second is not judged', shown(env, 'phone2') === HINT, shown(env, 'phone2'));
  check('... a save still judges it', save(env) === 'held');
  env.doc.activeElement = null; type(env, b, '677');
  check('... and leaving the box does', shown(env, 'phone2') === MATCH, shown(env, 'phone2'));
}
{
  const UNSEEN = 'They look the same, but one holds a character that cannot be seen, or a letter put together in another way. Empty both boxes and type them.';
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  for (const [x, y, why] of [['é', 'e\u0301', 'an accent built in another way'], ['12 3', '12\u00a03', 'a no-break space'], ['677', '\u202a677\u202c', 'direction marks'], ['677', '6\u200b77', 'a zero-width space']]) {
    type(env, a, x); type(env, b, y);
    check('CONFIRM-8: ' + why + ' differs, and the line says why', shown(env, 'phone2') === DIFFER + ' ' + UNSEEN && save(env) === 'held', shown(env, 'phone2'));
  }
  type(env, a, '677'); type(env, b, '678');
  check('CONFIRM-8: a real difference gets no such sentence', shown(env, 'phone2').indexOf(UNSEEN) < 0, shown(env, 'phone2'));
}
{
  const a = text('phone', ''), b = text('phone2', ''), calc = text('b_calc', ''), other = text('other', '');
  other.setAttribute('placeholder', '677');
  const env = boot([a, b, calc, other], { rules: [R({ confirmEchoSecond: ['b_calc'], confirmHint: ['other'] })] });
  type(env, b, '677');
  check('CONFIRM-9: a second typed first: what is worked out from it is hidden too', calc.style.visibility === 'hidden' && other.getAttribute('placeholder') === '677');
  type(env, a, '678');
  check('CONFIRM-9: the first hidden: its grey text in another box goes, the box stays', other.getAttribute('placeholder') === '' && other.style.visibility === '' && calc.style.visibility === '');
  type(env, a, '677');
  check('... and comes back with the match', other.getAttribute('placeholder') === '677');
}
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()], context: 'survey' });
  type(env, a, '677');
  check('CONFIRM-10: a respondent is asked in words without "source"', shown(env, 'phone2') === 'Type “phone” again here. The first entry is hidden until the two match.', shown(env, 'phone2'));
  for (const v of ['1', '2', '3']) type(env, b, v);
  check('... and told of a difference without it', shown(env, 'phone2') === 'The two entries differ. Type the second one again. If they keep differing, the first entry may be the wrong one: type that one again too.', shown(env, 'phone2'));
  type(env, a, '');
  check('... and of a blank first', shown(env, 'phone2') === 'Type “phone” above too, or empty this box. This entry is hidden until the two match.', shown(env, 'phone2'));
}
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  type(env, a, '677');
  check('CONFIRM-11: a copy refused says so', refused(a, 'copy') && shown(env, 'phone2') === HINT + ' Copy is turned off until the two entries match.', shown(env, 'phone2'));
  check('... and not for long', (type(env, b, '688'), shown(env, 'phone2') === DIFFER), shown(env, 'phone2'));
  check('CONFIRM-12: Show is 24 pixels high at least', showBtn(env, 'phone').style.getPropertyValue('min-height') === '24px');
}
{
  const a = text('phone', '677'), b = text('phone2', '');
  let top = 20;
  a.getBoundingClientRect = () => ({ left: 10, top, width: 120, height: 22 });
  const env = boot([a, b], { rules: [R()] }, { native: false });
  const at = dotsOf(env, 'phone').style.getPropertyValue('top');
  top = 80; env.mutate();
  check('CONFIRM-12: the dots go along when a line appears above the box', at === '120px' && dotsOf(env, 'phone').style.getPropertyValue('top') === '180px', dotsOf(env, 'phone').style.getPropertyValue('top'));
}
{
  const a = text('phone', '677'), b = text('phone2', '');
  const env = boot([a, b], { rules: [R(), { type: 'required', fields: ['phone2'], blockSave: 'hard' }] });
  check('CONFIRM-12: a field two rules hold is named once', save(env) === 'held' && said(env).split('phone2').length === 2, said(env));
}
{
  const els = [], rules = [];
  for (let i = 0; i < 20; i++) { els.push(text('a' + i, '1'), text('b' + i, '')); rules.push(R({ fields: ['b' + i], confirmOf: ['a' + i] })); }
  const env = boot(els, { rules });
  let looks = 0;
  const was = env.doc.querySelectorAll;
  env.doc.querySelectorAll = function (sel) { looks++; return was.call(this, sel); };
  env.mutate();
  check('CONFIRM-14: 20 hidden entries search a changed page once', looks === 1, looks);
  looks = 0; env.win.doBranching(); flush();
  check('CONFIRM-14: ... and not at all when REDCap runs its branching', looks === 0, looks);
}

console.log('confirm_dom_js: ' + n + ' checks, ' + fail + ' failure(s)');
process.exit(fail ? 1 : 0);
