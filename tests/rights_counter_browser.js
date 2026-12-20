/*
 * rights_counter_browser.js - the page side of @UVCOUNTER in a real browser
 * (headless Chrome), for the tag tests of 2026-12-12.
 *
 * Part 1 looks at the box as a person meets it: mouse, keyboard, screen
 * reader names, 375 px, the text of a blank box, a survey page. Part 2 times
 * the engine on forms of 50, 500 and 2,000 fields with 0, 1 and 25 counters.
 *
 * Run:  node tests/rights_counter_browser.js <scratch folder> [matrix.csv] [perf.csv]
 * The folder takes a throw-away browser profile and the pages.
 */
'use strict';
const fs = require('fs');
const path = require('path');
const { spawn, spawnSync } = require('child_process');
const { pathToFileURL } = require('url');
const CHROME = [process.env.UV_CHROME, 'C:/Program Files/Google/Chrome/Application/chrome.exe', '/usr/bin/google-chrome'].find((p) => p && fs.existsSync(p));
const dir = process.argv[2];
if (!dir || !CHROME) { console.error('usage: node tests/rights_counter_browser.js <scratch folder>; Chrome is needed'); process.exit(2); }
fs.mkdirSync(dir, { recursive: true });
const ENGINE = fs.readFileSync(path.join(__dirname, '..', 'js', 'engine.min.js'), 'utf8');
const DEFAULTS = require('./page_defaults.json').defaults;

const rows = [], perf = [];
let n = 0, bad = 0; const known = [];
function t(name, person, expected, actual, pass, finding) {
  n++;
  for (const p of person.split(' ')) rows.push([name, p, 'page', expected, typeof actual === 'string' ? actual : JSON.stringify(actual), pass ? 'pass' : 'fail', 'tests/rights_counter_browser.js' + (finding ? ' (' + finding + ')' : '')]);
  if (pass) return;
  if (finding) { known.push(finding + '  ' + name + ': got ' + JSON.stringify(actual)); return; }
  bad++; console.log('FAIL: ' + name + ': wanted ' + expected + ', got ' + JSON.stringify(actual));
}

/** A form as REDCap draws it: one row per field, the configuration and the engine above it. */
function html(fields, counters, opts, script) {
  opts = opts || {};
  const cfg = Object.assign({ singleFields: [], pooledFields: [] }, DEFAULTS, { context: opts.survey ? 'survey' : 'form', configShape: 1, rules: opts.rules || counters.map((f) => ({ type: 'counter', fields: [f] })) });
  const tr = fields.map((f) => '<tr id="' + f.name + '-tr" sq_id="' + f.name + '"><td class="labelrc col-7"><label id="label-' + f.name + '">' + (f.label || f.name) + '</label></td>'
    + '<td class="data col-5"><input autocomplete="new-password" aria-labelledby="label-' + f.name + '" class="x-form-text x-form-field" type="text" name="' + f.name + '" value="' + (f.value || '') + '"></td></tr>').join('\n');
  return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{font:13px Arial}.x-form-text{border:1px solid #b5b8c8;padding:3px;width:150px}</style></head><body>'
    + '<script>window.__t0=performance.now();</script>'
    + '<script type="application/json" id="inspire-validator-config">' + JSON.stringify(cfg) + '</script><script>' + ENGINE.replace(/<\/script/g, '<\\/script') + '</script><script>window.__t1=performance.now();</script>'
    + '<form name="form" id="form" onsubmit="return false"><table id="questiontable"><tbody>' + tr + '</tbody></table><button type="button" name="submit-btn-saverecord">Save &amp; Exit Form</button></form>'
    + '<pre id="out"></pre><script>\nconst sleep=(ms)=>new Promise(r=>setTimeout(r,ms));\nwindow.addEventListener("load",async()=>{let o;try{o=await (async()=>{' + script + '})();}catch(e){o={error:String(e&&e.stack||e)};}document.getElementById("out").textContent="@@"+JSON.stringify(o)+"@@";document.title="done";});</script></body></html>';
}
/* One browser for the whole run, driven over the DevTools protocol. */
let run = 0, child = null, ws = null, seqNo = 0; const waiting = new Map();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
async function startChrome() {
  const prof = path.resolve(dir, 'profile' + process.pid);
  child = spawn(CHROME, ['--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check', '--disable-extensions', '--remote-debugging-port=0', '--user-data-dir=' + prof, 'about:blank'], { stdio: 'ignore' });
  const portFile = path.join(prof, 'DevToolsActivePort');
  for (let i = 0; i < 240 && !fs.existsSync(portFile); i++) await sleep(250);
  await sleep(300);
  const port = fs.readFileSync(portFile, 'utf8').split('\n')[0].trim();
  let target = null;
  for (let i = 0; i < 40 && !target; i++) { target = (await (await fetch('http://127.0.0.1:' + port + '/json')).json()).find((x) => x.type === 'page'); if (!target) await sleep(250); }
  ws = new WebSocket(target.webSocketDebuggerUrl);
  await new Promise((ok, no) => { ws.onopen = ok; ws.onerror = no; });
  ws.onmessage = (m) => { const d = JSON.parse(m.data); if (d.id && waiting.has(d.id)) { waiting.get(d.id)(d); waiting.delete(d.id); } };
}
function send(method, params) { const id = ++seqNo; ws.send(JSON.stringify({ id, method, params: params || {} })); return new Promise((ok) => waiting.set(id, ok)); }
async function chrome(page, size) {
  const file = path.join(dir, 'p' + (++run) + '.html');
  fs.writeFileSync(file, page);
  const [w, h] = (size || '1200,900').split(',').map(Number);
  await send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 500 });
  await send('Page.navigate', { url: pathToFileURL(file).href });
  for (let i = 0; i < 1200; i++) {
    const a = await send('Runtime.evaluate', { expression: 'document.title==="done"&&location.href.endsWith("/p' + run + '.html")?document.getElementById("out").textContent:""', returnByValue: true });
    const m = /^@@(.*)@@$/s.exec((a.result && a.result.result && a.result.result.value) || '');
    if (m) { fs.unlinkSync(file); return JSON.parse(m[1]); }
    await sleep(50);
  }
  throw new Error('no answer from the page');
}
/* Browser.close can hang on a busy machine, so the browser's own process tree is ended by its id. */
function stopChrome() {
  if (!child) return;
  if (process.platform === 'win32') spawnSync('taskkill', ['/PID', String(child.pid), '/T', '/F'], { stdio: 'ignore', timeout: 20000 });
  else child.kill('SIGKILL');
  child = null;
}

