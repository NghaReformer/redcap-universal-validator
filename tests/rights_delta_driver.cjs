/* rights_delta_driver.cjs <scenarios> <answers> <out> [engine file]: runs each page
   configuration the module built through the engine, with the value typed. */
'use strict';
const fs = require('fs'), path = require('path');
const ENGINE = path.resolve((require.main === module && process.argv[5]) || path.join(__dirname, '..', 'js', 'engine.js'));
function makeEl(tag) {
  return { tagName: (tag || 'div').toUpperCase(), id: '', name: '', value: '', innerHTML: '', type: '', checked: false,
    style: { set cssText(v) { this._css = v; const m = /display:\s*([a-z]+)/.exec(v); this.display = m ? m[1] : ''; }, get cssText() { return this._css || ''; } },
    _attrs: {}, children: [], parentNode: null, readOnly: false, disabled: false, _handlers: {},
    setAttribute(k, v) { this._attrs[k] = String(v); if (k === 'id') this.id = String(v); },
    getAttribute(k) { return (k in this._attrs) ? this._attrs[k] : (k === 'id' ? (this.id || null) : null); },
    removeAttribute(k) { delete this._attrs[k]; },
    addEventListener(t, fn) { (this._handlers[t] = this._handlers[t] || []).push(fn); },
    fire(t, ev) { (this._handlers[t] || []).forEach((fn) => fn(ev || {})); },
    appendChild(c) { c.parentNode = this; this.children.push(c); return c; },
    insertBefore(node, ref) { node.parentNode = this; const i = ref ? this.children.indexOf(ref) : -1; if (i >= 0) this.children.splice(i, 0, node); else this.children.push(node); return node; },
    closest() { return null; }, focus() {},
    get nextSibling() { const i = this.parentNode ? this.parentNode.children.indexOf(this) : -1; return i >= 0 ? (this.parentNode.children[i + 1] || null) : null; },
    get firstChild() { return this.children[0] || null; } };
}
function boot(values, config) {
  delete require.cache[require.resolve(ENGINE)];
  const all = [], body = makeEl('body'), holders = {}, els = {};
  for (const f of Object.keys(values)) { const e = makeEl('input'); e.name = f; e.value = ''; e.type = 'text'; const h = makeEl('div'); h.appendChild(e); body.appendChild(h); all.push(e, h); holders[f] = h; els[f] = e; }
  const doc = { body, readyState: 'complete', _handlers: {}, activeElement: null,
    createElement(t) { const e = makeEl(t); all.push(e); return e; }, getElementById(id) { return all.find((e) => e.id === id) || null; },
    getElementsByName(n) { return all.filter((e) => e.name === n); }, querySelector() { return null; },
    addEventListener(t, fn) { (this._handlers[t] = this._handlers[t] || []).push(fn); }, fire(t, ev) { (this._handlers[t] || []).forEach((fn) => fn(ev)); } };
  const win = { _a: 0, _c: 0, alert() { this._a++; }, confirm() { this._c++; return false; }, INSPIRE_VALIDATOR_CONFIG: config };
  global.document = doc; global.window = win; require(ENGINE);
  return { doc, win, holders, els };
}
function notes(env, f) { return env.holders[f].children.slice(1).filter((c) => c.style.display !== 'none' && c.innerHTML !== ''); }
module.exports = { boot, notes, makeEl };
if (require.main === module) {
  const S = JSON.parse(fs.readFileSync(process.argv[2], 'utf8')), A = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
  const out = S.map((s, k) => s.hosts.map((h, j) => {
    const cfg = A[k].pages[j];
    const env = boot({ w: 1, b0: 1 }, cfg || { rules: [] });
    env.els.b0.value = h.b0 || ''; env.els.b0.fire('change');
    env.els.w.value = h.typed; env.els.w.fire('input'); env.els.w.fire('change'); env.els.w.fire('blur');
    const r = ((cfg && cfg.rules) || []).find((x) => (x.fields || []).includes('w'));
    const note = notes(env, 'w').map((c) => c.innerHTML).join(' ## ');
    const ev = { p: false, preventDefault() { this.p = true; }, stopImmediatePropagation() {} };
    env.doc.fire('submit', ev);
    return { note, config: r ? (r.configError || '') : 'no rule on the page', save: env.win._a ? 'held' : (env.win._c ? 'asked' : (ev.p ? 'prevented' : 'saved')) };
  }));
  fs.writeFileSync(process.argv[4], JSON.stringify(out));
}
