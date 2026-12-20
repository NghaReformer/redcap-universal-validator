/*
 * choices_dom_js.cjs — the @UVCHOICES choice-filter mode's DOM contract.
 *
 * Drives the real QRIDChoiceFilterInit factory through the same DOM stub the
 * other *_dom tests use (plus removeChild/option support — the dropdown
 * renderer physically removes <option>s, the one technique Safari honors),
 * and asserts:
 *   - dropdown: hidden options are REMOVED and re-inserted in original order
 *     when the "when" gate flips; the blank placeholder is never removed; a
 *     selected-but-hidden option is KEPT (enabled, marked stale, so the browser
 *     still submits it) and flagged, never cleared; options replaced by new
 *     nodes are never shown twice (CHO-5),
 *   - radio: hidden codes hide their wrapper; a checked hidden code stays
 *     visible and flags invalid; branches switch the visible set live,
 *   - checkbox: a checked hidden code is stale (message + block); unchecking
 *     restores the filter and clears,
 *   - stale selection + blockSave:"hard" traps the save; fixing releases it,
 *   - branch conflict: filter NOT applied, message shown, never blocks,
 *   - "show" without choicesAll -> visible config error, no filtering,
 *   - survey context mutes condition detail in messages,
 *   - a value outside choicesAll (missing-data code) is never flagged,
 *   - "Cannot save yet" focuses an option a person can reach (CHO-9), and a
 *     set-up error sits under a dropdown with a label that names no mode
 *     (CHO-10),
 *   - tests/choices_fixture.json: the hidden set matches the PHP audit
 *     (tests/hook_php.php consumes the same file) for every case.
 *
 * Run:  node tests/choices_dom_js.cjs
 */
'use strict';
const path = require('path');
const fs = require('fs');

let n = 0, fail = 0;
function check(label, cond) { n++; if (!cond) { fail++; console.error('FAIL: ' + label); } }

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
    appendChild(c) { c.parentNode = this; this.children.push(c); return c; },
    insertBefore(node, ref) {
      node.parentNode = this;
      const i = ref ? this.children.indexOf(ref) : -1;
      if (i >= 0) this.children.splice(i, 0, node); else this.children.push(node);
      return node;
    },
    removeChild(node) {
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
    getElementsByName(name) { return allEls.filter((e) => e.name === name); },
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
function rMsg(env, field) {
  const kids = env.holders[field].children;
  for (let i = 1; i < kids.length; i++) if (kids[i].getAttribute && kids[i].id && /^uvalidate-msg-/.test(kids[i].id)) return kids[i];
  return kids[1];
}
function submitEv() {
  return { _prevented: false, preventDefault() { this._prevented = true; }, stopImmediatePropagation() {} };
}
function option(value) { const o = makeEl('option'); o.value = value; return o; }
function selectValues(sel) { return sel.children.filter((c) => c.tagName === 'OPTION').map((o) => o.value); }

// A REDCap 17.x checkbox OPTION: a hidden mirror named __chk__<field>_RC_<code>
// (value = code when checked, "" when not; type=hidden so .checked is useless)
// plus the visible clickable <input type=checkbox> id="id-__chk__…" name
// "__chkn__<field>", both in ONE choicevert row (shared groupKey). This is the
// structure that exposed the live bug: reading .checked off the hidden mirror
// always returned unchecked. set(on) mimics REDCap's own click handler.
function r17chk(field, code) {
  const key = 'row:' + field + ':' + code;
  const hidden = makeEl('input');
  hidden.name = '__chk__' + field + '_RC_' + code; hidden.type = 'hidden'; hidden.value = ''; hidden.groupKey = key;
  const visible = makeEl('input');
  visible.type = 'checkbox'; visible.name = '__chkn__' + field; visible.id = 'id-__chk__' + field + '_RC_' + code;
  visible.checked = false; visible.groupKey = key;
  return {
    hidden, visible, code,
    set(on) { visible.checked = on; hidden.value = on ? code : ''; visible.fire('click'); },
    rowShown() { return hidden.parentNode.style.display !== 'none'; },
  };
}

// ---- 1) dropdown: remove/restore in order, stale selection kept + blocked --
{
  const method = makeEl('select'); method.name = 'method';
  ['', '1', '2', '9'].forEach((v) => method.appendChild(option(v)));
  method.value = '';
  const legacy = makeEl('input'); legacy.name = 'legacy'; legacy.value = '0';
  const env = boot([method, legacy], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['method'], choicesHide: ['9'],
              choicesAll: ['1', '2', '9'], when: "[legacy]='0'", blockSave: 'hard' }],
  });
  check('hidden option removed (blank kept)', selectValues(method).join(',') === ',1,2');
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('nothing selected: no block', ev._prevented === false);

  legacy.value = '1'; legacy.fire('change');
  check('gate off: option restored IN ORDER', selectValues(method).join(',') === ',1,2,9');
  method.value = '9'; method.fire('change');
  legacy.value = '0'; legacy.fire('change');
  check('selected option is KEPT while hidden', selectValues(method).join(',') === ',1,2,9');
  const kept = method.children.find((o) => o.value === '9');
  // A disabled selected <option> is left OUT of the form submission, so the kept
  // answer must stay enabled: marked stale, still posted.
  check('kept option stays ENABLED so the browser still submits it', kept.disabled === false);
  check('kept option is marked stale', kept.getAttribute('data-uv-stale') === '1');
  check('stale selection flags aria-invalid', method.getAttribute('aria-invalid') === 'true');
  const msg = rMsg(env, 'method');
  check('stale message shown and names the condition', /no longer available/.test(msg.innerHTML) && /legacy/.test(msg.innerHTML));
  ev = submitEv(); env.doc.fire('submit', ev);
  check('stale + hard: save trapped', ev._prevented === true);

  method.value = '2'; method.fire('change');
  check('repick: cleared', msg.style.display === 'none' && method.getAttribute('aria-invalid') === null);
  check('repick: the formerly kept option is now removed', selectValues(method).join(',') === ',1,2');
  check('repick: no orphaned disabled flag', method.children.every((o) => !o.disabled));
  check('repick: no orphaned stale mark', kept.getAttribute('data-uv-stale') === null);
  ev = submitEv(); env.doc.fire('submit', ev);
  check('repick: save allowed', ev._prevented === false);
}

// ---- 1a) a stale answer on a row REDCap's branching hides (CHO-16) ---------
// The person cannot see the field, so the save guard lets the save through;
// the notice stays and the audit still sees the value.
{
  const method = makeEl('select'); method.name = 'method';
  ['', '1', '2', '9'].forEach((v) => method.appendChild(option(v)));
  method.value = '';
  const legacy = makeEl('input'); legacy.name = 'legacy'; legacy.value = '1';
  const env = boot([method, legacy], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['method'], choicesHide: ['9'],
              choicesAll: ['1', '2', '9'], when: "[legacy]='0'", blockSave: 'hard' }],
  });
  const row = env.holders.method; row.tagName = 'TR'; row.id = 'method-tr';
  method.value = '9'; method.fire('change');
  legacy.value = '0'; legacy.fire('change');
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('hidden row: stale + hard while the row shows: save trapped', ev._prevented === true);
  row.style.display = 'none';
  ev = submitEv(); env.doc.fire('submit', ev);
  check('hidden row: once branching hides the row the save goes through', ev._prevented === false);
  check('hidden row: the field stays flagged', method.getAttribute('aria-invalid') === 'true');
  row.style.display = '';
  ev = submitEv(); env.doc.fire('submit', ev);
  check('hidden row: shown again, the save is trapped again', ev._prevented === true);
}

// ---- 1b) text in the "when" ignores letter case unless caseSensitive:true ---
{
  const run = (extra) => {
    const method = makeEl('select'); method.name = 'method';
    ['', '1', '2', '9'].forEach((v) => method.appendChild(option(v)));
    method.value = '';
    const legacy = makeEl('input'); legacy.name = 'legacy'; legacy.value = 'NO';
    boot([method, legacy], { singleFields: [], pooledFields: [],
      rules: [Object.assign({ type: 'choices', fields: ['method'], choicesHide: ['9'],
                              choicesAll: ['1', '2', '9'], when: "[legacy]='no'", blockSave: 'hard' }, extra)] });
    return selectValues(method).join(',');
  };
  check('choices, case default: "NO" matches when [legacy]=no (option hidden)', run({}) === ',1,2');
  check('choices, caseSensitive:true: "NO" does not match (all options kept)', run({ caseSensitive: true }) === ',1,2,9');
}

// ---- 1c) AND, OR, NOT and parentheses in one "when" -------------------------
{
  const method = makeEl('select'); method.name = 'method';
  ['', '1', '2', '9'].forEach((v) => method.appendChild(option(v)));
  method.value = '';
  const a = makeEl('input'); a.name = 'a'; a.value = '0';
  const b = makeEl('input'); b.name = 'b'; b.value = '0';
  const c = makeEl('input'); c.name = 'c'; c.value = '0';
  boot([method, a, b, c], { singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['method'], choicesHide: ['9'], choicesAll: ['1', '2', '9'],
              when: "([a]='1' OR [b]='1') AND NOT [c]='1'", blockSave: 'hard' }] });
  check('compound when: neither side of the OR -> all options kept', selectValues(method).join(',') === ',1,2,9');
  b.value = '1'; b.fire('change');
  check('compound when: one side of the OR -> option hidden', selectValues(method).join(',') === ',1,2');
  c.value = '1'; c.fire('change');
  check('compound when: AND NOT fails -> option back', selectValues(method).join(',') === ',1,2,9');
}

// ---- 2) radio cascade: branches switch the visible set live -----------------
{
  const country = makeEl('select'); country.name = 'country'; country.value = '';
  const mirror = makeEl('input'); mirror.name = 'site'; mirror.type = 'text'; mirror.value = '';
  const radios = ['101', '102', '201'].map((v) => {
    const r = makeEl('input'); r.name = 'site___radio'; r.type = 'radio'; r.value = v; return r;
  });
  const env = boot([country, mirror, ...radios], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['site'], branches: [
      { when: "[country]='1'", choicesShow: ['101', '102'], choicesAll: ['101', '102', '201'], blockSave: 'hard' },
      { when: "[country]='2'", choicesShow: ['201'], choicesAll: ['101', '102', '201'], blockSave: 'hard' },
    ] }],
  });
  const shown = () => radios.filter((r) => r.parentNode.style.display !== 'none').map((r) => r.value).join(',');
  check('no branch active: all radios visible', shown() === '101,102,201');

  country.value = '1'; country.fire('change');
  check('branch 1: only its show-set visible', shown() === '101,102');
  country.value = '2'; country.fire('change');
  check('branch 2: visible set switches live', shown() === '201');

  // stale: pick 201 under branch 2, then flip to branch 1 (201 becomes hidden)
  mirror.value = '201'; radios[2].checked = true; radios[2].fire('click');
  check('valid pick under branch 2: no flag', mirror.getAttribute('aria-invalid') === null);
  country.value = '1'; country.fire('change');
  check('checked hidden radio stays VISIBLE', shown() === '101,102,201');
  check('stale radio flags invalid', mirror.getAttribute('aria-invalid') === 'true');
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('stale radio + hard: save trapped', ev._prevented === true);
  check('registry test() reports the stale state', env.NS.validators.site.test() === false);

  // repick a shown code — REDCap writes the mirror, then the radio fires
  mirror.value = '101'; radios[2].checked = false; radios[0].checked = true; radios[0].fire('click');
  check('repick: cleared and filter reasserted', mirror.getAttribute('aria-invalid') === null && shown() === '101,102');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('repick: save allowed', ev._prevented === false);
}

