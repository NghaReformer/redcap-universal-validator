/* rights_range_js.cjs - what Save says about an unusual and an implausible value (RANGE-5). Run: node tests/rights_range_js.cjs */
'use strict';
const { open } = require('./support/rights_range_page.cjs');
let n = 0, bad = 0; const check = (l, ok, got) => { n++; if (!ok) { bad++; console.log('FAIL: ' + l + ' (got ' + JSON.stringify(got) + ')'); } };
const config = Object.assign({}, require('./page_defaults.json').defaults, { context: 'form', singleFields: [], pooledFields: [], rules: [
  { type: 'range', rangeSoftLo: '12', rangeSoftHi: '17', rangeHardLo: '3', rangeHardHi: '25', rangeSoftText: '12 to 17 g/dL', fields: ['hb'] }, { type: 'range', rangeHardLo: '40', rangeHardHi: '250', fields: ['sbp'] },
  { type: 'range', rangeHardLo: '30', rangeHardHi: '43', rangeHardBlock: 'confirm', fields: ['temp'] }] });
const html = '<script type="application/json" id="inspire-validator-config">' + JSON.stringify(config) + '</script>';
const page = () => open({ html, fields: [{ name: 'hb' }, { name: 'sbp' }, { name: 'temp' }], confirm: true });
let p = page(); p.set('hb', '11'); p.w.dataEntrySubmit('submit-btn-saverecord');
check('an unusual value alone is asked about once and saved on Yes', p.w.confirms.length === 1 && p.w.saved.length === 1, [p.w.confirms, p.w.saved]);
p = page(); p.set('sbp', '300'); p.w.dataEntrySubmit('submit-btn-saverecord');
check('an implausible value alone holds the save', p.w.alerts.length === 1 && p.w.saved.length === 0, [p.w.alerts, p.w.saved]);
p = page(); p.set('hb', '11'); p.set('sbp', '300'); p.w.dataEntrySubmit('submit-btn-saverecord');
check('with both, "please fix" names only the implausible one (RANGE-5)', p.w.alerts.length === 1 && !/hb/.test(p.w.alerts[0]), p.w.alerts);
p.set('sbp', '120'); p.w.dataEntrySubmit('submit-btn-saverecord');
check('once that is corrected, the unusual one is asked about', p.w.confirms.length === 1 && p.w.saved.length === 1, [p.w.confirms, p.w.saved]);
check('the question says the value is unusual, and what is usual', p.w.confirms[0] === 'Unusual, please check:\n• hb: expected 12 to 17 g/dL\n\nSave anyway?', p.w.confirms[0]);
p = page(); p.set('hb', '11'); p.set('temp', '50'); p.w.dataEntrySubmit('submit-btn-saverecord');
check('a check that failed and an unusual value each stand under their own heading', p.w.confirms[0] === 'Validation FAILED for:\n• temp\n\nUnusual, please check:\n• hb: expected 12 to 17 g/dL\n\nSave anyway?', p.w.confirms[0]);
p = page(); p.set('hb', '30'); p.set('hb', '11'); p.set('hb', '14'); p.w.dataEntrySubmit('submit-btn-saverecord');
check('a corrected value asks nothing', p.w.confirms.length === 0 && p.w.saved.length === 1, [p.w.confirms, p.w.saved]);
p = page(); p.set('hb', '11'); p.set('sbp', '300'); p.w.dataEntrySubmit('submit-btn-saverecord');
check('with both, the cursor goes to the implausible one (RANGE-5)', document.activeElement && document.activeElement.name === 'sbp', document.activeElement && document.activeElement.name);
console.log(`rights_range_js: ${n} checks, ${bad} failure(s)`); process.exit(bad ? 1 : 0);
