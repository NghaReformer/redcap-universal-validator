/*
 * rights_choices_page.cjs — a data entry form drawn the way REDCap 17 draws
 * one, in real Chromium, with the module's engine on it. Helper of
 * rights_choices_js.cjs; it runs no check of its own.
 */
'use strict';
const path = require('path');
const fs = require('fs');
const os = require('os');
const ROOT = path.join(__dirname, '..', '..', '..', '..');
const NM = process.env.UV_PLAYWRIGHT || path.join(os.homedir(), 'AppData/Roaming/npm/node_modules/n8n/node_modules/playwright-core');
const CHROME = process.env.UV_CHROME || path.join(os.homedir(), 'AppData/Local/ms-playwright/chromium-1234/chrome-win64/chrome.exe');
const ENGINE = fs.readFileSync(path.join(ROOT, 'js', process.env.UV_ENGINE || 'engine.min.js'), 'utf8');
const DEFAULTS = JSON.parse(fs.readFileSync(path.join(ROOT, 'tests', 'page_defaults.json'), 'utf8')).defaults;
const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');

function tr(f, inner) {
  return `<tr id="${f.name}-tr" sq_id="${f.name}"${f.branchHidden ? ' style="display:none"' : ''}><td class="labelrc col-7"><label id="label-${f.name}">${esc(f.label || 'Label of ' + f.name)}</label></td><td class="data col-5">${inner}</td></tr>`;
}
/* f: {name, type, codes: [[code, label]...], value, readonly} */
function field(f) {
  const ro = f.readonly ? ' disabled' : '';
  const v = f.value == null ? '' : f.value;
  const lab = (c) => esc(c[1] == null ? 'Label ' + c[0] : c[1]);
  if (f.type === 'dropdown') {
    return tr(f, `<select role="listbox" aria-labelledby="label-${f.name}" class="x-form-text x-form-field" name="${f.name}" tabindex="0"${ro}><option value=""></option>`
      + f.codes.map((c) => `<option value="${esc(c[0])}"${String(v) === String(c[0]) ? ' selected' : ''}>${lab(c)}</option>`).join('') + '</select>');
  }
  if (f.type === 'radio') {
    return tr(f, `<input class="hiddenradio" type="text" name="${f.name}" value="${esc(v)}" tabindex="-1" style="display:none">`
      + f.codes.map((c) => `<div class="${f.horizontal ? 'choicehoriz' : 'choicevert'}"><input type="radio" id="opt-${f.name}_${esc(c[0])}" name="${f.name}___radio" value="${esc(c[0])}" aria-labelledby="label-${f.name} label-${f.name}-${esc(c[0])}"${String(v) === String(c[0]) ? ' checked' : ''}${ro} onclick="document.forms.form['${f.name}'].value=this.value;"> <label class="mc" id="label-${f.name}-${esc(c[0])}" for="opt-${f.name}_${esc(c[0])}">${lab(c)}</label></div>`).join(''));
  }
  if (f.type === 'checkbox') {
    const on = v || [];
    return tr(f, f.codes.map((c) => { const k = on.indexOf(c[0]) >= 0; return `<div class="choicevert"><input type="checkbox" id="id-__chk__${f.name}_RC_${esc(c[0])}" name="__chkn__${f.name}" code="${esc(c[0])}"${k ? ' checked' : ''}${ro} onclick="document.forms.form['__chk__${f.name}_RC_${esc(c[0])}'].value=this.checked?this.getAttribute('code'):''"><input type="hidden" value="${k ? esc(c[0]) : ''}" name="__chk__${f.name}_RC_${esc(c[0])}"> <label class="mc" for="id-__chk__${f.name}_RC_${esc(c[0])}">${lab(c)}</label></div>`; }).join(''));
  }
  return tr(f, `<input type="text" name="${f.name}" value="${esc(v)}" class="x-form-text x-form-field"${f.readonly ? ' readonly' : ''}>`);
}
function html(fields, config, opts) {
  opts = opts || {};
  const cfg = JSON.stringify(Object.assign({}, DEFAULTS, { singleFields: [], pooledFields: [] }, config)).replace(/</g, '\\u003c');
  return `<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>t</title></head><body><div id="center">
<script type="application/json" id="inspire-validator-config">${cfg}</script>
<script>window.__saves=[];window.__dialogs=[];
function dataEntrySubmit(ob){ var d={}, fd=new FormData(document.forms.form); fd.forEach(function(v,k){ (d[k]=d[k]||[]).push(v); }); window.__saves.push(d); return false; }
</script>
<form name="form" id="form" onsubmit="return false"><table id="questiontable" role="presentation"><tbody>${fields.map(field).join('\n')}</tbody></table>
<button type="button" name="submit-btn-saverecord" id="submit-btn-saverecord" onclick="dataEntrySubmit(this);return false;">Save &amp; Exit Form</button></form></div>
<script>${opts.before || ''}</script><script>window.__t0=performance.now();document.addEventListener('DOMContentLoaded',function(){window.__boot=-1;});</script><script>${ENGINE.replace(/<\/script/g, '<\\/script')}</script><script>document.addEventListener('DOMContentLoaded',function(){window.__boot=performance.now()-window.__t0;});</script></body></html>`;
}
async function launch() {
  const { chromium } = require(NM);
  const server = await chromium.launchServer({ executablePath: CHROME });
  const pid = server.process().pid;
  const b = await chromium.connect(server.wsEndpoint());
  // close() can hang and leave the browser behind, so its process tree is stopped by id
  const end = (code) => { try { require('child_process').execFileSync('taskkill', ['/PID', String(pid), '/T', '/F'], { stdio: 'ignore', timeout: 15000 }); } catch (e) { /* gone already */ } process.exit(code); };
  process.stdout.on('error', () => end(1));
  process.on('SIGTERM', () => end(1)); process.on('SIGINT', () => end(1));
  process.on('uncaughtException', (e) => { console.error(e); end(1); });
  const limit = setTimeout(() => { console.error('time limit'); end(2); }, 1000 * (+process.env.UV_LIMIT || 110));
  b.end = (code) => { clearTimeout(limit); end(code || 0); };
  return b;
}
async function open(browser, fields, config, opts) {
  opts = opts || {};
  const ctx = await browser.newContext({ viewport: opts.viewport || { width: 1280, height: 900 }, hasTouch: !!opts.touch });
  const page = await ctx.newPage();
  page.dialogs = []; page.errors = [];
  page.on('dialog', async (d) => { page.dialogs.push(d.type() + ': ' + d.message()); if (opts.accept) await d.accept(); else await d.dismiss(); });
  page.on('pageerror', (e) => page.errors.push(String(e)));
  await page.setContent(html(fields, config, opts), { waitUntil: 'load' });
  return page;
}
/* what a person sees of one field */
const look = (page, name) => page.evaluate((name) => {
  const vis = (el) => !!el && el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden';
  const row = document.getElementById(name + '-tr');
  const sel = document.querySelector('select[name="' + name + '"]:not([data-uv-parking])');
  const out = { offered: [], value: null, stale: [] };
  if (sel) { out.offered = [...sel.options].map((o) => o.value).filter((v) => v !== ''); out.value = sel.value; out.stale = [...sel.options].filter((o) => o.getAttribute('data-uv-stale')).map((o) => o.value); }
  else {
    const rs = document.getElementsByName(name + '___radio');
    if (rs.length) { out.offered = [...rs].filter(vis).map((r) => r.value); out.value = ([...rs].find((r) => r.checked) || {}).value || ''; }
    else { const cs = document.getElementsByName('__chkn__' + name); out.offered = [...cs].filter(vis).map((r) => r.getAttribute('code')); out.value = [...cs].filter((r) => r.checked).map((r) => r.getAttribute('code')); }
  }
  const m = row ? [...row.querySelectorAll('[id^="uvalidate-msg"]')].filter(vis).map((e) => e.textContent.trim()).filter(Boolean) : [];
  out.msg = m;
  return out;
}, name);
const saveClick = async (page) => {
  const before = await page.evaluate(() => window.__saves.length);
  await page.click('#submit-btn-saverecord'); await page.waitForTimeout(50);
  return page.evaluate((b) => ({ saved: window.__saves.length > b, data: window.__saves[window.__saves.length - 1] || null,
    dialog: [...document.querySelectorAll('[role="dialog"],[role="alertdialog"]')].filter((e) => e.getClientRects().length).map((e) => e.textContent.replace(/\s+/g, ' ').trim()) }), before);
};
module.exports = { launch, open, look, saveClick, html, ROOT };