// ---- 3) checkbox: checked hidden code is stale; unchecking restores ---------
{
  const pilot = makeEl('input'); pilot.name = 'pilot'; pilot.value = '0';
  const chks = ['1', '2', '9'].map((v) => {
    const c = makeEl('input'); c.name = '__chk__reach_RC_' + v; c.type = 'checkbox'; c.value = v; return c;
  });
  const env = boot([pilot, ...chks], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['reach'], choicesHide: ['9'],
              choicesAll: ['1', '2', '9'], when: "[pilot]='1'", blockSave: 'hard',
              message: 'Legacy channels are unavailable during the pilot.' }],
  });
  const box9 = chks[2].parentNode;
  check('gate off: nothing hidden', box9.style.display !== 'none');
  // check the code while it is allowed, then the filter activates
  chks[2].checked = true; chks[2].fire('click');
  pilot.value = '1'; pilot.fire('change');
  check('checked hidden checkbox stays visible', box9.style.display !== 'none');
  const msg = rMsg(env, 'pilot') && env.holders['__chk__reach_RC_1'] ? rMsg(env, '__chk__reach_RC_1') : null;
  const anyMsg = env.allEls.find((e) => e.id && /^uvalidate-msg-/.test(e.id) && /Legacy channels/.test(e.innerHTML));
  check('custom stale message shown', !!anyMsg);
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('stale checkbox + hard: save trapped', ev._prevented === true);
  chks[2].checked = false; chks[2].fire('click');
  check('unchecked: filter hides the code again', box9.style.display === 'none');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('unchecked: save allowed', ev._prevented === false);
  check('unhidden codes were never touched', chks[0].parentNode.style.display !== 'none');
}

// ---- 4) branch conflict: filter NOT applied, shown, never blocks ------------
{
  const a = makeEl('input'); a.name = 'a'; a.value = '1';
  const mirror = makeEl('input'); mirror.name = 'pick'; mirror.type = 'text'; mirror.value = '2';
  const r1 = makeEl('input'); r1.name = 'pick___radio'; r1.type = 'radio'; r1.value = '1';
  const r2 = makeEl('input'); r2.name = 'pick___radio'; r2.type = 'radio'; r2.value = '2'; r2.checked = true;
  const env = boot([a, mirror, r1, r2], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['pick'], branches: [
      { when: "[a]='1'", choicesHide: ['2'], choicesAll: ['1', '2'], blockSave: 'hard' },
      { when: "[a]<>'0'", choicesHide: ['1'], choicesAll: ['1', '2'], blockSave: 'hard' },
    ] }],
  });
  check('conflict: nothing hidden', r1.parentNode.style.display !== 'none' && r2.parentNode.style.display !== 'none');
  const msg = rMsg(env, 'pick');
  check('conflict message shown, filter NOT applied', /conflict/i.test(msg.innerHTML) && /NOT/.test(msg.innerHTML));
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('conflict never blocks', ev._prevented === false);
}

// ---- 5) "show" without choicesAll -> visible config error, no filtering -----
{
  const mirror = makeEl('input'); mirror.name = 'site'; mirror.type = 'text'; mirror.value = '';
  const r1 = makeEl('input'); r1.name = 'site___radio'; r1.type = 'radio'; r1.value = '1';
  const env = boot([mirror, r1], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['site'], choicesShow: ['1'] }],
  });
  const cfgMsg = env.allEls.find((e) => e.id && /-cfg$/.test(e.id));
  check('missing choicesAll: config error region attached', !!cfgMsg && /choicesAll/.test(cfgMsg.innerHTML));
  check('missing choicesAll: nothing hidden', r1.parentNode.style.display !== 'none');
}

// ---- 6) survey context mutes condition detail -------------------------------
{
  const legacy = makeEl('input'); legacy.name = 'legacy'; legacy.value = '0';
  const method = makeEl('select'); method.name = 'method';
  ['', '2', '9'].forEach((v) => method.appendChild(option(v)));
  method.value = '9';
  const env = boot([method, legacy], {
    singleFields: [], pooledFields: [], context: 'survey',
    rules: [{ type: 'choices', fields: ['method'], choicesHide: ['9'],
              choicesAll: ['2', '9'], when: "[legacy]='0'", blockSave: 'hard' }],
  });
  const msg = rMsg(env, 'method');
  check('survey: stale message shown without the condition text',
    /no longer available/.test(msg.innerHTML) && !/legacy/.test(msg.innerHTML));
}

// ---- 7) a value outside choicesAll (missing-data code) is never flagged -----
{
  const mirror = makeEl('input'); mirror.name = 'site'; mirror.type = 'text'; mirror.value = '-99';
  const r1 = makeEl('input'); r1.name = 'site___radio'; r1.type = 'radio'; r1.value = '1';
  const env = boot([mirror, r1], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['site'], choicesShow: ['1'],
              choicesAll: ['1', '2'], blockSave: 'hard' }],
  });
  check('MDC value: not flagged', mirror.getAttribute('aria-invalid') === null);
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('MDC value: save allowed', ev._prevented === false);
}

// ---- 8) confirm mode: allow when confirmed, block when declined -------------
{
  const legacy = makeEl('input'); legacy.name = 'legacy'; legacy.value = '0';
  const method = makeEl('select'); method.name = 'method';
  ['', '2', '9'].forEach((v) => method.appendChild(option(v)));
  method.value = '9';
  const env = boot([method, legacy], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['method'], choicesHide: ['9'],
              choicesAll: ['2', '9'], when: "[legacy]='0'", blockSave: 'confirm' }],
  });
  check('confirm: stale flagged', method.getAttribute('aria-invalid') === 'true');
  env.win.confirm = () => false;               // user clicks "Cancel"
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('confirm declined: save trapped', ev._prevented === true);
  env.win.confirm = () => true;                // user clicks "Save anyway"
  ev = submitEv(); env.doc.fire('submit', ev);
  check('confirm accepted: save allowed', ev._prevented === false);
}

// ---- 9) composition: @UVCHOICES + @UVREQUIRED on the SAME field -------------
// independent guard items — a stale choice blocks even while the field is
// non-blank (required satisfied), and vice-versa.
{
  const country = makeEl('input'); country.name = 'country'; country.value = '1';
  const mirror = makeEl('input'); mirror.name = 'site'; mirror.type = 'text'; mirror.value = '';
  const r1 = makeEl('input'); r1.name = 'site___radio'; r1.type = 'radio'; r1.value = '101';
  const r2 = makeEl('input'); r2.name = 'site___radio'; r2.type = 'radio'; r2.value = '201';
  const env = boot([country, mirror, r1, r2], {
    singleFields: [], pooledFields: [],
    rules: [
      { type: 'choices', fields: ['site'], choicesShow: ['101'], choicesAll: ['101', '201'],
        when: "[country]='1'", blockSave: 'hard' },
      { type: 'required', fields: ['site'], blockSave: 'hard' },
    ],
  });
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('compose: blank blocks (required)', ev._prevented === true);
  // pick the HIDDEN code 201 (out of the country-1 whitelist): required now
  // satisfied, but the choice filter must still block
  mirror.value = '201'; r2.checked = true; r2.fire('click');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('compose: stale-but-nonblank still blocks (choices)', ev._prevented === true);
  // pick the shown code 101: both modes satisfied
  mirror.value = '101'; r2.checked = false; r1.checked = true; r1.fire('click');
  ev = submitEv(); env.doc.fire('submit', ev);
  check('compose: valid pick clears both, save allowed', ev._prevented === false);
}

// ---- 10) one rule, TWO fields (groupMulti) — each filtered independently ----
{
  const s1 = makeEl('select'); s1.name = 's1'; ['', '1', '2', '9'].forEach((v) => s1.appendChild(option(v))); s1.value = '';
  const s2 = makeEl('select'); s2.name = 's2'; ['', '1', '2', '9'].forEach((v) => s2.appendChild(option(v))); s2.value = '9';
  const env = boot([s1, s2], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['s1', 's2'], choicesHide: ['9'],
              choicesAll: ['1', '2', '9'], blockSave: 'hard' }],
  });
  check('multi-field: field 1 filtered', selectValues(s1).join(',') === ',1,2');
  check('multi-field: field 2 filtered (own stale 9 kept, marked, still submittable)',
    selectValues(s2).join(',') === ',1,2,9' && s2.children.find((o) => o.value === '9').disabled === false
    && s2.children.find((o) => o.value === '9').getAttribute('data-uv-stale') === '1');
  check('multi-field: only the stale field flags', s1.getAttribute('aria-invalid') === null
    && s2.getAttribute('aria-invalid') === 'true');
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('multi-field: the stale field blocks the shared save', ev._prevented === true);
}

// ---- 11) checkbox show-list on REDCap 17.x option markup --------------------
{
  const pilot = makeEl('input'); pilot.name = 'pilot'; pilot.value = '1';
  const reach = ['1', '2', '9'].map((v) => r17chk('reach', v));
  const flat = reach.reduce((a, o) => a.concat([o.hidden, o.visible]), []);
  boot([pilot, ...flat], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['reach'], choicesShow: ['1', '2'],
              choicesAll: ['1', '2', '9'], when: "[pilot]='1'", blockSave: 'hard' }],
  });
  check('R17 checkbox show-list: whitelisted 1,2 visible', reach[0].rowShown() && reach[1].rowShown());
  check('R17 checkbox show-list: complement 9 hidden', !reach[2].rowShown());
}

// ---- 12) readonly anchor: message shown, save NEVER trapped -----------------
{
  const legacy = makeEl('input'); legacy.name = 'legacy'; legacy.value = '0';
  const method = makeEl('select'); method.name = 'method'; method.readOnly = true;
  ['', '2', '9'].forEach((v) => method.appendChild(option(v)));
  method.value = '9';
  const env = boot([method, legacy], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['method'], choicesHide: ['9'],
              choicesAll: ['2', '9'], when: "[legacy]='0'", blockSave: 'hard' }],
  });
  const msg = rMsg(env, 'method');
  check('readonly: stale message still shown', /no longer available/.test(msg.innerHTML));
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('readonly: save never trapped (UX-003 exemption)', ev._prevented === false);
}

