/*
 * confirm_live_twin_js.cjs - replay the clicks and typing of
 * docs/testbed/CONFIRM_LIVE_ACCEPTANCE.md through js/engine.js, booted with
 * the page configs the real module built (tests/confirm_live_pages.json,
 * which tests/confirm_live_twin_php.php keeps in step with the module), on a
 * page built from the fixture's field types the way REDCap renders them:
 * text boxes (a password box for @PASSWORDMASK, read-only for @READONLY, a
 * calc and @CALCTEXT), a notes box, radio and yes/no buttons with their
 * hidden mirror, rows that branching logic or @HIDDEN hides, and REDCap's
 * live piping (span.piping_receiver piperec-380-<field>) in labels and notes.
 *
 * It checks each configuration error under its field, each note under the
 * first and the second entry word for word, the Show button and its name,
 * the mask (natively, and with the dot overlay where the browser has no
 * -webkit-text-security), the fields worked out from the first entry and its
 * piping hidden with it (also piping drawn later, as a Multi-Language
 * Management switch does), each hold and each line of the alert and the
 * "Save anyway?" dialog, the Enter key, paste, drop and suggested text
 * refused into the second and copy, cut and drag refused out of either entry
 * (WG-1, WG-2, WG-3), a refused paste giving no verdict, numbers with a
 * comma, "digits" with digits of other scripts, the rule's message in two
 * languages, Missing Data Codes (WG-4: a code picked from the "M" menu in a
 * read-only second still holds the save), @PASSWORDMASK, and pairs that
 * branching logic hides.
 *
 * RUN:  php tests/confirm_live_twin_php.php && node tests/confirm_live_twin_js.cjs
 */
'use strict';
const path = require('path');
const PAGES = require('./confirm_live_pages.json');

let n = 0, fail = 0;
function check(label, ok, got) { n++; if (!ok) { fail++; console.error('FAIL: ' + label + (got !== undefined ? ' (got ' + JSON.stringify(got) + ')' : '')); } }

/* A style declaration as a browser has it: setProperty, removeProperty,
   getPropertyValue and getPropertyPriority over one list of properties; the
   camelCase keys read and write the same list, and cssText is parsed into it. */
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
function makeEl(tag) {
  return {
    tagName: (tag || 'div').toUpperCase(), nodeType: 1, id: '', name: '', value: '', innerHTML: '', textContent: '',
    type: '', checked: false, className: '', style: browserStyle(),
    _attrs: {}, children: [], parentNode: null, readOnly: false, disabled: false, _handlers: {},
    setAttribute(k, v) { this._attrs[k] = String(v); if (k === 'id') this.id = String(v); },
    getAttribute(k) { return (k in this._attrs) ? this._attrs[k] : (k === 'id' ? (this.id || null) : null); },
    removeAttribute(k) { delete this._attrs[k]; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    removeEventListener(type, fn) { const l = this._handlers[type]; const i = l ? l.indexOf(fn) : -1; if (i >= 0) l.splice(i, 1); },
    dispatchEvent(ev) { this.fire(ev.type, ev); return true; },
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
      walk(this); return out;
    },
    closest() { return null; },
    getBoundingClientRect() { return { left: 10, top: 20, width: 120, height: 22 }; },
    focus() { this._focused = true; },
    get nextSibling() { const i = this.parentNode ? this.parentNode.children.indexOf(this) : -1; return i >= 0 ? (this.parentNode.children[i + 1] || null) : null; },
    get firstChild() { return this.children[0] || null; },
  };
}
global.Event = function (type) { this.type = type; };

/* Fake timers: the checks follow a tick after each change (setTimeout 0). */
let timers = [], timerSeq = 0;
global.setTimeout = (fn, ms) => { const id = ++timerSeq; timers.push({ id, fn, ms: ms || 0 }); return id; };
global.clearTimeout = (id) => { timers = timers.filter((t) => t.id !== id); };
function flush() {
  for (let round = 0; round < 30; round++) {
    const due = timers.filter((t) => t.ms < 5000);
    if (!due.length) return;
    timers = timers.filter((t) => t.ms >= 5000);
    due.forEach((t) => t.fn());
  }
}
/* A MutationObserver that reports when the replay says REDCap drew something. */
let observers = [];
class FakeObserver {
  constructor(cb) { this.cb = cb; this.watching = false; observers.push(this); }
  observe() { this.watching = true; }
  disconnect() { this.watching = false; }
}
/* Multi-Language Management: the calls the engine makes. switchTo() runs the
   callbacks the way MLM does after it has drawn the page again. */
