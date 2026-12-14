/*
 * validate_messages_dom_js.cjs: what a person meets on a form with @UVALIDATE,
 * beside the verdict itself (findings VALIDATE-4, 5, 7, 8, 14 and 15 of the
 * tag tests of 2026-12-13).
 *
 *   A) an emptied or inert box leaves no text in its hidden message
 *   B) a respondent gets plain words, staff the exact ones
 *   C) a failed check whose "when" reads another form says so, and that it
 *      does not block
 *   D) "FORMAT error at character N" names the first character no reading of
 *      the pattern takes
 *   E) a large rack of IDs scrolls in a box, with the wrong ones above it
 *   F) a press whose button moves away under the pointer still clicks it,
 *      and nothing else is clicked
 *
 * Run:  node tests/validate_messages_dom_js.cjs
 */
'use strict';
const path = require('path');

let n = 0, fail = 0;
function check(label, cond, seen) {
  n++;
  if (!cond) { fail++; console.error('FAIL: ' + label + (seen === undefined ? '' : ' (got ' + JSON.stringify(seen) + ')')); }
}

function makeEl(tag) {
  return {
    tagName: (tag || 'div').toUpperCase(), id: '', name: '', value: '', innerHTML: '', type: '', checked: false,
    style: {}, _attrs: {}, children: [], parentNode: null, readOnly: false, disabled: false, _handlers: {},
    offsetWidth: 80, offsetHeight: 20, _at: { left: 10, top: 100 }, clicks: 0,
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
    closest() { return null; },
    focus() {},
    click() { this.clicks++; },
    contains(x) { for (; x; x = x.parentNode) if (x === this) return true; return false; },
    getBoundingClientRect() { return this._at; },
    get nextSibling() {
      const i = this.parentNode ? this.parentNode.children.indexOf(this) : -1;
      return i >= 0 ? (this.parentNode.children[i + 1] || null) : null;
    },
    get firstChild() { return this.children[0] || null; },
  };
}

// One rule on field "f"; more fields by name in `values`.
function boot(rule, opts) {
  const o = opts || {};
  const all = [];
  const body = makeEl('body');
  const add = (tag, name, value) => {
    const el = makeEl(tag), holder = makeEl('div');
    el.name = name; el.value = value || '';
    holder.appendChild(el); body.appendChild(holder); all.push(el, holder);
    return el;
  };
  const field = add('input', 'f');
  Object.keys(o.values || {}).forEach((k) => add('input', k, o.values[k]));
  const win = {};
  global.document = {
    body, readyState: 'complete', documentElement: body,
    createElement(t) { const e = makeEl(t); all.push(e); return e; },
    getElementById(id) { return all.find((e) => e.id === id) || null; },
    getElementsByName(name) { return all.filter((e) => e.name === name); },
    querySelector() { return null; },
    addEventListener() {},
  };
  global.window = {
    alert() {}, confirm() { return true; },
    addEventListener(type, fn) { (win[type] = win[type] || []).push(fn); },
    INSPIRE_VALIDATOR_CONFIG: {
      singleFields: [], pooledFields: [], context: o.survey ? 'survey' : 'form',
      rules: [Object.assign({ type: 'single', fields: ['f'], algorithm: 'iso7064_mod37_36', strip: '-/ _|\\' }, rule)],
    },
  };
  const enginePath = path.join(__dirname, '..', 'js', 'engine.js');
  delete require.cache[require.resolve(enginePath)];
  require(enginePath);
  const msg = () => field.parentNode.children.filter((c) => c !== field).map((c) => c.innerHTML).join('');
  const enter = (v) => { field.value = v; field.fire('change'); return msg(); };
  return { body, field, msg, enter, add, fireWin: (type, ev) => (win[type] || []).forEach((fn) => fn(ev)) };
}

const GOOD = 'FC1-0589C', BAD = 'FC1-0589D', PATTERN = 'FC[1-9]-[0-9]{4}[0-9A-Z]';
const POOL = { type: 'pooled', idPattern: '[0-9A-Z]{9}', idLengths: [9] };

// ---- A) nothing left to read in a hidden message ----
for (const [name, rule, value] of [['single', { idPattern: PATTERN }, GOOD], ['pooled', POOL, '0ABC0000H']]) {
  const p = boot(rule);
  check(name + ': a message is shown for a value', p.enter(value) !== '');
  check(name + ': an emptied box leaves no text behind', p.enter('') === '', p.msg());
}
{
  const p = boot({ idPattern: PATTERN, when: "[g]='1'" }, { values: { g: '1' } });
  check('a rule that applies shows its verdict', p.enter(BAD) !== '');
  global.document.getElementsByName('g')[0].value = '2';
  check('a rule that stops applying leaves no text behind', p.enter(BAD) === '', p.msg());
}

