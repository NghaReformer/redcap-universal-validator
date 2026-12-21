/* rights_delta_js.cjs <pages.json> [matrix.csv]: what each kind of person reads under the
   fields, and what a save does. Pages come from tests/rights_delta_pages.php. */
'use strict';
const fs = require('fs'); const { boot, notes } = require('./rights_delta_driver.cjs');
const P = JSON.parse(fs.readFileSync(process.argv[2], 'utf8')); const rows = []; let fail = 0;
const FIELDS = { w0: 1, same: 1, ask: 1, prev: 1, sec: 1, free: 1, lang: 1, bad: 1 };
function row(c, who, surface, want, got) {
  const ok = want instanceof RegExp ? want.test(got) : JSON.stringify(want) === JSON.stringify(got); if (!ok) fail++;
  const t = (v) => (v instanceof RegExp ? String(v) : typeof v === 'string' ? v : JSON.stringify(v));
  rows.push([c, who, surface, t(want), t(got), ok ? 'pass' : 'fail', 'tests/rights_delta_js.cjs']);
  if (!ok) console.error(`FAIL [${who}] ${c}\n   want ${t(want)}\n   got  ${t(got)}`);
}
const text = (env, f) => notes(env, f).map((c) => c.innerHTML.replace(/<[^>]+>/g, '').replace(/&#10007;/g, '✗').replace(/&#9888;/g, '⚠').replace(/&quot;/g, '"').replace(/&#39;/g, "'")).join(' | ');
function put(env, f, v) { env.els[f].value = v; for (const t of ['input', 'change', 'blur']) env.els[f].fire(t); }
function save(env) { const a = env.win._a, c = env.win._c, ev = { p: false, preventDefault() { this.p = true; }, stopImmediatePropagation() {} }; env.doc.fire('submit', ev); return env.win._a > a ? 'held' : env.win._c > c ? 'asked' : ev.p ? 'prevented' : 'saved'; }
for (const [who, p] of Object.entries(P)) {
  const survey = who.startsWith('P16'), barred = /barred/.test(who), unread = /unreadable/.test(who), surface = survey ? 'survey' : 'page';
  if (unread) {   /* 2.7.4: rights that cannot be read give a page with no rule of the module; the save is still audited */
    row('rights that cannot be read: no rule of the module on the page', who, surface, 0, ((p.cfg && p.cfg.rules) || []).length);
    row('...and no value of another entry in the page', who, surface, false, JSON.stringify(p.cfg || {}).includes('61.237') || JSON.stringify(p.cfg || {}).includes('70.4'));
    continue;
  }
  const fresh = (f, v, cfg) => { const e = boot(FIELDS, cfg || p.cfg); put(e, 'w0', '70'); put(e, f, v); return e; };
  let e = fresh('same', '76');
  row('a field on this page: the note', who, surface, survey ? /^✗ This value rose by 6 kg \(8\.6%\) from 70 kg\. Allowed: a change of at most 5 kg\.$/ : /^✗ This value rose by 6 kg \(8\.6%\) from 70 kg \(\[w0\]\)\. Allowed: a change of at most 5 kg\.$/, text(e, 'same'));
  row('a field on this page, "hard": the save is held', who, surface, 'held', save(e));
  row('a field on this page, "confirm": the save asks', who, surface, 'asked', save(fresh('ask', '76')));
  row('a change of exactly the limit: nothing is shown', who, surface, '', text(fresh('same', '75'), 'same'));
  e = fresh('prev', '90');
  row('the previous visit of this form: the note', who, surface, survey ? /^$/ : /rose by 19\.6 kg \(27\.8%\) from 70\.4 kg \(the previous event\)\. Allowed: a change of at most 10%\./, text(e, 'prev'));
  row('the previous visit, "hard": a saved value never holds the save (ex:5159)', who, surface, 'saved', save(e));
  if (!survey) {
    e = fresh('prev', '90', p.gap);
    row('a visit stepped over: the note names the entry', who, surface, /from 70\.4 kg \(the nearest earlier value, at visit1_arm_1\)/, text(e, 'prev'));
  }
  e = fresh('sec', '90');
  const told = text(e, 'sec');
  row('a value of a form this person may ' + (barred || unread || survey ? 'not ' : '') + 'open: the note', who, surface,
    survey ? /^$/ : barred || unread ? /not checked on this page: that value is on a form you cannot view here\. It is checked when the record is saved\./ : /rose by 28\.763 kg \(47%\) from 61\.237 kg \(\[enrol_arm_1\]\[w_sec\]\)/, told);
  row('...and it does not hold the save', who, surface, 'saved', save(e));
  row('...the value is nowhere on the page', who, surface, !(barred || unread || survey), JSON.stringify(p.cfg).includes('61.237'));
  row('the same field left blank: no note', who, surface, '', text(fresh('sec', ''), 'sec'));
  row('text in a field with no validation is named, whoever it is (ex:4968)', who, surface, /^✗ This is not a number\.$/, text(fresh('free', '7O kg'), 'free'));
  row('a message with languages, none chosen', who, surface, '✗ Weigh again.', text(fresh('lang', '90'), 'lang'));
  const fr = fresh('lang', '70'); fr.win.REDCap = { MultiLanguage: { getCurrentLanguage: () => 'fr' } }; put(fr, 'lang', '90');
  row('a message with languages, French chosen', who, surface, '✗ Pesez encore.', text(fr, 'lang'));
  fr.win.REDCap.MultiLanguage.getCurrentLanguage = () => 'de'; put(fr, 'lang', '91');
  row('a message with languages, one chosen that the map does not hold', who, surface, '✗ Weigh again.', text(fr, 'lang'));
  const bad = text(fresh('bad', '5'), 'bad');
  row('a tag that cannot work: the note under the field', who, surface, survey ? /Automatic checking of this field is unavailable/ : /"vs" names "\[nope\]", which is not a field in this project/, bad);
  row('errors of fields on other forms are told to designers only', who, surface, /^P[13] /.test(who), JSON.stringify(p.cfg).includes('nope_secret'));
  const ids = notes(fresh('same', '76'), 'same');
  row('the note is a live region tied to the field', who, surface, [true, true, true], [ids[0].getAttribute('aria-live') === 'polite' || ids[0].getAttribute('role') === 'status', e.els.same.getAttribute('aria-describedby') !== null, true]);
}
if (process.argv[3]) fs.writeFileSync(process.argv[3], rows.map((r) => r.map((c) => '"' + String(c).replace(/"/g, '""') + '"').join(',')).join('\n') + '\n');
console.log(`rights_delta_js: ${rows.length} checks, ${fail} failure(s)`); process.exit(fail ? 1 : 0);