function makeMlm(lang) {
  const m = { lang, cbs: [], getCurrentLanguage() { return this.lang; }, onLangChanged(cb) { this.cbs.push(cb); }, isInitialized() { return true; } };
  m.switchTo = (l) => { m.lang = l; m.cbs.forEach((cb) => cb()); };
  return m;
}
function esc(t) { return String(t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }

/* REDCap's codes of a choices list: "1, Yes | 0, No"; a yes/no field is 1 and 0. */
function codes(t) {
  if (t.type === 'yesno') return ['1', '0'];
  return String(t.choices || '').split('|').map((c) => c.split(',')[0].trim()).filter((c) => c !== '');
}
/* REDCap's live piping of [field] or [field:value] in a label or a note. */
function receivers(holder, text, values) {
  String(text || '').replace(/\[([a-z][a-z0-9_]*)(?::value)?\]/g, (m, x) => {
    const s = makeEl('span');
    s.className = 'piping_receiver piperec-380-' + x;
    s.innerHTML = esc((values && values[x]) || '');
    holder.appendChild(s);
    return m;
  });
}
/*
 * One page: each field of PAGES.types (or of opts.types) as REDCap renders
 * it, holding the saved values; the server's config as the page has it. A
 * row whose branching logic is false on the saved values starts hidden, and
 * so does a row with @HIDDEN. opts.native: whether the browser has
 * -webkit-text-security. opts.mask: "password" (REDCap draws @PASSWORDMASK
 * as a password box, the default) or "text".
 */
function boot(cfg, values, opts) {
  opts = opts || {};
  const enginePath = path.join(__dirname, '..', 'js', 'engine.js');
  delete require.cache[require.resolve(enginePath)];
  timers = [];
  observers = [];
  global.MutationObserver = FakeObserver;
  const all = [], holders = {}, ctl = {};
  const body = makeEl('body');
  const add = (holder, el) => { holder.appendChild(el); all.push(el); return el; };
  const types = opts.types || PAGES.types;
  const labels = opts.labels || PAGES.labels;
  for (const f of Object.keys(types)) {
    const t = types[f], v = (values && values[f]) || '', ann = t.annotation || '';
    const row = makeEl('tr'); row.id = f + '-tr'; body.appendChild(row); all.push(row);
    holders[f] = row;
    if (/@HIDDEN(?![\w-])/.test(ann)) row.style.display = 'none';
    const lab = makeEl('td'); lab.id = 'label-' + f; lab.textContent = labels[f]; add(row, lab);
    receivers(lab, labels[f], values);
    const c = { type: t.type };
    if (t.type === 'descriptive') {
      /* a line of text, no box */
    } else if (t.type === 'radio' || t.type === 'yesno') {
      c.el = add(row, makeEl('input')); c.el.name = f; c.el.type = 'text'; c.el.value = v; c.el.style.display = 'none';
      c.buttons = codes(t).map((code) => { const b = add(row, makeEl('input')); b.name = f + '___radio'; b.type = 'radio'; b.value = code; b.checked = code === v; return b; });
    } else {
      c.el = add(row, makeEl(t.type === 'notes' ? 'textarea' : 'input')); c.el.name = f; c.el.id = f; c.el.value = v;
      c.el.type = t.type === 'notes' ? 'textarea' : (/@PASSWORDMASK/.test(ann) && opts.mask !== 'text' ? 'password' : 'text');
      if (t.type === 'calc' || /@CALCTEXT/.test(ann)) c.el.readOnly = true;
    }
    if (t.note) { const nt = add(row, makeEl('div')); nt.className = 'note'; nt.textContent = t.note; receivers(nt, t.note, values); }
    ctl[f] = c;
  }
  /* branching logic as REDCap's doBranching() applies it: an "[x]='1'" row is
     hidden while x is not 1. It fires no DOM event. */
  function drawBranching() {
    for (const f of Object.keys(holders)) {
      const m = /^\[([a-z0-9_]+)\]='([^']*)'$/.exec(types[f].branching || '');
      if (!m) continue;
      const now = ctl[m[1]] && ctl[m[1]].el ? ctl[m[1]].el.value : ((values && values[m[1]]) || '');
      holders[f].style.display = String(now) === m[2] ? '' : 'none';
    }
  }
  drawBranching();
  const walk = (root, test, out) => { for (const c of root.children) { if (test(c)) out.push(c); walk(c, test, out); } return out; };
  const doc = {
    body, head: null, readyState: 'complete', _handlers: {}, activeElement: null,
    createElement(t) { const e = makeEl(t); all.push(e); return e; },
    getElementById(id) { return all.find((e) => e.id === id) || null; },
    getElementsByName(nm) { return all.filter((e) => e.name === nm); },
    querySelector() { return null; },
    querySelectorAll(sel) {
      /* the marked spans of a rule text in two languages (QRID_relabelTexts):
         each becomes an element whose textContent setter rewrites that span */
      if (sel === '[data-uv-text]') {
        const out = [];
        for (const el of all) {
          const re = /<span data-uv-text="(\d+)">/g;
          let m;
          while ((m = re.exec(el.innerHTML || ''))) {
            const id = m[1];
            out.push({ getAttribute: (k) => (k === 'data-uv-text' ? id : null),
              set textContent(v) { el.innerHTML = el.innerHTML.replace(new RegExp('(<span data-uv-text="' + id + '">)[^<]*(</span>)'), (s, a, b) => a + esc(v) + b); } });
          }
        }
        return out;
      }
      const cls = String(sel).replace(/^\./, '');
      return walk(body, (c) => (' ' + c.className + ' ').indexOf(' ' + cls + ' ') >= 0, []);
    },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    fire(type, ev) { (this._handlers[type] || []).forEach((fn) => fn(ev)); },
  };
  const submits = [];
  const mlm = makeMlm('en');
  const win = { _alerts: [], _confirms: [], confirmAnswer: false, _handlers: {}, pageXOffset: 0, pageYOffset: 100,
    alert(m) { this._alerts.push(m); }, confirm(m) { this._confirms.push(m); return this.confirmAnswer; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    removeEventListener(type, fn) { const l = this._handlers[type]; const i = l ? l.indexOf(fn) : -1; if (i >= 0) l.splice(i, 1); },
    getComputedStyle() { return { color: 'rgb(33, 37, 41)', paddingLeft: '4px', paddingRight: '4px', borderLeftWidth: '1px', borderRightWidth: '1px', fontSize: '13px' }; },
    /* REDCap's own, which the Enter key in a text field calls */
    dataEntrySubmit(ob) { submits.push(ob); return 'redcap-save'; },
    doBranching() { drawBranching(); },
    REDCap: { MultiLanguage: mlm },
    INSPIRE_VALIDATOR_CONFIG: JSON.parse(JSON.stringify(cfg)) };
  global.CSS = { supports(p, v) { return opts.native !== false && p === '-webkit-text-security' && v === 'disc'; } };
  global.document = doc; global.window = win;
  const intervals = [];
  global.setInterval = (fn) => { intervals.push(fn); return { unref() {} }; };
  global.clearInterval = () => {};
  require(enginePath);
  /* REDCap's own start-up (jQuery's ready handlers): @READONLY */
  for (const f of Object.keys(types)) if (/@READONLY(?![\w-])/.test(types[f].annotation || '') && ctl[f].el) ctl[f].el.readOnly = true;
  flush();
  return { doc, win, holders, ctl, all, body, mlm, submits,
    poll() { intervals.forEach((fn) => fn()); flush(); },
    /* REDCap drew something new: every observer watching hears it */
    mutate() { observers.filter((o) => o.watching).forEach((o) => o.cb([])); flush(); },
    add(el) { body.appendChild(el); all.push(el); return el; } };
}
function plain(html) {
  return String(html).replace(/&#10007; /g, '✗ ').replace(/&#10003; /g, '✓ ').replace(/&#9888; /g, '⚠ ').replace(/<[^>]*>/g, '')
    .replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
}
/* What a region shows ('' when hidden or empty): suffix "v" (the line under the second entry), "vh" (the note under a hidden entry), "cfg". */
function shown(env, f, suffix) {
  const m = env.all.find((e) => e.id === 'uvalidate-msg-' + f + '-' + suffix);
  return m && m.style.display !== 'none' ? plain(m.innerHTML) : '';
}
const line = (env, f) => shown(env, f, 'v');
function el(env, f) { return env.ctl[f].el; }
function masked(e) { return e.style.getPropertyValue('-webkit-text-security') === 'disc'; }
function showBtn(env, f) { return env.all.find((e) => e.getAttribute && e.getAttribute('data-uv-confirm-show') === f) || null; }
function btnShown(env, f) { const b = showBtn(env, f); return !!b && b.style.display === 'inline-block'; }
function pipes(env, f) { return env.doc.querySelectorAll('.piperec-380-' + f); }
function hiddenBox(e) { return e.style.visibility === 'hidden'; }
function save(env) {
  const a = env.win._alerts.length, c = env.win._confirms.length;
  const ev = { _prevented: false, preventDefault() { this._prevented = true; }, stopImmediatePropagation() {} };
  env.doc.fire('submit', ev);
  flush();
  env.lastPrevented = ev._prevented;
  if (env.win._alerts.length > a) return 'held: ' + env.win._alerts[env.win._alerts.length - 1];
  if (env.win._confirms.length > c) return 'asked: ' + env.win._confirms[env.win._confirms.length - 1];
  return ev._prevented ? 'prevented' : 'saved';
}
/* Enter in a text field, as REDCap's keydown handler does it: blur, then dataEntrySubmit. */
function pressEnter(env, f) {
  const a = env.win._alerts.length, s = env.submits.length;
  el(env, f).fire('blur');
  flush();
  const btn = makeEl('input'); btn.setAttribute('name', 'submit-btn-saverecord');
  env.win.dataEntrySubmit(btn);
  flush();
  if (env.win._alerts.length > a) return 'held: ' + env.win._alerts[env.win._alerts.length - 1];
  return env.submits.length > s ? 'saved' : 'nothing';
}
/* What a person does: type and leave; type and stay in the box; pick an answer. */
function type(env, f, v) { const e = el(env, f); env.doc.activeElement = e; e.value = v; e.fire('input'); e.fire('change'); e.fire('blur'); env.doc.activeElement = null; flush(); }
function typing(env, f, v) { const e = el(env, f); env.doc.activeElement = e; e.value = v; e.fire('input'); flush(); }
function answer(env, f, code) {
  const c = env.ctl[f];
  c.buttons.forEach((x) => { x.checked = x.value === code; });
  c.el.value = code; c.el.fire('change');
  env.win.doBranching();
  flush();
}
function ev(extra) { return Object.assign({ _prevented: false, preventDefault() { this._prevented = true; } }, extra || {}); }
/* Whether the browser's event of this type is refused on the box. */
function refused(env, f, t, extra) { const e = ev(extra); el(env, f).fire(t, e); flush(); return e._prevented === true; }
/* A paste: refused, or the text goes in (a paste fires input, not change). Returns whether it was refused. */
function paste(env, f, text) {
  const e = ev(); const box = el(env, f);
  env.doc.activeElement = box;
  box.fire('paste', e); flush();
  if (!e._prevented) { box.value = text; box.fire('input'); flush(); }
  return e._prevented === true;
}
function leave(env, f) { const e = el(env, f); e.fire('change'); e.fire('blur'); env.doc.activeElement = null; flush(); }
/* REDCap's Missing Data Code menu ("M"): it writes the code with no event, and may make the box read-only (L5). */
function markCode(env, f, code, readOnly) { const e = el(env, f); e.value = code; e.readOnly = !!readOnly; env.poll(); }
function clearCode(env, f) { const e = el(env, f); e.value = ''; e.readOnly = false; env.poll(); }

const HELD = 'Cannot save yet — please fix the flagged field(s):';
const label = (f) => PAGES.labels[f];
const held = (...fs) => 'held: ' + HELD + fs.map((f) => '\n• ' + label(f)).join('');
const HINT = (f) => 'Type “' + label(f) + '” again here, from the source. The first entry is hidden until the two match.';
const NO_FIRST = (f) => 'Type the first entry in “' + label(f) + '” too, from the source, or empty this box. This entry is hidden until the two match.';
const DIFFER = '✗ The two entries differ. Check the source and type the second one again.';
const AGAIN = 'If they keep differing, check the source document: the first entry may be the wrong one.';
const MATCH = '✓ The two entries match.';
const NO_PASTE = 'Paste and suggested text are turned off here: type the value.';
const HIDDEN = 'Hidden, so that the next box is typed without looking at this one.';
const HIDDEN_SECOND = 'Hidden, so that the first entry is typed without looking at this one.';
const DOSE_EN = PAGES.form.rules.find((r) => r.fields[0] === 'uc_dose2').i18n.message.en;
const DOSE_FR = PAGES.form.rules.find((r) => r.fields[0] === 'uc_dose2').i18n.message.fr;
const V = PAGES.values;
const PAIRS = { uc_phone2: 'uc_phone', uc_dose2: 'uc_dose', uc_momo2: 'uc_momo', uc_ref2: 'uc_ref', uc_lab2: 'uc_lab', uc_alt2: 'uc_alt', uc_pin2: 'uc_pin', uc_clin2: 'uc_clin', uc_kin2: 'uc_kin' };
const ECHO = ['uc_echo_calc', 'uc_echo_text', 'uc_echo_def'];

// ---- Section A: the configuration errors, under each field ------------------------------------------
{
  const env = boot(PAGES.form, V.A1);
  for (const f of Object.keys(PAGES.errors)) {
    check('A1 ' + f + ': its error is shown under the field, word for word', shown(env, f, 'cfg') === '⚠ Validator configuration error: ' + PAGES.errors[f], shown(env, f, 'cfg'));
  }
  const others = Object.keys(env.holders).filter((f) => !PAGES.errors[f] && shown(env, f, 'cfg') !== '');
  check('A1 no other field shows an error', others.length === 0, others);
  check('A1 the 17 errors are the refused tags', Object.keys(PAGES.errors).length === 17);
  const said = Object.keys(PAIRS).filter((f) => line(env, f) !== '' || masked(el(env, PAIRS[f])) || btnShown(env, PAIRS[f]));
  check('A1 the nine pairs, all blank: nothing hidden, nothing said, no Show', said.length === 0, said);
  check('A1 the hidden source of uc_bad_hid is not on show', env.holders.uc_src_hid.style.display === 'none');
  check('A1 the read-only second entry is read-only, its error under it', el(env, 'uc_bad_ro').readOnly === true);

  // ---- Section B: the phone pair ----
  check('B1 Save with nothing typed: the record saves', save(env) === 'saved');
}
{
  // the form reopens after B1's save (Save & Stay)
  const env = boot(PAGES.form, V.B2);
  type(env, 'uc_phone', '677123456');
  const a = el(env, 'uc_phone'), b = el(env, 'uc_phone2');
  check('B2 the first, once left with no second, is hidden by the browser\'s mask (-webkit-text-security), its type still text', masked(a) && a.type === 'text');
  check('B2 a Show button right after it, named "Show Phone number", not pressed', btnShown(env, 'uc_phone') && showBtn(env, 'uc_phone').innerHTML === 'Show'
    && showBtn(env, 'uc_phone').getAttribute('aria-label') === 'Show Phone number' && showBtn(env, 'uc_phone').getAttribute('aria-pressed') === 'false'
    && a.parentNode.children.indexOf(showBtn(env, 'uc_phone')) === a.parentNode.children.indexOf(a) + 1);
  check('B2 the note under the first', shown(env, 'uc_phone', 'vh') === HIDDEN, shown(env, 'uc_phone', 'vh'));
  check('B2 the line under the second', line(env, 'uc_phone2') === HINT('uc_phone'), line(env, 'uc_phone2'));
  check('B2 the three fields worked out from the phone are hidden with it', ECHO.every((f) => hiddenBox(el(env, f))), ECHO.map((f) => el(env, f).style.visibility));
  check('B2 the phone piped into "The phone number as typed:" is hidden', pipes(env, 'uc_phone').length === 1 && pipes(env, 'uc_phone').every(hiddenBox));
  check('B2 the first asks the browser for no suggested text and no autofill while hidden', a.getAttribute('spellcheck') === 'false' && a.getAttribute('autocomplete') === 'off');
  // B2b: Multi-Language Management draws the labels again, with new piping
  env.mlm.switchTo('fr');
  const late = makeEl('span'); late.className = 'piping_receiver piperec-380-uc_phone'; late.innerHTML = '677123456';
  env.add(late); env.mutate();
  check('B2b piping drawn after the switch is hidden as it comes', hiddenBox(late));
  env.mlm.switchTo('en');
  const late2 = makeEl('span'); late2.className = 'piping_receiver piperec-380-uc_phone-label'; late2.innerHTML = '677123456';
  env.add(late2); env.mutate();
  check('B2b ... and again after the switch back', hiddenBox(late2));
  check('B3 Save is held, one line', save(env) === held('uc_phone2'), env.win._alerts);
  // B4: Show and Hide; a new value presses Show off
  const btn = showBtn(env, 'uc_phone');
  btn.fire('click', ev());
  check('B4 Show: the number shows, the button reads Hide, named "Hide Phone number"', !masked(a) && btn.innerHTML === 'Hide'
    && btn.getAttribute('aria-pressed') === 'true' && btn.getAttribute('aria-label') === 'Hide Phone number');
  check('B4 ... and the fields worked out from it show too', ECHO.every((f) => !hiddenBox(el(env, f))));
  check('B4 ... the save is still held', save(env) === held('uc_phone2'));
  btn.fire('click', ev());
  check('B4 Hide: hidden again', masked(a) && btn.innerHTML === 'Show');
  btn.fire('click', ev());
  env.doc.activeElement = a; a.value = '6771234567'; a.fire('input'); flush();
  check('B4 a 7 typed while shown: hidden again at once, Show not pressed', masked(a) && btn.getAttribute('aria-pressed') === 'false' && btn.innerHTML === 'Show');
  a.value = '677123456'; a.fire('input'); leave(env, 'uc_phone');
  check('B4 the 7 taken out and the box left: still hidden, the line of B2', masked(a) && line(env, 'uc_phone2') === HINT('uc_phone'));
  // B5: paste, drop and suggested text refused into the second
  check('B5 the second asks the browser for no autofill and no suggested text', b.getAttribute('autocomplete') === 'off' && b.getAttribute('spellcheck') === 'false');
  check('B5 a paste into the second is refused', paste(env, 'uc_phone2', '677123456') && b.value === '');
  check('B5 ... the note is added to the line, and no verdict', line(env, 'uc_phone2') === HINT('uc_phone') + ' ' + NO_PASTE
    && b.getAttribute('aria-invalid') === null, line(env, 'uc_phone2'));
  check('B5 a drop is refused, the note not doubled', refused(env, 'uc_phone2', 'drop') && line(env, 'uc_phone2') === HINT('uc_phone') + ' ' + NO_PASTE);
  // B6: no verdict while the second is typed
  typing(env, 'uc_phone2', '6771');
  check('B6 6771 typed, still in the box: no verdict, the paste note kept', line(env, 'uc_phone2') === HINT('uc_phone') + ' ' + NO_PASTE, line(env, 'uc_phone2'));
  b.value = '677123465'; b.fire('input'); flush();
  leave(env, 'uc_phone2');
  check('B6 677123465 and Tab: the difference, the paste note gone', line(env, 'uc_phone2') === DIFFER, line(env, 'uc_phone2'));
  check('B6 ... the first stays hidden', masked(a) && btnShown(env, 'uc_phone'));
  check('B6 ... and Save is held', save(env) === held('uc_phone2'));
  type(env, 'uc_phone2', '677123466');
  check('B7 a second difference: the same line', line(env, 'uc_phone2') === DIFFER, line(env, 'uc_phone2'));
  type(env, 'uc_phone2', '677123467');
  check('B7 the third in a row: the line adds "again"', line(env, 'uc_phone2') === DIFFER + ' ' + AGAIN, line(env, 'uc_phone2'));
  check('B7 the line never says what either box holds', !/6771234/.test(line(env, 'uc_phone2')));
  check('B8 Enter in the second: held, nothing saved', pressEnter(env, 'uc_phone2') === held('uc_phone2'));
  // B9: copy, cut and drag out of either entry while the pair is unconfirmed
  btn.fire('click', ev());
  for (const t of ['copy', 'cut', 'dragstart']) {
    check('B9 ' + t + ' out of the first (shown with Show) is refused', refused(env, 'uc_phone', t));
    check('B9 ' + t + ' out of the second is refused', refused(env, 'uc_phone2', t));
  }
  btn.fire('click', ev());
  type(env, 'uc_phone2', '677123456');
  check('B10 677123456: the tick', line(env, 'uc_phone2') === MATCH, line(env, 'uc_phone2'));
  check('B10 ... the first shows, the Show button goes, the note under it goes', !masked(a) && !btnShown(env, 'uc_phone') && shown(env, 'uc_phone', 'vh') === '');
  check('B10 ... the fields worked out from it and the piped phone show again', ECHO.every((f) => !hiddenBox(el(env, f))) && pipes(env, 'uc_phone').every((s) => !hiddenBox(s)));
  check('B10 ... copy is free again', !refused(env, 'uc_phone', 'copy') && !refused(env, 'uc_phone2', 'copy'));
  check('B10 ... the first\'s own spelling setting is back; it still asks for no autofill, as paste is refused',
    a.getAttribute('autocomplete') === 'off' && a.getAttribute('spellcheck') === null);
  check('B10 the record saves', save(env) === 'saved');
  check('B10 the module never changed either value', a.value === '677123456' && b.value === '677123456');
}
{
  // B11: the pair as saved; then the first changed after the match
  const env = boot(PAGES.form, V.B11);
  const a = el(env, 'uc_phone'), b = el(env, 'uc_phone2');
  check('B11 reopened: nothing hidden, no tick, nothing said', !masked(a) && line(env, 'uc_phone2') === '' && !btnShown(env, 'uc_phone'));
  type(env, 'uc_phone', '677123457');
  check('B11 the first changed and left: hidden again', masked(a) && btnShown(env, 'uc_phone'));
  check('B11 ... the second keeps its value, which now differs', b.value === '677123456' && line(env, 'uc_phone2') === DIFFER, line(env, 'uc_phone2'));
  check('B11 ... Save is held', save(env) === held('uc_phone2'));
  type(env, 'uc_phone', '677123456');
  check('B11 the first put back and left: the tick, and it shows', line(env, 'uc_phone2') === MATCH && !masked(a), line(env, 'uc_phone2'));
  check('B11 the record saves', save(env) === 'saved');
}

// ---- Section C: the second entry typed first (XE-3) ---------------------------------------------------
{
  const env = boot(PAGES.form, V.C1);
  const a = el(env, 'uc_phone'), b = el(env, 'uc_phone2');
  check('C1 a paste into the second while the first is blank is let through', !paste(env, 'uc_phone2', '677123456') && b.value === '677123456');
  leave(env, 'uc_phone2');
  check('C1 left: the second is hidden, the blank first is not', masked(b) && !masked(a));
  check('C1 ... with a Show of its own, named "Show Phone number again"; the first has none', btnShown(env, 'uc_phone2')
    && showBtn(env, 'uc_phone2').getAttribute('aria-label') === 'Show Phone number again' && !btnShown(env, 'uc_phone'));
  check('C1 ... its note', shown(env, 'uc_phone2', 'vh') === HIDDEN_SECOND, shown(env, 'uc_phone2', 'vh'));
  check('C1 ... and the line asks for the first', line(env, 'uc_phone2') === NO_FIRST('uc_phone'), line(env, 'uc_phone2'));
  check('C1 Save is held', save(env) === held('uc_phone2'));
  for (const t of ['copy', 'cut', 'dragstart']) check('C2 ' + t + ' out of the second is refused (WG-1)', refused(env, 'uc_phone2', t));
  typing(env, 'uc_phone', '677');
  check('C3 677 typed in the first, still in the box: the second stays hidden', masked(b));
  for (const t of ['copy', 'cut', 'dragstart']) check('C3 ' + t + ' out of the first before it is left is refused (WG-2)', refused(env, 'uc_phone', t));
  a.value = '677123465'; a.fire('input'); leave(env, 'uc_phone');
  check('C4 the first left as 677123465: the first hidden, the second shown, its Show and note gone', masked(a) && !masked(b)
    && !btnShown(env, 'uc_phone2') && btnShown(env, 'uc_phone') && shown(env, 'uc_phone2', 'vh') === '');
  check('C4 ... the difference', line(env, 'uc_phone2') === DIFFER, line(env, 'uc_phone2'));
  type(env, 'uc_phone', '677123456');
  check('C5 the first typed again as 677123456: both shown, the tick, copy free', !masked(a) && !masked(b) && line(env, 'uc_phone2') === MATCH
    && !refused(env, 'uc_phone', 'copy') && !refused(env, 'uc_phone2', 'copy'), line(env, 'uc_phone2'));
  check('C5 the record saves', save(env) === 'saved');
}

// ---- Section D: numbers, digits and a message in two languages (XE-1) ---------------------------------
{
  const env = boot(PAGES.form, V.D1);
  type(env, 'uc_dose', '12,5');
  type(env, 'uc_dose2', '125');
  check('D1 12,5 and 125: the rule\'s own message, in English', line(env, 'uc_dose2') === '✗ ' + DOSE_EN, line(env, 'uc_dose2'));
  check('D1 Save is held', save(env) === held('uc_dose2'));
  env.mlm.switchTo('fr');
  check('D2 Multi-Language Management to fr: the message in French, in place', line(env, 'uc_dose2') === '✗ ' + DOSE_FR, line(env, 'uc_dose2'));
  env.mlm.switchTo('en');
  check('D2 ... and back to en', line(env, 'uc_dose2') === '✗ ' + DOSE_EN, line(env, 'uc_dose2'));
  type(env, 'uc_dose2', '12,50');
  check('D3 12,50: one number with 12,5, the tick', line(env, 'uc_dose2') === MATCH, line(env, 'uc_dose2'));
  check('D3 the record saves', save(env) === 'saved');
}
{
  const env = boot(PAGES.form, V.D4);
  const a = el(env, 'uc_momo'), b = el(env, 'uc_momo2');
  answer(env, 'uc_momo_yn', '0');
  type(env, 'uc_momo', '677 12 34 56');
  check('D4 "Has a mobile money account?" = No: the number is not hidden, nothing said', !masked(a) && line(env, 'uc_momo2') === '' && !btnShown(env, 'uc_momo'));
  check('D4 ... a paste into the second is still refused (WG-3), its note alone under it', paste(env, 'uc_momo2', '677 12 34 56') && line(env, 'uc_momo2') === NO_PASTE, line(env, 'uc_momo2'));
  check('D4 ... copy out of the first is still refused (WG-3)', refused(env, 'uc_momo', 'copy'));
  check('D4 ... and the save is not held', save(env) === 'saved');
}
{
  // the form reopens after D4's save
  const env = boot(PAGES.form, V.D5);
  const a = el(env, 'uc_momo');
  check('D5 reopened with No: the number is not hidden, nothing said', !masked(a) && line(env, 'uc_momo2') === '');
  answer(env, 'uc_momo_yn', '1');
  check('D5 Yes: the first is hidden, the line asks for the second', masked(a) && line(env, 'uc_momo2') === HINT('uc_momo'), line(env, 'uc_momo2'));
  check('D5 Save is held', save(env) === held('uc_momo2'));
  type(env, 'uc_momo2', '677-123-456');
  check('D6 677-123-456: the same digits, the tick', line(env, 'uc_momo2') === MATCH && !masked(a), line(env, 'uc_momo2'));
  check('D7 a paste into the first is let through', !paste(env, 'uc_momo', '６７７ 12 34 56'));
  leave(env, 'uc_momo');
  check('D7 fullwidth ６７７ against 677: the digits differ, the first hidden', line(env, 'uc_momo2') === DIFFER && masked(a), line(env, 'uc_momo2'));
  check('D8 a paste into the hidden first is let through too', !paste(env, 'uc_momo', '٦٧٧١٢٣٤٥٦'));
  leave(env, 'uc_momo');
  check('D8 Arabic-Indic digits against 677-123-456: they differ', line(env, 'uc_momo2') === DIFFER, line(env, 'uc_momo2'));
  type(env, 'uc_momo', '677 12 34 56');
  check('D9 677 12 34 56 typed again: the tick', line(env, 'uc_momo2') === MATCH && !masked(a), line(env, 'uc_momo2'));
  check('D9 the record saves', save(env) === 'saved');
}

// ---- Section E: paste allowed, "Save anyway?", and a pair that never blocks (XE-1) ---------------------
{
  const env = boot(PAGES.form, V.E1);
  const a = el(env, 'uc_ref'), b = el(env, 'uc_ref2');
  check('E1 the second of a pair that allows paste keeps the browser\'s autofill', b.getAttribute('autocomplete') === null && b.getAttribute('spellcheck') === null);
  type(env, 'uc_ref', 'RF-2291');
  check('E1 RF-2291 left: hidden, the line asks for the second', masked(a) && line(env, 'uc_ref2') === HINT('uc_ref'), line(env, 'uc_ref2'));
  showBtn(env, 'uc_ref').fire('click', ev());
  check('E1 copy out of the first, shown with Show, is still refused', refused(env, 'uc_ref', 'copy'));
  showBtn(env, 'uc_ref').fire('click', ev());
  check('E1 a paste into the second is let through, with no paste note', !paste(env, 'uc_ref2', 'RF-2291') && line(env, 'uc_ref2') === HINT('uc_ref') + ' Copy is turned off until the two entries match.', line(env, 'uc_ref2'));
  leave(env, 'uc_ref2');
  check('E1 left: the tick', line(env, 'uc_ref2') === MATCH, line(env, 'uc_ref2'));
  check('E2 the record saves', save(env) === 'saved');
}
{
  const env = boot(PAGES.form, V.E3);
  type(env, 'uc_lab', 'LS-0451');
  type(env, 'uc_lab2', 'LS-0415');
  check('E3 LS-0451 and LS-0415: the difference', line(env, 'uc_lab2') === DIFFER, line(env, 'uc_lab2'));
  env.win.confirmAnswer = false;
  const s = save(env);
  check('E3 Save asks "Save anyway?", word for word', s === 'asked: Validation FAILED for:\n• ' + label('uc_lab2') + '\n\nSave anyway?', s);
  check('E3 Cancel: nothing is saved', env.lastPrevented === true && env.win._alerts.length === 0);
  env.win.confirmAnswer = true;
  check('E4 Save, OK: the record saves', /^asked: /.test(save(env)) && env.lastPrevented === false);
}
{
  const env = boot(PAGES.form, V.E4b);
  check('E4b reopened: the saved difference is said at once, the first hidden', line(env, 'uc_lab2') === DIFFER && masked(el(env, 'uc_lab')), line(env, 'uc_lab2'));
  type(env, 'uc_lab2', 'LS-0451');
  check('E4b LS-0451: the tick, and Save asks nothing', line(env, 'uc_lab2') === MATCH && save(env) === 'saved' && env.win._confirms.length === 0);
}
{
  const env = boot(PAGES.form, V.E5);
  type(env, 'uc_alt', '699000111');
  check('E5 699000111 left: hidden, the line asks for the second', masked(el(env, 'uc_alt')) && line(env, 'uc_alt2') === HINT('uc_alt'), line(env, 'uc_alt2'));
  check('E5 Save goes through with no alert and no question', save(env) === 'saved' && env.win._alerts.length === 0 && env.win._confirms.length === 0);
}
{
  const env = boot(PAGES.form, V.E6);
  check('E6 reopened: the first saved with no second is hidden, the line asks for the second', masked(el(env, 'uc_alt')) && line(env, 'uc_alt2') === HINT('uc_alt'), line(env, 'uc_alt2'));
  type(env, 'uc_alt2', '699000112');
  check('E6 699000112: the difference', line(env, 'uc_alt2') === DIFFER, line(env, 'uc_alt2'));
  check('E6 Save goes through with no alert and no question', save(env) === 'saved' && env.win._alerts.length === 0 && env.win._confirms.length === 0);
}

// ---- Section F: a masked first entry (XE-1) -------------------------------------------------------------
{
  const env = boot(PAGES.form, V.F1);
  const a = el(env, 'uc_pin');
  check('F1 the second phone saved apart: hidden and said on load, the save not held by it', masked(el(env, 'uc_alt')) && line(env, 'uc_alt2') === DIFFER);
  type(env, 'uc_pin', '4821');
  check('F1 REDCap\'s password box: no Show button, no note, no mask of the module\'s own', showBtn(env, 'uc_pin') === null
    && env.all.every((e) => e.id !== 'uvalidate-msg-uc_pin-vh') && !masked(a) && a.getAttribute('spellcheck') === null);
  check('F1 the PIN piped into "The PIN as piped:" is hidden', pipes(env, 'uc_pin').length === 1 && pipes(env, 'uc_pin').every(hiddenBox));
  check('F1 the line asks for the second', line(env, 'uc_pin2') === HINT('uc_pin'), line(env, 'uc_pin2'));
  check('F1 Save is held', save(env) === held('uc_pin2'));
  type(env, 'uc_pin2', '4821');
  check('F2 4821 again: the tick, the piping shown', line(env, 'uc_pin2') === MATCH && pipes(env, 'uc_pin').every((s) => !hiddenBox(s)));
  check('F2 the record saves', save(env) === 'saved');
}
{
  // L6: were REDCap to draw @PASSWORDMASK as a plain text box, the module would hide it with its own mask and a Show button
  const env = boot(PAGES.form, V.F1, { mask: 'text' });
  type(env, 'uc_pin', '4821');
  check('L6 (a text box) the module hides the PIN itself, with a Show button', masked(el(env, 'uc_pin')) && btnShown(env, 'uc_pin'));
}

// ---- Section G: Missing Data Codes (XE-2) -----------------------------------------------------------------
for (const ro of [true, false]) {
  const tag = ' (box ' + (ro ? 'read-only' : 'not read-only') + ' after the code, L5)';
  {
    const env = boot(PAGES.form, V.G1);
    markCode(env, 'uc_phone', 'UNK', ro);
    check('G1 UNK in the first: not hidden, no Show, nothing said' + tag, !masked(el(env, 'uc_phone')) && !btnShown(env, 'uc_phone') && line(env, 'uc_phone2') === '');
    check('G1 the record saves' + tag, save(env) === 'saved');
  }
  {
    const env = boot(PAGES.form, V.G2);
    if (ro) el(env, 'uc_phone').readOnly = true;
    check('G2 reopened with UNK: nothing hidden, nothing said' + tag, !masked(el(env, 'uc_phone')) && line(env, 'uc_phone2') === '');
    check('G2 a paste into the second is let through: the first holds no value to copy' + tag, !refused(env, 'uc_phone2', 'paste') && el(env, 'uc_phone2').getAttribute('spellcheck') === null);
    type(env, 'uc_phone2', '677123456');
    check('G2 677123456 against UNK: the difference, nothing hidden' + tag, line(env, 'uc_phone2') === DIFFER && !masked(el(env, 'uc_phone')) && !masked(el(env, 'uc_phone2')), line(env, 'uc_phone2'));
    check('G2 Save is held' + tag, save(env) === held('uc_phone2'));
    for (const v of ['677123457', '677123458', '677123459']) type(env, 'uc_phone2', v);
    check('G2 three more values against a code: the same line, no "again"' + tag, line(env, 'uc_phone2') === DIFFER, line(env, 'uc_phone2'));
    markCode(env, 'uc_phone2', 'UNK', ro);
    check('G3 UNK in the second too: nothing said' + tag, line(env, 'uc_phone2') === '', line(env, 'uc_phone2'));
    check('G3 the record saves' + tag, save(env) === 'saved');
  }
  {
    const env = boot(PAGES.form, V.G4);
    if (ro) { el(env, 'uc_phone').readOnly = true; el(env, 'uc_phone2').readOnly = true; }
    check('G4 reopened with UNK twice: nothing said, nothing hidden' + tag, line(env, 'uc_phone2') === '' && !masked(el(env, 'uc_phone')));
    clearCode(env, 'uc_phone');
    type(env, 'uc_phone', '677123456');
    check('G4 677123456 in the first, UNK in the second: the first hidden, the difference' + tag, masked(el(env, 'uc_phone')) && line(env, 'uc_phone2') === DIFFER, line(env, 'uc_phone2'));
    check('G4 Save is held, though the second may be read-only (WG-4)' + tag, save(env) === held('uc_phone2'));
    check('G4 ... and so is Enter in the first' + tag, pressEnter(env, 'uc_phone') === held('uc_phone2'));
    clearCode(env, 'uc_phone2');
    type(env, 'uc_phone2', '677123456');
    check('G5 the code cleared and 677123456 typed: the tick, the record saves' + tag, line(env, 'uc_phone2') === MATCH && save(env) === 'saved', line(env, 'uc_phone2'));
  }
}

// ---- Section H: branching logic (XE-4) -------------------------------------------------------------------
for (const erase of [false, true]) {
  const env = boot(PAGES.form, V.H2);
  const hid = (f) => env.holders[f].style.display === 'none';
  if (!erase) {
    check('H2 "Clinic phone again" and "Next-of-kin phone" hidden by the import\'s No', hid('uc_clin2') && hid('uc_kin') && !hid('uc_clin') && !hid('uc_kin2'));
    check('H2 nothing hidden by the module, nothing said', !masked(el(env, 'uc_clin')) && !masked(el(env, 'uc_kin2')) && line(env, 'uc_clin2') === '' && line(env, 'uc_kin2') === '');
    check('H2 the record saves', save(env) === 'saved');
  }
  const env4 = boot(PAGES.form, V.H4);
  check('H4 shown: both firsts hidden, both differences said', masked(el(env4, 'uc_clin')) && masked(el(env4, 'uc_kin'))
    && line(env4, 'uc_clin2') === DIFFER && line(env4, 'uc_kin2') === DIFFER, [line(env4, 'uc_clin2'), line(env4, 'uc_kin2')]);
  check('H4 Save is held, two lines', save(env4) === held('uc_clin2', 'uc_kin2'), env4.win._alerts);
  answer(env4, 'uc_show', '0');
  if (erase) { el(env4, 'uc_clin2').value = ''; el(env4, 'uc_kin').value = ''; env4.poll(); }
  const what = erase ? ' (values erased)' : ' (values kept)';
  check('H5 No: both rows hidden, nothing hidden by the module, nothing said' + what, env4.holders.uc_clin2.style.display === 'none'
    && !masked(el(env4, 'uc_clin')) && !masked(el(env4, 'uc_kin')) && line(env4, 'uc_clin2') === '' && line(env4, 'uc_kin2') === '');
  check('H5 the record saves' + what, save(env4) === 'saved');
}

// ---- Section J: the Data Import Tool (XE-3) --------------------------------------------------------------
{
  const env = boot(PAGES.form, V.J3);
  check('J3 the imported phones: the first hidden, the difference said on load', masked(el(env, 'uc_phone')) && line(env, 'uc_phone2') === DIFFER, line(env, 'uc_phone2'));
  check('J3 the mobile money number with no second: hidden, the line asks for it', masked(el(env, 'uc_momo')) && line(env, 'uc_momo2') === HINT('uc_momo'), line(env, 'uc_momo2'));
  check('J3 Save is held, two lines', save(env) === held('uc_phone2', 'uc_momo2'), env.win._alerts);
}

// ---- Section K: the record ID field on the scratch project --------------------------------------------------
{
  const types = { record_id: { type: 'text' }, uc_bad_form: PAGES.types.uc_bad_form };
  const env = boot(PAGES.scratch, { record_id: '1' }, { types, labels: { record_id: 'Record ID', uc_bad_form: label('uc_bad_form') } });
  check('K1 the error under "Confirms the record ID", word for word', shown(env, 'uc_bad_form', 'cfg') === '⚠ Validator configuration error: ' + PAGES.scratchError, shown(env, 'uc_bad_form', 'cfg'));
}

// ---- Section L: what the device checks read, from the engine's side ------------------------------------------
{
  // L1: a browser with no -webkit-text-security (the dot overlay)
  const env = boot(PAGES.form, V.B11, { native: false });
  const a = el(env, 'uc_phone');
  type(env, 'uc_phone', '677123457');
  const dots = env.all.find((e) => e.getAttribute && e.getAttribute('data-uv-confirm-dots') === 'uc_phone');
  check('L1 (no native mask) the text is made transparent, no -webkit-text-security', a.style.color === 'transparent' && !masked(a));
  check('L1 ... a row of nine dots lies over the box', !!dots && dots.textContent === '•••••••••' && dots.style.display === 'block' && dots.getAttribute('aria-hidden') === 'true');
  const sheet = env.all.find((e) => e.tagName === 'STYLE' && e.getAttribute('data-uv-confirm-selection') === '1');
  check('L1 ... the box is marked, and one style sheet makes its selected text transparent', a.getAttribute('data-uv-confirm-masked') === '1' && !!sheet
    && sheet.textContent.indexOf('[data-uv-confirm-masked]::-moz-selection{color:transparent;background:transparent}') >= 0);
  type(env, 'uc_phone', '677123456');
  check('L1 ... a match takes the dots away and puts the colour back', dots.style.display === 'none' && a.style.color === '' && a.getAttribute('data-uv-confirm-masked') === null);
}
{
  // L3: before any value, both boxes ask for no autofill, so one pick cannot fill both
  const env0 = boot(PAGES.form, V.A1);
  check('L3 a blank pair: both boxes ask for no autofill', el(env0, 'uc_phone2').getAttribute('autocomplete') === 'off'
    && el(env0, 'uc_phone').getAttribute('autocomplete') === 'off', [el(env0, 'uc_phone2').getAttribute('autocomplete'), el(env0, 'uc_phone').getAttribute('autocomplete')]);
}
{
  // L3 and L4: what Chrome autofill and an Android keyboard's clipboard chip meet
  const env = boot(PAGES.form, V.B11);
  type(env, 'uc_phone', '677123457');
  check('L3 both boxes ask for no autofill while the pair is open', el(env, 'uc_phone').getAttribute('autocomplete') === 'off' && el(env, 'uc_phone2').getAttribute('autocomplete') === 'off');
  check('L3 a text the browser puts in itself (insertReplacementText) is refused', refused(env, 'uc_phone2', 'beforeinput', { inputType: 'insertReplacementText' }));
  check('L4 an insertion marked insertFromPaste is refused', refused(env, 'uc_phone2', 'beforeinput', { inputType: 'insertFromPaste' }));
  check('L4 ... one marked insertText reads as typing and is let through', !refused(env, 'uc_phone2', 'beforeinput', { inputType: 'insertText' }));
}

console.log('confirm_live_twin_js: ' + n + ' checks, ' + fail + ' failure(s)');
process.exit(fail ? 1 : 0);