// ---- B) plain words for a respondent ----
{
  const s = boot({ idPattern: PATTERN, suggestFix: true }, { survey: true });
  const f = boot({ idPattern: PATTERN, suggestFix: true });
  check('form: a wrong format names the character', /FORMAT error at character/.test(f.enter('FC1-05X9C')), f.msg());
  check('form: a wrong check character is named', /CHECK character/.test(f.enter(BAD)), f.msg());
  const words = { 'FC1-05X9C': 'This entry is not in the expected format.', [BAD]: 'This ID looks mistyped - please check it.', [GOOD]: 'This ID is OK.' };
  for (const v of Object.keys(words)) {
    const seen = s.enter(v).replace(/&#\d+;\s*/g, '');
    check('survey: ' + v + ' says "' + words[v] + '"', seen === words[v], seen);
  }
  const pool = boot(POOL, { survey: true });
  const t = pool.enter('0ABC0000H 0ABC0001X');
  check('survey: a pooled box says which ID looks mistyped, with no word on check characters', /1 ID looks mistyped/.test(t) && !/check.character/i.test(t), t);
  check('survey: a clean pooled box is "all OK"', /all OK/.test(pool.enter('0ABC0000H')) && !/verified|check.character/i.test(pool.msg()), pool.msg());
}

// ---- C) the condition was read from another form ----
{
  const far = { idPattern: PATTERN, blockSave: 'off', snapshotFields: ['kind', ''] };
  const p = boot(far);
  const t = p.enter(BAD);
  check('the note names the field, when it was read, and that the save is not held',
    /checked because of kind and a value on another form, read when this page was opened/.test(t) && /does not block saving/.test(t), t);
  check('a good ID has no such note', !/does not block/.test(p.enter(GOOD)), p.msg());
  check('a respondent gets no such note', !/does not block/.test(boot(far, { survey: true }).enter(BAD)));
  const q = boot(Object.assign({}, POOL, { snapshotFields: ['kind'] }));
  check('a pooled box has it too', /does not block saving/.test(q.enter('0ABC0000H 0ABC0001X')), q.msg());
  check('a name is text, never markup', !/<img/.test(boot({ idPattern: PATTERN, snapshotFields: ['<img src=x>'] }).enter(BAD)));
}

// ---- D) the first character no reading takes ----
for (const [pattern, value, at] of [
  ['[A-Z]{2,3}T[0-9]{4}', 'ABT12X4', 6],      // the greedy reading stops at 4
  ['[A-Z]{2,3}T[0-9]{4}', 'AB-1234', 3],
  ['A[0-9]{0,2}[0-9A-F]{3}X', 'A12345Y', 7],
  ['FC[0-9]{2,4}-[A-Z]', 'FC123-9', 7],
]) {
  const t = boot({ algorithm: 'none', idPattern: pattern }).enter(value);
  const m = /at character (\d+)/.exec(t);
  check(pattern + ' and ' + value + ': character ' + at, m !== null && Number(m[1]) === at, t);
}

// ---- E) a large rack ----
{
  const p = boot(POOL);
  const Q = global.window.INSPIREUniversalValidator.engine;
  const scheme = Q.makeScheme({ algorithm: 'iso7064_mod37_36', source: 'normalized_id', placement: 'append', enabled: true,
    normalize_rules: { strip_delimiters: '', uppercase: true, unify_unicode_dashes: true, keep_only: null } });
  const ids = [];
  for (let i = 0; i < 40; i++) ids.push(Q.appendCheck('0ABC' + String(1000 + i), scheme));
  let t = p.enter(ids.slice(0, 24).join(' '));
  check('24 IDs are shown in full, in no box of their own', /24 IDs read/.test(t) && !/overflow:auto/.test(t), t.slice(0, 200));
  t = p.enter(ids.join(' '));
  check('40 IDs scroll in a box the keyboard reaches', /40 IDs read/.test(t) && /max-height:\d+px;overflow:auto/.test(t) && /tabindex="0"/.test(t));
  check('a clean rack has nothing to check', !/To check/.test(t));
  t = p.enter(ids.concat([ids[3]]).join(' '));
  check('the repeated ID stands above the box', /To check: .*again!.*<div tabindex/.test(t), t.slice(0, 400));
  t = p.enter(Array(40).fill(ids[0]).join(' '));
  check('a long list of wrong ones is cut, with the count of the rest', / and 27 more<br>/.test(t), t.slice(0, 200));
}

// ---- F) the press whose button moves away ----
(async function () {
  const later = () => new Promise((r) => setTimeout(r, 5));
  // move: what the page does to the button between press and release
  async function press(label, want, o) {
    const p = boot({ idPattern: PATTERN });
    const b = p.add(o.tag || 'button', 'b');
    b.type = o.type || '';
    const under = p.add('div', 'under');
    p.fireWin('mousedown', { button: o.button || 0, target: o.target ? o.target(p, b) : b, clientX: 30, clientY: 110, isTrusted: o.trusted });
    if (o.move) o.move(b, p);
    p.fireWin('mouseup', { button: o.button || 0, target: o.on ? o.on(b, under) : under, clientX: 30 + (o.dx || 0), clientY: 110 + (o.dy || 0) });
    await later();
    check(label, b.clicks === want, b.clicks);
  }
  const down = (b) => { b._at = { left: 10, top: 140 }; };
  await press('the button moved down: it is clicked', 1, { move: down });
  await press('a submit input too', 1, { tag: 'input', type: 'submit', move: down });
  await press('a press on the text inside the button', 1, { move: down, target: (p, b) => { const s = makeEl('span'); b.appendChild(s); return s; } });
  await press('released on the button: the browser clicks it, the module does not', 0, { move: down, on: (b) => b });
  // The browser clicks the nearest element that holds the press and the release.
  for (const type of ['checkbox', 'radio']) {
    const wrap = (b, p) => { down(b); const l = makeEl('label'), s = makeEl('span'); l.appendChild(s); p.body.appendChild(l); l.appendChild(b); p.words = s; p.label = l; };
    await press(`a ${type} in a label, released on its words: the label clicks it, the module does not`, 0, { tag: 'input', type, move: wrap, on: (b) => b.parentNode.children[0] });
    await press(`a ${type} in a label, released on the label itself: the same`, 0, { tag: 'input', type, move: wrap, on: (b) => b.parentNode });
    await press(`a ${type} in a label, released beside the label: the module clicks it`, 1, { tag: 'input', type, move: wrap });
    await press(`a ${type} beside its label, released on the label: the module clicks it`, 1, { tag: 'input', type, move: down,
      on: (b) => { const l = makeEl('label'); b.parentNode.appendChild(l); return l; } });
  }
  await press('a button in a link, released on the link: the browser clicks the link', 0, { on: (b) => b.parentNode,
    move: (b, p) => { down(b); const a = makeEl('a'); p.body.appendChild(a); a.appendChild(b); } });
  await press('released on another button: the pressed one is clicked', 1, { move: down, on: (b, under) => { const c = makeEl('button'); under.appendChild(c); return c; } });
  await press("the calendar picture of a date box", 1, { tag: 'img', move: down, target: (p, b) => { b.setAttribute('class', 'ui-datepicker-trigger'); return b; } });
  await press('a picture with an onclick of its own', 1, { tag: 'img', move: down, target: (p, b) => { b.onclick = () => {}; return b; } });
  await press('any other picture is no button', 0, { tag: 'img', move: down, target: (p, b) => { b.setAttribute('class', 'not-ui-datepicker-trigger'); return b; } });
  await press('the button did not move: no click', 0, {});
  await press('the pointer was dragged off: no click', 0, { move: down, dx: 40 });
  await press('the right button: no click', 0, { move: down, button: 2 });
  await press('a press made by a script: no click', 0, { move: down, trusted: false });
  await press('a text box is no button: no click', 0, { tag: 'input', type: 'text', move: down });
  await press('a disabled button: no click', 0, { move: (b) => { down(b); b.disabled = true; } });
  await press('a button that is gone from the page: no click', 0, { move: (b) => { down(b); b.parentNode.parentNode = null; } });
  await press('a button that was hidden: no click', 0, { move: (b) => { down(b); b.offsetWidth = b.offsetHeight = 0; } });

  console.log(`validate_messages_dom_js: ${n} checks, ${fail} failure(s)`);
  process.exit(fail === 0 ? 0 : 1);
})();