// ---- 13) fixture: the hidden-set contract shared with tests/hook_php.php -----
{
  const fx = JSON.parse(fs.readFileSync(path.join(__dirname, 'choices_fixture.json'), 'utf8'));
  check('fixture loads', Array.isArray(fx.cases) && fx.cases.length > 0);
  for (const c of fx.cases) {
    const sel = makeEl('select'); sel.name = 'pick';
    sel.appendChild(option(''));
    c.all.forEach((v) => sel.appendChild(option(v)));
    sel.value = '';
    const rule = { type: 'choices', fields: ['pick'], choicesAll: c.all.slice() };
    if (c.show) rule.choicesShow = c.show.slice(); else rule.choicesHide = c.hide.slice();
    boot([sel], { singleFields: [], pooledFields: [], rules: [rule] });
    const visible = selectValues(sel).filter((v) => v !== '');
    const expected = c.all.filter((v) => c.hidden.indexOf(v) === -1);
    check('fixture "' + c.name + '": visible = all minus hidden, in order',
      visible.join(',') === expected.join(','));
  }
}

// ---- 14) checkbox REF gate + checkbox target stale (LIVE-FOUND, REDCap 17) --
// The filter on `reach` is gated on a CHECKBOX ref [pilot(1)]='1'. Before the
// fix the engine read the hidden mirror's .checked (always false on 17.x) so the
// gate never fired live (pid 149). Now it reads the mirror VALUE / visible box.
// Also verifies a checked-but-hidden checkbox code is detected as stale.
{
  const pilot = r17chk('pilot', '1');
  const reach = ['1', '2', '9'].map((v) => r17chk('reach', v));
  const flat = [pilot.hidden, pilot.visible].concat(
    reach.reduce((a, o) => a.concat([o.hidden, o.visible]), []));
  const env = boot(flat, {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['reach'], choicesShow: ['1', '2'],
              choicesAll: ['1', '2', '9'], when: "[pilot(1)]='1'", blockSave: 'hard',
              message: 'Only Radio and TV during the pilot.' }],
  });
  check('checkbox-ref gate off: all reach rows shown',
    reach[0].rowShown() && reach[1].rowShown() && reach[2].rowShown());
  pilot.set(true);   // tick the VISIBLE pilot box -> gate must read it as checked
  check('checkbox-ref gate reads a checked box live -> filter activates', !reach[2].rowShown());
  check('checkbox-ref gate: whitelisted rows still shown', reach[0].rowShown() && reach[1].rowShown());
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('gate active, nothing stale: save allowed', ev._prevented === false);
  reach[2].set(true);   // check a HIDDEN code -> stale
  check('checked hidden checkbox code stays VISIBLE (never hidden)', reach[2].rowShown());
  const anyMsg = env.allEls.find((e) => e.id && /^uvalidate-msg-/.test(e.id) && /Only Radio and TV/.test(e.innerHTML));
  check('checked hidden checkbox: custom stale message shown', !!anyMsg);
  ev = submitEv(); env.doc.fire('submit', ev);
  check('checked hidden checkbox: hard block traps save', ev._prevented === true);
  reach[2].set(false);
  check('uncheck stale code: row hidden again', !reach[2].rowShown());
  ev = submitEv(); env.doc.fire('submit', ev);
  check('uncheck stale code: save allowed', ev._prevented === false);
}

// Extended unresolved selectors restore choices and never activate the fallback.
{
  const sel=makeEl('select');sel.name='pick';sel.value='';
  ['', '1', '9'].forEach(v=>sel.appendChild(option(v)));
  const key=makeEl('input');key.name='key';key.value='A';
  const tree=['temporal',['cmp','=', ['guard',[['key','A']],['lit','1']],['lit','1']]];
  const env=boot([sel,key],{rules:[{type:'choices',fields:['pick'],branches:[
    {when:"[key]='A'",whenAst:tree,choicesHide:['9'],choicesAll:['1','9'],blockSave:'hard'},
    {when:null,choicesHide:['1'],choicesAll:['1','9'],blockSave:'hard'}]}]});
  check('extended known gate really filters',selectValues(sel).join(',')===',1');
  key.value='B';key.fire('change');
  check('extended unknown gate restores all choices',selectValues(sel).join(',')===',1,9');
  const ev=submitEv();env.doc.fire('submit',ev);
  check('extended unknown choices never block',!ev._prevented);
}

// Dropdown mirrors, optgroups and autocomplete must use the same coded answer.
{
  const mirror = makeEl('input'); mirror.type = 'hidden'; mirror.name = 'site'; mirror.value = '';
  const site = makeEl('select'); site.name = 'site'; site.value = '1BAM';
  site.appendChild(option(''));
  const group = makeEl('optgroup'); site.appendChild(group);
  ['1BAM', '2ADI', '7KET'].forEach(code => group.appendChild(option(code)));
  group.children[2].disabled = true; // another REDCap feature owns this restriction
  const region = makeEl('select'); region.name = 'region'; region.value = '1';
  const env = boot([mirror, site, region], { rules: [{type:'choices', fields:['site'], branches:[
    {when:"[region]='1'", choicesShow:['1BAM'], choicesAll:['1BAM','2ADI','7KET'], blockSave:'hard'},
    {when:"[region]='2'", choicesShow:['2ADI'], choicesAll:['1BAM','2ADI','7KET'], blockSave:'hard'}
  ]}] });
  check('dropdown: prefer select over preceding hidden mirror', site.getAttribute('data-qrid-bound-cf') === '1' && !mirror.getAttribute('data-qrid-bound-cf'));
  check('dropdown: grouped options are filtered', selectValues(group).join(',') === '1BAM');
  region.value='2'; region.fire('change');
  check('dropdown: stale grouped selection is retained', site.value === '1BAM' && selectValues(group).join(',') === '1BAM,2ADI');
  check('dropdown: stale answer read from select, not blank mirror', site.getAttribute('aria-invalid') === 'true');
  let ev=submitEv(); env.doc.fire('submit',ev);
  check('dropdown: stale grouped choice blocks save',ev._prevented);
  site.value='2ADI'; site.fire('change');
  check('dropdown: repick removes stale grouped option',selectValues(group).join(',')==='2ADI');
  region.value=''; region.fire('change');
  check('dropdown: original optgroup order restored',selectValues(group).join(',')==='1BAM,2ADI,7KET');
  check('dropdown: preexisting disabled option stays disabled',group.children[2].disabled);
}
{
  const site=makeEl('select'); site.name='site'; site.value='1BAM';
  ['', '1BAM','2ADI','7KET'].forEach(code=>{ const o=option(code);o.text=code+' Site';site.appendChild(o); });
  const ac=makeEl('input');ac.id='rc-ac-input_site';ac.value='1BAM Site';
  const region=makeEl('select');region.name='region';region.value='1';
  let closeCount=0;
  function jq(el){ return {
    on(events, fn){ events.split(' ').forEach(event=>{const name=event.split('.')[0];(el._jqHandlers||(el._jqHandlers={}))[name]=(el._jqHandlers[name]||[]).concat(fn);});return this; },
    autocomplete(method){if(method==='close')closeCount++;return this;}
  }; }
  jq.fn={on:true,autocomplete:true};
  function trigger(el,name,ui){(el._jqHandlers && el._jqHandlers[name] || []).forEach(fn=>fn({},ui));}
  const env=boot([site,ac,region],{rules:[{type:'choices',fields:['site'],branches:[
    {when:"[region]='1'",choicesShow:['1BAM'],choicesAll:['1BAM','2ADI','7KET'],blockSave:'hard'},
    {when:"[region]='2'",choicesShow:['2ADI'],choicesAll:['1BAM','2ADI','7KET'],blockSave:'hard'}
  ]}]},win=>{win.jQuery=jq;});
  const response={content:[{value:'1BAM',label:'First'},{value:'2ADI',label:'Second'},{value:'7KET Site',label:'7KET Site'}]};
  trigger(ac,'autocompleteresponse',response);
  check('autocomplete: cached suggestions filtered by codes and labels',response.content.length===1 && response.content[0].value==='1BAM');
  region.value='2';trigger(region,'change'); // deliberately no native event
  check('autocomplete: jQuery-only region changes switch branch',selectValues(site).join(',')===',1BAM,2ADI');
  check('autocomplete: old open menu closes after filter change',closeCount>=2);
  const stale={content:[{option:{value:'1BAM'},label:'First'},{option:{value:'2ADI'},label:'Second'}]};
  trigger(ac,'autocompleteresponse',stale);
  check('autocomplete: stale current option is not offered as a fresh suggestion',stale.content.length===1 && stale.content[0].option.value==='2ADI');
  check('autocomplete: invalid state is exposed on the visible textbox',ac.getAttribute('aria-invalid')==='true');
  check('autocomplete: textbox has status relationship',/uvalidate-msg-site-ch/.test(ac.getAttribute('aria-describedby')));
  check('autocomplete: filtering does not overwrite typed/saved text',ac.value==='1BAM Site' && site.value==='1BAM');
  site.value='2ADI';trigger(site,'change');
  check('autocomplete: valid selection clears visible invalid state',ac.getAttribute('aria-invalid')===null);
  let ev=submitEv();env.doc.fire('submit',ev);
  check('autocomplete: valid selection releases the save',!ev._prevented);
}

// Full region/site configuration supplied by the user, on a dropdown.
{
  const fixture=JSON.parse(fs.readFileSync(path.join(__dirname,'choices_region_fixture.json'),'utf8'));
  const all=fixture.regions.flat();
  const site=makeEl('select');site.name='site';site.value='';
  ['',...all].forEach(c=>site.appendChild(option(c)));
  const region=makeEl('select');region.name='region';region.value='';
  const branches=fixture.branches.map(b=>({when:b.when,choicesShow:b.show,choicesAll:all,blockSave:b.blockSave}));
  boot([site,region],{rules:[{type:'choices',fields:['site'],branches}]});
  fixture.regions.forEach((codes,i)=>{
    region.value=String(i+1);region.fire('change');
    check('site dropdown region '+(i+1)+' exactly matches authored codes',selectValues(site).join(',')===['',...codes].join(','));
  });
  region.value='';region.fire('change');
  check('site dropdown no active region restores original code order',selectValues(site).join(',')===['',...all].join(','));
}

