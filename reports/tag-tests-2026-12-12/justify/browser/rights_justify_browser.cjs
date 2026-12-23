/*
 * rights_justify_browser.cjs: @UVJUSTIFY on a page drawn by a real browser (headless
 * Chrome or Edge), with the module's own configuration and js/engine.min.js.
 *
 *   node reports/tag-tests-2026-12-12/justify/browser/rights_justify_browser.cjs               what the person sees
 *   node reports/tag-tests-2026-12-12/justify/browser/rights_justify_browser.cjs perf [out.csv] times on forms of 50, 100, 500 and 2,000 fields
 *   UVTAG_MATRIX=out.csv                            one CSV row per check
 *
 * BROWSER=<path> picks the browser.
 */
'use strict';
const fs = require('fs'), os = require('os'), path = require('path');
const { spawn, spawnSync } = require('child_process');
const BROWSER = process.env.BROWSER || ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'uvj-'));
process.on('exit', () => { try { fs.rmSync(tmp, { recursive: true, force: true }); } catch (e) {} });
let n = 0, fail = 0; const rows = [];
const csv = (a) => a.map((x) => '"' + String(x).replace(/"/g, '""') + '"').join(',');
function check(name, person, want, got) {
  n++;
  const ok = JSON.stringify(want) === JSON.stringify(got);
  if (!ok) { fail++; console.error('FAIL: [' + person + '] ' + name + ': expected ' + JSON.stringify(want) + ', got ' + JSON.stringify(got)); }
  rows.push(csv([name, person, 'page', typeof want === 'string' ? want : JSON.stringify(want), typeof got === 'string' ? got : JSON.stringify(got), ok ? 'pass' : 'fail', 'reports/tag-tests-2026-12-12/justify/browser/rights_justify_browser.cjs']));
}
const HELP = `
const $f = (x) => document.getElementsByName(x)[0];
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const fire = (e, t) => e.dispatchEvent(new Event(t, { bubbles: true }));
async function type(x, v) { const e = $f(x); e.focus(); e.value = v; fire(e, 'input'); fire(e, 'change'); e.blur(); await sleep(30); }
async function save() { alerts.length = 0; window.sent = 0; document.getElementById('submit-btn-saverecord').click(); await sleep(30); return alerts[0] || (window.sent ? 'saved' : 'prevented'); }
const note = (x) => { const m = document.querySelector('#' + x + '-tr [id$="-j"]'); return m && getComputedStyle(m).display !== 'none' ? m.textContent : ''; };
const done = (o) => { document.getElementById('out').textContent = JSON.stringify(o); };
`;
/* One browser for the whole run, driven over its debugging port. Only this process is ever stopped. */
const prof = path.join(tmp, 'prof');
let chrome = null, port = 0;
async function start() {
  chrome = spawn(BROWSER, ['--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check', '--allow-file-access-from-files',
    '--remote-debugging-port=0', '--user-data-dir=' + prof, 'about:blank'], { stdio: 'ignore' });
  for (let i = 0; i < 300; i++) {
    try { port = Number(fs.readFileSync(path.join(prof, 'DevToolsActivePort'), 'utf8').split('\n')[0]); if (port) return; } catch (e) {}
    await new Promise((r) => setTimeout(r, 200));
  }
  throw new Error('the browser did not start');
}
async function stop() {
  try { const v = await (await fetch('http://127.0.0.1:' + port + '/json/version')).json(); const ws = new WebSocket(v.webSocketDebuggerUrl); await new Promise((r) => { ws.onopen = r; }); ws.send('{"id":1,"method":"Browser.close"}'); await new Promise((r) => setTimeout(r, 1500)); } catch (e) {}
  if (chrome && chrome.exitCode === null) chrome.kill();
}
/* The page with $script run in it, as {the script's answer, what PHP said}. */
async function run(fields, kind, ro, shared, script, o = {}) {
  const js = path.join(tmp, 's.js'), html = path.join(tmp, 'p' + Math.random().toString(36).slice(2) + '.html');
  fs.writeFileSync(js, HELP + '(async () => { try { ' + script + ' } catch (e) { done({ error: String(e && e.stack || e) }); } })();');
  const p = spawnSync('php', [path.join(__dirname, '../../../../tests/rights_justify_page.php'), String(fields), kind, ro ? '1' : '0', shared ? '1' : '0', js], { maxBuffer: 1 << 28 });
  let out = p.stdout.toString('utf8');
  if (o.edit) out = o.edit(out);
  fs.writeFileSync(html, out);
  const tab = await (await fetch('http://127.0.0.1:' + port + '/json/new?about:blank', { method: 'PUT' })).json();
  const ws = new WebSocket(tab.webSocketDebuggerUrl);
  await new Promise((r) => { ws.onopen = r; });
  let id = 0; const wait = new Map();
  ws.onmessage = (m) => { const d = JSON.parse(m.data); if (wait.has(d.id)) { wait.get(d.id)(d.result || d.error); wait.delete(d.id); } };
  const send = (method, params = {}) => new Promise((r) => { wait.set(++id, r); ws.send(JSON.stringify({ id, method, params })); });
  if (o.width) await send('Emulation.setDeviceMetricsOverride', { width: o.width, height: 812, deviceScaleFactor: 1, mobile: true });
  await send('Page.enable');
  await send('Page.navigate', { url: 'file:///' + html.replace(/\\/g, '/') });
  let ans = { error: 'no answer' };
  for (let i = 0; i < (o.wait || 30000) / 100; i++) {
    const r = await send('Runtime.evaluate', { expression: "(document.getElementById('out')||{}).textContent||''", returnByValue: true });
    const v = r && r.result ? r.result.value : '';
    if (v) { ans = JSON.parse(v); break; }
    await new Promise((q) => setTimeout(q, 100));
  }
  if (o.shot) { const png = await send('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(o.shot, Buffer.from(png.data, 'base64')); }
  ws.close();
  await fetch('http://127.0.0.1:' + port + '/json/close/' + tab.id).catch(() => {});
  fs.unlinkSync(html);
  return { ans, php: JSON.parse(p.stderr.toString('utf8').trim().split('\n').pop()) };
}

(async () => {
await start();
if (process.argv[2] === 'perf') {
  const reps = 15, lines = [];
  const say = (what, size, ms, bytes) => {
    ms = ms.slice().sort((a, b) => a - b);
    const med = ms[Math.floor(ms.length / 2)], p95 = ms[Math.min(ms.length - 1, Math.floor(ms.length * 0.95))];
    console.log(what.padEnd(66), String(size).padStart(6), 'median', med.toFixed(1).padStart(8), 'p95', p95.toFixed(1).padStart(8), 'bytes', bytes);
    lines.push(csv([what, size, med.toFixed(1), p95.toFixed(1), '', bytes]));
  };
  const SCRIPT = `
    await sleep(200);
    const o = {};
    o.boot = window.__boot;
    const time = async (fn) => { const out = []; for (let i = 0; i < ${reps}; i++) { const t = performance.now(); fn(i); await new Promise((r) => { const c = new MessageChannel(); c.port1.onmessage = r; setTimeout(() => setTimeout(() => c.port2.postMessage(0), 0), 0); }); out.push(performance.now() - t); await sleep(5); } return out; };
    const reason = document.getElementsByName('why_1')[0] ? 'why_1' : 'why_all';
    o.idle = await time(() => {});
    o.change = await time((i) => { const e = $f('wt_1'); e.value = i % 2 ? '70' : '300'; fire(e, 'input'); fire(e, 'change'); fire(e, 'blur'); });
    $f('wt_1').value = '300'; fire($f('wt_1'), 'change'); await sleep(50);
    o.why = await time((i) => { const e = $f(reason); e.value = i % 2 ? '' : 'x' + i; fire(e, 'input'); fire(e, 'change'); });
    o.branch = await time(() => { window.doBranching(); });
    o.guard = []; for (let i = 0; i < ${reps}; i++) { const t = performance.now(); document.getElementById('submit-btn-saverecord').click(); o.guard.push(performance.now() - t); await sleep(5); }
    for (const e of document.querySelectorAll('input[name^="wt_"]')) { e.value = '300'; fire(e, 'change'); } await sleep(700);
    o.whyAll = await time((i) => { const e = $f(reason); e.value = i % 2 ? '' : 'y' + i; fire(e, 'input'); fire(e, 'change'); });
    o.branchAll = await time(() => { window.doBranching(); });
    done(o);`;
  const boot = (h) => h.replace('<script type="application/json" id="inspire-validator-config">', '<script>window.__e0=performance.now();</script><script type="application/json" id="inspire-validator-config">')
    .replace('</script></body>', '</script><script>document.addEventListener("DOMContentLoaded",function(){var t=performance.now();window.__boot=[t-window.__dom];});</script></body>')
    .replace('<form id="form"', '<script>window.__engine=performance.now()-window.__e0;document.addEventListener("DOMContentLoaded",function(){window.__dom=performance.now();},true);</script><form id="form"');
  for (const shared of [0, 1]) for (const size of [50, 100, 500, 2000]) {
    const how = shared ? ', one reason field for all' : ', a reason field each';
    /* the page's load listeners: one put before the engine's takes the time, one after it reads it */
    const first = (h) => h.replace('<script>window.__t0=', '<script>document.addEventListener("DOMContentLoaded",function(){window.__dom=performance.now();});window.__t0=')
      .replace('<pre id="out"></pre>', '<pre id="out"></pre><script>document.addEventListener("DOMContentLoaded",function(){window.__boot=[performance.now()-window.__dom];});</script>');
    const r = await run(size, 'form', 0, shared, SCRIPT, { edit: first, wait: 60000 });
    if (r.ans.error) { console.log(size, shared, r.ans.error); continue; }
    say('page: PHP builds the configuration' + how, size, [r.php.ms], r.php.configBytes);
    say('page: engine binds the form (first run)' + how, size, r.ans.boot, r.php.configBytes);
    say('page: one change of a checked field' + how, size, r.ans.change, '');
    say('page: one change of a reason field' + how, size, r.ans.why, '');
    say('page: one doBranching() call' + how, size, r.ans.branch, '');
    say('page: the save guard' + how, size, r.ans.guard, '');
    say('page: one change of a reason field, every value broken' + how, size, r.ans.whyAll, '');
    say('page: one doBranching() call, every value broken' + how, size, r.ans.branchAll, '');
    say('page: the measure itself (nothing changed)' + how, size, r.ans.idle, '');
  }
  if (process.argv[3]) fs.writeFileSync(process.argv[3], lines.join('\n') + '\n');
  await stop();
  process.exit(0);
}

const FLOW = `
  await sleep(300);
  const o = {};
  o.note0 = note('wt_1');
  await type('wt_1', '300');
  o.noteBroken = note('wt_1');
  o.held = await save();
  o.focus = document.activeElement && document.activeElement.name;
  const m = document.querySelector('#wt_1-tr [id$="-j"]');
  o.aria = m && [m.getAttribute('role'), m.getAttribute('aria-live'), ($f('wt_1').getAttribute('aria-describedby') || '').split(' ').indexOf(m.id) >= 0, $f('wt_1').getAttribute('aria-invalid')];
  const r = m && m.getBoundingClientRect();
  o.fits = r && r.right <= document.documentElement.clientWidth && document.documentElement.scrollWidth <= document.documentElement.clientWidth;
  o.font = m && getComputedStyle(m).fontSize;
  await type('why_1', '   '); o.spaces = await save();
  await type('why_1', '.'); o.one = await save(); o.noteGiven = note('wt_1');
  await type('why_1', ''); o.cleared = await save();
  await type('why_1', '<img src=x onerror="window.hacked=1">'); o.script = await save(); o.hacked = !!window.hacked;
  o.valueKept = $f('wt_1').value;
  done(o);`;
const HELD = 'Cannot save yet — please fix the flagged field(s):\n• Weight 1 (or give a reason in “Why weight 1 is right”)';
const NOTE = 'Fix this value, or say why it is right in “Why weight 1 is right”.';
for (const [kind, who] of [['form', 'P5 no design rights, no group'], ['survey', 'P16 survey respondent']]) {
  const a = (await run(3, kind, 0, 0, FLOW)).ans;
  if (a.error) { check('the page ran', who, '', a.error); continue; }
  check(kind + ': no note while the value is right', who, '', a.note0);
  check(kind + ': a note under the broken value asks for the reason', who, NOTE, a.noteBroken);
  check(kind + ': Save is held and says what to do', who, HELD, a.held);
  check(kind + ': focus goes to the broken field', who, 'wt_1', a.focus);
  check(kind + ': the note is a polite status, is named by the field, and the field is marked invalid', who, ['status', 'polite', true, 'true'], a.aria);
  check(kind + ': spaces alone: still held', who, HELD, a.spaces);
  check(kind + ': one full stop is a reason (documented)', who, 'saved', a.one);
  check(kind + ': the note goes once a reason is given', who, '', a.noteGiven);
  check(kind + ': the reason cleared: held again', who, HELD, a.cleared);
  check(kind + ': script text as a reason saves and does not run', who, ['saved', false], [a.script, a.hacked]);
  check(kind + ': what was typed stays after each held save', who, '300', a.valueKept);
}
{ // P11a: the form is read only. Nothing the person can do, so nothing may hold or ask.
  const a = (await run(3, 'form', 1, 0, `await sleep(300); const e = $f('wt_1'); e.value = '300'; fire(e, 'change'); await sleep(50); const o = { note: note('wt_1'), save: await save() }; done(o);`)).ans;
  check('read-only form with a broken saved value: no note, no hold', 'P11a this form: read only', ['', 'saved'], [a.note, a.save]);
}
{ // a phone, 375 px wide; and the same at 200 % zoom (half the width)
  for (const [width, what] of [[375, 'a phone, 375 px wide'], [600, 'a 1,200 px window at 200 % zoom']]) {
    const a = (await run(2, 'form', 0, 0, FLOW, { width, shot: process.env.UVTAG_SHOTS ? path.join(process.env.UVTAG_SHOTS, 'page_' + width + '.png') : null })).ans;
    check(what + ': the note stays on the screen', 'P5 no design rights, no group', true, a.fits);
  }
}
{ // the note while the saved reason is for an earlier value, with the rule's own message in two languages
  const edit = (h) => h.replace('{"type":"justify","justifyReason":"why_1","fields":["wt_1"]}', '{"type":"justify","justifyReason":"why_1","fields":["wt_1"],"justifyStale":["wt_1"],"message":"Dites pourquoi.","i18n":{"message":{"fr":"Dites pourquoi."}}}')
    .replace('name="why_1" value=""', 'name="why_1" value="vieux motif"');
  const a = (await run(2, 'form', 0, 0, `await sleep(300); const o = {}; await type('wt_1', '300'); o.stale = note('wt_1'); o.held = await save(); await type('why_1', ''); o.blank = note('wt_1'); await type('why_1', 'nouveau'); o.ok = await save(); done(o);`, { edit })).ans;
  check('an old reason: held, a new one is asked for', 'P5 no design rights, no group', 'Cannot save yet — please fix the flagged field(s):\n• Weight 1 (or give a new reason in “Why weight 1 is right”)', a.held);
  check('the message in the project\'s language asks for a missing reason', 'P5 no design rights, no group', 'Dites pourquoi.', a.blank);
  check('a message set in the project\'s language also stands for an old reason', 'P5 no design rights, no group', false, /was given for an earlier value/.test(a.stale));
  check('a new reason releases the save', 'P5 no design rights, no group', 'saved', a.ok);
}
{ // one reason field for two values: the second value is new, its field was blank
  const edit = (h) => h.replace('name="why_all" value=""', 'name="why_all" value="scale reads high"').replace('name="wt_2" value="70"', 'name="wt_2" value=""').replace('name="wt_1" value="70"', 'name="wt_1" value="300"');
  const a = (await run(2, 'form', 0, 1, `await sleep(300); const o = {}; o.first = note('wt_1'); await type('wt_2', '300'); o.second = note('wt_2'); o.held = await save(); done(o);`, { edit })).ans;
  check('shared reason: the value it was saved with stands', 'P5 no design rights, no group', '', a.first);
  check('shared reason: a first value in another field is not called a change of an earlier value', 'P5 no design rights, no group', false, /earlier value/.test(a.second));
}
if (process.env.UVTAG_MATRIX) fs.writeFileSync(process.env.UVTAG_MATRIX, rows.join('\n') + '\n');
console.log('rights_justify_browser: ' + n + ' checks, ' + fail + ' failure(s)');
await stop();
process.exit(fail ? 1 : 0);
})().catch(async (e) => { console.error(e); await stop(); process.exit(1); });
