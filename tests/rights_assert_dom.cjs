/*
 * rights_assert_dom.cjs - the browser half of the rights_assert_*_php.php files.
 * Boots js/engine.js on the DOM stub of tests/constraint_dom_js.cjs with a page
 * configuration, fills the page, and prints what the person sees: each field's
 * message, aria-invalid, whether Save is held, and the dialogs.
 *
 *   node tests/rights_assert_dom.cjs SPEC.json
 * SPEC is one job, or { jobs: [job, ...] }; each job boots the engine anew.
 * job: { config, elements: [{name, tag, type, value, checked, readOnly}],
 *        steps: [{set, check, silent}], confirm, watch }
 */
'use strict';
const fs = require('fs');
const path = require('path');
const PAGE_DEFAULTS = require('./page_defaults.json').defaults;
const ENGINE = path.join(__dirname, '..', 'js', process.env.UV_ENGINE || 'engine.js');
function run(spec) {

/* a style whose cssText sets display, as a real one does */
function makeStyle() {
  const st = { display: '' };
  Object.defineProperty(st, 'cssText', {
    get() { return this._css || ''; },
    set(v) { this._css = String(v); const m = /display\s*:\s*([a-z-]+)/.exec(this._css); this.display = m ? m[1] : ''; },
  });
  return st;
}
function makeEl(tag) {
  return {
    tagName: (tag || 'div').toUpperCase(), id: '', name: '', value: '', innerHTML: '', textContent: '',
    type: '', checked: false, style: makeStyle(), _attrs: {}, children: [], parentNode: null, readOnly: false, disabled: false,
    _handlers: {},
    setAttribute(k, v) { this._attrs[k] = String(v); if (k === 'id') this.id = String(v); },
    getAttribute(k) { return (k in this._attrs) ? this._attrs[k] : (k === 'id' ? (this.id || null) : null); },
    removeAttribute(k) { delete this._attrs[k]; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    fire(type, ev) { (this._handlers[type] || []).forEach((fn) => fn.call(this, ev || {})); },
    appendChild(c) { c.parentNode = this; this.children.push(c); return c; },
    insertBefore(node, ref) {
      node.parentNode = this;
      const i = ref ? this.children.indexOf(ref) : -1;
      if (i >= 0) this.children.splice(i, 0, node); else this.children.push(node);
      return node;
    },
    closest() { return null; },
    focus() { this._focused = true; },
    get nextSibling() {
      const i = this.parentNode ? this.parentNode.children.indexOf(this) : -1;
      return i >= 0 ? (this.parentNode.children[i + 1] || null) : null;
    },
    get firstChild() { return this.children[0] || null; },
  };
}

const config = Object.assign({}, PAGE_DEFAULTS, spec.config);
const els = [];
const byName = {};
for (const e of spec.elements) {
  const el = makeEl(e.tag || 'input');
  el.name = e.name; el.type = e.type || 'text'; el.value = e.value == null ? '' : String(e.value);
  el.checked = !!e.checked; el.readOnly = !!e.readOnly;
  if (e.id) el.id = e.id;
  els.push(el); byName[e.name] = el;
}
const allEls = [];
const body = makeEl('body');
const holders = {};
for (const el of els) {
  const holder = makeEl('div');
  holder.appendChild(el);
  body.appendChild(holder);
  allEls.push(el, holder);
  holders[el.name] = holder;
}
const doc = {
  body, readyState: 'complete', _handlers: {},
  createElement(t) { const e = makeEl(t); allEls.push(e); return e; },
  getElementById(id) { return allEls.find((e) => e.id === id) || null; },
  getElementsByName(name) { return allEls.filter((e) => e.name === name); },
  querySelector() { return null; },
  addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
  fire(type, ev) { (this._handlers[type] || []).forEach((fn) => fn(ev)); },
};
const win = { _alerts: [], _confirms: [], alert(m) { this._alerts.push(m); },
  confirm(m) { this._confirms.push(m); return spec.confirm === true; }, INSPIRE_VALIDATOR_CONFIG: config };
global.document = doc; global.window = win;
const consoleErrors = [];
const origError = console.error;
console.error = (m) => consoleErrors.push(String(m));
try { delete require.cache[require.resolve(ENGINE)]; require(ENGINE); } finally { console.error = origError; }

function msgOf(name) {
  const kids = holders[name] ? holders[name].children : [];
  const regions = kids.slice(1).filter((k) => k.id && /^uvalidate-msg-/.test(k.id));
  /* a mode can keep a second region (@UVCONFIRM's note over a hidden entry): the one that shows */
  return regions.find((k) => k.style.display !== 'none') || regions[0] || kids[1] || null;
}
function snapshot(label) {
  const fields = {};
  for (const f of (spec.watch || Object.keys(byName))) {
    const m = msgOf(f);
    const el = byName[f];
    fields[f] = { msg: m ? (m.style.display === 'none' ? '(hidden)' : m.innerHTML) : null,
                  invalid: el ? el.getAttribute('aria-invalid') : null };
  }
  const ev = { _prevented: false, preventDefault() { this._prevented = true; }, stopImmediatePropagation() {} };
  win._alerts = []; win._confirms = [];
  doc.fire('submit', ev);
  return { step: label, fields, saveHeld: ev._prevented, alerts: win._alerts.slice(), confirms: win._confirms.slice(),
           consoleErrors: consoleErrors.splice(0) };
}
const out = [snapshot('loaded')];
(spec.steps || []).forEach((s, i) => {
  for (const k of Object.keys(s.set || {})) { byName[k].value = String(s.set[k]); byName[k].fire('input'); byName[k].fire('change'); }
  for (const k of Object.keys(s.check || {})) { byName[k].checked = !!s.check[k]; byName[k].fire('click'); byName[k].fire('change'); }
  /* a value written by script with no event (a calc result, the radio reset
     link, @SETVALUE): Save is clicked before the 400 ms silent-change poll runs */
  for (const k of Object.keys(s.silent || {})) { byName[k].value = String(s.silent[k]); }
  out.push(snapshot(s.label || ('step ' + (i + 1))));
});
return out;
}
const all = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
fs.writeSync(1, JSON.stringify(all.jobs ? all.jobs.map(run) : run(all)) + '\n');
process.exit(0);
