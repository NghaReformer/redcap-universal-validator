/* The page engine on a stand-in DOM, many pages in one process, for
 * tests/rights_validate_fuzz.py. Standard input: [{cfg, values: {field: value}}];
 * standard output: [{field: {bad, text}}], "bad" being what holds a save and
 * "text" the message under the field. UV_MIN=1 runs engine.min.js. */
'use strict';
const fs = require('fs'), path = require('path'), vm = require('vm');
const src = new vm.Script(fs.readFileSync(path.join(__dirname, '..', 'js', process.env.UV_MIN ? 'engine.min.js' : 'engine.js'), 'utf8'), { filename: 'engine.js' });
function makeEl(tag) {
  return { tagName: (tag || 'div').toUpperCase(), id: '', name: '', value: '', innerHTML: '', type: '', checked: false, style: { display: '', _t: '', get cssText() { return this._t; }, set cssText(v) { this._t = v; const m = /display:\s*([a-z-]+)/.exec(v); this.display = m ? m[1] : ''; } }, _a: {}, children: [], parentNode: null, readOnly: false, disabled: false, _h: {},
    classList: { add() {}, remove() {}, contains() { return false; } },
    setAttribute(k, v) { this._a[k] = String(v); if (k === 'id') this.id = String(v); }, getAttribute(k) { return k in this._a ? this._a[k] : (k === 'id' ? this.id || null : null); }, removeAttribute(k) { delete this._a[k]; }, hasAttribute(k) { return k in this._a; },
    addEventListener(t, f) { (this._h[t] = this._h[t] || []).push(f); }, removeEventListener() {}, fire(t, e) { (this._h[t] || []).forEach((f) => f(e || {})); },
    appendChild(c) { c.parentNode = this; this.children.push(c); return c; }, insertBefore(n, r) { n.parentNode = this; const i = r ? this.children.indexOf(r) : -1; if (i >= 0) this.children.splice(i, 0, n); else this.children.push(n); return n; },
    closest() { return null; }, focus() {}, get nextSibling() { const i = this.parentNode ? this.parentNode.children.indexOf(this) : -1; return i >= 0 ? this.parentNode.children[i + 1] || null : null; }, get firstChild() { return this.children[0] || null; }, querySelector() { return null; }, querySelectorAll() { return []; } };
}
const strip = (h) => String(h).replace(/<[^>]*>/g, '').replace(/&mdash;/g, '-').replace(/&#10003;/g, 'OK').replace(/&#10007;/g, 'X').replace(/&#8230;/g, '...').replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&').replace(/\s+/g, ' ').trim();
function page(cfg, values) {
  const all = [], body = makeEl('body'), els = {};
  for (const [k, v] of Object.entries(values)) { const el = makeEl('input'); el.type = 'text'; el.name = k; el.value = v; const h = makeEl('div'); h.appendChild(el); body.appendChild(h); all.push(el, h); els[k] = el; }
  const doc = { body, readyState: 'complete', createElement(t) { const e = makeEl(t); all.push(e); return e; }, createTextNode(t) { return makeEl('#text'); }, getElementById(id) { return all.find((e) => e.id === id) || null; }, getElementsByName(n) { return all.filter((e) => e.name === n); }, querySelector() { return null; }, querySelectorAll() { return []; }, addEventListener() {}, documentElement: makeEl('html') };
  const win = { document: doc, console: { log() {}, warn() {}, error() {} }, setTimeout: () => 0, clearTimeout() {}, setInterval: () => 0, clearInterval() {}, alert() {}, confirm() { return true; }, addEventListener() {}, navigator: {}, location: { href: 'https://x/' } };
  win.window = win; win.self = win; win.__c = JSON.stringify(cfg);
  vm.createContext(win); vm.runInContext('window.INSPIRE_VALIDATOR_CONFIG = JSON.parse(__c)', win);
  src.runInContext(win);
  const out = {};
  for (const [k, el] of Object.entries(els)) { const ids = (el._a['aria-describedby'] || '').split(/\s+/).filter(Boolean); const m = ids.map((i) => doc.getElementById(i)).filter(Boolean);
    out[k] = { bad: !!el.__qridInvalid, text: m.filter((e) => e.style.display !== 'none').map((e) => strip(e.innerHTML)).join(' | '), dom: body.children.length }; }
  return out;
}
const jobs = JSON.parse(fs.readFileSync(0, 'utf8'));
process.stdout.write(JSON.stringify(jobs.map((j) => { try { return page(j.cfg, j.values); } catch (e) { return { error: e.stack }; } })));
