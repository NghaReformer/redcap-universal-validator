/*
 * rights_choices_steps_js.cjs: counts the work of one parent change instead of
 * timing it, so the numbers do not depend on the machine. Page stub of
 * tests/choices_dom_js.cjs, no browser.
 *
 * A browser keeps the answers of getElementsByName only until the page changes.
 * The filter moves <option>s for one field, then looks the parent up again by
 * name for the next one, so every such lookup walks the whole page again:
 * fields x page size. "cold" counts the lookups that follow a change of the page.
 *
 *   node tests/rights_choices_steps_js.cjs
 */
'use strict';
const path = require('path');
let page = { moved: 0, dirty: false, cold: 0, calls: 0 };
function makeEl(tag) {
  return {
    tagName: (tag || 'div').toUpperCase(), nodeType: 1, id: '', name: '', value: '', innerHTML: '',
    type: '', checked: false, disabled: false,
    style: {}, _attrs: {}, children: [], parentNode: null, readOnly: false,
    _handlers: {},
    setAttribute(k, v) { this._attrs[k] = String(v); if (k === 'id') this.id = String(v); },
    getAttribute(k) { return (k in this._attrs) ? this._attrs[k] : (k === 'id' ? (this.id || null) : null); },
    removeAttribute(k) { delete this._attrs[k]; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    fire(type, ev) { (this._handlers[type] || []).forEach((fn) => fn(ev || {})); },
    appendChild(c) { page.moved++; page.dirty = true; c.parentNode = this; this.children.push(c); return c; },
    insertBefore(node, ref) {
      page.moved++; page.dirty = true;
      node.parentNode = this;
      const i = ref ? this.children.indexOf(ref) : -1;
      if (i >= 0) this.children.splice(i, 0, node); else this.children.push(node);
      return node;
    },
    removeChild(node) {
      page.moved++; page.dirty = true;
      const i = this.children.indexOf(node);
      if (i >= 0) this.children.splice(i, 1);
      node.parentNode = null;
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

function boot(els, config, setup) {
  const enginePath = path.join(__dirname, '..', 'js', 'engine.js');
  delete require.cache[require.resolve(enginePath)];
  const allEls = [];
  const body = makeEl('body');
  const holders = {};
  const groupHolders = {};
  for (const el of els) {
    // Elements sharing a groupKey land in ONE holder — models REDCap's
    // choicevert row, where a checkbox option's hidden mirror and visible
    // <input type=checkbox> live together (so hiding the row hides both).
    let holder;
    if (el.groupKey && groupHolders[el.groupKey]) {
      holder = groupHolders[el.groupKey];
    } else {
      holder = makeEl('div');
      body.appendChild(holder);
      allEls.push(holder);
      if (el.groupKey) groupHolders[el.groupKey] = holder;
    }
    holder.appendChild(el);
    allEls.push(el);
    if (el.name && !holders[el.name]) holders[el.name] = holder;
    if (el.id) holders['#' + el.id] = holder;
  }
  const doc = {
    body, readyState: 'complete', _handlers: {},
    createElement(t) { const e = makeEl(t); allEls.push(e); return e; },
    getElementById(id) { return allEls.find((e) => e.id === id) || null; },
    getElementsByName(name) { page.calls++; if (page.dirty) { page.cold++; page.dirty = false; } return allEls.filter((e) => e.name === name); },
    querySelector() { return null; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    fire(type, ev) { (this._handlers[type] || []).forEach((fn) => fn(ev)); },
  };
  const win = {
    _alerts: [], alert(m) { this._alerts.push(m); }, confirm() { return true; },
    INSPIRE_VALIDATOR_CONFIG: config,
  };
  global.document = doc; global.window = win;
  if(setup) setup(win, doc);
  // Everything is in the DOM at boot in these tests — the 500ms late-render
  // retry loops only wait on elements that will never appear. Neuter the
  // intervals so the test finishes instantly (setTimeout/debounce untouched).
  global.setInterval = () => 0;
  global.clearInterval = () => {};
  const origError = console.error;
  const consoleErrors = [];
  console.error = (m) => consoleErrors.push(String(m));
  try { require(enginePath); } finally { console.error = origError; }
  return { doc, win, holders, allEls, NS: win.INSPIREUniversalValidator, consoleErrors };
}

let bad = 0; const cold = {};
for (const nf of [50, 100, 200, 500]) {
  const codes = Array.from({ length: 20 }, (_, i) => 'S' + (i + 1)), els = [], rules = [];
  const region = makeEl('select'); region.name = 'region'; region.value = ''; els.push(region);
  for (let i = 1; i <= nf; i++) {
    const s = makeEl('select'); s.name = 'site_' + i; s.value = '';
    for (const c of [''].concat(codes)) { const o = makeEl('option'); o.value = c; s.appendChild(o); }
    els.push(s);
    rules.push({ type: 'choices', fields: ['site_' + i], choicesAll: codes, branches: [
      { when: "[region]='r1'", whenAst: ['cmp', '=', ['ref', 'region', null], ['lit', 'r1']], choicesShow: codes.slice(0, 10) },
      { when: "[region]='r2'", whenAst: ['cmp', '=', ['ref', 'region', null], ['lit', 'r2']], choicesShow: codes.slice(10) }] });
  }
  const env = boot(els, { singleFields: [], pooledFields: [], rules });
  region.value = 'r1'; region.fire('change');
  page = { moved: 0, dirty: false, cold: 0, calls: 0 };
  region.value = 'r2'; region.fire('change');
  cold[nf] = page.cold;
  console.log(nf + ' filtered dropdowns: ' + page.calls + ' lookups by name, ' + page.cold + ' of them cold, ' + page.moved + ' options moved');
  void env;
}
if (cold[500] > 20) { bad++; console.error('FAIL: the parent is looked up again for each field (' + cold[500] + ' cold lookups for 500 fields); read it once per change'); }
console.log('rights_choices_steps_js: 1 checks, ' + bad + ' failure(s)');
process.exit(bad ? 1 : 0);
