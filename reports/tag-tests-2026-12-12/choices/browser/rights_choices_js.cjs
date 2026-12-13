/*
 * rights_choices_js.cjs: what each kind of person is offered by @UVCHOICES.
 *
 * tests/rights_choices_php.php writes the page configuration of every person
 * (P1 to P20). This suite draws the form with each one in real Chromium and
 * reads what is on screen, what a save holds and what it sends. The record
 * holds a hidden answer in every filtered field: region=201, ward=2, bed=3 and
 * reach=9 ticked.
 *
 *   node reports/tag-tests-2026-12-12/choices/browser/rights_choices_js.cjs [matrix.csv]
 */
'use strict';
const fs = require('fs'), os = require('os'), path = require('path');
const { execFileSync } = require('child_process');
const K = require('./rights_choices_page.cjs');
const L = (a) => a.map((x) => [x]);
let n = 0, bad = 0; const rows = [];
function check(what, who, surface, want, got) {
  n++; const a = JSON.stringify(want), g = JSON.stringify(got), ok = a === g;
  rows.push([what, who, surface, a, g, ok ? 'pass' : 'fail', 'browser/rights_choices_js.cjs']);
  if (!ok) { bad++; console.error('FAIL: ' + what + ' [' + who + '] expected ' + a + ', got ' + g); }
}
const pick = (p, f, v) => p.evaluate(([f, v]) => { const s = document.querySelector('select[name="' + f + '"]'); if (s) { s.value = v; s.dispatchEvent(new Event('change', { bubbles: true })); return; } const r = [...document.getElementsByName(f + '___radio')].find((x) => x.value === v); if (r) { r.click(); return; } const i = document.getElementsByName(f)[0]; i.value = v; i.dispatchEvent(new Event('input', { bubbles: true })); i.dispatchEvent(new Event('change', { bubbles: true })); }, [f, v]);
(async () => {
  const tmp = path.join(os.tmpdir(), 'rights_choices_pages_' + process.pid + '.json');
  execFileSync('php', [path.join(__dirname, '..', '..', '..', '..', 'tests', 'rights_choices_php.php'), '--pages=' + tmp], { stdio: ['ignore', 'ignore', 'inherit'] });
  const pages = JSON.parse(fs.readFileSync(tmp, 'utf8')); fs.unlinkSync(tmp);
  const b = await K.launch();
  for (const who of Object.keys(pages)) {
    const P = pages[who], c = P.config;
    if (!c || /^event /.test(who)) continue;
    const ro = !!P.readonly, reads = !!P.person.reads, sv = !!P.survey;
    const F = [
      { name: 'country', type: 'radio', codes: L(['1', '2']), value: '1', readonly: ro },
      { name: 'region', type: 'dropdown', codes: L(['101', '102', '201', '202']), value: '201', readonly: ro },
      { name: 'ward', type: 'radio', codes: L(['1', '2', '3']), value: '2', readonly: ro },
      { name: 'bed', type: 'dropdown', codes: L(['1', '2', '3']), value: '3', readonly: ro },
      { name: 'code_here', type: 'text', value: 'ZZCHOICES99', readonly: ro },
      { name: 'reach', type: 'checkbox', codes: L(['1', '2', '9']), value: ['1', '9'], readonly: ro }];
    const p = await K.open(b, F, c);
    const at = sv ? 'survey' : 'page';
    let r = await K.look(p, 'region');
    check('a hidden saved answer stays on screen, the rest of the hidden ones go', who, at, [['101', '102', '201'], '201', true], [r.offered, r.value, r.msg.length > 0]);
    r = await K.look(p, 'ward');
    check('parent on another form, fixed value: the same choices for everybody', who, at, [['1', '2'], '2'], [r.offered, r.value]);
    r = await K.look(p, 'bed');
    check('parent on another form, live value: filtered with rights, every choice without', who, at, [reads ? ['1', '3'] : ['1', '2', '3'], '3'], [r.offered, r.value]);
    r = await K.look(p, 'reach');
    check('a ticked hidden box stays and stays ticked', who, at, [['1', '2', '9'], ['1', '9']], [r.offered, r.value]);
    let s = await K.saveClick(p);
    if (ro) {
      check('a field that cannot be changed never holds the save', who, 'save', true, s.saved);
    } else {
      check('hard: the save is held while the hidden answer is there', who, 'save', [false, true], [s.saved, p.dialogs.join(' ').includes('Label of region')]);
      p.dialogs.length = 0;
      await pick(p, 'region', '101');
      if (reads) await pick(p, 'bed', '1');
      await p.waitForTimeout(30);
      s = await K.saveClick(p);
      check('a permitted answer saves; the untouched hidden ones are sent as they were', who, 'save',
        [true, ['101'], ['2'], ['9']], [s.saved, s.data && s.data.region, s.data && s.data.ward, s.data && s.data['__chk__reach_RC_9']]);
      await pick(p, 'country', '2'); await p.waitForTimeout(30);
      r = await K.look(p, 'region');
      check('the parent changes: the other branch at once', who, at, ['101', '201', '202'], r.offered);
    }
    check('no script error', who, at, [], p.errors);
    const ctx = p.context(); await Promise.race([ctx.close(), new Promise((q) => setTimeout(q, 3000))]);
  }
  if (process.argv[2]) fs.writeFileSync(process.argv[2], rows.map((r) => r.map((v) => '"' + String(v).slice(0, 400).replace(/"/g, '""') + '"').join(',')).join('\n') + '\n');
  console.log('rights_choices_js: ' + n + ' checks, ' + bad + ' failure(s)');
  b.end(bad ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