async function main() {
await startChrome();
// ---- 1. the box --------------------------------------------------------------------
const look = 'const el=document.getElementsByName("seq")[0];const c=getComputedStyle(el);const other=getComputedStyle(document.getElementsByName("age")[0]);el.focus();const focus=document.activeElement===el;'
  + 'el.setSelectionRange&&el.setSelectionRange(0,0);document.execCommand("insertText",false,"9");'
  + 'return {value:el.value,readOnly:el.readOnly,aria:el.getAttribute("aria-readonly"),ph:el.placeholder,focus,sameLook:c.backgroundColor===other.backgroundColor&&c.color===other.color&&c.borderColor===other.borderColor&&c.cursor===other.cursor,'
  + 'width:el.getBoundingClientRect().width,phWidth:(()=>{const k=document.createElement("canvas").getContext("2d");k.font=c.font;return k.measureText(el.placeholder).width;})(),desc:el.getAttribute("aria-describedby"),title:el.title,row:getComputedStyle(document.getElementById("seq-tr")).display};';
let r = await chrome(html([{ name: 'age', value: '40' }, { name: 'seq' }], ['seq'], {}, look));
t('the box takes no typing', 'P1 P5 P6', 'value stays blank', r, r.value === '' && r.readOnly === true);
t('a screen reader hears that the box is read only, and Tab still reaches it', 'P5', 'aria-readonly true, focus', r, r.aria === 'true' && r.focus === true);
t('the blank box says when the number comes', 'P5', 'Assigned when the record is saved', r.ph, r.ph === 'Assigned when the record is saved');
t('the text of the blank box fits a box of REDCap\'s usual width', 'P5', 'text narrower than the box', [Math.round(r.phWidth), Math.round(r.width)], r.phWidth <= r.width - 6, 'COUNTER-PLACEHOLDER');
t('the box looks different from a box the person fills in', 'P5', 'another colour, border or cursor', r.sameLook ? 'the same background, text, border and cursor' : 'different', !r.sameLook, 'COUNTER-LOOK');
r = await chrome(html([{ name: 'age', value: '40' }, { name: 'seq', value: '17' }], ['seq'], {}, look));
t('a box that holds a number keeps it and takes no typing', 'P5', '17', r, r.value === '17' && r.readOnly === true);
t('a numbered box says somewhere on the page why it cannot be changed', 'P5', 'a title, a description or another look', { title: r.title, desc: r.desc, sameLook: r.sameLook }, !!(r.title || r.desc || !r.sameLook), 'COUNTER-LOOK');
r = await chrome(html([{ name: 'age', value: '40' }, { name: 'seq' }], ['seq'], {}, look), '375,800');
t('375 px wide: the box is on the page and takes no typing', 'P5', 'read only', r, r.readOnly === true && r.value === '' && r.width > 0);
r = await chrome(html([{ name: 'age', value: '40' }, { name: 'seq', value: '17' }], ['seq'], { survey: true }, look));
t('a survey page hides the row', 'P16', 'display none', r.row, r.row === 'none');
// a record already saved whose person does not qualify: the page cannot tell, the text still promises a number
r = await chrome(html([{ name: 'eligible', value: '0' }, { name: 'age', value: '40' }, { name: 'seq' }], ['seq'], {}, look));
t('a saved record that is not counted (eligible 0): the blank box promises no number', 'P5', 'another text, such as "Given to people who qualify"', r.ph, r.ph !== 'Assigned when the record is saved', 'COUNTER-PLACEHOLDER');
// a value put in by another script
r = await chrome(html([{ name: 'age', value: '40' }, { name: 'seq' }], ['seq'], {}, 'const el=document.getElementsByName("seq")[0];el.value="55";el.dispatchEvent(new Event("change",{bubbles:true}));await sleep(1500);return {value:el.value};'));
t('a value another script puts into the box is sent (the server reports it, the page does not stop it)', 'P5', '55 stays', r, r.value === '55');
// beside a hard rule
r = await chrome(html([{ name: 'age', value: '40' }, { name: 'seq' }], ['seq'], { rules: [{ type: 'counter', fields: ['seq'] }, { type: 'required', fields: ['seq'], blockSave: 'hard' }] },
  'const b=document.querySelector("button");let asked=0;window.alert=()=>{asked++;};window.confirm=()=>{asked++;return false;};b.click();const ev=new Event("submit",{bubbles:true,cancelable:true});document.forms[0].dispatchEvent(ev);await sleep(300);return {asked,prevented:ev.defaultPrevented};'));
t('@UVREQUIRED hard on the counter box does not hold the save', 'P5', 'no message', r, r.asked === 0);

// ---- 2. times -----------------------------------------------------------------------
const timing = 'await sleep(100);const ev=(el,v)=>{el.value=v;const t=performance.now();el.dispatchEvent(new Event("input",{bubbles:true}));el.dispatchEvent(new Event("change",{bubbles:true}));el.dispatchEvent(new Event("blur",{bubbles:true}));return performance.now()-t;};'
  + 'const el=document.getElementsByName("f1")[0];const a=[];for(let i=0;i<60;i++)a.push(ev(el,String(i)));a.sort((x,y)=>x-y);'
  + 'const ro=[...document.querySelectorAll("input")].filter(e=>e.readOnly).length;return {engine:window.__t1-window.__t0,med:a[30],p95:a[57],ro};';
for (const size of [50, 500, 2000]) for (const k of [0, 1, 25]) {
  const names = []; for (let i = 0; i < size; i++) names.push({ name: 'f' + i, value: i % 3 ? String(i) : '' });
  const counters = []; for (let i = 0; i < k; i++) { counters.push('seq' + i); names.splice(2 * i + 2, 0, { name: 'seq' + i }); }
  const got = []; let page;
  for (let i = 0; i < 5; i++) { page = html(names, counters, {}, timing); got.push(await chrome(page)); }
  const med = (f) => got.map(f).sort((x, y) => x - y)[2];
  const cfg = /id="inspire-validator-config">(.*?)<\/script>/s.exec(page)[1].length;
  perf.push(['page: engine run, ' + k + ' counters', size + ' fields', med((x) => x.engine).toFixed(1), Math.max(...got.map((x) => x.engine)).toFixed(1), 0, cfg]);
  perf.push(['page: one change event, ' + k + ' counters', size + ' fields', med((x) => x.med).toFixed(2), Math.max(...got.map((x) => x.p95)).toFixed(2), 0, cfg]);
  t('all ' + k + ' counter boxes of a form of ' + size + ' fields are read only', 'P5', String(k), got[0].ro, got[0].ro === k);
  if (size === 500) t('a change event on a form of 500 fields with ' + k + ' counters takes under 50 ms', 'P5', '< 50 ms', med((x) => x.med).toFixed(2) + ' ms', med((x) => x.med) < 50);
}
perf.forEach((p) => console.log(p.join(' | ')));
const csv = (list, head) => [head].concat(list).map((r) => r.map((c) => /[",\n]/.test(String(c)) ? '"' + String(c).replace(/"/g, '""') + '"' : c).join(',')).join('\n') + '\n';
if (process.argv[3]) fs.writeFileSync(process.argv[3], csv(rows, ['case', 'person', 'surface', 'expected', 'actual', 'result', 'evidence']));
if (process.argv[4]) fs.writeFileSync(process.argv[4], csv(perf, ['what', 'size', 'ms_median', 'ms_p95', 'queries', 'bytes']));
known.forEach((k) => console.log('  ' + k.slice(0, 300)));
stopChrome();
console.log(n + ' checks, ' + known.length + ' show a known defect, ' + bad + ' unexpected');
process.exitCode = bad ? 1 : 0;
setTimeout(() => process.exit(), 1500).unref();
}
main().catch(async (e) => { console.error(e); stopChrome(); process.exit(1); });
