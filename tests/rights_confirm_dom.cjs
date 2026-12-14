/* rights_confirm_dom.cjs - the @UVCONFIRM findings that need no real browser, on the DOM
   stub of confirm_dom_js.cjs. Each check says what the guide promises; a failing check is
   the defect named in reports/tag-tests-2026-12-12/confirm/findings.md.
   Run:  node tests/rights_confirm_dom.cjs [--csv FILE] */
'use strict';
const fs = require('fs'), path = require('path'), Module = require('module');
const file = path.join(__dirname, 'confirm_dom_js.cjs');
const src = fs.readFileSync(file, 'utf8');
const m = new Module(file); m.filename = file; m.paths = Module._nodeModulePaths(__dirname);
m._compile(src.slice(0, src.indexOf('// ---- 1) the four states')) + '\nmodule.exports = { boot, text, type, typing, flush, save, said, shown, masked, refused, R, HINT, DIFFER, MATCH };', file);
const { boot, text, type, typing, flush, save, shown, masked, refused, R, HINT, DIFFER, MATCH } = m.exports;
const rows = []; let fail = 0;
function check(id, name, person, surface, expected, actual) {
  const ok = JSON.stringify(expected) === JSON.stringify(actual);
  if (!ok) { fail++; console.log(`FAIL ${id} [${person}] ${name}\n     expected ${JSON.stringify(expected)}\n     actual   ${JSON.stringify(actual)}`); }
  rows.push([name, person, surface, JSON.stringify(expected), JSON.stringify(actual), ok ? 'pass' : 'fail', 'tests/rights_confirm_dom.cjs']);
}
const pair = (a, b, rule, cfg, opts) => { const x = text('phone', a), y = text('phone2', b); return [x, y, boot([x, y], Object.assign({ rules: [R(rule)] }, cfg), opts)]; };

{ // CONFIRM-1
  const [a, b, env] = pair('', '');
  /* as a browser pastes: two events that can be refused, then an input event that names its kind */
  const paste = (el) => {
    if (refused(el, 'paste') || refused(el, 'beforeinput', { inputType: 'insertFromPaste' })) return;
    el.value = '677123456'; el.fire('input', { inputType: 'insertFromPaste', isTrusted: true }); el.fire('change'); el.fire('blur'); flush();
  };
  paste(b); paste(a);
  check('CONFIRM-1', 'DOM stub: the same text pasted into the second box, then the first: the save is held', 'P5 clerk', 'save', 'held', save(env));
}
{ // CONFIRM-4
  for (const [second, why] of [['', 'a first entry with no second'], ['677', 'a pair that differs']]) {
    const x = text('phone', '677123456', { disabled: true }), y = text('phone2', second, { disabled: true });
    const env = boot([x, y], { rules: [R()] });
    check('CONFIRM-4', `DOM stub: both boxes disabled (read-only or locked form), ${why}: the saved value is shown`, 'P11, P14', 'page', false, masked(x));
    check('CONFIRM-4', `DOM stub: ... and nobody is told to type, ${why}`, 'P11, P14', 'page', false, /[Tt]ype /.test(shown(env, 'phone2')));
  }
}
{ // CONFIRM-5
  const [a, b, env] = pair('', '');
  type(env, a, '677123456');
  env.doc.hasFocus = () => false;
  for (let i = 1; i <= 3; i++) { typing(env, b, '677'.slice(0, i)); b.fire('change'); b.fire('blur'); flush(); }
  check('CONFIRM-5', 'DOM stub: the window loses focus three times while the second is typed: no verdict yet', 'P5 clerk', 'page', HINT, shown(env, 'phone2'));
}
{ // CONFIRM-7
  const [a, b, env] = pair('1', '2', { when: "[other]='1'", whenAst: ['const', true], snapshotFields: ['other'] });
  check('CONFIRM-7', 'DOM stub: a "when" settled from another form: the line names the field it was read from', 'P5 clerk', 'page', true, /other/.test(shown(env, 'phone2')));
  check('CONFIRM-7', 'DOM stub: ... the save goes through', 'P5 clerk', 'save', 'saved', save(env));
}
{ // CONFIRM-9
  const x = text('phone', ''), y = text('phone2', ''), c = text('calc2', '');
  const env = boot([x, y, c], { rules: [R({ confirmEchoSecond: ['calc2'] })] });   /* the list the dictionary hook writes */
  type(env, y, '677123456'); c.value = '677123456'; env.poll();
  check('CONFIRM-9', 'DOM stub: second entry typed first: hidden, and the calc that reads it too', 'P5 clerk', 'page', [true, 'hidden'], [masked(y), c.style.getPropertyValue('visibility')]);
}
{ // CONFIRM-11
  const [a, b, env] = pair('', '');
  type(env, a, '677123456');
  const before = shown(env, 'phone2');
  check('CONFIRM-11', 'DOM stub: copy out of the first entry is refused', 'P5 clerk', 'page', true, refused(a, 'copy'));
  check('CONFIRM-11', 'DOM stub: ... and a line says so', 'P5 clerk', 'page', true, shown(env, 'phone2') !== before);
}
{ // holds: typed twice, and a chain of changes
  const [a, b, env] = pair('', '');
  type(env, a, 'A-1'); type(env, b, 'a-1');
  check('-', 'DOM stub: typed twice, letter case aside: matches and saves', 'P5 clerk', 'save', [MATCH, 'saved'], [shown(env, 'phone2'), save(env)]);
  type(env, b, 'A-2');
  check('-', 'DOM stub: ... then changed: differs and is held', 'P5 clerk', 'save', [DIFFER, 'held'], [shown(env, 'phone2'), save(env)]);
}
const at = process.argv.indexOf('--csv');
if (at > 0) fs.writeFileSync(process.argv[at + 1], rows.map((r) => r.map((x) => '"' + String(x).replace(/"/g, '""') + '"').join(',')).join('\n') + '\n');
console.log(`rights_confirm_dom: ${rows.length} checks, ${fail} failure(s)`);
process.exit(fail ? 1 : 0);
