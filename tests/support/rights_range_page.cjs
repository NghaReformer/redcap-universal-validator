/* The page engine on a DOM stub with indexed lookups: runs the module's own page output. No browser.
   usage: const { open } = require('./rights_range_page.cjs'); open({ html, fields: [{ name, value, readOnly }], confirm }) */
'use strict';
const fs = require('fs'), path = require('path'), vm = require('vm');
const ROOT = path.join(__dirname, '..', '..');
function open({ html, fields, confirm = false, min = false }) {
  const byId = new Map(), byName = new Map();
  function El(tag) {
    const e = { tagName: tag.toUpperCase(), name: '', value: '', type: tag === 'input' ? 'text' : '', checked: false, readOnly: false, disabled: false, children: [], childNodes: null, parentNode: null, _a: {}, _h: {}, _t: '', hidden: false, open: false, offsetParent: {}, offsetWidth: 400, clientWidth: 400,
      style: { set cssText(v) { this._c = v; const m = /display:\s*([a-z-]+)/.exec(v); this.display = m ? m[1] : ''; }, get cssText() { return this._c || ''; }, setProperty(k, v) { this[k] = v; } },
      get id() { return this._a.id || ''; }, set id(v) { this._a.id = v; byId.set(v, this); },
      setAttribute(k, v) { this._a[k] = String(v); if (k === 'id') byId.set(String(v), this); }, getAttribute(k) { return k in this._a ? this._a[k] : null; }, removeAttribute(k) { delete this._a[k]; }, hasAttribute(k) { return k in this._a; },
      addEventListener(t, f) { (this._h[t] = this._h[t] || []).push(f); }, removeEventListener() {},
      dispatchEvent(ev) { ev.target = ev.target || this; let p = this; while (p) { (p._h[ev.type] || []).slice().forEach(f => f.call(p, ev)); p = p.parentNode; } (document._h[ev.type] || []).slice().forEach(f => f(ev)); return true; },
      appendChild(c) { if (c.parentNode) c.parentNode.removeChild(c); c.parentNode = this; this.children.push(c); return c; },
      insertBefore(c, r) { c.parentNode = this; const i = r ? this.children.indexOf(r) : -1; i >= 0 ? this.children.splice(i, 0, c) : this.children.push(c); return c; },
      removeChild(c) { const i = this.children.indexOf(c); if (i >= 0) this.children.splice(i, 1); c.parentNode = null; return c; },
      get firstChild() { return this.children[0] || null; }, get nextSibling() { const s = this.parentNode ? this.parentNode.children : []; return s[s.indexOf(this) + 1] || null; },
      closest() { return null; }, focus() { document.activeElement = this; }, contains() { return false; }, querySelector() { return null; }, querySelectorAll() { return []; }, getElementsByTagName() { return []; }, getBoundingClientRect() { return { width: 400, height: 20, top: 0, left: 0 }; },
      get textContent() { return this.children.length ? this.children.map(c => c.textContent).join('') : this._t; }, set textContent(v) { this.children = []; this._t = String(v); }, get innerHTML() { return this._t; }, set innerHTML(v) { this.children = []; this._t = String(v); }, classList: { add() {}, remove() {}, contains() { return false; } } };
    return e;
  }
  const body = El('body');
  global.document = { body, documentElement: El('html'), readyState: 'complete', _h: {}, activeElement: null, createElement: El, createElementNS: (n, t) => El(t), createTextNode: t => { const e = El('#text'); e._t = t; return e; },
    getElementById: id => byId.get(id) || null, getElementsByName: n => byName.get(n) || [], querySelector: () => null, querySelectorAll: () => [], getElementsByTagName: () => [], addEventListener(t, f) { (this._h[t] = this._h[t] || []).push(f); }, removeEventListener() {} };
  const cfg = /id="inspire-validator-config">([\s\S]*?)<\/script>/.exec(html);
  const c = El('script'); c.id = 'inspire-validator-config'; c.textContent = cfg ? cfg[1] : '{}';
  for (const f of fields) { const t = El('td'), e = El('input'); e.name = f.name; e.value = f.value == null ? '' : String(f.value); e.readOnly = !!f.readOnly; t.appendChild(e); body.appendChild(t); byName.set(f.name, [e]); }
  const w = global.window = { alerts: [], confirms: [], saved: [], alert(m) { this.alerts.push(m); }, confirm(m) { this.confirms.push(m); return this.answer; }, answer: confirm, dataEntrySubmit(b) { w.saved.push(b); }, addEventListener() {}, setTimeout, clearTimeout, setInterval: () => 0, clearInterval() {}, document: global.document, location: { href: '' }, navigator: { userAgent: 'x' } };
  global.Event = class { constructor(t, o) { this.type = t; Object.assign(this, o); } preventDefault() {} stopPropagation() {} stopImmediatePropagation() {} };
  global.navigator_ = w.navigator;
  for (const m of html.matchAll(/<script[^>]* src="\/mod\/js\/(growth\/[^"?]+)/g)) vm.runInThisContext(fs.readFileSync(path.join(ROOT, 'js', m[1]), 'utf8'));
  const eng = path.join(ROOT, 'js', min ? 'engine.min.js' : 'engine.js'); delete require.cache[require.resolve(eng)];
  const t0 = process.hrtime.bigint(); require(eng); const boot = Number(process.hrtime.bigint() - t0) / 1e6;
  const el = n => (byName.get(n) || [])[0];
  return { w, boot, el, ids: byId, body, val: n => el(n).value,
    set(n, v) { const e = el(n); e.value = v; const t = process.hrtime.bigint(); for (const x of ['input', 'change', 'blur']) e.dispatchEvent(new Event(x)); return Number(process.hrtime.bigint() - t) / 1e6; },
    note(n) { const e = byId.get('uvalidate-msg-' + n + '-n'); return e && e.style.display !== 'none' ? (e.innerHTML || e.textContent).replace(/<[^>]+>/g, '') : ''; } };
}
module.exports = { open };