// ---- 15) adversarial review 2026-09-20 --------------------------------------
// (a) REDCap 17 checkbox: the message must not live inside an option row the
//     filter can hide, and the verdict must reach the VISIBLE boxes.
{
  const pilot = makeEl('input'); pilot.name = 'pilot'; pilot.value = '0';
  const opts = ['1', '2', '9'].map((code) => r17chk('reach', code));
  const env = boot([pilot, ...opts.flatMap((o) => [o.hidden, o.visible])], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['reach'], choicesHide: ['1'], choicesAll: ['1', '2', '9'],
              when: "[pilot]='1'", blockSave: 'hard', message: 'Channel one is closed.' }],
  });
  opts[2].set(true);                       // an allowed code, so the field has an answer
  pilot.value = '1'; pilot.fire('change'); // code 1 (the FIRST row, the anchor's row) is now hidden
  check('first option row is hidden by the filter', opts[0].rowShown() === false);
  const msg = env.allEls.find((e) => e.id && /^uvalidate-msg-/.test(e.id) && /-ch$/.test(e.id));
  check('checkbox message region is not inside the hidden option row', !!msg && msg.parentNode !== opts[0].hidden.parentNode);
  pilot.value = '0'; pilot.fire('change');
  opts[0].set(true);
  pilot.value = '1'; pilot.fire('change'); // code 1 is checked AND hidden: stale
  check('stale checkbox message is on screen', /Channel one is closed/.test(msg.innerHTML) && msg.style.cssText.indexOf('display:block') >= 0
    && msg.parentNode.style.display !== 'none');
  check('stale verdict reaches the visible boxes', opts[0].visible.getAttribute('aria-invalid') === 'true');
  check('visible boxes are tied to the message region', (opts[0].visible.getAttribute('aria-describedby') || '').indexOf(msg.id) >= 0);
  opts[0].set(false);
  check('released verdict leaves the visible boxes', opts[0].visible.getAttribute('aria-invalid') === null);
}
// (b) the save guard asks for a fresh verdict: a controlling field changed with
//     NO DOM event must neither leave a stale block nor let a stale answer pass.
{
  const legacy = makeEl('input'); legacy.name = 'legacy'; legacy.value = '1';
  const method = makeEl('select'); method.name = 'method'; method.value = '9';
  ['', '1', '2', '9'].forEach((v) => method.appendChild(option(v)));
  const env = boot([legacy, method], { singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['method'], choicesHide: ['9'], choicesAll: ['1', '2', '9'],
              when: "[legacy]<>'1'", blockSave: 'hard' }] });
  let ev = submitEv(); env.doc.fire('submit', ev);
  check('guard: nothing stale, save allowed', ev._prevented === false);
  legacy.value = '0';                      // no event fired
  ev = submitEv(); env.doc.fire('submit', ev);
  check('guard: event-less controller change is judged at submit', ev._prevented === true);
  legacy.value = '1';                      // and back, again silently
  ev = submitEv(); env.doc.fire('submit', ev);
  check('guard: event-less release is honoured at submit', ev._prevented === false);
}
// (c) @READONLY radios: the mirror input stays enabled, the options do not.
{
  const country = makeEl('input'); country.name = 'country'; country.value = '1';
  const mirror = makeEl('input'); mirror.name = 'site'; mirror.type = 'text'; mirror.value = '201';
  const radios = ['101', '201'].map((v) => { const r = makeEl('input'); r.name = 'site___radio'; r.type = 'radio'; r.value = v; r.disabled = true; return r; });
  const env = boot([country, mirror, ...radios], { singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['site'], choicesShow: ['101'], choicesAll: ['101', '201'],
              when: "[country]='1'", blockSave: 'hard' }] });
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('read-only radio options never trap the save', ev._prevented === false);
  check('read-only radio still shows its stale message', env.allEls.some((e) => /no longer available/.test(e.innerHTML || '')));
}
// (d) one change, one check: N managed codes must not mean N re-evaluations.
{
  const region = makeEl('select'); region.name = 'region'; region.value = '1';
  const site = makeEl('select'); site.name = 'site'; site.value = '';
  const all = []; for (let i = 0; i < 400; i++) all.push('c' + i);
  [''].concat(all).forEach((v) => site.appendChild(option(v)));
  let inserts = 0, removes = 0;
  const ins = site.insertBefore, rem = site.removeChild;
  site.insertBefore = function (a, b) { inserts++; return ins.call(this, a, b); };
  site.removeChild = function (a) { removes++; return rem.call(this, a); };
  const branches = [1, 2, 3, 4].map((k) => ({ when: "[region]='" + k + "'", choicesShow: all.filter((c, i) => i % 4 === k - 1), blockSave: 'hard' }));
  boot([region, site], { singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['site'], choicesAll: all, branches }] });
  check('rule-level choicesAll reaches every branch', selectValues(site).length === 101);
  inserts = 0; removes = 0;
  region.value = '2'; region.fire('change');
  check('one controller change moves each option at most once', inserts === 100 && removes === 100);
  check('cascade result is exact and ordered', selectValues(site).join(',') === [''].concat(all.filter((c, i) => i % 4 === 1)).join(','));
  region.value = ''; region.fire('change');
  check('whole list restored in original order', selectValues(site).join(',') === [''].concat(all).join(','));
}
// (e) autocomplete: the widget's own code beats an ambiguous label.
{
  const site = makeEl('select'); site.name = 'site'; site.value = '';
  [['', ''], ['1GH', 'General Hospital'], ['2GH', 'General Hospital']].forEach(([code, text]) => { const o = option(code); o.text = text; site.appendChild(o); });
  const ac = makeEl('input'); ac.id = 'rc-ac-input_site'; ac.value = '';
  const region = makeEl('select'); region.name = 'region'; region.value = '1';
  function jq(el) { return {
    on(events, fn) { events.split(' ').forEach((event) => { const name = event.split('.')[0]; (el._jqHandlers || (el._jqHandlers = {}))[name] = (el._jqHandlers[name] || []).concat(fn); }); return this; },
    autocomplete() { return this; } }; }
  jq.fn = { on: true, autocomplete: true };
  boot([site, ac, region], { rules: [{ type: 'choices', fields: ['site'], choicesAll: ['1GH', '2GH'], branches: [
    { when: "[region]='1'", choicesShow: ['1GH'], blockSave: 'hard' },
    { when: "[region]='2'", choicesShow: ['2GH'], blockSave: 'hard' }] }] }, (win) => { win.jQuery = jq; });
  const ui = { content: [{ label: 'General Hospital', value: 'General Hospital', code: '1GH' }, { label: 'General Hospital', value: 'General Hospital', code: '2GH' }] };
  (ac._jqHandlers.autocompleteresponse || []).forEach((fn) => fn({}, ui));
  check('autocomplete keeps the permitted same-label option by its code', ui.content.length === 1 && ui.content[0].code === '1GH');
}

// A value with a long run of spaces is read in linear time (the trim used to
// retry its end-anchored pattern from every space).
{
  const method = makeEl('select'); method.name = 'method';
  ['', '1', '2', '9'].forEach((v) => method.appendChild(option(v)));
  method.value = '9';
  const env = boot([method], { singleFields: [], pooledFields: [], rules: [{ type: 'choices', fields: ['method'], choicesHide: ['9'], choicesAll: ['1', '2', '9'] }] });
  // One value with 50,000 spaces is timed against 100 values with 500, the
  // same characters in all: a trim that retried from every space would take
  // about 100 times as long for the long one. The best of three runs of each
  // is taken, so a busy machine slows both alike.
  function best(fn){
    let low = Infinity;
    for(let k = 0; k < 3; k++){ const t0 = process.hrtime.bigint(); fn(); low = Math.min(low, Number(process.hrtime.bigint() - t0) / 1e6); }
    return low;
  }
  const longValue = '9' + ' '.repeat(50000) + '9', shortValue = '9' + ' '.repeat(500) + '9';
  const tLong = best(() => { method.value = longValue; env.NS.validators.method.test(); });
  const tShort = best(() => { method.value = shortValue; for(let k = 0; k < 100; k++) env.NS.validators.method.test(); });
  check('50,000 spaces in a choice value cost no more than ten times 100 values of 500 (took ' + tLong.toFixed(1)
        + ' ms against ' + tShort.toFixed(1) + ' ms)', tLong < 10 * tShort + 20);
}

// ---- enhanced survey choices (CHO-ENH) and display kept (CHO-4) -------------
// REDCap's survey option "Enhanced radio buttons and checkboxes" draws each
// choice again as <div class="enhancedchoice"><label comps="field,code,1"
// for="opt-field_1">, hides the original rows inline, and the respondent
// clicks the button. A filtered choice must hide its button, and showing it
// again must not bring the original rows back beside the buttons.
function enhancedButton(field, code, attrs) {
  const box = makeEl('div'); box.className = 'enhancedchoice';
  const wrap = makeEl('div'); wrap.className = 'enhancedchoice_wrapper';
  const lab = makeEl('label');
  for (const k in attrs) lab.setAttribute(k, attrs[k]);
  box.appendChild(lab); wrap.appendChild(box);
  return { box, lab, shown: () => box.style.display !== 'none' };
}
function withButtons(labels) {
  return (win, doc) => {
    doc.querySelectorAll = (sel) => (sel === '.enhancedchoice label' ? labels() : []);
  };
}
{
  const country = makeEl('select'); country.name = 'country'; country.value = '1';
  const mirror = makeEl('input'); mirror.name = 'region'; mirror.type = 'text'; mirror.value = '';
  const codes = ['101', '102', '201', '202'];
  const radios = codes.map((v) => {
    const r = makeEl('input'); r.name = 'region___radio'; r.type = 'radio'; r.value = v; r.id = 'opt-region_' + v; return r;
  });
  const buttons = {};
  for (const v of codes) buttons[v] = enhancedButton('region', v, { comps: 'region,code,' + v, for: 'opt-region_' + v });
  // A button of another field with the same code is never touched.
  const other = enhancedButton('district', '201', { comps: 'district,code,201', for: 'opt-district_201' });
  const labels = () => codes.map((v) => buttons[v].lab).concat([other.lab]);
  const env = boot([country, mirror, ...radios], {
    singleFields: [], pooledFields: [], context: 'survey',
    rules: [{ type: 'choices', fields: ['region'], when: "[country]='1'", choicesShow: ['101', '102'],
              choicesAll: codes, blockSave: 'off' }],
  }, (win, doc) => {
    withButtons(labels)(win, doc);
    for (const r of radios) r.parentNode.style.display = 'none';   // REDCap hides the original rows
  });
  const shownButtons = () => codes.filter((v) => buttons[v].shown()).join(',');
  check('enhanced: a filtered choice hides its button', shownButtons() === '101,102');
  check('enhanced: another field\'s button with the same code is left alone', other.shown());
  check('enhanced: the original rows stay hidden', radios.every((r) => r.parentNode.style.display === 'none'));
  country.value = '2'; country.fire('change');
  check('enhanced: no filter, every button back', shownButtons() === '101,102,201,202');
  check('enhanced: the original rows do not come back beside the buttons',
    radios.every((r) => r.parentNode.style.display === 'none'));
  mirror.value = '201'; radios[2].checked = true; radios[2].fire('click');
  country.value = '1'; country.fire('change');
  check('enhanced: a selected hidden choice keeps its button', shownButtons() === '101,102,201');
  void env;
}
{
  // Checkbox buttons named only by "for", and a button built after the bind.
  const pilot = makeEl('input'); pilot.name = 'pilot'; pilot.value = '1';
  const rows = ['1', '2', '9'].map((c) => r17chk('reach', c));
  const buttons = {};
  for (const r of rows) buttons[r.code] = enhancedButton('reach', r.code, { for: 'id-__chk__reach_RC_' + r.code });
  let built = ['1', '2'];
  const labels = () => built.map((c) => buttons[c].lab);
  const els = [pilot];
  for (const r of rows) els.push(r.hidden, r.visible);
  const env = boot(els, {
    singleFields: [], pooledFields: [], context: 'survey',
    rules: [{ type: 'choices', fields: ['reach'], when: "[pilot]='1'", choicesHide: ['2', '9'],
              choicesAll: ['1', '2', '9'], blockSave: 'off' }],
  }, withButtons(labels));
  check('enhanced checkbox: a button named by "for" hides', !buttons['2'].shown() && buttons['1'].shown());
  built = ['1', '2', '9'];
  pilot.value = '0'; pilot.fire('change');
  pilot.value = '1'; pilot.fire('change');
  check('enhanced checkbox: a button built after the bind is filtered at the next draw', !buttons['9'].shown());
  void env;
}
{
  // CHO-4 on a plain form: a row something else hid stays hidden after the
  // filter shows its choices again.
  const country = makeEl('select'); country.name = 'country'; country.value = '1';
  const mirror = makeEl('input'); mirror.name = 'site'; mirror.type = 'text'; mirror.value = '';
  const radios = ['1', '2', '3'].map((v) => {
    const r = makeEl('input'); r.name = 'site___radio'; r.type = 'radio'; r.value = v; return r;
  });
  boot([country, mirror, ...radios], {
    singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['site'], when: "[country]='1'", choicesHide: ['2', '3'],
              choicesAll: ['1', '2', '3'], blockSave: 'off' }],
  }, () => { radios[2].parentNode.style.display = 'none'; });
  country.value = '2'; country.fire('change');
  check('CHO-4: a row the filter hid comes back', radios[1].parentNode.style.display !== 'none');
  check('CHO-4: a row hidden by something else stays hidden', radios[2].parentNode.style.display === 'none');
}

