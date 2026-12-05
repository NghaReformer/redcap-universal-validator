/*
 * vendor_check_js.cjs - `node tools/vendor.cjs --check` refuses a vendored
 * file that is not the reviewed one.
 *
 * tools/vendor.cjs writes js/vendor/<lib>/VENDOR.json itself, so a file
 * changed by hand together with a VENDOR.json written to match would pass a
 * check against VENDOR.json alone. The check compares every file with the
 * sha256 in tools/vendor_pins.json, the reviewed pin (scan review
 * 2026-12-04, SR-22). This suite copies the pins and the vendored files into
 * a temporary folder and runs the check there (--root), unchanged and then
 * with each kind of tampering.
 *
 * Run:  node tests/vendor_check_js.cjs
 */
'use strict';
const fs = require('fs');
const os = require('os');
const path = require('path');
const crypto = require('crypto');
const cp = require('child_process');

let n = 0, fail = 0;
function check(label, cond, got) {
  n++;
  if (!cond) { fail++; console.error('FAIL: ' + label + (got !== undefined ? ' (got ' + JSON.stringify(got) + ')' : '')); }
}
const ROOT = path.join(__dirname, '..');
const TOOL = path.join(ROOT, 'tools', 'vendor.cjs');
const sha256 = (b) => crypto.createHash('sha256').update(b).digest('hex');

function copyTree(from, to) {
  fs.mkdirSync(to, { recursive: true });
  for (const e of fs.readdirSync(from, { withFileTypes: true })) {
    const a = path.join(from, e.name), b = path.join(to, e.name);
    if (e.isDirectory()) copyTree(a, b); else fs.copyFileSync(a, b);
  }
}
/* A temporary module folder holding the pins and js/vendor/, changed by edit(dir). */
function run(edit) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'uv-vendor-'));
  try {
    fs.mkdirSync(path.join(dir, 'tools'));
    fs.copyFileSync(path.join(ROOT, 'tools', 'vendor_pins.json'), path.join(dir, 'tools', 'vendor_pins.json'));
    copyTree(path.join(ROOT, 'js', 'vendor'), path.join(dir, 'js', 'vendor'));
    if (edit) edit(dir);
    const r = cp.spawnSync(process.execPath, [TOOL, '--check', '--root=' + dir], { encoding: 'utf8' });
    return { code: r.status, out: (r.stdout || '') + (r.stderr || '') };
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
}
const LIB = path.join('js', 'vendor', 'zxing-wasm');
/* Change one vendored file and write VENDOR.json to match it, as a hand edit that covers its tracks would. */
function tamperWithRecord(name, change) {
  return (dir) => {
    const p = path.join(dir, LIB, name);
    const buf = change(fs.readFileSync(p));
    fs.writeFileSync(p, buf);
    const recPath = path.join(dir, LIB, 'VENDOR.json');
    const rec = JSON.parse(fs.readFileSync(recPath, 'utf8'));
    rec.files[name] = { sha256: sha256(buf), bytes: buf.length };
    fs.writeFileSync(recPath, JSON.stringify(rec, null, 2) + '\n');
  };
}

const ok = run(null);
check('the committed files pass --check', ok.code === 0 && /match their pins/.test(ok.out), ok);

let r = run(tamperWithRecord('zxing-reader.js', (b) => Buffer.concat([b, Buffer.from('\n// changed\n')])));
check('a changed reader script with a VENDOR.json written to match is refused against the pin',
  r.code !== 0 && /zxing-reader\.js differs from the sha256 pinned/.test(r.out), r);

r = run(tamperWithRecord('zxing_reader.wasm', (b) => { const c = Buffer.from(b); c[c.length - 1] ^= 1; return c; }));
check('a changed .wasm with a VENDOR.json written to match is refused against the pin',
  r.code !== 0 && /zxing_reader\.wasm differs from the sha256 pinned/.test(r.out), r);

r = run(tamperWithRecord('LICENSE-zxing-cpp.txt', (b) => Buffer.concat([b, Buffer.from(' ')])));
check('a changed licence file (an extra download) is refused against its pinned sha256',
  r.code !== 0 && /LICENSE-zxing-cpp\.txt differs from the sha256 pinned/.test(r.out), r);

r = run((dir) => {
  const p = path.join(dir, LIB, 'zxing-reader.js');
  fs.writeFileSync(p, Buffer.concat([fs.readFileSync(p), Buffer.from(' ')]));
});
check('a changed file with VENDOR.json left alone is refused', r.code !== 0 && /differs from VENDOR\.json/.test(r.out), r);

r = run((dir) => {
  const p = path.join(dir, 'tools', 'vendor_pins.json');
  const j = JSON.parse(fs.readFileSync(p, 'utf8'));
  delete j.libraries['zxing-wasm'].sha256['zxing-reader.js'];
  fs.writeFileSync(p, JSON.stringify(j, null, 2));
});
check('a copied file with no sha256 in the pin is refused', r.code !== 0 && /zxing-reader\.js has no sha256/.test(r.out), r);

r = run((dir) => fs.writeFileSync(path.join(dir, LIB, 'extra.js'), 'x'));
check('a file VENDOR.json does not list is refused', r.code !== 0 && /extra\.js is in/.test(r.out), r);

const pins = JSON.parse(fs.readFileSync(path.join(ROOT, 'tools', 'vendor_pins.json'), 'utf8')).libraries;
for (const [lib, pin] of Object.entries(pins)) {
  for (const to of Object.values(pin.files)) {
    check(lib + ': ' + to + ' has a pinned sha256', pin.sha256 && /^[0-9a-f]{64}$/.test(pin.sha256[to] || ''));
  }
}

console.log((fail ? 'FAILED' : 'OK') + ' — vendor_check_js: ' + n + ' checks, ' + fail + ' failure(s)');
process.exit(fail ? 1 : 0);
