/*
 * steps.cjs - the work @UVASSERT does in the browser, counted and not
 * timed: how often the engine reads a field's value and looks a field up by name, at
 * the start of the page and at one change. Counts do not depend on how busy the
 * machine is. Reads pages.json of perf_server.php.
 *
 *   node steps.cjs DIR     prints CSV: what,size,reads,lookups
 */
'use strict';
const fs = require('fs'), path = require('path');
const ENGINE = path.join(__dirname, '../../../..', 'js', process.env.UV_ENGINE || 'engine.js');
const DEFAULTS = require('../../../../tests/page_defaults.json').defaults;
const pages = JSON.parse(fs.readFileSync(path.join(process.argv[2], 'pages.json'), 'utf8'));
let reads = 0, lookups = 0;
function el(tag) {
  const e = { tagName: tag.toUpperCase(), id: '', name: '', _v: '', innerHTML: '', textContent: '', type: '', checked: false,
    style: {}, _a: {}, children: [], parentNode: null, readOnly: false, disabled: false, _h: {},
    setAttribute(k, v) { this._a[k] = String(v); if (k === 'id') this.id = String(v); },
    getAttribute(k) { return k in this._a ? this._a[k] : null; }, removeAttribute(k) { delete this._a[k]; },
    addEventListener(t, f) { (this._h[t] = this._h[t] || []).push(f); }, fire(t) { (this._h[t] || []).forEach((f) => f.call(this, {})); },
    appendChild(c) { c.parentNode = this; this.children.push(c); return c; },
    insertBefore(n, r) { n.parentNode = this; const i = r ? this.children.indexOf(r) : -1; if (i >= 0) this.children.splice(i, 0, n); else this.children.push(n); return n; },
    closest() { return null; }, focus() {},
    get nextSibling() { const i = this.parentNode ? this.parentNode.children.indexOf(this) : -1; return i >= 0 ? this.parentNode.children[i + 1] || null : null; },
    get firstChild() { return this.children[0] || null; } };
  Object.defineProperty(e, 'value', { get() { reads++; return this._v; }, set(v) { this._v = String(v); } });
  return e;
}
for (const p of pages) {
  const by = new Map(), ids = [], body = el('body');
  for (const [name, value, tag] of p.elements) { const e = el(tag); e.name = name; e.type = 'text'; e._v = value; const h = el('div'); h.appendChild(e); body.appendChild(h); by.set(name, e); }
  global.document = { body, readyState: 'complete', addEventListener() {}, querySelector() { return null; },
    createElement(t) { const e = el(t); ids.push(e); return e; }, getElementById(id) { return ids.find((e) => e.id === id) || null; },
    getElementsByName(n) { lookups++; return by.has(n) ? [by.get(n)] : []; } };
  global.window = { alert() {}, confirm() { return true; }, INSPIRE_VALIDATOR_CONFIG: Object.assign({}, DEFAULTS, JSON.parse(p.config)) };
  reads = lookups = 0;
  delete require.cache[require.resolve(ENGINE)]; require(ENGINE);
  const size = `${p.name} (${p.rules} rules)`;
  console.log(`"page start","${size}",${reads},${lookups}`);
  reads = lookups = 0;
  const f = by.get(p.probe); f._v = '4999'; f.fire('input'); f.fire('change');
  console.log(`"one change","${size}",${reads},${lookups}`);
}
process.exit(0);