// ---- CHO-1: one controller change walks a radio's options once, not once per code
{
  const walkedFor = (count) => {
    const codes = [];
    for (let i = 1; i <= count; i++) codes.push(String(i));
    const country = makeEl('select'); country.name = 'country';
    const mirror = makeEl('input'); mirror.name = 'site'; mirror.type = 'text';
    const radios = codes.map((v) => {
      const r = makeEl('input'); r.name = 'site___radio'; r.type = 'radio'; r.value = v; return r;
    });
    let walked = 0, counting = false;
    const env = boot([country, mirror, ...radios], {
      singleFields: [], pooledFields: [],
      rules: [{ type: 'choices', fields: ['site'], when: "[country]='1'", choicesShow: codes.slice(0, count / 2),
                choicesAll: codes, blockSave: 'hard' }],
    }, (w, d) => {
      const gebn = d.getElementsByName.bind(d);
      d.getElementsByName = (nm) => { const r = gebn(nm); if (counting) walked += r.length; return r; };
    });
    counting = true;
    country.value = '1'; country.fire('change');
    counting = false;
    // A row is written only when its display changes: a second change that
    // keeps the last row hidden writes nothing to it.
    const row = radios[count - 1].parentNode;
    let writes = 0, disp = row.style.display;
    row.style = { get display() { return disp; }, set display(v) { writes++; disp = v; } };
    country.fire('change');
    return { walked, writes, disp, hidden: radios.filter((r) => r.parentNode.style.display === 'none').length };
  };
  const small = walkedFor(50), big = walkedFor(400);
  check('CHO-1: the filter still hides half of 400 radio options', big.hidden === 200 && small.hidden === 25);
  check('CHO-1: 8 times the options cost at most 16 times the element visits (got '
    + small.walked + ' -> ' + big.walked + ')', big.walked <= small.walked * 16);
  check('CHO-1: a row already hidden is not written again (got ' + big.writes + ' writes)',
    big.writes === 0 && big.disp === 'none');
}

// ---- CHO-5: options replaced by new nodes are never shown twice ---------------
{
  const mk = (v, t) => { const o = option(v); o.text = t; return o; };
  const pick = makeEl('select'); pick.name = 'pick';
  ['', '1', '2', '3'].forEach((v) => pick.appendChild(mk(v, v ? 'Label ' + v : '')));
  pick.value = '';
  const g = makeEl('input'); g.name = 'g'; g.value = '1';
  const env = boot([pick, g], { singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['pick'], choicesHide: ['1'], choicesAll: ['1', '2', '3'],
              when: "[g]='1'", blockSave: 'hard' }] });
  check('CHO-5: the filter hides 1 before the rebuild', selectValues(pick).join(',') === ',2,3');
  // A script replaces every option with new nodes, the hidden one included.
  pick.children.slice().forEach((o) => pick.removeChild(o));
  ['', '1', '2', '3'].forEach((v) => pick.appendChild(mk(v, v ? 'New ' + v : '')));
  pick.fire('change');
  check('CHO-5: no choice shows twice after the rebuild (got ' + selectValues(pick).join(',') + ')',
    selectValues(pick).join(',') === ',2,3');
  g.value = '0'; g.fire('change');
  check('CHO-5: the whole list once when no filter applies (got ' + selectValues(pick).join(',') + ')',
    selectValues(pick).join(',') === ',1,2,3');
  check('CHO-5: only the new labels', pick.children.map((o) => o.text).join('/') === '/New 1/New 2/New 3');
  const parking = env.allEls.filter((e) => e.getAttribute && e.getAttribute('data-uv-parking') === 'pick');
  check('CHO-5: the old nodes left the parking select', parking.every((p) => p.children.length === 0));
  g.value = '1'; g.fire('change');
  check('CHO-5: the filter hides the new node', selectValues(pick).join(',') === ',2,3');
  g.value = '0'; g.fire('change');
  check('CHO-5: and puts it back in its place', selectValues(pick).join(',') === ',1,2,3');
}

// ---- CHO-9: "Cannot save yet" focuses an option a person can reach -----------
{
  const country = makeEl('input'); country.name = 'country'; country.value = '2';
  const mirror = makeEl('input'); mirror.name = 'site'; mirror.type = 'text'; mirror.value = '201';
  const radios = ['101', '201'].map((v) => {
    const r = makeEl('input'); r.name = 'site___radio'; r.type = 'radio'; r.value = v; return r;
  });
  radios[1].checked = true;
  const env = boot([country, mirror, ...radios], { singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['site'], when: "[country]='1'", choicesShow: ['101'],
              choicesAll: ['101', '201'], blockSave: 'hard' }] });
  country.value = '1'; country.fire('change');
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('CHO-9: a stale radio blocks the save', ev._prevented === true);
  check('CHO-9: the focus goes to the checked radio, not the hidden mirror',
    radios[1]._focused === true && !mirror._focused);
}
{
  const pilot = makeEl('input'); pilot.name = 'pilot'; pilot.value = '1';
  const reach = ['1', '2', '9'].map((v) => r17chk('reach', v));
  reach[2].visible.checked = true; reach[2].hidden.value = '9';
  const flat = reach.reduce((a, o) => a.concat([o.hidden, o.visible]), []);
  const env = boot([pilot, ...flat], { singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['reach'], choicesHide: ['9'], choicesAll: ['1', '2', '9'],
              when: "[pilot]='1'", blockSave: 'hard' }] });
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('CHO-9: a stale REDCap 17 checkbox blocks the save', ev._prevented === true);
  check('CHO-9: the focus goes to its visible box',
    reach[2].visible._focused === true && !flat.some((e) => e.type === 'hidden' && e._focused));
}
{
  // Every mode's guard shares the target: a blank required radio focuses the
  // first option on show, skipping one the choices filter hides.
  const country = makeEl('input'); country.name = 'country'; country.value = '1';
  const mirror = makeEl('input'); mirror.name = 'site'; mirror.type = 'text'; mirror.value = '';
  const r1 = makeEl('input'); r1.name = 'site___radio'; r1.type = 'radio'; r1.value = '201';
  const r2 = makeEl('input'); r2.name = 'site___radio'; r2.type = 'radio'; r2.value = '101';
  const env = boot([country, mirror, r1, r2], { singleFields: [], pooledFields: [],
    rules: [
      { type: 'choices', fields: ['site'], choicesShow: ['101'], choicesAll: ['101', '201'],
        when: "[country]='1'", blockSave: 'hard' },
      { type: 'required', fields: ['site'], blockSave: 'hard' },
    ] });
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('CHO-9: a blank required radio blocks the save', ev._prevented === true);
  check('CHO-9: the focus skips the hidden option and lands on the one on show',
    r2._focused === true && !r1._focused && !mirror._focused);
}

// ---- CHO-10: set-up errors name no mode, and sit under a dropdown ------------
{
  // The select and the element after it (where REDCap's autocomplete puts
  // its companion) share one cell.
  const dd = makeEl('select'); dd.name = 'dd'; dd.groupKey = 'cell:dd';
  ['', '1', '2'].forEach((v) => dd.appendChild(option(v)));
  const after = makeEl('span'); after.id = 'rc-ac-companion'; after.groupKey = 'cell:dd';
  const env = boot([dd, after], { singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['dd'], choicesShow: ['1'] }] });
  const cell = env.holders.dd;
  const cfg = env.allEls.find((e) => e.id === 'uvalidate-msg-dd-cfg');
  check('CHO-10: a dropdown set-up error sits in the field\'s cell', !!cfg && cfg.parentNode === cell);
  check('CHO-10: the select keeps the element after it next to it',
    cell.children.indexOf(after) === cell.children.indexOf(dd) + 1 && cell.children.indexOf(cfg) > cell.children.indexOf(after));
  check('CHO-10: the label names no mode', !!cfg && /^&#9888; Validator configuration error: /.test(cfg.innerHTML)
    && !/ID-check/.test(cfg.innerHTML));
  check('CHO-10: no page-level notice for it', !env.allEls.some((e) => e.id === 'uvalidate-config-errors'));
  check('CHO-10: the select is described by the region', /uvalidate-msg-dd-cfg/.test(dd.getAttribute('aria-describedby') || ''));
}

