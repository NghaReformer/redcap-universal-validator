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
 * and around them: paste, drop and the browser's other insertions refused
 * in the second (typing and dictation are not), not refused with
 * "paste":"allow"; copy, cut and drag out of the hidden first refused, and
 * free once it shows again; Show and Hide; the fallback mask where the
 * browser has no -webkit-text-security (transparent text, a row of dots
 * over the box, the colour put back); REDCap's live piping of the first
 * hidden while the mask is on; @PASSWORDMASK left to REDCap; a "when" that
 * is false makes it inert; a Missing Data Code first needs no second;
 * numbers, comma decimals and "digits" compare as on the server; a survey
 * page turn is not held; a hidden row never holds the save; a
 * configuration error is shown; and the module never changes either value.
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

function makeEl(tag) {
  return {
    tagName: (tag || 'div').toUpperCase(), nodeType: 1, id: '', name: '', value: '', innerHTML: '', textContent: '',
    type: '', checked: false, className: '',
    style: { set cssText(v) { this._css = v; const m = /display:\s*([a-z-]+)/.exec(v); this.display = m ? m[1] : ''; },
             get cssText() { return this._css || ''; } },
    _attrs: {}, children: [], parentNode: null, readOnly: false, disabled: false,
    _handlers: {},
    setAttribute(k, v) { this._attrs[k] = String(v); if (k === 'id') this.id = String(v); },
    getAttribute(k) { return (k in this._attrs) ? this._attrs[k] : (k === 'id' ? (this.id || null) : null); },
    removeAttribute(k) { delete this._attrs[k]; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    dispatchEvent(ev) { this.fire(ev.type, ev); return true; },
    fire(type, ev) { (this._handlers[type] || []).forEach((fn) => fn.call(this, ev || {})); },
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

/* Boot the engine over els (each in its own holder; els with a row id share
   a row). opts.native: whether the browser has -webkit-text-security. */
function boot(els, config, opts) {
  opts = opts || {};
  const enginePath = path.join(__dirname, '..', 'js', 'engine.js');
  delete require.cache[require.resolve(enginePath)];
  timers = [];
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
    getComputedStyle() { return { color: 'rgb(33, 37, 41)', paddingLeft: '4px', paddingRight: '4px', borderLeftWidth: '1px', borderRightWidth: '1px', fontSize: '13px' }; },
    INSPIRE_VALIDATOR_CONFIG: Object.assign({ singleFields: [], pooledFields: [] }, PAGE_DEFAULTS, config),
  };
  global.CSS = { supports(p, v) { return opts.native !== false && p === '-webkit-text-security' && v === 'disc'; } };
  global.document = doc; global.window = win;
  const intervals = [];
  global.setInterval = (fn) => { intervals.push(fn); return { unref() {} }; };
  global.clearInterval = () => {};
  require(enginePath);
  flush();
  /* poll: one beat of the page's late-render timer (QRID_lateAttach) */
  return { doc, win, holders, allEls, body, NS: win.INSPIREUniversalValidator, poll() { intervals.forEach((f) => f()); flush(); } };
}
function region(env, field, suffix) {
  const re = new RegExp('-' + suffix + '$');
  return env.allEls.find((e) => e.id && e.id.indexOf('uvalidate-msg-' + field) === 0 && re.test(e.id)) || null;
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
function masked(el) { return el.style.webkitTextSecurity === 'disc'; }
function showBtn(env, field) { return env.allEls.find((e) => e.getAttribute && e.getAttribute('data-uv-confirm-show') === field) || null; }
function dotsOf(env, field) { return env.allEls.find((e) => e.getAttribute && e.getAttribute('data-uv-confirm-dots') === field) || null; }
const R = (extra) => Object.assign({ type: 'confirm', fields: ['phone2'], confirmOf: ['phone'], blockSave: 'hard' }, extra || {});
const HINT = 'Type “phone” again here, from the source. The first entry is hidden until the two match.';
const DIFFER = 'The two entries differ. Check the source and type the second one again.';
const AGAIN = 'If they keep differing, check the source document: the first entry may be the wrong one.';
const MATCH = 'The two entries match.';
const NO_PASTE = 'Paste is turned off here: type the value.';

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
  const a = text('phone', '1'), b = text('phone2', ''), w = text('taken', '0');
  const env = boot([a, b, w], { rules: [R({ when: "[taken]='1'" })] });
  const e = ev(); b.fire('paste', e);
  check('while "when" is false paste is not refused', e._prevented === false);
}

// ---- 7) copy, cut and drag out of the hidden first -----------------------------------------
{
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  let e = ev(); a.fire('copy', e);
  check('nothing hidden: copy is free', e._prevented === false);
  type(env, a, '677123456');
  for (const t of ['copy', 'cut', 'dragstart']) {
    e = ev(); a.fire(t, e);
    check(t + ' out of the hidden first is refused', e._prevented === true);
  }
  type(env, b, '677123456');
  e = ev(); a.fire('copy', e);
  check('shown again: copy is free', e._prevented === false);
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
  const a = text('phone', '', { type: 'password' }), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  type(env, a, '1234');
  check('a password box is left to REDCap: no mask, no Show', showBtn(env, 'phone') === null && !masked(a));
  check('... the pair is still compared', shown(env, 'phone2') === HINT && save(env) === 'held');
  type(env, b, '1234');
  check('... and released on a match', save(env) === 'saved');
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
  // a second entry with no first: a difference, with nothing to hide
  const a = text('phone', ''), b = text('phone2', '');
  const env = boot([a, b], { rules: [R()] });
  type(env, b, '123');
  check('a second with no first differs, and the blank first is not hidden', shown(env, 'phone2') === DIFFER
    && !masked(a) && showBtn(env, 'phone').style.display === 'none', shown(env, 'phone2'));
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

console.log('confirm_dom_js: ' + n + ' checks, ' + fail + ' failure(s)');
process.exit(fail ? 1 : 0);
