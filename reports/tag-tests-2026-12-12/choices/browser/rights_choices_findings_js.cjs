/*
 * rights_choices_findings_js.cjs: one block per page-side defect of @UVCHOICES
 * found on 2026-12-12 (reports/tag-tests-2026-12-12/choices/findings.md). Each
 * check states what the documents promise, so it FAILS on 2.6.2 and passes once
 * the defect is fixed. Lines marked "control" pass today and must keep passing.
 *
 *   node reports/tag-tests-2026-12-12/choices/browser/rights_choices_findings_js.cjs [block letters, e.g. GH]
 */
'use strict';
const http = require('http');
const K = require('./rights_choices_page.cjs');
const only = process.argv[2] || 'GHIJKL';
const L = (a) => a.map((x) => [x]);
const br = (f, v, o) => Object.assign({ when: '[' + f + "]='" + v + "'", whenAst: ['cmp', '=', ['ref', f, null], ['lit', v]] }, o);
let n = 0, bad = 0;
function check(what, want, got, ok) { n++; if (ok === undefined) ok = JSON.stringify(want) === JSON.stringify(got); if (!ok) bad++; console[ok ? 'log' : 'error']((ok ? 'ok    ' : 'FAIL  ') + what + ': expected ' + JSON.stringify(want) + ', got ' + JSON.stringify(got)); }
const set = (p, f, v) => p.evaluate(([f, v]) => { const s = document.getElementsByName(f)[0]; s.value = v; s.dispatchEvent(new Event('change', { bubbles: true })); }, [f, v]);
const close = (p) => Promise.race([p.context().close(), new Promise((q) => setTimeout(q, 3000))]);
(async () => {
  const b = await K.launch(); let p;

  // ---- G. Back button: the answer on screen goes blank and the next save clears it -------------
  // README.md: "Silently erasing an entered value is the one thing this mode refuses to do".
  if (only.includes('G')) {
    const all = ['101', '102', '201', '202'];
    const rules = [{ type: 'choices', fields: ['site'], choicesAll: all, branches: [br('country', '1', { choicesShow: ['101', '102'], blockSave: 'hard' }), br('country', '2', { choicesShow: ['201', '202'], blockSave: 'hard' })] }];
    const srv = http.createServer((q, r) => { r.setHeader('content-type', 'text/html'); r.setHeader('cache-control', 'no-store, no-cache, must-revalidate');
      r.end(/away/.test(q.url) ? '<p>another page</p>' : K.html([{ name: 'country', type: 'dropdown', codes: L(['1', '2']), value: '1' }, { name: 'site', type: /radio/.test(q.url) ? 'radio' : 'dropdown', codes: L(all), value: '101' }], { rules: /off/.test(q.url) ? [] : rules })); }).listen(0);
    const base = 'http://127.0.0.1:' + srv.address().port;
    for (const [url, name] of [['/dropdown-off', 'control, the module has no rule'], ['/radio', 'control, a radio field'], ['/dropdown', 'a filtered dropdown']]) {
      p = await (await b.newContext()).newPage(); p.dialogs = []; p.errors = []; p.on('dialog', (d) => { p.dialogs.push(d.message()); d.accept(); });
      await p.goto(base + url); await p.selectOption('select[name="country"]', '2');
      if (/radio/.test(url)) await p.click('#opt-site_201'); else await p.selectOption('select[name="site"]', '201');
      await p.goto(base + '/away'); await p.goBack(); await p.waitForTimeout(700);
      const country = await p.evaluate(() => document.getElementsByName('country')[0].value), r = await K.look(p, 'site'), s = await K.saveClick(p);
      check('G: ' + name + ', country, site on screen and site sent after Back', ['2', '201', ['201']], [country, r.value, s.data && s.data.site], country === '2' && r.value === '201' && (!s.data || s.data.site[0] === '201'));
      await close(p);
    }
    srv.close();
  }

  // ---- H. Time of one parent change by the number of filtered dropdowns (brief: 50 ms at 500 fields) ---
  if (only.includes('H')) {
    const t = {};
    for (const nf of [125, 500]) {
      const fields = [{ name: 'region', type: 'dropdown', codes: L(['r1', 'r2']), value: '' }], rules = [], codes = Array.from({ length: 20 }, (_, i) => 'S' + (i + 1));
      for (let i = 1; i <= nf; i++) { fields.push({ name: 'site_' + i, type: 'dropdown', codes: L(codes), value: '' }); rules.push({ type: 'choices', fields: ['site_' + i], choicesAll: codes, branches: [br('region', 'r1', { choicesShow: codes.slice(0, 10) }), br('region', 'r2', { choicesShow: codes.slice(10) })] }); }
      p = await K.open(b, fields, { rules });
      const ms = await p.evaluate(() => { const s = document.getElementsByName('region')[0], r = []; for (const v of ['r1', 'r2', 'r1', 'r2', 'r1']) { s.value = v; const a = performance.now(); s.dispatchEvent(new Event('change', { bubbles: true })); r.push(performance.now() - a); } return r.sort((x, y) => x - y)[2]; });
      t[nf] = Math.round(ms); await close(p);
    }
    check('H: 4 times the fields cost about 4 times the time, not 16 (ms for 125 and 500 fields)', 'at most 6 times', t, t[500] <= 6 * Math.max(1, t[125]));
  }

  // ---- I. A ticked box whose code is also a project Missing Data Code --------------------------------
  // README.md: "Nor is a project Missing Data Code that is also one of the field's codes: the page and the server both leave such a field alone".
  if (only.includes('I')) for (const type of ['dropdown', 'radio', 'checkbox']) {
    p = await K.open(b, [{ name: 'country', type: 'dropdown', codes: L(['1', '2']), value: '1' }, { name: 'a', type, codes: L(['1', '2', '9']), value: type === 'checkbox' ? ['9'] : '9' }], { missingCodes: ['9'], rules: [Object.assign({ type: 'choices', fields: ['a'], choicesAll: ['1', '2', '9'] }, br('country', '1', { choicesShow: ['1'], blockSave: 'hard' }))] });
    const r = await K.look(p, 'a'), s = await K.saveClick(p);
    check('I' + (type === 'checkbox' ? '' : ' control') + ': ' + type + ' that holds the Missing Data Code 9: messages, saved', [0, true], [r.msg.length, s.saved]); await close(p);
  }

  // ---- J. Keyboard: the box that is unticked goes away and takes the focus with it ----------------------
  if (only.includes('J')) {
    p = await K.open(b, [{ name: 'country', type: 'dropdown', codes: L(['1', '2']), value: '1' }, { name: 'a', type: 'checkbox', codes: L(['1', '2', '9']), value: ['9'] }, { name: 'next', type: 'text', value: '' }], { rules: [Object.assign({ type: 'choices', fields: ['a'], choicesAll: ['1', '2', '9'] }, br('country', '1', { choicesHide: ['9'] }))] });
    await p.focus('#id-__chk__a_RC_9'); await p.keyboard.press('Space'); await p.waitForTimeout(150);
    const f = await p.evaluate(() => { const e = document.activeElement, r = document.getElementById('a-tr'); return r.contains(e) ? 'in the field' : e.tagName; });
    check('J: after Space on the last hidden box the focus is still in the field', 'in the field', f); await close(p);
  }

  // ---- K. 375 px: a message with one long word must not widen the page ------------------------------------
  if (only.includes('K')) {
    const codes = ['1', '2', '9'], long = "[" + 'a_long_field_name_of_the_parent_question_number_one' + "]='1' and [" + 'another_long_field_name_of_the_second_parent_question' + "]='1'";
    for (const [what, when] of [['control, a short condition', "[country]='1'"], ['a condition with long field names', long.replace(/ /g, ' ')], ['one word of 100 letters', 'x'.repeat(100)]]) {
      p = await K.open(b, [{ name: 'a', type: 'dropdown', codes: L(codes), value: '9' }], { rules: [{ type: 'choices', fields: ['a'], choicesAll: codes, choicesHide: ['9'], when, whenAst: ['const', true] }] }, { viewport: { width: 375, height: 700 } });
      const w = await p.evaluate(() => document.documentElement.scrollWidth);
      check('K: ' + what + ': page width on a 375 px phone', 'at most 375', w, w <= 375); await close(p);
    }
  }

  // ---- L. Words: what a person is told to do must be possible --------------------------------------------
  if (only.includes('L')) {
    const rule = (f) => Object.assign({ type: 'choices', fields: [f], choicesAll: ['1', '2', '9'] }, br('country', '1', { choicesHide: ['9'], blockSave: 'hard' }));
    p = await K.open(b, [{ name: 'country', type: 'dropdown', codes: L(['1', '2']), value: '1' }, { name: 'a', type: 'checkbox', codes: [['1', 'Radio'], ['2', 'Phone'], ['9', 'Van']], value: ['1', '9'] }, { name: 'ro', type: 'dropdown', codes: [['1', 'Radio'], ['2', 'Phone'], ['9', 'Van']], value: '9', readonly: true }], { rules: [rule('a'), rule('ro')] });
    const a = (await K.look(p, 'a')).msg.join(' '), ro = (await K.look(p, 'ro')).msg.join(' ');
    check('L: a checkbox message names the ticked box that is not offered', 'names "Van"', a, /Van/.test(a));
    check('L: a checkbox message does not say "pick one"', 'untick', a, !/pick one/.test(a));
    check('L: a read-only field does not tell the person to pick', 'no instruction', ro, !/pick one/.test(ro)); await close(p);
  }
  console.log('rights_choices_findings_js: ' + n + ' checks, ' + bad + ' failure(s)');
  b.end(bad ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