// ---- review of 2026-11-13 (its own CHO-1 to CHO-11) --------------------------
// REDCap's autocomplete dropdown, as REDCap builds it (enableDropdownAutocomplete):
// a jQuery UI autocomplete on the text box rc-ac-input_<field>, whose source
// is a list of {value: label, code: code} made ONCE from the options the
// select holds at that moment. The same array serves REDCap's blur handler,
// which turns typed text into a code (the select takes it and fires change),
// and blanks the box and the select when the text matches no item. jQuery UI
// filters whatever array the source option names when it is asked.
// separateList models a build whose blur handler reads a copy of the list.
function redcapAutocomplete(select, ac, opts) {
  opts = opts || {};
  const w = { built: false, list: null, source: null, closes: 0 };
  const fireBoth = (el, name) => {
    (el._jqHandlers && el._jqHandlers[name] || []).forEach((fn) => fn.call(el, {}));
    el.fire(name);
  };
  w.jq = function (el) {
    return {
      on(events, fn) {
        events.split(' ').forEach((event) => {
          const name = event.split('.')[0];
          (el._jqHandlers || (el._jqHandlers = {}))[name] = (el._jqHandlers[name] || []).concat(fn);
        });
        return this;
      },
      autocomplete(method, key, value) {
        if (el !== ac || !w.built) throw new Error('cannot call methods on autocomplete prior to initialization');
        if (method === 'close') { w.closes++; return this; }
        if (method === 'option' && key === 'source') {
          if (arguments.length < 3) return w.source;
          w.source = value;
          return this;
        }
        return this;
      },
    };
  };
  w.jq.fn = { on: true, autocomplete: true };
  w.build = () => {
    const list = [];
    const visit = (parent) => parent.children.forEach((o) => {
      if (o.tagName === 'OPTGROUP') { visit(o); return; }
      if (o.value !== '') list.push({ value: o.text, code: o.value });
    });
    visit(select);
    w.list = opts.separateList ? list.slice() : list;
    w.source = list;
    w.built = true;
  };
  // the codes the open menu offers for the typed text, after every listener
  // of autocompleteresponse had its say
  w.offers = (term) => {
    const ui = { content: w.source.filter((i) => i.value.toLowerCase().indexOf(term.toLowerCase()) >= 0)
      .map((i) => Object.assign({}, i, { label: i.value })) };
    (ac._jqHandlers && ac._jqHandlers.autocompleteresponse || []).forEach((fn) => fn({}, ui));
    return ui.content.map((i) => i.code).join(',');
  };
  // text typed in full, then Tab: REDCap's blur handler
  w.typeAndLeave = (text) => {
    ac.value = text;
    const hit = w.list.find((i) => i.value === text);
    if (hit) {
      const there = select.children.some((o) => o.value === hit.code || (o.children || []).some((c) => c.value === hit.code));
      // a select set to a code it has no option for holds nothing
      select.value = there ? hit.code : '';
      select.selectedIndex = there ? 1 : -1;
    } else { ac.value = ''; select.value = ''; select.selectedIndex = 0; }
    fireBoth(select, 'change');
    fireBoth(ac, 'change');
  };
  w.fireBoth = fireBoth;
  return w;
}
function acFixture(value, opts) {
  const site = makeEl('select'); site.name = 'site'; site.value = value;
  ['', '1BAM', '2ADI', '7KET'].forEach((code) => { const o = option(code); o.text = code === '' ? '' : code + ' Site'; site.appendChild(o); });
  const ac = makeEl('input'); ac.id = 'rc-ac-input_site'; ac.type = 'text'; ac.value = value ? value + ' Site' : '';
  const region = makeEl('select'); region.name = 'region'; region.value = '1';
  const widget = redcapAutocomplete(site, ac, opts);
  const rules = [{ type: 'choices', fields: ['site'], branches: [
    { when: "[region]='1'", choicesShow: ['1BAM'], choicesAll: ['1BAM', '2ADI', '7KET'], blockSave: 'hard' },
    { when: "[region]='2'", choicesShow: ['2ADI'], choicesAll: ['1BAM', '2ADI', '7KET'], blockSave: 'hard' },
  ] }];
  const setRegion = (v) => { region.value = v; widget.fireBoth(region, 'change'); };
  return { site, ac, region, widget, rules, setRegion, codes: () => widget.source.map((i) => i.code).join(',') };
}
// CHO-1: the widget is built AFTER the engine hid options, so its list holds
// only what was on show then. A choice the rule releases later must reach it.
{
  const f = acFixture('');
  boot([f.site, f.ac, f.region], { rules: f.rules }, (win) => { win.jQuery = f.widget.jq; });
  check('R1113 CHO-1: the engine hid the other regions before the widget was built', selectValues(f.site).join(',') === ',1BAM');
  f.widget.build();
  const list = f.widget.source;
  check('R1113 CHO-1: REDCap built its list from what was on show', f.codes() === '1BAM');
  f.setRegion('2');
  check('R1113 CHO-1: the select follows the new region', selectValues(f.site).join(',') === ',2ADI');
  check('R1113 CHO-1: the widget list follows it (got ' + f.codes() + ')', f.codes() === '2ADI');
  check('R1113 CHO-1: the list is REDCap\'s own array, refilled in place', f.widget.source === list && f.widget.list === list);
  check('R1113 CHO-1: the released choice is offered when typed', f.widget.offers('adi') === '2ADI');
  check('R1113 CHO-1: a new item has REDCap\'s shape', JSON.stringify(list[0]) === JSON.stringify({ value: '2ADI Site', code: '2ADI' }));
  f.widget.typeAndLeave('2ADI Site');
  check('R1113 CHO-1: the released choice typed in full is taken', f.site.value === '2ADI' && f.ac.value === '2ADI Site');
  f.setRegion('');
  check('R1113 CHO-1: no region: the list holds every choice in its order', f.codes() === '1BAM,2ADI,7KET');
  f.setRegion('1');
  check('R1113 CHO-1: a stale answer stays in the list, so leaving the box keeps it', f.codes() === '1BAM,2ADI' && f.site.value === '2ADI');
  check('R1113 CHO-1: ...and is not offered as a fresh suggestion', f.widget.offers('site') === '1BAM');
  f.widget.typeAndLeave('2ADI Site');
  check('R1113 CHO-1: leaving the box on the stale answer keeps it', f.site.value === '2ADI' && f.ac.value === '2ADI Site');
}
// CHO-1: the widget is built BEFORE the engine binds, with every choice.
{
  const f = acFixture('');
  f.widget.build();
  const first = f.widget.source[0];
  boot([f.site, f.ac, f.region], { rules: f.rules }, (win) => { win.jQuery = f.widget.jq; });
  check('R1113 CHO-1: a list built first loses the hidden choices (got ' + f.codes() + ')', f.codes() === '1BAM');
  check('R1113 CHO-1: an item REDCap made is kept as it is', f.widget.source[0] === first);
  // CHO-3: a hidden choice typed in full is text that matches no choice
  f.widget.typeAndLeave('7KET Site');
  check('R1113 CHO-3: a hidden choice typed in full leaves the box and the select blank', f.ac.value === '' && f.site.value === '');
  f.setRegion('2');
  f.setRegion('1');
  check('R1113 CHO-1: back and forth, the list is right again', f.codes() === '1BAM' && f.widget.source[0] === first);
}
// CHO-1: a widget whose source is not REDCap's list is left alone.
{
  const f = acFixture('');
  f.widget.build();
  const foreign = [{ label: 'One', value: '1BAM' }, { label: 'Two', value: '2ADI' }];
  f.widget.source = foreign;
  boot([f.site, f.ac, f.region], { rules: f.rules }, (win) => { win.jQuery = f.widget.jq; });
  f.setRegion('2');
  check('R1113 CHO-1: a source without codes is not rewritten', f.widget.source === foreign && foreign.length === 2 && foreign[0].label === 'One');
}
// CHO-3: REDCap's blur handler reads a list the engine cannot refill, takes a
// hidden choice's label, and empties the select. The box must not keep it.
{
  const f = acFixture('1BAM', { separateList: true });
  f.widget.build();
  const env = boot([f.site, f.ac, f.region], { rules: f.rules }, (win) => { win.jQuery = f.widget.jq; });
  f.widget.typeAndLeave('7KET Site');
  check('R1113 CHO-3: the box does not keep an answer the select does not hold (box "' + f.ac.value + '")',
    f.ac.value === '' && f.site.value === '');
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('R1113 CHO-3: a blank field does not hold the save', ev._prevented === false);
  // text typed so far, with the cursor still in the box, is never taken out
  f.ac.value = '7KET Site'; f.site.value = '';
  env.doc.activeElement = f.ac;
  f.setRegion('1');
  check('R1113 CHO-3: text still being typed is left alone', f.ac.value === '7KET Site');
  env.doc.activeElement = null;
}
// CHO-4: suggestions that carry no code are matched through an index, and a
// label that is another choice's code names the choice it labels.
{
  const site = makeEl('select'); site.name = 'site'; site.value = '';
  const labels = { '': '', 1: '2', 2: 'Two' };
  let reads = 0;
  const N = 300;
  const all = ['1', '2'];
  for (let i = 3; i <= N; i++) { all.push(String(i)); labels[i] = 'Label ' + i; }
  [''].concat(all).forEach((code) => {
    const o = option(code);
    Object.defineProperty(o, 'text', { get() { reads++; return labels[code]; } });
    site.appendChild(o);
  });
  const ac = makeEl('input'); ac.id = 'rc-ac-input_site'; ac.type = 'text';
  const ctl = makeEl('input'); ctl.name = 'ctl'; ctl.value = '1';
  function jq(el) { return {
    on(events, fn) { events.split(' ').forEach((event) => { const name = event.split('.')[0]; (el._jqHandlers || (el._jqHandlers = {}))[name] = (el._jqHandlers[name] || []).concat(fn); }); return this; },
    autocomplete() { return this; },
  }; }
  jq.fn = { on: true, autocomplete: true };
  boot([site, ac, ctl], { rules: [{ type: 'choices', fields: ['site'], choicesHide: ['2'], choicesAll: all, when: "[ctl]='1'" }] },
    (win) => { win.jQuery = jq; });
  const respond = (content) => { const ui = { content }; ac._jqHandlers.autocompleteresponse.forEach((fn) => fn({}, ui)); return ui.content; };
  const left = respond([{ value: '2', label: '2' }, { value: 'Two', label: 'Two' }]);
  check('R1113 CHO-4: a label that is another choice\'s code names its own choice (left ' + JSON.stringify(left) + ')',
    left.length === 1 && left[0].label === '2');
  check('R1113 CHO-4: a code with another label is still read as a code', respond([{ value: '2', label: 'Second' }, { value: '1', label: 'First' }]).map((i) => i.value).join(',') === '1');
  reads = 0;
  const many = respond(all.map((c) => ({ value: labels[c], label: labels[c] })));
  check('R1113 CHO-4: ' + N + ' label-only suggestions: only the hidden one goes', many.length === N - 1);
  check('R1113 CHO-4: ...and the options are not walked once per suggestion (' + reads + ' label reads)', reads <= 2 * (N + 1));
}
// CHO-5: one change of the controlling field does not look every checkbox
// option up in the document again.
{
  const pilot = makeEl('input'); pilot.name = 'pilot'; pilot.value = '0';
  const codes = []; for (let i = 1; i <= 60; i++) codes.push('c' + i);
  const opts = codes.map((code) => r17chk('reach', code));
  const env = boot([pilot, ...opts.flatMap((o) => [o.hidden, o.visible])], { singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['reach'], choicesShow: ['c1', 'c2'], choicesAll: codes, when: "[pilot]='1'", blockSave: 'hard' }] });
  opts[5].set(true);
  let lookups = 0;
  const byName = env.doc.getElementsByName, byId = env.doc.getElementById;
  env.doc.getElementsByName = function (x) { lookups++; return byName.call(this, x); };
  env.doc.getElementById = function (x) { lookups++; return byId.call(this, x); };
  pilot.value = '1'; pilot.fire('change');
  const shown = opts.filter((o) => o.rowShown()).map((o) => o.code).join(',');
  check('R1113 CHO-5: the filter still draws (shown ' + shown + ')', shown === 'c1,c2,c6');
  check('R1113 CHO-5: the ticked hidden option is flagged', opts[5].visible.getAttribute('aria-invalid') === 'true');
  check('R1113 CHO-5: 60 options redrawn with ' + lookups + ' document lookups', lookups <= 12);
  // an option REDCap draws again is found again
  const row = opts[1].hidden.parentNode;
  const again = r17chk('reach', 'c2');
  [opts[1].hidden, opts[1].visible].forEach((old) => { row.removeChild(old); env.allEls.splice(env.allEls.indexOf(old), 1); });
  [again.hidden, again.visible].forEach((el) => { row.appendChild(el); env.allEls.push(el); });
  pilot.value = '0'; pilot.fire('change');
  again.set(true);
  pilot.value = '9'; pilot.fire('change');
  pilot.value = '1'; pilot.fire('change');
  check('R1113 CHO-5: an option drawn again is read from its new elements', again.rowShown() && opts[0].rowShown() && !opts[2].rowShown());
}
// CHO-2: a checkbox mirror REDCap draws as a text input hidden by a style
// (as it does a radio's) is read by its name, like one of type "hidden".
{
  const pilot = makeEl('input'); pilot.name = 'pilot'; pilot.value = '1';
  const opts = ['1', '2'].map((code) => { const o = r17chk('reach', code); o.hidden.type = 'text'; return o; });
  opts[0].hidden.value = '1'; opts[0].visible.checked = true;
  const env = boot([pilot, ...opts.flatMap((o) => [o.hidden, o.visible])], { singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['reach'], choicesHide: ['1'], choicesAll: ['1', '2'], when: "[pilot]='1'", blockSave: 'hard' }] });
  const ev = submitEv(); env.doc.fire('submit', ev);
  check('R1113 CHO-2: a ticked option behind a text mirror is seen', opts[0].rowShown() && ev._prevented === true);
}
// CHO-2: on REDCap 17 the input that holds a radio's answer is type "text".
// A click on the controlling radio must redraw the filter at once, with no
// timer and no other event to help.
{
  const mirror = makeEl('input'); mirror.name = 'country'; mirror.type = 'text'; mirror.value = '1';
  const cr = ['1', '2'].map((v) => { const r = makeEl('input'); r.name = 'country___radio'; r.type = 'radio'; r.value = v; return r; });
  const site = makeEl('select'); site.name = 'site'; site.value = '';
  ['', '101', '201'].forEach((v) => site.appendChild(option(v)));
  const note = makeEl('input'); note.name = 'note'; note.type = 'text'; note.value = 'x';
  boot([mirror, ...cr, site, note], { singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['site'], branches: [
      { when: "[country]='1'", choicesShow: ['101'], choicesAll: ['101', '201'], blockSave: 'hard' },
      { when: "[country]='2' and [note]<>''", choicesShow: ['201'], choicesAll: ['101', '201'], blockSave: 'hard' },
    ] }] });
  check('R1113 CHO-2: branch 1 at boot', selectValues(site).join(',') === ',101');
  mirror.value = '2'; cr[1].checked = true; cr[1].fire('click');   // REDCap writes the mirror, the radio fires
  check('R1113 CHO-2: a radio click behind a text mirror redraws at once (got ' + selectValues(site).join(',') + ')',
    selectValues(site).join(',') === ',201');
}
// CHO-6: an option's `disabled` belongs to REDCap and to other scripts.
{
  const site = makeEl('select'); site.name = 'site'; site.value = '';
  ['', '1', '2', '3', '4'].forEach((v) => site.appendChild(option(v)));
  site.children[4].disabled = true;      // disabled when the page opens
  const ctl = makeEl('input'); ctl.name = 'ctl'; ctl.value = '1';
  boot([site, ctl], { singleFields: [], pooledFields: [],
    rules: [{ type: 'choices', fields: ['site'], choicesHide: ['2'], choicesAll: ['1', '2', '3', '4'], when: "[ctl]='1'" }] });
  const o3 = site.children.find((o) => o.value === '3'), o4 = site.children.find((o) => o.value === '4');
  o3.disabled = true;                    // another script disables one later
  o4.disabled = false;                   // ...and enables the other
  ctl.value = '0'; ctl.fire('change');
  ctl.value = '1'; ctl.fire('change');
  check('R1113 CHO-6: an option disabled after load stays disabled', o3.disabled === true);
  check('R1113 CHO-6: an option enabled after load stays enabled', o4.disabled === false);
}
// CHO-11: a Missing Data Code the filter hides is not judged, so the option
// that holds it is not drawn as a stale answer either.
{
  const mk = (missing) => {
    const pick = makeEl('select'); pick.name = 'pick'; pick.value = 'NA';
    ['', '1', 'NA'].forEach((v) => pick.appendChild(option(v)));
    const env = boot([pick], { singleFields: [], pooledFields: [], missingCodes: missing,
      rules: [{ type: 'choices', fields: ['pick'], choicesHide: ['NA'], choicesAll: ['1', 'NA'], blockSave: 'hard' }] });
    const o = pick.children.find((c) => c.value === 'NA');
    return { pick, o, env };
  };
  const a = mk(['NA']);
  check('R1113 CHO-11: the option holding the code is kept', !!a.o && a.pick.value === 'NA');
  check('R1113 CHO-11: ...and is not marked or greyed as stale', a.o.getAttribute('data-uv-stale') === null && !a.o.style.color);
  check('R1113 CHO-11: ...and the field is not flagged', a.pick.getAttribute('aria-invalid') === null);
  const b = mk(['UNK']);
  check('R1113 CHO-11 control: where NA is not a code the option is marked stale', b.o.getAttribute('data-uv-stale') === '1' && b.o.style.color === '#6b6b6b');
}

// ---- tag test 2026-12-12 (reports/tag-tests-2026-12-12/choices/findings.md) ----
// when: the condition and its tree, as the server sends both.
const eq = (f, v) => ({ when: '[' + f + "]='" + v + "'", whenAst: ['cmp', '=', ['ref', f, null], ['lit', v]] });
function named(sel, labels) { sel.children.forEach((o) => { o.text = labels[o.value] || ''; }); sel.options = sel.children; return sel; }
function select(name, codes, value, labels) {
  const el = makeEl('select'); el.name = name;
  [''].concat(codes).forEach((v) => el.appendChild(option(v)));
  el.value = value;
  Object.defineProperty(el, 'selectedIndex', { get() { return el.children.findIndex((o) => o.value === el.value); }, configurable: true });
  return labels ? named(el, labels) : el;
}
function label(field, text) { const el = makeEl('td'); el.id = 'label-' + field; el.textContent = text; return el; }

// CHOICES-2: 60 filtered dropdowns on one field look that field up once per change.
{
  const ctl = select('region', ['1', '2'], '1');
  const els = [ctl], rules = [];
  for (let i = 0; i < 60; i++) {
    els.push(select('s' + i, ['a', 'b'], ''));
    rules.push({ type: 'choices', fields: ['s' + i], choicesAll: ['a', 'b'],
      branches: [Object.assign({ choicesShow: ['a'] }, eq('region', '1')), Object.assign({ choicesShow: ['b'] }, eq('region', '2'))] });
  }
  const env = boot(els, { singleFields: [], pooledFields: [], rules });
  let looked = 0; const byName = env.doc.getElementsByName;
  env.doc.getElementsByName = (nm) => { if (nm === 'region') looked++; return byName.call(env.doc, nm); };
  ctl.value = '2'; ctl.fire('change');
  check('CHOICES-2: all 60 are filtered by the new answer', els.slice(1).every((e) => selectValues(e).join(',') === ',b'));
  check('CHOICES-2: the changed field is looked up once, not once per rule (got ' + looked + ')', looked <= 1);
  // the kept element is asked again when it has left the page
  ctl.isConnected = false; const ctl2 = select('region', ['1', '2'], '1'); env.allEls[env.allEls.indexOf(ctl)] = ctl2;
  ctl.fire('change');
  check('CHOICES-2: a field REDCap drew again is read afresh', els.slice(1).every((e) => selectValues(e).join(',') === ',a'));
}

// CHOICES-6: after Back the browser puts the typed answers back once the page
// is parsed. Every choice stays until that is over.
{
  const own = Object.getOwnPropertyDescriptor(globalThis, 'performance'), later = global.setTimeout;
  const run = (type, readyState) => {
    const country = select('country', ['1', '2'], '1'), site = select('site', ['101', '201'], '101', { 101: 'Centre', 201: 'Lagos' });
    const box = makeEl('input'); box.id = 'rc-ac-input_site'; box.type = 'text'; box.value = 'Centre';   // REDCap's autocomplete box
    const waits = [], win = {};
    Object.defineProperty(globalThis, 'performance', { value: { getEntriesByType: (k) => (k === 'navigation' ? [{ type }] : []) }, configurable: true, writable: true });
    global.setTimeout = (fn, ms) => { waits.push([ms, fn]); return 0; };
    const env = boot([country, site, box], { singleFields: [], pooledFields: [], rules: [{ type: 'choices', fields: ['site'], choicesAll: ['101', '201'],
      branches: [Object.assign({ choicesShow: ['101'], blockSave: 'hard' }, eq('country', '1')), Object.assign({ choicesShow: ['201'], blockSave: 'hard' }, eq('country', '2'))] }] },
    (w, d) => { d.readyState = readyState; w.addEventListener = (t, fn) => { (win[t] = win[t] || []).push(fn); }; });
    return { country, site, box, env, waits, shown: () => (win.pageshow || []).forEach((fn) => fn({})), flush: (ms) => waits.splice(0).forEach((w) => { if (w[0] <= ms) w[1](); else waits.push(w); }) };
  };
  let t = run('back_forward', 'interactive');
  check('CHOICES-6: after Back every choice stays until the answers are back', selectValues(t.site).join(',') === ',101,201');
  t.country.value = '2'; t.site.value = '201';          // the browser, without an event
  t.shown(); t.flush(0);
  check('CHOICES-6: the restored answer is kept and the filter is on', t.site.value === '201' && selectValues(t.site).join(',') === ',201');
  check('CHOICES-6: ...with no message', !/no longer/.test((rMsg(t.env, 'site') || {}).innerHTML || ''));
  check('CHOICES-6: ...and the autocomplete box shows that answer, not the saved one (got ' + t.box.value + ')', t.box.value === 'Lagos');
  t = run('back_forward', 'interactive'); t.country.value = '2'; t.site.value = ''; t.shown(); t.flush(0);
  check('CHOICES-6: an answer taken away before leaving leaves the box blank', t.box.value === '');
  t = run('back_forward', 'interactive'); t.country.value = '2'; t.site.value = '201'; t.box.value = 'La'; t.env.doc.activeElement = t.box; t.shown(); t.flush(0);
  check('CHOICES-6: a box somebody is typing in is left alone', t.box.value === 'La');
  t = run('back_forward', 'interactive'); t.country.value = '2'; t.site.value = '201'; t.flush(3000);
  check('CHOICES-6: a page that never finishes loading is filtered after a while', selectValues(t.site).join(',') === ',201');
  t = run('reload', 'interactive');
  check('CHOICES-6: the same on a reload, where Firefox keeps the answers', selectValues(t.site).join(',') === ',101,201');
  t = run('navigate', 'interactive');
  check('CHOICES-6 control: an ordinary page is filtered at once', selectValues(t.site).join(',') === ',101');
  t = run('back_forward', 'complete');
  check('CHOICES-6 control: a page that is already there is filtered at once', selectValues(t.site).join(',') === ',101');
  global.setTimeout = later;
  if (own) Object.defineProperty(globalThis, 'performance', own); else delete globalThis.performance;
}

// CHOICES-8: a ticked box whose code is a project Missing Data Code marks the field.
{
  const mk = (missing) => {
    const ctl = select('country', ['1', '2'], '1'), opts = ['1', '3', '9'].map((c) => r17chk('a', c));
    opts[2].visible.checked = true; opts[2].hidden.value = '9';
    const els = [ctl]; opts.forEach((o) => els.push(o.hidden, o.visible));
    const env = boot(els, { singleFields: [], pooledFields: [], missingCodes: missing, rules: [Object.assign({ type: 'choices', fields: ['a'], choicesAll: ['1', '3', '9'], choicesShow: ['1'], blockSave: 'hard' }, eq('country', '1'))] });
    const ev = submitEv(); env.doc.fire('submit', ev);
    return { env, opts, held: ev._prevented };
  };
  let t = mk(['9']);
  check('CHOICES-8: the box is left alone and the save goes through', t.held === false && t.env.NS.validators.a && t.env.NS.validators.a.test() === true);
  check('CHOICES-8: ...and stays on the page', t.opts[2].rowShown());
  t.opts[1].set(true); const ev = submitEv(); t.env.doc.fire('submit', ev);
  check('CHOICES-8: another hidden box is still judged', ev._prevented === true);
  t = mk(['UNK']);
  check('CHOICES-8 control: where 9 is an ordinary code the box is judged', t.held === true);
}

// CHOICES-11: the message names the choice, the answer it depends on, and what can be done.
{
  const both = (o) => {
    const country = select('country', ['1', '2'], '1', { 1: 'Cameroon', 2: 'Nigeria' }), site = select('site', ['101', '201'], '201', { 101: 'Bamenda', 201: 'Lagos <b>' });
    if (o.locked) site.disabled = true;
    const env = boot([country, site, label('country', 'Country of residence')], Object.assign({ singleFields: [], pooledFields: [],
      rules: [Object.assign({ type: 'choices', fields: ['site'], choicesAll: ['101', '201'], choicesShow: ['101'], blockSave: 'hard' }, eq('country', '1'), o.rule || {})] }, o.config || {}));
    return env.allEls.map((e) => e.innerHTML || '').filter((t) => /no longer/.test(t)).join('');
  };
  let m = both({});
  check('CHOICES-11: a dropdown names the choice and the parent\'s answer, escaped (got ' + m + ')',
    m === '&#10007; "Lagos &lt;b&gt;" is no longer available while "Country of residence" is "Cameroon" — pick one of the choices shown (the current answer is kept until you do).');
  m = both({ locked: true });
  check('CHOICES-11: a field that cannot be changed sends to the study team (got ' + m + ')', /cannot be changed here, so tell the study team\.$/.test(m) && !/pick/.test(m));
  m = both({ rule: { when: "[country]='1' or [country]='9'", whenAst: ['or', [['cmp', '=', ['ref', 'country', null], ['lit', '1']], ['cmp', '=', ['ref', 'country', null], ['lit', '9']]]] } });
  check('CHOICES-11: any other condition is given as written (got ' + m + ')', m.indexOf(" while: [country]=") > 0);
  m = both({ config: { context: 'survey' } });
  check('CHOICES-11: a survey names no condition (got ' + m + ')', /no longer available — pick/.test(m) && !/Country/.test(m));
  const boxes = (ticked) => {
    const ctl = select('country', ['1'], '1'), opts = ['1', '2', '3'].map((c) => r17chk('a', c));
    const els = [ctl]; opts.forEach((o) => { if (ticked.includes(o.code)) { o.visible.checked = true; o.hidden.value = o.code; } els.push(o.hidden, o.visible); });
    const env = boot(els, { singleFields: [], pooledFields: [], rules: [Object.assign({ type: 'choices', fields: ['a'], choicesAll: ['1', '2', '3'], choicesShow: ['1'] }, eq('country', '1'))] },
      () => { ['Fever', 'Cough', 'Rash'].forEach((t, i) => { opts[i].visible.parentNode.textContent = ' ' + t + ' '; }); });
    return env.allEls.map((e) => e.innerHTML || '').filter((t) => /no longer/.test(t)).join('');
  };
  m = boxes(['2']);
  check('CHOICES-11: one box: untick it (got ' + m + ')', /"Cough" is no longer available/.test(m) && /— untick it \(/.test(m));
  m = boxes(['1', '2', '3']);
  check('CHOICES-11: several boxes are all named (got ' + m + ')', /"Cough" and "Rash" are no longer available/.test(m) && /— untick them \(/.test(m) && !/Fever/.test(m));
}

// CHOICES-12: a box that goes away under the keyboard hands the focus to the next choice shown.
{
  const go = (codes, show, at) => {
    const ctl = select('country', ['1'], '1'), opts = codes.map((c) => r17chk('a', c)), el = opts[codes.indexOf(at)];
    el.visible.checked = true; el.hidden.value = at;
    const els = [ctl]; opts.forEach((o) => els.push(o.hidden, o.visible));
    const env = boot(els, { singleFields: [], pooledFields: [], rules: [Object.assign({ type: 'choices', fields: ['a'], choicesAll: codes, choicesShow: show }, eq('country', '1'))] });
    env.doc.activeElement = el.visible;
    el.set(false);
    return opts.filter((o) => o.visible._focused).map((o) => o.code).join(',') + (el.rowShown() ? ' shown' : ' gone');
  };
  check('CHOICES-12: to the next one', go(['1', '2', '3', '4'], ['1', '4'], '2') === '4 gone');
  check('CHOICES-12: to the one before when none follows', go(['1', '2', '3', '4'], ['1', '2'], '4') === '2 gone');
  check('CHOICES-12 control: a box that stays keeps the focus', go(['1', '2'], ['1'], '1') === ' shown');
}

// CHOICES-13: long words break. CHOICES-3: a rule this person cannot run says so.
{
  const country = select('country', ['1'], '1'), site = select('site', ['101', '201'], '201');
  let env = boot([country, site], { singleFields: [], pooledFields: [], rules: [Object.assign({ type: 'choices', fields: ['site'], choicesAll: ['101', '201'], choicesShow: ['101'] }, eq('country', '1'))] });
  check('CHOICES-13: the message may break anywhere', /overflow-wrap:anywhere/.test(rMsg(env, 'site').style.cssText));
  const why = 'it reads an answer on a form you may not open.';
  const held = (config) => {
    const s = select('site', ['101', '201'], '201');
    env = boot([s], Object.assign({ singleFields: [], pooledFields: [], rules: [{ type: 'choices', fields: ['site'], choicesAll: ['101', '201'], choicesShow: ['101'], blockSave: 'hard',
      when: '(an answer on a form you may not open)', whenAst: ['const', true], deferred: true, deferredWhy: [why], deferredChecked: true }] }, config || {}));
    const ev = submitEv(); env.doc.fire('submit', ev);
    return { all: selectValues(s).join(',') === ',101,201', held: ev._prevented, m: env.allEls.map((e) => e.innerHTML || '').join('') };
  };
  let h = held();
  check('CHOICES-3: every choice shows, the save goes through', h.all && !h.held);
  check('CHOICES-3: the page says that the rule is off here and checked after the save (got ' + h.m + ')',
    h.m.indexOf('This rule is not being checked — ' + why + ' It is checked after the record is saved.') > 0);
  h = held({ context: 'survey' });
  check('CHOICES-3: a survey says nothing', h.all && !h.held && h.m.indexOf('not being checked') < 0);
}

// CHOICES-5: the warning for a condition with a code the field does not have.
{
  const words = 'The "when" condition compares "[country]" with \'Cameroon\', which is not one of its codes (1, 2). Write the code, not the label.';
  const line = (config) => {
    const site = select('site', ['101'], '');
    const env = boot([site], Object.assign({ singleFields: [], pooledFields: [], rules: [], setupWarnings: { site: [words], elsewhere: ['x'] } }, config || {}));
    return env.allEls.filter((e) => /-setupwarn$/.test(e.id)).map((e) => e.textContent);
  };
  let got = line();
  check('CHOICES-5: one line under the field (got ' + JSON.stringify(got) + ')', got.length === 1 && got[0].indexOf('Validator configuration warning: ' + words) > 0);
  check('CHOICES-5: none on a survey', line({ context: 'survey' }).length === 0);
}

console.log((fail === 0 ? 'OK' : 'FAILED') + ' — choices_dom_js: ' + n + ' checks, ' + fail + ' failure(s)');

process.exit(fail === 0 ? 0 : 1);
